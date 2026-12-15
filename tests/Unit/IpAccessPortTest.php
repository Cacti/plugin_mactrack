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
 * The access switch and port shown beside each ARP row on the IP Addresses
 * view (issue #505).
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
});

const MT_AP_SCAN = '2026-12-13 06:00:00';

/**
 * Builds an ARP row reported by the core switch, device 1.
 *
 * @param  string $mac  MAC address.
 * @param  int    $site Site identifier.
 * @param  string $date Scan date.
 * @return array<string, mixed>
 */
function mt_ap_arp(string $mac, int $site = 1, string $date = MT_AP_SCAN): array {
	return ['site_id' => $site, 'device_id' => 1, 'mac_address' => $mac, 'scan_date' => $date];
}

/**
 * Builds a mac_track_ports row.
 *
 * @param  int    $device Device identifier.
 * @param  string $mac    MAC address.
 * @param  string $port   Port number.
 * @param  string $name   Port name.
 * @param  int    $site   Site identifier.
 * @param  string $date   Scan date.
 * @return array<string, mixed>
 */
function mt_ap_port(int $device, string $mac, string $port, string $name = '', int $site = 1, string $date = MT_AP_SCAN): array {
	return [
		'site_id'     => $site,
		'device_id'   => $device,
		'device_name' => "Switch $device",
		'hostname'    => "sw$device.example.net",
		'mac_address' => $mac,
		'port_number' => $port,
		'port_name'   => $name,
		'scan_date'   => $date,
	];
}

/**
 * Builds a per-port MAC count row.
 *
 * @param  int    $device Device identifier.
 * @param  string $port   Port number.
 * @param  int    $macs   MACs learned on the port in the scan.
 * @return array<string, mixed>
 */
function mt_ap_count(int $device, string $port, int $macs): array {
	return ['site_id' => 1, 'device_id' => $device, 'port_number' => $port, 'scan_date' => MT_AP_SCAN, 'macs' => $macs];
}

it('takes the port with the fewest MACs as the access port, preferring a device other than the ARP device on a tie', function () {
	// AA: core (1) -> distribution (3) -> edge (7); the distribution switch sorts first by name
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'mac_address, scan_date) IN', [
		mt_ap_port(1, 'AA', 'Te1/1', 'to-dist'),
		mt_ap_port(3, 'AA', 'Gi0/1', 'to-edge'),
		mt_ap_port(7, 'AA', 'Gi1/0/5', 'desk-12'),
		mt_ap_port(1, 'BB', 'Gi1/0/2'),
		mt_ap_port(1, 'CC', 'Gi1/0/3'),
		mt_ap_port(9, 'CC', 'Gi1/0/3'),
		mt_ap_port(7, 'DD', 'Gi1/0/9', '', 2),
		mt_ap_port(7, 'EE', 'Gi1/0/9', '', 1, '2026-12-12 06:00:00'),
	]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'COUNT(*) AS macs', [
		mt_ap_count(1, 'Te1/1', 40),
		mt_ap_count(3, 'Gi0/1', 12),
		mt_ap_count(7, 'Gi1/0/5', 1),
		mt_ap_count(1, 'Gi1/0/2', 1),
		mt_ap_count(1, 'Gi1/0/3', 1),
		mt_ap_count(9, 'Gi1/0/3', 1),
	]);

	$rows = mactrack_ips_access_ports([
		mt_ap_arp('AA'),
		mt_ap_arp('BB'),
		mt_ap_arp('CC'),
		mt_ap_arp('DD'),
		mt_ap_arp('EE'),
		mt_ap_arp(''),
	]);

	expect(array_map(fn ($r) => [$r['access_device_name'], $r['access_hostname'], mactrack_ips_access_port_label($r)], $rows))->toBe([
		['Switch 7', 'sw7.example.net', 'Gi1/0/5 (desk-12)'],
		['Switch 1', 'sw1.example.net', 'Gi1/0/2'],
		['Switch 9', 'sw9.example.net', 'Gi1/0/3'],
		['', '', ''],
		['', '', ''],
		['', '', ''],
	]);
});

it('binds exact site, MAC and scan date tuples in one query per 500 endpoints and none for an empty page', function () {
	mactrack_ips_access_ports([]);
	mactrack_ips_access_ports([mt_ap_arp('')]);

	expect($GLOBALS['__test_db_calls'])->toBe([]);

	$rows = [];

	for ($i = 0; $i < 501; $i++) {
		$rows[] = mt_ap_arp(sprintf('%012X', $i));
	}

	$rows[] = mt_ap_arp('000000000000');

	mactrack_ips_access_ports($rows);

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(2)
		->and($calls[0]['params'])->toHaveCount(1500)
		->and(array_slice($calls[0]['params'], 0, 3))->toBe([1, '000000000000', MT_AP_SCAN])
		->and($calls[1]['params'])->toBe([1, '0000000001F4', MT_AP_SCAN])
		->and(preg_replace('/\s+/', ' ', $calls[1]['sql']))->toContain('WHERE (site_id, mac_address, scan_date) IN ((?, ?, ?))');
});

it('names the filtered access switch even when another switch has a port with fewer MACs', function () {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'mac_address, scan_date) IN', [
		mt_ap_port(3, 'AA', 'Gi0/1', 'to-edge'),
		mt_ap_port(7, 'AA', 'Gi1/0/5', 'desk-12'),
	]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'COUNT(*) AS macs', [
		mt_ap_count(3, 'Gi0/1', 12),
		mt_ap_count(7, 'Gi1/0/5', 1),
	]);

	$rows = mactrack_ips_access_ports([mt_ap_arp('AA')], [3]);

	expect([$rows[0]['access_device_name'], mactrack_ips_access_port_label($rows[0])])->toBe(['Switch 3', 'Gi0/1 (to-edge)'])
		->and($GLOBALS['__test_db_calls'][1]['params'])->toBe([1, 3, 'Gi0/1', MT_AP_SCAN]);
});

it('parses the Access Switch filter into unique positive device ids', function () {
	expect(mactrack_ips_access_device_ids('7,3,7,0,x, 12'))->toBe([3, 7, 12])
		->and(mactrack_ips_access_device_ids(''))->toBe([])
		->and(mactrack_ips_access_device_ids(['1']))->toBe([]);
});

it('accepts only an empty value or a comma list of ids for the Access Switch filter', function () {
	$filter = mactrack_ips_access_device_ids_filter();

	foreach (['', '3', '3,7,12'] as $valid) {
		expect(filter_var($valid, $filter['filter'], $filter['options']))->toBe($valid);
	}

	foreach (['3,', ',3', '3,,7', '3;7', '-1', 'x'] as $invalid) {
		expect(filter_var($invalid, $filter['filter'], $filter['options']))->toBeFalse();
	}

	expect($filter['pageset'])->toBeTrue()->and($filter['default'])->toBe('');
});

it('uses core select2 for the Access Switch filter on Cacti 1.2.32 and newer', function () {
	expect(CACTI_VERSION)->toBe('1.2.32')
		->and(mactrack_multiselect_class())->toBe('select2-multi-count');
});

it('limits ARP rows to MACs seen on the selected switches in the same site and scan', function () {
	$sql = preg_replace('/\s+/', ' ', mactrack_ips_access_device_sql([3, 7]));

	expect(mactrack_ips_access_device_sql([]))->toBe('')
		->and($sql)->toBe('EXISTS (SELECT 1 FROM mac_track_ports AS mtap WHERE mtap.mac_address = mti.mac_address AND mtap.site_id = mti.site_id AND mtap.scan_date = mti.scan_date AND mtap.device_id IN (3, 7))');
});
