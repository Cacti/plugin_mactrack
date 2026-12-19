<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Verifies the Aruba AOS-CX default device types dispatch to registered
 * scanner callbacks, including repair of callback names on upgrade.
 */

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

it('repairs only known obsolete aruba defaults on upgrade', function () {
	mactrack_test_queue_return('db_fetch_cell', '0');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
	mactrack_test_queue_return('db_fetch_cell_prepared', '0');
	mactrack_test_queue_return('db_fetch_cell_prepared', '1');
	mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW COLUMNS FROM mac_track_ips', [
		['Field' => 'port_number', 'Type' => 'varchar(30)'],
	]);
	mactrack_database_upgrade();

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], static function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'UPDATE mac_track_device_types') !== false;
	}));

	expect($updates)->toHaveCount(4);
	expect($updates[0]['params'])->toBe([
		'get_aruba_oscx_switch_ports', 'Aruba 6300-default', 'get_oscx_switch_ports',
	]);
	expect($updates[1]['params'])->toBe([
		'get_aruba_oscx_arp_table', 'Aruba 6300-default', 'get_oscx_arp_table',
	]);
	expect($updates[2]['params'])->toBe([
		'get_aruba_oscx_switch_ports', 'Aruba 6200-default', 'get_oscx_switch_ports',
	]);
	expect($updates[3]['params'])->toBe([
		'get_aruba_oscx_arp_table', 'Aruba 6200-default', 'get_oscx_arp_table',
	]);
	expect($updates[0]['sql'])->toContain('AND scanning_function = ?');
	expect($updates[1]['sql'])->toContain('AND ip_scanning_function = ?');

	$inserts = array_column(array_filter($GLOBALS['__test_db_calls'], static function ($call) {
		return $call['fn'] === 'db_execute' && (strpos($call['sql'], "'Aruba 6300-default'") !== false || strpos($call['sql'], "'Aruba 6200-default'") !== false) && strpos($call['sql'], 'INSERT INTO mac_track_device_types') !== false;
	}), 'sql');
	expect($inserts)->toHaveCount(2);
	$callbacks = "'get_aruba_oscx_switch_ports','get_aruba_oscx_arp_table'";
	expect($inserts[0])->toContain($callbacks);
	expect($inserts[1])->toContain($callbacks);
});

it('uses registered callback names for seeded aruba types', function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_aruba_oscx.php');

	expect(is_callable('get_aruba_oscx_switch_ports'))->toBeTrue();
	expect(is_callable('get_aruba_oscx_arp_table'))->toBeTrue();

	$source = file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');
	expect(substr_count($source, "'get_aruba_oscx_switch_ports','get_aruba_oscx_arp_table'"))->toBe(4);
});

it('seeds aruba oscx callbacks in setup_database', function () {
	// The COUNT(*) gate uses == 0; PHP 8 treats '' == 0 as false, so the
	// stub must return the string '0' rather than its empty-string default.
	mactrack_test_queue_return('db_fetch_cell', '0');
	mactrack_test_queue_return_for('db_fetch_cell', "description LIKE '%-default'", '0');
	mactrack_setup_database();

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], static function ($call) {
		return $call['fn'] === 'db_execute' && (strpos($call['sql'], "'Aruba 6300-default'") !== false || strpos($call['sql'], "'Aruba 6200-default'") !== false) && strpos($call['sql'], 'INSERT INTO mac_track_device_types') !== false;
	}));
	expect($inserts)->toHaveCount(2);
	$callbacks = "'get_aruba_oscx_switch_ports','get_aruba_oscx_arp_table'";
	expect($inserts[0]['sql'])->toContain($callbacks);
	expect($inserts[1]['sql'])->toContain($callbacks);
});
