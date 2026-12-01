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
require_once dirname(__DIR__, 2) . '/lib/mactrack_aruba_oscx.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_cabletron.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_enterasys.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_enterasys_N7.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_foundry.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_h3c_3com.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_hp.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_hp_ngi.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_norbay.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_norbay_ng.php';

/*
 * Scanners join separate SNMP walks by index. A row present in one walk can
 * be absent from another, so every join must tolerate a missing key; under
 * failOnWarning an unguarded lookup fails these tests.
 */
beforeEach(function () {
	$GLOBALS['__test_db_calls']                               = [];
	$GLOBALS['__test_next_returns']                           = [];
	$GLOBALS['__test_snmp_walk']                              = [];
	$GLOBALS['__test_config_options']['mt_ignorePorts_delim'] = '-1';
	$GLOBALS['scan_date']                                     = '2026-11-12 00:00:00';

	$this->device = [
		'device_id'       => 1, 'host_id' => 0, 'site_id' => 1, 'device_name' => 'sw1', 'hostname' => '192.0.2.1',
		'ignorePorts'     => '', 'snmp_sysDescr' => '', 'last_rundate' => '2026-11-12 00:00:00',
		'snmp_readstring' => 'x', 'snmp_version' => 2, 'snmp_port' => 161, 'snmp_timeout' => 500,
		'snmp_retries'    => 1, 'max_oids' => 10,
	] + array_fill_keys([
		'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id',
	], '');
});

afterEach(function () {
	unset($GLOBALS['__test_snmp_walk'], $GLOBALS['__test_config_options']['mt_ignorePorts_delim']);
});

it('tolerates bridge ports that are not ifIndexes', function (string $scanner, int $macs) {
	// one interface, ifIndex 101, reached through bridge port 1
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.1', [101 => '101']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.3', [101 => '6']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.31.1.1.1.1', [101 => 'ge1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.8', [101 => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.1.4.1.2', [1 => '101']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.3', ['0.0.0.0.0.1' => '3']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.2', ['0.0.0.0.0.1' => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.4.3.1.1', ['0.0.0.0.0.1' => "\0\0\0\0\0\1"]);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.17.7.1.2.2.1.2', ['10.0.0.0.0.0.1' => '1']);
	// a Nortel trunk port, to reach its trunk logging
	mactrack_test_snmp_walk('.1.3.6.1.4.1.2272.1.3.3.1.4', [101 => '2']);

	// each vendor's VLAN table, so the scan reaches its port loop
	foreach ([
		'.1.3.6.1.2.1.17.7.1.4.3.1.1',
		'.1.3.6.1.2.1.47.1.2.1.1.2',
		'.1.3.6.1.4.1.11.2.14.11.5.1.3.1.1.4.1.2',
		'.1.3.6.1.4.1.1991.1.1.3.2.7.1.21',
		'.1.3.6.1.4.1.2272.1.3.2.1.2',
		'.1.3.6.1.4.1.25506.8.35.2.1.1.1.1',
		'.1.3.6.1.4.1.52.4.1.2.16.4.4.1.2',
		'SNMPv2-SMI::enterprises.2272.1.3.2.1.2',
	] as $oid) {
		mactrack_test_snmp_walk($oid, [10 => 'users']);
	}

	$result = $scanner('site', $this->device);

	expect($result['macs_active'])->toBe($macs);
})->with([
	// these map the bridge port to its ifIndex, so they find the MAC
	'Aruba CX'       => ['get_aruba_oscx_switch_ports', 1],
	'Enterasys N7'   => ['get_enterasys_N7_switch_ports', 1],
	'H3C'            => ['get_h3c_3com_switch_ports', 1],
	// these read the bridge port as an ifIndex, which has no interface row
	'Enterasys'      => ['get_enterasys_switch_ports', 0],
	'Foundry'        => ['get_foundry_switch_ports', 0],
	'HP ProCurve'    => ['get_procurve_switch_ports', 0],
	'HP ProCurve NG' => ['get_procurve_ngi_switch_ports', 0],
	'Nortel Accelar' => ['get_norbay_accelar_switch_ports', 0],
	'Nortel'         => ['get_norbay_switch_ports', 0],
	'Nortel NG'      => ['get_norbay_ng_switch_ports', 0],
]);

it('skips SecureFast entries missing a MAC address or an interface', function () {
	$interfaces = [1 => ['ifType' => '6']];

	// ifIndex 2 is up but absent from the interface table
	mactrack_test_snmp_walk('.1.3.6.1.2.1.2.2.1.8', [1 => '1', 2 => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.4.1.52.4.2.4.2.2.3.6.1.1.6', ['1.1.1' => '1', '1.1.2' => '2']);
	mactrack_test_snmp_walk('.1.3.6.1.4.1.52.4.2.4.2.2.3.6.1.1.8', ['1.1.1' => "\0\0\0\0\0\1"]);

	$ports = get_base_sfps_ports('site', $this->device, $interfaces, '', false, 0, 9999);

	expect(array_keys($ports))->toBe([1]);
});

it('stores standard ARP rows whose MAC or IP walk missed the entry', function () {
	mactrack_test_snmp_walk('.1.3.6.1.2.1.3.1.1.1', ['1.1.192.0.2.10' => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.4.22.1.1', ['1.192.0.2.10' => '1', '1.192.0.2.11' => '1']);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.4.22.1.2', ['1.192.0.2.10' => "\0\0\0\0\0\1"]);
	mactrack_test_snmp_walk('.1.3.6.1.2.1.4.22.1.3', ['1.192.0.2.11' => '192.0.2.11']);

	get_netscreen_arp_table('site', $this->device);

	$rows = array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'REPLACE INTO mac_track_ips') !== false);

	expect(array_map(fn ($call) => [$call['params'][5], $call['params'][6]], array_values($rows)))->toBe([
		['000000000001', ''],
		['', '192.0.2.11'],
	]);
});
