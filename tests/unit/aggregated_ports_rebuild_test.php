<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Covers mactrack_rebuild_aggregated_ports() and its schema helper, which
 * rename mac_track_aggregated_ports aside, recreate the modified table, copy
 * it back one scan date at a time with normalized MAC addresses, and drop the
 * old table once every date has been copied.
 */

const MACTRACK_REBUILD_KEY_COLUMNS = ['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id', 'authorized'];

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/setup.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/includes/database.php');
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
 * Stub whether a table exists (drives mactrack_db_table_exists()).
 *
 * @param string $table  Table name.
 * @param bool   $exists Whether SHOW TABLES should find it.
 *
 * @return void
 */
function mactrack_rebuild_stub_table(string $table, bool $exists): void {
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE '$table'", $exists ? [['t' => $table]] : []);
}

/**
 * Stub the SHOW INDEXES rows for a table (drives mactrack_db_key_exists()).
 * The longer (source) name is a superstring of the live name, so callers
 * must stub the source before the live table.
 *
 * @param string                                $table Table name.
 * @param array<int, array<string, int|string>> $rows  Index rows.
 *
 * @return void
 */
function mactrack_rebuild_stub_show_indexes(string $table, array $rows): void {
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW INDEXES FROM $table", $rows);
}

/**
 * Stub the unique-key probe (drives mactrack_aggregated_ports_key_is_unique()).
 *
 * @param string $table      Table name.
 * @param int    $non_unique 0 for UNIQUE, 1 otherwise.
 *
 * @return void
 */
function mactrack_rebuild_stub_unique_key(string $table, int $non_unique): void {
	$rows = [];

	foreach (MACTRACK_REBUILD_KEY_COLUMNS as $i => $column) {
		$rows[] = ['Key_name' => 'port_number', 'Non_unique' => $non_unique, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
	}

	mactrack_test_queue_return_for('db_fetch_assoc_prepared', "SHOW INDEX FROM $table WHERE Key_name = ?", $rows);
}

/**
 * Stub the SHOW COLUMNS probe used by the schema normalizer.
 *
 * @param string $type Column type returned for row_id/port_number.
 *
 * @return void
 */
function mactrack_rebuild_stub_column_type(string $type): void {
	mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE', ['Field' => 'col', 'Type' => $type]);
}

/**
 * Stub the remaining-row COUNT guard before the source table is dropped.
 *
 * @param int $count Rows the COUNT(*) should report remaining.
 *
 * @return void
 */
function mactrack_rebuild_stub_source_count(int $count): void {
	mactrack_test_queue_return_for('db_fetch_cell', 'COUNT(*) FROM mac_track_aggregated_ports_upgrade', (string) $count);
}

/**
 * Stub a held advisory lock (GET_LOCK/RELEASE_LOCK both succeed).
 *
 * @return void
 */
function mactrack_rebuild_stub_lock(): void {
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
}

/**
 * SQL of every recorded call whose SQL contains $fragment.
 *
 * @param string $fragment SQL substring.
 *
 * @return array<int, string>
 */
function mactrack_rebuild_calls_matching(string $fragment): array {
	return array_values(array_filter(
		array_column($GLOBALS['__test_db_calls'], 'sql'),
		static fn ($sql) => strpos((string) preg_replace('/\s+/', ' ', $sql), $fragment) !== false
	));
}

it('is a no-op when already rebuilt with healthy key', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('GET_LOCK'))->toBe([]);
});

it('finishes cleanup when completion flag is set with drained work table', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_source_count(0);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('INSERT INTO mac_track_aggregated_ports'))->toBe([]);
});

it('still defers when cleanup fails even with completed flag', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_source_count(0);
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	mactrack_rebuild_stub_show_indexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
	// The port-number column is widened before the drained table is dropped.
	mactrack_test_queue_return('db_execute', true);
	mactrack_test_queue_return('db_execute', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('RELEASE_LOCK'))->toHaveCount(1);
});

it('does not discard uncopied rows when completed flag is set', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_source_count(7);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('DROP TABLE'))->toBe([]);
});

it('repairs a non-unique key when already rebuilt', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 1);
	mactrack_rebuild_stub_lock();

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
});

it('records completion when no aggregated table exists', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', false);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->toBe('on');
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
});

it('defers the rebuild on lock contention', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('detects concurrent completion after locking', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	// Flag reads off before the lock, then on just after acquiring it.
	mactrack_test_queue_return('read_config_option', '');
	mactrack_test_queue_return('read_config_option', 'on');

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('RELEASE_LOCK'))->toHaveCount(1);
});

it('renames, copies per scan date, and drops on rebuild', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	// row_id/port_number still on the legacy types, so both are widened.
	mactrack_rebuild_stub_column_type('int(10) unsigned');
	// The destination key is already unique, so normalization passes.
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	// One scan date to copy.
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();

	expect(mactrack_rebuild_calls_matching('RENAME TABLE mac_track_aggregated_ports TO mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('ALTER TABLE mac_track_aggregated_ports_upgrade ADD INDEX `date_last`'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('MODIFY COLUMN row_id bigint(20)'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('MODIFY COLUMN port_number varchar(30)'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('INSERT INTO mac_track_aggregated_ports'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('ON DUPLICATE KEY UPDATE count_rec = mac_track_aggregated_ports.count_rec + VALUES(count_rec)'))->toHaveCount(1);
	// The newer survivor's descriptive fields win on a merge.
	expect(mactrack_rebuild_calls_matching('port_name = VALUES(port_name)'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('DELETE FROM'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('TRANSACTION'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->toBe('on');
});

it('resumes without renaming when the source exists', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', false);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_lock();
	// The destination is already on the target column types (no ALTER).
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	// Source already carries the date_last index, so it is not re-added.
	mactrack_rebuild_stub_show_indexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
	mactrack_rebuild_stub_source_count(0);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();

	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('CREATE TABLE mac_track_aggregated_ports LIKE mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('ADD INDEX `date_last`'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('MODIFY COLUMN row_id'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
});

it('aborts rebuild when the unique key cannot be established', function () {
	mactrack_rebuild_stub_source_count(0);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	// Key stays non-unique even after the ADD attempt (simulates a failed
	// ALTER) and the existing key is present, so it is dropped first.
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 1);
	mactrack_rebuild_stub_show_indexes('mac_track_aggregated_ports', [['Key_name' => 'port_number']]);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();

	expect(mactrack_rebuild_calls_matching('DROP INDEX port_number'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('INSERT INTO mac_track_aggregated_ports'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS'))->toBe([]);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('returns false on a copy failure during rebuild', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
	mactrack_test_queue_return_for('db_execute_prepared', 'INSERT INTO mac_track_aggregated_ports', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('ROLLBACK'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS'))->toBe([]);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('defers rebuild when scan dates cannot be read from a non-empty source', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	// The scan-date lookup returns no dates (default), but the
	// COUNT still reports rows, so the source is not dropped.
	mactrack_rebuild_stub_source_count(5);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS'))->toBe([]);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('defers rebuild while a poller is running', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_lock();
	// A non-stale mactrack/master poller process is registered.
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM processes', [['started' => 100, 'now' => 150, 'timeout' => 3600]]);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toBe([]);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('returns poller_running false without a processes table', function () {
	mactrack_test_queue_return('db_table_exists', false);

	expect(mactrack_poller_running())->toBeFalse();
});

it('ignores stale registrations in poller_running', function () {
	mactrack_test_queue_return('db_table_exists', true);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM processes', [['started' => 0, 'now' => 100000, 'timeout' => 300]]);

	expect(mactrack_poller_running())->toBeFalse();
});

it('retries rebuild when dropping the drained source fails', function () {
	// Resume shape (source present, destination missing) keeps the db_execute
	// sequence to CREATE then DROP, so only the drop is forced to fail.
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', false);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_column_type('bigint(20) unsigned');
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_rebuild_stub_show_indexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
	mactrack_rebuild_stub_source_count(0);
	// CREATE TABLE and the single column MODIFY succeed; DROP TABLE fails.
	mactrack_test_queue_return('db_execute', true);
	mactrack_test_queue_return('db_execute', true);
	mactrack_test_queue_return('db_execute', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
});

it('clears only the derived table before replaying an intact source on retry', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'copying');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	$calls    = array_column($GLOBALS['__test_db_calls'], 'sql');
	$truncate = array_search('TRUNCATE TABLE mac_track_aggregated_ports', $calls, true);
	$copy     = array_search(mactrack_rebuild_calls_matching('INSERT INTO mac_track_aggregated_ports')[0], $calls, true);
	expect($truncate)->not->toBeFalse();
	expect($copy)->not->toBeFalse();
	expect($truncate)->toBeLessThan($copy);
	expect(mactrack_rebuild_calls_matching('DELETE FROM'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('TRANSACTION'))->toBe([]);
});

it('stops before copying when destination cannot be cleared on retry', function () {
	set_config_option('mt_aggregated_ports_rebuilt', 'copying');
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
	mactrack_test_queue_return_for('db_execute_prepared', 'TRUNCATE TABLE', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('INSERT INTO'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE'))->toBe([]);
});

it('keeps unmarked legacy tables for recovery', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '1');

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('TRUNCATE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('INSERT INTO'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('DROP TABLE'))->toBe([]);
});

it('allows unmarked source to restart when the destination is empty', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_rebuild_stub_unique_key('mac_track_aggregated_ports', 0);
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '0');

	expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
	expect(mactrack_rebuild_calls_matching('TRUNCATE TABLE'))->toHaveCount(1);
});

it('leaves the original table untouched on failed rename', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', false);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_test_queue_return('db_execute', false);

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('RENAME TABLE'))->toHaveCount(1);
	expect(mactrack_rebuild_calls_matching('SELECT DISTINCT date_last'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('TRUNCATE TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('INSERT INTO'))->toBe([]);
});

it('does not modify legacy tables on failed restart marker', function () {
	mactrack_rebuild_stub_table('mac_track_aggregated_ports_upgrade', true);
	mactrack_rebuild_stub_table('mac_track_aggregated_ports', true);
	mactrack_rebuild_stub_lock();
	mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '0');
	foreach (['', '', '', ''] as $value) {
		mactrack_test_queue_return('read_config_option', $value);
	}

	expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
	expect(mactrack_rebuild_calls_matching('TRUNCATE TABLE'))->toBe([]);
	expect(mactrack_rebuild_calls_matching('INSERT INTO'))->toBe([]);
});
