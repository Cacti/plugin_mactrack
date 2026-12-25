<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the interface/dot1x status-pill helpers added to
 * lib/mactrack_functions.php: the show-issues gate, the per-interface active
 * status computation, the graph-existence lookup, and the interface and
 * dot1x pill markup. These pin the behaviour the Status pills and multi-select
 * Status filter rely on so a future legend or status-map change surfaces here.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_next_returns']       = [];
	$GLOBALS['__test_matched_returns']    = [];
	$GLOBALS['__test_db_calls']           = [];
	$GLOBALS['__test_request_vars']       = [];
	$GLOBALS['__test_number_format_i18n'] = [];
});

/**
 * A complete, healthy interface stat row, with overrides merged in. Shared
 * by the interface-row rendering tests so they do not duplicate the field
 * list.
 *
 * @param array $over
 *
 * @return array
 */
function mactrack_status_pills_interface_row(array $over = []): array {
	return array_merge([
		'device_id'             => 10,
		'ifIndex'               => 2,
		'device_name'           => 'switch-a',
		'device_type'           => 'cisco',
		'ifName'                => 'Gi1/0/1',
		'ifDescr'               => 'GigabitEthernet1/0/1',
		'ifAlias'               => 'uplink',
		'inBound'               => 5,
		'outBound'              => 7,
		'int_ifHCInOctets'      => 0,
		'int_ifHCOutOctets'     => 0,
		'int_ifInErrors'        => 0,
		'int_ifInDiscards'      => 0,
		'int_ifInUnknownProtos' => 0,
		'int_ifOutErrors'       => 0,
		'int_ifOutDiscards'     => 0,
		'ifInErrors'            => 0,
		'ifInDiscards'          => 0,
		'ifInUnknownProtos'     => 0,
		'ifOutErrors'           => 0,
		'ifOutDiscards'         => 0,
		'ifOperStatus'          => 1,
		'ifLastChange'          => 0,
		'sysUptime'             => 100,
		'last_rundate'          => '2026-01-01 00:00:00',
		'int_errors_present'    => 0,
		'int_discards_present'  => 0,
		'has_graphs'            => 1,
	], $over);
}

/**
 * @param array $over
 *
 * @return array
 */
function mactrack_status_pills_stat(array $over): array {
	return array_merge([
		'ifOperStatus'         => 1,
		'ifAlias'              => 'uplink',
		'int_errors_present'   => 0,
		'int_discards_present' => 0,
		'has_graphs'           => 1,
	], $over);
}

it('reports show issues true on supported core', function () {
	expect(mactrack_interfaces_show_issues())->toBeTrue();
});

it('exposes the six known classes in legend', function () {
	expect(array_keys(mactrack_interface_status_legend()))->toBe(
		['int_up', 'int_up_wo_alias', 'int_errors', 'int_discards', 'int_no_graph', 'int_down']
	);
});

it('returns has_graphs false when host is empty', function () {
	expect(mactrack_interface_has_graphs(0, 5))->toBeFalse();
});

it('returns has_graphs true when db reports a count', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', 3);

	expect(mactrack_interface_has_graphs(10, 5))->toBeTrue();
});

it('returns has_graphs false when db reports zero', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', 0);

	expect(mactrack_interface_has_graphs(10, 5))->toBeFalse();
});

it('returns int_statuses up with alias and graphs', function () {
	$active = mactrack_int_statuses(mactrack_status_pills_stat([]));

	expect($active)
		->toHaveKey('int_up')
		->not->toHaveKey('int_up_wo_alias')
		->not->toHaveKey('int_errors')
		->not->toHaveKey('int_discards')
		->not->toHaveKey('int_no_graph')
		->not->toHaveKey('int_down');
});

it('returns int_statuses up without alias with errors, discards, and no graphs', function () {
	$active = mactrack_int_statuses(mactrack_status_pills_stat([
		'ifAlias'              => '',
		'int_errors_present'   => 1,
		'int_discards_present' => 1,
		'has_graphs'           => 0,
	]));

	expect($active)
		->toHaveKey('int_up')
		->toHaveKey('int_up_wo_alias')
		->toHaveKey('int_errors')
		->toHaveKey('int_discards')
		->toHaveKey('int_no_graph');
});

it('returns int_statuses down', function () {
	$active = mactrack_int_statuses(mactrack_status_pills_stat(['ifOperStatus' => 2]));

	expect($active)
		->toHaveKey('int_down')
		->not->toHaveKey('int_up');
});

it('falls back to db when has_graphs is absent in int_statuses', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', 0);

	$active = mactrack_int_statuses([
		'ifOperStatus'         => 1,
		'ifAlias'              => 'uplink',
		'int_errors_present'   => 0,
		'int_discards_present' => 0,
		'host_id'              => 10,
		'ifIndex'              => 5,
	]);

	expect($active)->toHaveKey('int_no_graph');
});

it('renders only active exception statuses in interface pills', function () {
	$html = mactrack_interface_status_pills(mactrack_status_pills_stat([
		'ifAlias'              => '',
		'int_errors_present'   => 1,
		'int_discards_present' => 0,
		'has_graphs'           => 1,
	]));

	expect($html)
		->toContain('class="mactrackPills"')
		// Only the active exception statuses render, each marked active.
		->toContain('data-status="int_up_wo_alias"')
		->toContain('data-status="int_errors"')
		->toContain('mactrackPillActive')
		// 'Up' is never a pill, and inactive exceptions are omitted.
		->not->toContain('data-status="int_up"')
		->not->toContain('data-status="int_discards"')
		->not->toContain('data-status="int_no_graph"')
		->not->toContain('data-status="int_down"');
});

it('renders empty interface pills for healthy interface', function () {
	$html = mactrack_interface_status_pills(mactrack_status_pills_stat([]));

	expect($html)
		->toContain('class="mactrackPills"')
		->not->toContain('mactrackPill ')
		->not->toContain('data-status=');
});

it('renders dot1x pill for failure status', function () {
	$html = mactrack_dot1x_status_pill(['status' => 5]);

	expect($html)
		->toContain('mactrackPill')
		->toContain('data-dot1x-status="5"')
		->toContain('dot1x_auth_failed');
});

it('renders empty dot1x pill for non-failure status', function () {
	expect(mactrack_dot1x_status_pill(['status' => 2]))->toBe('');
});

it('renders empty dot1x pill for unknown status', function () {
	expect(mactrack_dot1x_status_pill(['status' => 99]))->toBe('');
});

it('emits single status pill cell in format_dot1x_row', function () {
	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);
	set_request_var('scan_date', '1');

	$html = mactrack_format_dot1x_row([
		'scan_date'     => '2026-01-01 00:00:00',
		'max_scan_date' => '2026-01-01 00:00:00',
		'device_id'     => 10,
		'port_number'   => '1',
		'device_name'   => 'switch-a',
		'hostname'      => 'switch-a.example.net',
		'username'      => 'jdoe',
		'status'        => 7,
		'ip_address'    => '10.0.0.5',
		'mac_address'   => '001122334455',
		'ifName'        => 'Gi1/0/1',
		'domain'        => 2,
	]);

	expect($html)->toContain('data-dot1x-status="7"')
		->and(substr_count($html, 'data-dot1x-status='))->toBe(1);
});

it('inserts issue pills after description in format_interface_row', function () {
	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

	$html = mactrack_format_interface_row(mactrack_status_pills_interface_row());

	$pos_descr = strpos($html, 'GigabitEthernet1/0/1');
	$pos_pill  = strpos($html, 'mactrackPills');
	$pos_alias = strpos($html, '<td>uplink</td>');

	expect($pos_pill)->not->toBeFalse()
		->and($pos_pill)->toBeGreaterThan($pos_descr)
		->and($pos_alias)->toBeGreaterThan($pos_pill);
});

it('renders totals through number_format_i18n in format_interface_row', function () {
	$GLOBALS['__test_request_vars']['totals'] = 'true';

	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

	$totals = [
		'ifInErrors'        => 12345,
		'ifInDiscards'      => 23456,
		'ifInUnknownProtos' => 34567,
		'ifOutErrors'       => 45678,
		'ifOutDiscards'     => 56789,
	];

	mactrack_format_interface_row(mactrack_status_pills_interface_row($totals));

	// Assert the five total counters were routed through number_format_i18n()
	// at integer precision, so dropping the formatter (or changing precision)
	// fails the test even though the stub echoes the raw value.
	$calls = array_column($GLOBALS['__test_number_format_i18n'], 'decimals', 'number');

	foreach ($totals as $value) {
		expect($calls)->toHaveKey($value);
		expect($calls[$value])->toBeNull();
	}
});

it('uses green class and label for authorized mac auth pill', function () {
	$html = mactrack_mac_auth_pill(true);

	expect($html)
		->toContain('class="mactrackPills"')
		->toContain('mactrackPill mactrackPillActive mac_authorized')
		->toContain('data-mac-authorized="1"')
		->toContain('Authorized')
		->not->toContain('mac_unauthorized');
});

it('uses red class and label for unauthorized mac auth pill', function () {
	$html = mactrack_mac_auth_pill(false);

	expect($html)
		->toContain('mac_unauthorized')
		->toContain('data-mac-authorized="0"')
		->toContain('Unauthorized');
});

it('overrides the jQuery UI button styling in every pill stylesheet', function () {
	$files = array_filter(
		glob(dirname(__DIR__, 2) . '/css/*.css'),
		fn ($file) => str_contains(file_get_contents($file), '.mactrackPill {')
	);

	expect($files)->not->toBeEmpty();

	foreach ($files as $file) {
		$css = file_get_contents($file);

		expect(preg_match('/\.mactrackPills \.mactrackPill\.ui-button \{([^}]*)\}/', $css, $rule))
			->toBe(1, basename($file) . ' is missing the buttonized pill override');

		foreach (['padding', 'border', 'border-radius', 'background', 'color'] as $property) {
			expect($rule[1])->toMatch('/\s' . $property . ':[^;]*!important;/');
		}

		expect($css)
			->toContain('.mactrackPills .mactrackPill.ui-button:hover,')
			->toContain('.mactrackPills .mactrackPill.ui-button.mactrackPillActive {');
	}
});
