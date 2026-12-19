<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Coverage for the fixes to issues #477, #478, and #479 in
 * lib/mactrack_functions.php.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']       = array();
	$GLOBALS['__test_next_returns']   = array();
	$GLOBALS['__test_config_options'] = array();
	$GLOBALS['__test_request_vars']   = array();
	$_SESSION                         = array();
});

it('reads the last runtime stats the poller stores with a trailing space', function () {
	$GLOBALS['__test_config_options']['stats_mactrack']       = 'Time:12.3456 ConcurrentProcesses:10 Devices:42 ';
	$GLOBALS['__test_config_options']['mt_collection_timing'] = 'disabled';

	ob_start();
	mactrack_display_stats();
	$output = ob_get_clean();

	expect($output)->toContain('LastRuntime: 12.3 seconds, Processes: 10 processes, Devices: 42');
});

it('parses stats regardless of order or extra whitespace', function () {
	expect(mactrack_parse_stats("  Devices:7   Time:1.5\tConcurrentProcesses:3 "))->toBe(array(
		'Devices'             => '7',
		'Time'                => '1.5',
		'ConcurrentProcesses' => '3',
	));
	expect(mactrack_parse_stats(''))->toBe(array());
});

it('keeps zero-only text filters that core collapses to a single zero', function () {
	$filters = array(
		'mac_filter' => array(
			'filter'  => FILTER_CALLBACK,
			'default' => '',
			'options' => array('options' => 'sanitize_search_string'),
		),
		'ip_filter' => array(
			'filter'  => FILTER_CALLBACK,
			'default' => '',
			'options' => array('options' => 'sanitize_search_string'),
		),
		'vlan' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '-1',
		),
	);

	$GLOBALS['__test_request_vars'] = array(
		'mac_filter' => '00',
		'ip_filter'  => '0',
		'vlan'       => '00',
	);

	mactrack_validate_store_request_vars($filters, 'sess_test');

	expect($GLOBALS['__test_request_vars']['mac_filter'])->toBe('00');
	expect($_SESSION['sess_test_mac_filter'])->toBe('00');
	expect($GLOBALS['__test_request_vars']['ip_filter'])->toBe('0');
	expect($GLOBALS['__test_request_vars']['vlan'])->toBe('0');
});

it('leaves cleared filters at their defaults', function () {
	$filters = array(
		'mac_filter' => array(
			'filter'  => FILTER_CALLBACK,
			'default' => '',
			'options' => array('options' => 'sanitize_search_string'),
		),
	);

	$GLOBALS['__test_request_vars'] = array('mac_filter' => '00');
	mactrack_test_queue_return('isset_request_var', true);

	mactrack_validate_store_request_vars($filters, 'sess_test');

	expect($GLOBALS['__test_request_vars']['mac_filter'])->toBe('0');
});

it('backfills VLANs still used by stored MAC history once', function () {
	mactrack_backfill_vlans();
	mactrack_backfill_vlans();

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && strpos($call['sql'], 'INSERT IGNORE INTO mac_track_vlans') !== false;
	}));

	expect($inserts)->toHaveCount(2);
	expect($inserts[0]['sql'])->toContain('FROM mac_track_ports');
	expect($inserts[1]['sql'])->toContain('FROM mac_track_aggregated_ports');
	expect($GLOBALS['__test_config_options']['mt_vlans_backfilled'])->toBe('on');
});

it('retries the VLAN backfill when an insert fails', function () {
	mactrack_test_queue_return('db_execute', true);
	mactrack_test_queue_return('db_execute', false);

	mactrack_backfill_vlans();

	expect($GLOBALS['__test_config_options'])->not->toHaveKey('mt_vlans_backfilled');
});
