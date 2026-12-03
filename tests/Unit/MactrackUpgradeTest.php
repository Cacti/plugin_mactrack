<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the version-drift housekeeping in
 * mactrack_perform_upgrade() (setup.php), including the upgrade-time manifest
 * prune (mactrack_prune_files()). The background CLI runs this routine; the
 * web hook only launches that CLI.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = array();
	$GLOBALS['__test_cacti_log']       = array();
	$GLOBALS['__test_next_returns']    = array();
	$GLOBALS['__test_matched_returns'] = array();
	$GLOBALS['__test_config_options']  = array('mt_convert_readstrings' => 'on');
});

it('runs the upgrade housekeeping and prune on a version drift', function () {
	// Load the relocated schema + function libraries from the real checkout so
	// their functions are defined before we sandbox base_path.
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/includes/database.php';
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/lib/mactrack_functions.php';

	// Stored row present but disabled (status 0): drifts, yet skips the inner
	// install/schema-upgrade block (which depends on unstubbed Cacti core).
	mactrack_test_queue_return('db_fetch_row', array('version' => '1.0.0', 'status' => 0));
	// Permission realms already present -> the realm-insert branch is skipped.
	mactrack_test_queue_return('db_fetch_cell', '1');

	// Sandbox base_path (with empty include stubs + a minimal INFO) so the
	// upgrade-time prune runs against a throwaway tree, never the real checkout.
	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mactrack-upg-' . uniqid();
	mkdir($base . '/plugins/mactrack/includes', 0777, true);
	mkdir($base . '/plugins/mactrack/lib', 0777, true);
	file_put_contents($base . '/plugins/mactrack/INFO', "[info]\nversion = 9.9.9\nname = mactrack\nlongname = MacTrack\nauthor = x\nhomepage = x\n");
	file_put_contents($base . '/plugins/mactrack/includes/database.php', "<?php\n");
	file_put_contents($base . '/plugins/mactrack/lib/mactrack_functions.php', "<?php\n");
	file_put_contents($base . '/plugins/mactrack/lib/mactrack_vendors.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mactrack_perform_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	// The drift path ran (it updated plugin_config) and left the real tree intact.
	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($updates)->not->toBeEmpty();

	// The unregistered KVM prefix is added to the OUI table, after the version
	// update's housekeeping and before the upgrade returns.
	$vendors = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT IGNORE INTO mac_track_oui_database') !== false;
	}));

	expect($vendors)->toHaveCount(1);
	expect($vendors[0]['params'])->toBe(['525400', 'Virtual/KVM Host', '']);

	// The never-fired top_header_tabs hook and the tombstoned
	// mactrack_ajax.php realm entry are cleaned up on upgrade.
	$cleanup = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared'
			&& (strpos($call['sql'], 'DELETE FROM plugin_hooks') !== false || strpos($call['sql'], 'UPDATE plugin_realms') !== false);
	}));

	expect($cleanup)->toHaveCount(2);
	expect($cleanup[0]['params'])->toBe(['mactrack', 'top_header_tabs']);
	expect($cleanup[1]['sql'])->toContain("',mactrack_ajax.php,'");
	expect($cleanup[1]['params'])->toBe(['mactrack']);
});

it('reinstalls hooks and upgrades the schema when the plugin is not yet recorded', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/includes/database.php';
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/lib/mactrack_functions.php';

	// No stored plugin_config row: the install/schema-upgrade block runs.
	mactrack_test_queue_return('db_fetch_row', array());
	// Lookups mactrack_database_upgrade() makes outside the aggregated rebuild.
	mactrack_test_queue_return('db_fetch_cell', '0');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');
	mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW COLUMNS FROM mac_track_ips', array(
		array('Field' => 'port_number', 'Type' => 'varchar(30)'),
	));
	// The aggregated table is absent, so the rebuild records completion quickly.
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", array());

	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mactrack-upg-' . uniqid();
	mkdir($base . '/plugins/mactrack/includes', 0777, true);
	mkdir($base . '/plugins/mactrack/lib', 0777, true);
	file_put_contents($base . '/plugins/mactrack/INFO', "[info]\nversion = 9.9.9\nname = mactrack\nlongname = MacTrack\nauthor = x\nhomepage = x\n");
	file_put_contents($base . '/plugins/mactrack/includes/database.php', "<?php\n");
	file_put_contents($base . '/plugins/mactrack/lib/mactrack_functions.php', "<?php\n");
	file_put_contents($base . '/plugins/mactrack/lib/mactrack_vendors.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mactrack_perform_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	// The install block ran (hooks re-registered) and the version was recorded.
	$hooks = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_register_hook';
	});

	$updates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($hooks)->not->toBeEmpty();
	expect($updates)->not->toBeEmpty();
});

it('leaves the version unrecorded when the aggregated-ports rebuild cannot finish', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/includes/database.php';
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/lib/mactrack_functions.php';

	// No stored row: the install block runs and the rebuild is attempted first.
	mactrack_test_queue_return('db_fetch_row', array());
	// The aggregated table exists but the advisory lock is held, so the rebuild
	// cannot start and returns failure.
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", array(array('t' => 'mac_track_aggregated_ports')));
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports_upgrade'", array());
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

	$completed = mactrack_perform_upgrade();

	expect($completed)->toBeFalse();

	// Neither the hooks were re-registered nor the version recorded.
	$hooks = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_register_hook';
	});
	$updates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($hooks)->toBeEmpty();
	expect($updates)->toBeEmpty();

	// An upgrade that has not finished adds no vendors; the retry does.
	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos((string) $call['sql'], 'mac_track_oui_database') !== false;
	}))->toBeEmpty();
});

it('leaves the version unrecorded when shared MAC authorization ids cannot be repaired', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/includes/database.php';
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/lib/mactrack_functions.php';

	// No stored row and no aggregated table, so the rebuild has nothing to do
	// and the install block reaches the MAC authorization repair.
	mactrack_test_queue_return('db_fetch_row', array());
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_macauth'", array(array('t' => 'mac_track_macauth')));
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_macauth', array(array('Non_unique' => '1')));
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'HAVING COUNT(*) > 1', array(
		array('mac_address' => '001122334455', 'mac_id' => '5'),
		array('mac_address' => 'AABBCCDDEEFF', 'mac_id' => '5'),
	));
	mactrack_test_queue_return_for('db_execute_prepared', 'UPDATE mac_track_macauth', false);

	expect(mactrack_perform_upgrade())->toBeFalse();

	// The table definitions were not reapplied and the version was not recorded.
	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_register_hook'
			|| ($call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false);
	}))->toBeEmpty();
});

it('removes the dead hook and realm entry on an upgrade at the same version', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/includes/database.php';
	require_once $GLOBALS['config']['base_path'] . '/plugins/mactrack/lib/mactrack_functions.php';

	// Recorded at the current version and disabled, so a schema check
	// relaunched the upgrade without a version change.
	$info = plugin_mactrack_version();
	mactrack_test_queue_return('db_fetch_row', array('version' => $info['version'], 'status' => 0));

	mactrack_perform_upgrade();

	$sql = array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	}), 'sql');

	expect(array_filter($sql, fn ($q) => strpos($q, 'DELETE FROM plugin_hooks') !== false))->toHaveCount(1);
	expect(array_filter($sql, fn ($q) => strpos($q, 'UPDATE plugin_realms') !== false))->toHaveCount(1);
	// The version-change work (including recording the version) is skipped.
	expect(array_filter($sql, fn ($q) => stripos($q, 'UPDATE plugin_config') !== false))->toBeEmpty();
});
