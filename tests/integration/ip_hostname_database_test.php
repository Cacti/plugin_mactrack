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
 * Host names on the ARP rows the IP Addresses view reads (issue #505).
 *
 * Optional MySQL/MariaDB verification. Supply MACTRACK_TEST_DSN,
 * MACTRACK_TEST_DB_USER and MACTRACK_TEST_DB_PASSWORD. All fixture tables
 * are connection-local temporary tables; installed data is never changed.
 */

const MACTRACK_IP_HOST_SCAN = '2026-12-11 06:00:00';
const MACTRACK_IP_HOST_LAST = '2026-12-10 06:00:00';

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_graph_calls']     = [];
	$GLOBALS['__test_graph_total']     = 0;

	$dsn = getenv('MACTRACK_TEST_DSN');

	if (!$dsn) {
		test()->markTestSkipped('Set MACTRACK_TEST_DSN to run database integration tests.');
	}

	$db = new PDO($dsn, getenv('MACTRACK_TEST_DB_USER'), getenv('MACTRACK_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$db->exec("CREATE TEMPORARY TABLE mac_track_ips (
		site_id INT NOT NULL, device_id INT NOT NULL DEFAULT 0,
		hostname VARCHAR(40) NOT NULL DEFAULT '', device_name VARCHAR(100) NOT NULL DEFAULT '',
		port_number VARCHAR(30) NOT NULL DEFAULT '', mac_address VARCHAR(20) NOT NULL DEFAULT '',
		ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
		scan_date TIMESTAMP NOT NULL DEFAULT '2000-01-01 00:00:00',
		PRIMARY KEY (scan_date, ip_address, mac_address, site_id)
	) ENGINE=InnoDB");
	$db->exec("CREATE TEMPORARY TABLE mac_track_temp_ports (
		site_id INT NOT NULL, device_id INT NOT NULL, mac_address VARCHAR(20) NOT NULL DEFAULT '',
		ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
		scan_date TIMESTAMP NOT NULL DEFAULT '2000-01-01 00:00:00'
	) ENGINE=InnoDB");

	$this->db = $db;
});

function mactrack_ip_host_arp(PDO $db, int $site, string $mac, string $ip, ?string $name = null, string $date = MACTRACK_IP_HOST_SCAN): void {
	$db->prepare('INSERT INTO mac_track_ips (site_id, mac_address, ip_address, dns_hostname, scan_date) VALUES (?, ?, ?, ?, ?)')->execute([$site, $mac, $ip, $name, $date]);
}

function mactrack_ip_host_port(PDO $db, int $site, int $id, string $mac, string $ip, ?string $name, string $date = MACTRACK_IP_HOST_SCAN): void {
	$db->prepare('INSERT INTO mac_track_temp_ports VALUES (?, ?, ?, ?, ?, ?)')->execute([$site, $id, $mac, $ip, $name, $date]);
}

function mactrack_ip_host_execute(PDO $db, callable $helper): array {
	$GLOBALS['__test_db_calls'] = [];
	$helper();
	$result = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		$statement = $db->prepare($call['sql']);
		$statement->execute($call['params']);
		$result = $statement->columnCount() ? $statement->fetchAll(PDO::FETCH_COLUMN) : [];
	}

	return $result;
}

function mactrack_ip_host_names(PDO $db): array {
	$names = [];

	foreach ($db->query('SELECT * FROM mac_track_ips')->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$names["{$row['site_id']}/{$row['mac_address']}/{$row['ip_address']}/{$row['scan_date']}"] = $row['dns_hostname'];
	}

	ksort($names);

	return $names;
}

it('copies port names only onto unnamed arp rows of the same scan, site, mac, and ip', function () {
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1');
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1', null, MACTRACK_IP_HOST_LAST);
	mactrack_ip_host_arp($this->db, 1, 'BB', '10.0.0.2', 'kept.example.net');
	mactrack_ip_host_arp($this->db, 1, 'CC', '10.0.0.3', '');
	mactrack_ip_host_arp($this->db, 1, 'DD', '10.0.0.9');
	mactrack_ip_host_arp($this->db, 2, 'AA', '10.0.0.1');

	// the same endpoint seen on an access port and on an uplink
	mactrack_ip_host_port($this->db, 1, 10, 'AA', '10.0.0.1', 'pc1.example.net');
	mactrack_ip_host_port($this->db, 1, 11, 'AA', '10.0.0.1', 'pc1.example.net');
	mactrack_ip_host_port($this->db, 1, 10, 'BB', '10.0.0.2', 'new.example.net');
	mactrack_ip_host_port($this->db, 1, 10, 'CC', '10.0.0.3', '');
	mactrack_ip_host_port($this->db, 1, 10, 'DD', '10.0.0.4', 'dd.example.net');

	mactrack_ip_host_execute($this->db, fn () => mactrack_ips_copy_hostnames(MACTRACK_IP_HOST_SCAN));

	expect(mactrack_ip_host_names($this->db))->toBe([
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_LAST => null,
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => 'pc1.example.net',
		'1/BB/10.0.0.2/' . MACTRACK_IP_HOST_SCAN => 'kept.example.net',
		'1/CC/10.0.0.3/' . MACTRACK_IP_HOST_SCAN => '',
		'1/DD/10.0.0.9/' . MACTRACK_IP_HOST_SCAN => null,
		'2/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => null,
	]);
});

it('ignores port rows retained from an earlier scan', function () {
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1');
	mactrack_ip_host_arp($this->db, 1, 'EE', '10.0.0.5');

	// a failed transfer leaves the earlier scan's rows in the temp table
	mactrack_ip_host_port($this->db, 1, 10, 'AA', '10.0.0.1', 'stale.example.net', MACTRACK_IP_HOST_LAST);
	mactrack_ip_host_port($this->db, 1, 10, 'AA', '10.0.0.1', 'fresh.example.net');
	mactrack_ip_host_port($this->db, 1, 10, 'EE', '10.0.0.5', 'stale-only.example.net', MACTRACK_IP_HOST_LAST);

	mactrack_ip_host_execute($this->db, fn () => mactrack_ips_copy_hostnames(MACTRACK_IP_HOST_SCAN));

	expect(mactrack_ip_host_names($this->db))->toBe([
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => 'fresh.example.net',
		'1/EE/10.0.0.5/' . MACTRACK_IP_HOST_SCAN => null,
	]);
});

it('keeps the stored host name on rescan of the same scan', function () {
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1', 'gw.example.net');

	// a device rescan reuses the scan date and rewrites the ARP rows
	$write = $this->db->prepare('INSERT INTO mac_track_ips
		(site_id, device_id, hostname, device_name, port_number, mac_address, ip_address, scan_date)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?) ' . mactrack_ips_on_duplicate());
	$write->execute([
		1, 2, 'core2', 'Core 2', 'Vlan20', 'AA', '10.0.0.1', MACTRACK_IP_HOST_SCAN,
		1, 2, 'core2', 'Core 2', 'Vlan20', 'BB', '10.0.0.2', MACTRACK_IP_HOST_SCAN,
	]);

	$rows = $this->db->query('SELECT mac_address, device_id, hostname, device_name, port_number, dns_hostname FROM mac_track_ips ORDER BY mac_address')->fetchAll(PDO::FETCH_ASSOC);

	expect($rows)->toBe([
		['mac_address' => 'AA', 'device_id' => 2, 'hostname' => 'core2', 'device_name' => 'Core 2', 'port_number' => 'Vlan20', 'dns_hostname' => 'gw.example.net'],
		['mac_address' => 'BB', 'device_id' => 2, 'hostname' => 'core2', 'device_name' => 'Core 2', 'port_number' => 'Vlan20', 'dns_hostname' => null],
	]);
});

it('names only that site on site scan', function () {
	foreach ([1, 2] as $site) {
		mactrack_ip_host_arp($this->db, $site, 'AA', '10.0.0.1');
		mactrack_ip_host_port($this->db, $site, $site, 'AA', '10.0.0.1', "pc-$site.example.net");
	}

	mactrack_ip_host_execute($this->db, fn () => mactrack_ips_copy_hostnames(MACTRACK_IP_HOST_SCAN, 2));

	expect(mactrack_ip_host_names($this->db))->toBe([
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => null,
		'2/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => 'pc-2.example.net',
	]);
});

it('lists and names the scan unnamed addresses once', function () {
	// a router interface answering for two MACs, and one with an empty name
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1');
	mactrack_ip_host_arp($this->db, 1, 'BB', '10.0.0.1');
	mactrack_ip_host_arp($this->db, 1, 'CC', '10.0.0.2', '');
	mactrack_ip_host_arp($this->db, 1, 'DD', '10.0.0.3', 'named.example.net');
	mactrack_ip_host_arp($this->db, 1, 'EE', '');
	mactrack_ip_host_arp($this->db, 1, 'AA', '10.0.0.1', null, MACTRACK_IP_HOST_LAST);
	mactrack_ip_host_arp($this->db, 2, 'AA', '10.0.0.1');

	$unresolved = mactrack_ip_host_execute($this->db, fn () => mactrack_ips_unresolved(MACTRACK_IP_HOST_SCAN, 1));
	sort($unresolved);
	expect($unresolved)->toBe(['10.0.0.1', '10.0.0.2']);

	mactrack_ip_host_execute($this->db, fn () => mactrack_ips_store_hostname(MACTRACK_IP_HOST_SCAN, '10.0.0.1', 'gw.example.net', 1));
	mactrack_ip_host_execute($this->db, fn () => mactrack_ips_store_hostname(MACTRACK_IP_HOST_SCAN, '10.0.0.3', 'other.example.net', 1));

	expect(mactrack_ip_host_names($this->db))->toBe([
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_LAST => null,
		'1/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => 'gw.example.net',
		'1/BB/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => 'gw.example.net',
		'1/CC/10.0.0.2/' . MACTRACK_IP_HOST_SCAN => '',
		'1/DD/10.0.0.3/' . MACTRACK_IP_HOST_SCAN => 'named.example.net',
		'1/EE//' . MACTRACK_IP_HOST_SCAN         => null,
		'2/AA/10.0.0.1/' . MACTRACK_IP_HOST_SCAN => null,
	]);
	expect(mactrack_ip_host_execute($this->db, fn () => mactrack_ips_unresolved(MACTRACK_IP_HOST_SCAN, 1)))->toBe(['10.0.0.2']);
});
