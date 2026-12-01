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

require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_foundry.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_enterasys.php';

/*
 * The Foundry and Enterasys scanners build their own interface table. It must
 * survive to the trunk count and the port scan rather than being reset first.
 */
beforeEach(function () {
	$GLOBALS['__test_next_returns'] = [];
	$GLOBALS['__test_snmp_walk']    = [];

	$this->device = [
		'device_id'   => 1, 'host_id' => 0, 'site_id' => 1, 'device_name' => 'sw1', 'hostname' => '192.0.2.1',
		'ignorePorts' => '', 'snmp_sysDescr' => '', 'snmp_readstring' => 'x', 'snmp_version' => 2,
		'snmp_port'   => 161, 'snmp_timeout' => 500, 'snmp_retries' => 1, 'max_oids' => 10,
	] + array_fill_keys([
		'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id',
	], '');

	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.1', [1 => '1', 2 => '2']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.3', [1 => '6', 2 => '6']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.31.1.1.1.1', [1 => 'e1', 2 => 'e2']);
});

afterEach(function () {
	unset($GLOBALS['__test_snmp_walk']);
});

it('counts Foundry trunk ports from the interface table', function () {
	mactrack_test_snmp_walk('.1.3.6.1.4.1.1991.1.1.3.3.5.1.4', [1 => '1', 2 => '2']);
	mactrack_test_snmp_walk('.1.3.6.1.4.1.1991.1.1.3.3.5.1.24', [1 => '0', 2 => '0']);

	$result = get_foundry_switch_ports('site', $this->device);

	expect($result['ports_total'])->toBe(2);
	expect($result['ports_trunk'])->toBe(1);
});

it('counts Enterasys trunk ports from the interface table', function () {
	mactrack_test_snmp_walk('.1.3.6.1.4.1.52.4.1.2.16.3.1.1.5.4', [1 => '1', 2 => '2']);

	$result = get_enterasys_switch_ports('site', $this->device);

	expect($result['ports_total'])->toBe(2);
	expect($result['ports_trunk'])->toBe(1);
});

it('counts each active Foundry port once when MAC addresses are found', function () {
	mactrack_test_snmp_walk('.1.3.6.1.4.1.1991.1.1.3.2.7.1.21', [10 => 'users']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.8', [1 => '1', 2 => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.1.4.1.2', [1 => '1', 2 => '2']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.3', ['0.0.0.0.0.1' => '3', '0.0.0.0.0.2' => '3']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.2', ['0.0.0.0.0.1' => '1', '0.0.0.0.0.2' => '2']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.1', ['0.0.0.0.0.1' => "\0\0\0\0\0\1", '0.0.0.0.0.2' => "\0\0\0\0\0\2"]);

	$result = get_foundry_switch_ports('site', $this->device);

	expect($result['macs_active'])->toBe(2);
	expect($result['ports_active'])->toBe(2);
});
