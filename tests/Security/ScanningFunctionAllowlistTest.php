<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The scanner calls the function a device type names, so a device type may
 * only name a function a vendor library registered.
 */

require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';

beforeEach(function () {
	$this->registries = [];

	foreach (['mactrack_scanning_functions', 'mactrack_scanning_functions_ip', 'mactrack_scanning_functions_dot1x'] as $name) {
		$this->registries[$name] = $GLOBALS[$name] ?? null;
	}

	$GLOBALS['mactrack_scanning_functions']       = ['get_IOS_dot1dTpFdbEntry_ports'];
	$GLOBALS['mactrack_scanning_functions_ip']    = ['get_cisco_vrf_arp_table'];
	$GLOBALS['mactrack_scanning_functions_dot1x'] = ['get_cisco_dot1x_table'];
});

afterEach(function () {
	foreach ($this->registries as $name => $value) {
		$GLOBALS[$name] = $value;
	}
});

test('registered vendor functions are allowed for their own column only', function () {
	expect(mactrack_scanning_function_allowed('get_IOS_dot1dTpFdbEntry_ports', 'scanning_function', true))->toBeTrue();
	expect(mactrack_scanning_function_allowed('get_cisco_vrf_arp_table', 'ip_scanning_function', true))->toBeTrue();
	expect(mactrack_scanning_function_allowed('get_cisco_dot1x_table', 'dot1x_scanning_function', true))->toBeTrue();
	expect(mactrack_scanning_function_allowed('get_cisco_vrf_arp_table', 'scanning_function', true))->toBeFalse();
});

test('registered names match without regard to letter case, as PHP function names do', function ($function, $column) {
	expect(mactrack_scanning_function_allowed($function, $column))->toBeTrue();
	expect(mactrack_scanning_function_allowed($function, $column, true))->toBeTrue();
})->with([
	['GET_IOS_DOT1DTPFDBENTRY_PORTS', 'scanning_function'],
	['Get_Cisco_Vrf_Arp_Table', 'ip_scanning_function'],
	['get_CISCO_dot1x_table', 'dot1x_scanning_function'],
]);

test('a case-insensitive match stays within the column and the registry', function () {
	expect(mactrack_scanning_function_allowed('GET_CISCO_VRF_ARP_TABLE', 'scanning_function', true))->toBeFalse();
	expect(mactrack_scanning_function_allowed('EXEC', 'ip_scanning_function'))->toBeFalse();
	expect(mactrack_scanning_function_allowed('System', 'scanning_function', true))->toBeFalse();
});

test('the scanner reports a defined but unregistered function as not registered', function ($function, $reason) {
	expect(mactrack_scanning_function_refusal($function))->toBe($reason);
})->with([
	['strlen', 'Is Not a Registered Scanning Function'],
	['STRLEN', 'Is Not a Registered Scanning Function'],
	['get_mactrack_test_function_that_is_not_defined', 'Does Not Exist'],
]);

test('a refused scanning function is recorded on the device with its reason', function () {
	// Cacti core defines this status; the unit bootstrap does not load core
	defined('HOST_ERROR') || define('HOST_ERROR', 4);

	$device = ['hostname' => '192.0.2.10', 'snmp_sysDescr' => 'Test Switch'];

	mactrack_scanning_function_refused('HQ', $device, 'strlen', 'IP Address Scanning Function');

	expect($device['last_runmessage'])->toBe("WARNING: IP Address Scanning Function 'strlen' Is Not a Registered Scanning Function.");
	expect($device['snmp_status'])->toBe(HOST_ERROR);
});

test('arbitrary PHP functions are refused', function ($function, $column) {
	expect(mactrack_scanning_function_allowed($function, $column))->toBeFalse();
	expect(mactrack_scanning_function_allowed($function, $column, true))->toBeFalse();
})->with([
	['exec', 'ip_scanning_function'],
	['system', 'scanning_function'],
	['passthru', 'dot1x_scanning_function'],
	['get_cisco_vrf_arp_table', 'unknown_column'],
]);

test('placeholders and empty values may be stored but never called', function ($function, $column) {
	expect(mactrack_scanning_function_allowed($function, $column))->toBeTrue();
	expect(mactrack_scanning_function_allowed($function, $column, true))->toBeFalse();
})->with([
	['', 'scanning_function'],
	['0', 'dot1x_scanning_function'],
	['Not Applicable - Router', 'scanning_function'],
	['Not Applicable - Switch/Hub', 'ip_scanning_function'],
	['Not Applicable', 'dot1x_scanning_function'],
	['Nicht zutreffend - Router', 'scanning_function'],
	['不适用', 'dot1x_scanning_function'],
]);

test('the web scanner output escapes the message', function () {
	$GLOBALS['web']   = true;
	$GLOBALS['debug'] = false;

	try {
		ob_start();
		mactrack_debug('WARNING: SITE: <img src=x onerror=alert(1)>');
		$output = (string) ob_get_clean();
	} finally {
		unset($GLOBALS['web']);
	}

	expect($output)->toContain('&lt;img src=x onerror=alert(1)&gt;<br>')->not->toContain('<img');
});

test('the scanner, the device type form and the CSV import check the allowlist', function () {
	$scanner = plugin_test_read_source('mactrack_scanner.php');

	foreach (['scanning_function', 'ip_scanning_function', 'dot1x_scanning_function'] as $column) {
		expect($scanner)->toContain("mactrack_scanning_function_allowed((string) \$device_type['$column'], '$column', true) && function_exists(");
		expect($scanner)->toContain("mactrack_scanning_function_refused(\$site, \$device, (string) \$device_type['$column'], ");
	}

	expect($scanner)->not->toContain("' Does Not Exist.'");

	$types = plugin_test_read_source('mactrack_device_types.php');

	expect($types)->toContain('mactrack_scanning_function_allowed((string) $save[$column], $column)');
	expect($types)->toContain('mactrack_scanning_function_allowed($line_item, $scanning_columns[$j])');
});
