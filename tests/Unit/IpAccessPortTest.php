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

it('shows the access switch rather than the ARP device, and the ARP device only when it is the sole match', function () {
	mactrack_test_queue_return('db_fetch_assoc_prepared', [
		mt_ap_port(1, 'AA', 'Gi1/0/48', 'uplink'),
		mt_ap_port(7, 'AA', 'Gi1/0/5', 'desk-12'),
		mt_ap_port(1, 'BB', 'Gi1/0/2'),
		mt_ap_port(7, 'CC', 'Gi1/0/9', '', 2),
		mt_ap_port(7, 'DD', 'Gi1/0/9', '', 1, '2026-12-12 06:00:00'),
	]);

	$rows = mactrack_ips_access_ports([
		mt_ap_arp('AA'),
		mt_ap_arp('BB'),
		mt_ap_arp('CC'),
		mt_ap_arp('DD'),
		mt_ap_arp(''),
	]);

	expect(array_map(fn ($r) => [$r['access_device_name'], $r['access_hostname'], mactrack_ips_access_port_label($r)], $rows))->toBe([
		['Switch 7', 'sw7.example.net', 'Gi1/0/5 (desk-12)'],
		['Switch 1', 'sw1.example.net', 'Gi1/0/2'],
		['', '', ''],
		['', '', ''],
		['', '', ''],
	]);
});

it('looks the ports up in one bound query per 500 endpoints and not at all for an empty page', function () {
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
		->and($calls[0]['params'])->toHaveCount(502)
		->and($calls[1]['params'])->toBe(['0000000001F4', MT_AP_SCAN, 1])
		->and($calls[0]['sql'])->toContain('FROM mac_track_ports')
		->and($calls[0]['sql'])->not->toContain('000000000000');
});
