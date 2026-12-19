<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Covers the repair of the mac_track_aggregated_ports `port_number` unique
 * key. The 4.9 upgrade recreated it as a plain index on every upgrade, so
 * poller passes inserted duplicate rows and Cacti's table refresh then
 * failed with "Duplicate entry ... for key 'port_number'".
 */

const MACTRACK_AGG_KEY_COLUMNS = ['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id', 'authorized'];

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/includes/database.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/setup.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_graph_calls']     = [];
	$GLOBALS['__test_graph_total']     = 0;
});

/**
 * SHOW INDEX rows for a `port_number` key over $columns.
 *
 * @param int                $non_unique 0 for a UNIQUE index, 1 otherwise.
 * @param array<int, string> $columns    Key columns in index order.
 *
 * @return array<int, array<string, int|string>>
 */
function mactrack_agg_key_rows(int $non_unique, array $columns = MACTRACK_AGG_KEY_COLUMNS): array {
	$rows = [];

	foreach ($columns as $i => $column) {
		$rows[] = ['Key_name' => 'port_number', 'Non_unique' => $non_unique, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
	}

	return $rows;
}

/**
 * Stub the table, its `port_number` key, and the lock.
 *
 * @param array<int, array<string, int|string>> $rows SHOW INDEX result.
 *
 * @return void
 */
function mactrack_agg_given_key(array $rows): void {
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['Tables_in_cacti' => 'mac_track_aggregated_ports']]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?', $rows);
	mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW INDEXES FROM mac_track_aggregated_ports', $rows);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
}

/**
 * Position of the first recorded call whose SQL contains $fragment.
 *
 * @param string $fragment SQL substring.
 *
 * @return int|null
 */
function mactrack_agg_call_index(string $fragment): ?int {
	foreach ($GLOBALS['__test_db_calls'] as $i => $call) {
		if (strpos(preg_replace('/\s+/', ' ', $call['sql']), $fragment) !== false) {
			return $i;
		}
	}

	return null;
}

/**
 * SQL of every recorded call whose SQL contains $fragment.
 *
 * @param string $fragment SQL substring.
 *
 * @return array<int, string>
 */
function mactrack_agg_calls_matching(string $fragment): array {
	return array_values(array_filter(
		array_column($GLOBALS['__test_db_calls'], 'sql'),
		static fn ($sql) => strpos($sql, $fragment) !== false
	));
}

/**
 * Stub the lookups mactrack_database_upgrade() makes outside this change.
 *
 * @return void
 */
function mactrack_agg_given_upgrade_fixtures(): void {
	mactrack_test_queue_return('db_fetch_cell', '0');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');
	mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW COLUMNS FROM mac_track_ips', [
		['Field' => 'port_number', 'Type' => 'varchar(30)'],
	]);
}

it('leaves intact unique key alone', function () {
	mactrack_agg_given_key(mactrack_agg_key_rows(0));

	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
	expect(mactrack_agg_call_index('GET_LOCK'))->toBeNull();
	expect(mactrack_agg_calls_matching('ALTER TABLE'))->toBe([]);
	expect(mactrack_agg_calls_matching('DELETE'))->toBe([]);
});

it('dedupes non-unique key before rebuilding the unique key', function () {
	mactrack_agg_given_key(mactrack_agg_key_rows(1));

	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();

	$order = [
		mactrack_agg_call_index('GET_LOCK'),
		mactrack_agg_call_index('BEGIN'),
		mactrack_agg_call_index('SUM(count_rec) AS count_rec'),
		mactrack_agg_call_index('DELETE a FROM mac_track_aggregated_ports'),
		mactrack_agg_call_index('COMMIT'),
		mactrack_agg_call_index('ALTER TABLE mac_track_aggregated_ports'),
		mactrack_agg_call_index('RELEASE_LOCK'),
	];

	expect($order)->not->toContain(null);
	$sorted = $order;
	sort($sorted);
	expect($order)->toBe($sorted);

	$merge = mactrack_agg_calls_matching('SUM(count_rec)')[0];
	expect($merge)
		->toContain('GROUP BY ' . implode(', ', MACTRACK_AGG_KEY_COLUMNS))
		->toContain('MIN(first_scan_date)')
		->toContain('MAX(date_last)');

	$delete = mactrack_agg_calls_matching('DELETE a FROM')[0];
	expect($delete)
		->toContain('a.authorized = d.authorized')
		->toContain('a.row_id < d.keep_id');

	expect(mactrack_agg_calls_matching('ALTER TABLE'))->toBe(
		['ALTER TABLE mac_track_aggregated_ports DROP INDEX `port_number`, ADD UNIQUE INDEX `port_number` (`' . implode('`, `', MACTRACK_AGG_KEY_COLUMNS) . '`)']
	);
	expect($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: Restored the mac_track_aggregated_ports unique key');
});

it('rebuilds unique key over the wrong columns', function () {
	mactrack_agg_given_key(mactrack_agg_key_rows(0, ['port_number', 'mac_address', 'device_id']));

	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
	expect(mactrack_agg_calls_matching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
});

it('adds missing key without a drop', function () {
	mactrack_agg_given_key([]);

	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
	expect(mactrack_agg_calls_matching('ALTER TABLE'))->toBe(
		['ALTER TABLE mac_track_aggregated_ports ADD UNIQUE INDEX `port_number` (`' . implode('`, `', MACTRACK_AGG_KEY_COLUMNS) . '`)']
	);
});

it('leaves missing table to the installer', function () {
	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
	expect(mactrack_agg_call_index('SHOW INDEX FROM'))->toBeNull();
	expect(mactrack_agg_call_index('GET_LOCK'))->toBeNull();
});

it('skips concurrent repair while another request holds the lock', function () {
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');
	mactrack_agg_given_key(mactrack_agg_key_rows(1));

	expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
	expect(mactrack_agg_call_index('BEGIN'))->toBeNull();
	expect(mactrack_agg_call_index('RELEASE_LOCK'))->toBeNull();
});

it('does not repeat repair finished by another request while waiting', function () {
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['Tables_in_cacti' => 'mac_track_aggregated_ports']]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
	mactrack_test_queue_return('db_fetch_assoc_prepared', mactrack_agg_key_rows(1)); // before the lock
	mactrack_test_queue_return('db_fetch_assoc_prepared', mactrack_agg_key_rows(0)); // after the lock

	expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
	expect(mactrack_agg_call_index('BEGIN'))->toBeNull();
	expect(mactrack_agg_calls_matching('ALTER TABLE'))->toBe([]);
	expect(mactrack_agg_call_index('RELEASE_LOCK'))->not->toBeNull();
});

it('rolls back and keeps the key on failed merge', function () {
	mactrack_agg_given_key(mactrack_agg_key_rows(1));
	mactrack_test_queue_return('db_execute_prepared', false); // merge UPDATE

	expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
	expect(mactrack_agg_call_index('ROLLBACK'))->not->toBeNull();
	expect(mactrack_agg_call_index('DELETE a FROM'))->toBeNull();
	expect(mactrack_agg_calls_matching('ALTER TABLE'))->toBe([]);
	expect(mactrack_agg_call_index('RELEASE_LOCK'))->not->toBeNull();
});

it('reports failed key rebuild', function () {
	mactrack_agg_given_key(mactrack_agg_key_rows(1));

	foreach ([true, true, false] as $result) { // UPDATE, DELETE, ALTER
		mactrack_test_queue_return('db_execute_prepared', $result);
	}

	expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: Could not restore the mac_track_aggregated_ports unique key');
	expect(mactrack_agg_call_index('RELEASE_LOCK'))->not->toBeNull();
});

it('normalizes satellite tables and delegates the aggregated table in separator migration', function () {
	mactrack_agg_given_upgrade_fixtures();
	mactrack_agg_given_key(mactrack_agg_key_rows(0));

	mactrack_database_upgrade();

	expect(read_config_option('mt_mac_separators_removed'))->toBe('on');
	expect(mactrack_agg_calls_matching('UPDATE mac_track_ports SET mac_address = REPLACE'))->toHaveCount(2);

	// The aggregated-ports table is no longer rewritten in place; the
	// dedicated rebuild renames it aside and repopulates it per scan date.
	expect(mactrack_agg_calls_matching('UPDATE mac_track_aggregated_ports SET mac_address'))->toBe([]);
	expect(mactrack_agg_calls_matching('RENAME TABLE mac_track_aggregated_ports TO mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
});

it('skips the separator migration on later upgrades', function () {
	set_config_option('mt_mac_separators_removed', 'on');
	mactrack_agg_given_upgrade_fixtures();
	mactrack_agg_given_key(mactrack_agg_key_rows(0));

	mactrack_database_upgrade();

	expect(mactrack_agg_calls_matching('REPLACE(mac_address'))->toBe([]);
	expect(mactrack_agg_calls_matching('INDEX port_number'))->toBe([]);
	expect(mactrack_agg_calls_matching('INDEX `port_number`'))->toBe([]);
});

it('widens an int row_id to bigint on upgrade', function () {
	mactrack_test_queue_return_for('db_fetch_cell', 'COUNT(*) FROM mac_track_aggregated_ports_upgrade', '0');
	mactrack_agg_given_upgrade_fixtures();
	mactrack_agg_given_key(mactrack_agg_key_rows(0));
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE ?', ['Field' => 'row_id', 'Type' => 'int(10) unsigned']);

	mactrack_database_upgrade();

	expect(mactrack_agg_calls_matching('MODIFY COLUMN row_id'))->toBe(
		['ALTER TABLE mac_track_aggregated_ports MODIFY COLUMN row_id bigint(20) unsigned NOT NULL auto_increment']
	);
});

it('leaves a bigint row_id alone on upgrade', function () {
	mactrack_agg_given_upgrade_fixtures();
	mactrack_agg_given_key(mactrack_agg_key_rows(0));
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE ?', ['Field' => 'row_id', 'Type' => 'bigint(20) unsigned']);

	mactrack_database_upgrade();

	expect(mactrack_agg_calls_matching('MODIFY COLUMN row_id'))->toBe([]);
});

it('uses a bigint row_id in fresh schema', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');

	expect($source)
		->toContain("['name' => 'row_id', 'unsigned' => true, 'type' => 'bigint(20)'")
		->not->toContain("['name' => 'row_id', 'unsigned' => true, 'type' => 'int(10)'");
});

it('launches the background upgrade when the key is not unique', function () {
	$info = plugin_mactrack_version();
	set_config_option('path_php_binary', PHP_BINARY);
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
	mactrack_agg_given_key(mactrack_agg_key_rows(1));

	mactrack_check_upgrade();

	$launches = array_values(array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background'));

	expect($launches)->toHaveCount(1);
	expect($launches[0]['params'][0])->toContain('upgrade_database.php');
	expect(read_config_option('mt_db_upgrade_notified'))->toBe('on');
	expect(mactrack_agg_call_index('UPDATE plugin_config'))->toBeNull();
});

it('leaves a disabled plugin alone in check_upgrade', function () {
	$info = plugin_mactrack_version();
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 0]);
	mactrack_agg_given_key(mactrack_agg_key_rows(1));

	mactrack_check_upgrade();

	expect(mactrack_agg_call_index('SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?'))->toBeNull();
});

it('does not relaunch while the upgrade is running', function () {
	set_config_option('path_php_binary', PHP_BINARY);
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', ['version' => '4.8', 'status' => 1]);
	// A registered upgrade process that has not outlived its timeout.
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => getmypid(), 'started' => 100, 'now' => 150, 'timeout' => 86400]);

	mactrack_check_upgrade();

	$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

	expect($launches)->toHaveCount(0);
});

it('does nothing in check_upgrade once the upgrade has finished', function () {
	$info = plugin_mactrack_version();
	set_config_option('path_php_binary', PHP_BINARY);
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
	// Realms already cover every file, so the inline realm repair is skipped.
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM plugin_realms', [
		['file' => 'mactrack_view_dashboard.php,mactrack_view_ips.php,mactrack_view_arp.php,mactrack_view_macs.php,mactrack_view_dot1x.php,mactrack_view_sites.php,mactrack_view_devices.php,mactrack_view_interfaces.php,mactrack_view_graphs.php,mactrack_ajax_admin.php,mactrack_devices.php,mactrack_snmp.php,mactrack_sites.php,mactrack_device_types.php,mactrack_utilities.php,mactrack_macwatch.php,mactrack_macauth.php,mactrack_vendormacs.php'],
	]);
	mactrack_agg_given_key(mactrack_agg_key_rows(0));

	mactrack_check_upgrade();

	$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

	expect($launches)->toHaveCount(0);
	expect(mactrack_agg_call_index('UPDATE plugin_config'))->toBeNull();
});

it('launches while the rebuild work table remains', function () {
	$info = plugin_mactrack_version();
	set_config_option('path_php_binary', PHP_BINARY);
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
	// The aggregated table is healthy (unique key)...
	mactrack_agg_given_key(mactrack_agg_key_rows(0));
	// ...but the renamed rebuild work table is still present.
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports_upgrade'", [['t' => 'mac_track_aggregated_ports_upgrade']]);

	mactrack_check_upgrade();

	$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

	expect($launches)->toHaveCount(1);
});

it('rebuilds aggregated ports before reinstalling in perform_upgrade', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');
	$body   = substr($source, (int) strpos($source, 'function mactrack_perform_upgrade('));

	$rebuild = strpos($body, 'mactrack_rebuild_aggregated_ports(');
	$install = strpos($body, 'plugin_mactrack_install(false);');

	expect($rebuild)->not->toBeFalse();
	expect($install)->not->toBeFalse();
	expect($rebuild)->toBeLessThan($install);
});

it('treats background upgrade as not running without a processes table', function () {
	mactrack_test_queue_return('db_table_exists', false);

	expect(mactrack_background_upgrade_running())->toBeFalse();
});

it('treats an expired registration as stale in background_upgrade_running', function () {
	mactrack_test_queue_return('db_table_exists', true);
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => 7, 'started' => 0, 'now' => 100000, 'timeout' => 300]);

	expect(mactrack_background_upgrade_running())->toBeFalse();
});

it('detects a dead worker before its timeout in background_upgrade_running', function () {
	if (!function_exists('posix_kill')) {
		test()->markTestSkipped('Process liveness requires POSIX support.');
	}

	$child = proc_open([PHP_BINARY, '-r', 'usleep(100000);'], [], $pipes);
	expect($child)->toBeResource();
	$pid = proc_get_status($child)['pid'];
	proc_close($child);
	mactrack_test_queue_return('db_table_exists', true);
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => $pid, 'started' => 100, 'now' => 101, 'timeout' => 86400]);

	expect(mactrack_background_upgrade_running())->toBeFalse();
});

it('keeps a live worker registered in background_upgrade_running', function () {
	mactrack_test_queue_return('db_table_exists', true);
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => getmypid(), 'started' => 100, 'now' => 101, 'timeout' => 86400]);

	expect(mactrack_background_upgrade_running())->toBeTrue();
});

it('rejects invalid process identifiers in background_upgrade_running', function () {
	foreach ([0, -1, PHP_INT_MAX] as $pid) {
		mactrack_test_queue_return('db_table_exists', true);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => $pid, 'started' => 100, 'now' => 101, 'timeout' => 86400]);

		expect(mactrack_background_upgrade_running())->toBeFalse();
	}
});
