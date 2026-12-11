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

/**
 * Host names on the ARP rows the IP Addresses view reads (issue #505).
 *
 * Optional MySQL/MariaDB verification. Supply MACTRACK_TEST_DSN,
 * MACTRACK_TEST_DB_USER and MACTRACK_TEST_DB_PASSWORD. All fixture tables
 * are connection-local temporary tables; installed data is never changed.
 */
final class IpHostnameDatabaseTest extends TestCase {
	private const SCAN = '2026-12-11 06:00:00';
	private const LAST = '2026-12-10 06:00:00';

	private PDO $db;

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		self::loadPluginSource('lib/mactrack_functions.php');

		$this->db = $this->connectTestDatabase();
		$this->createFixtureTables();
	}

	/**
	 * Create the ARP and port tables, with only the columns the helpers use.
	 *
	 * @return void
	 */
	private function createFixtureTables(): void {
		$this->db->exec("CREATE TEMPORARY TABLE mac_track_ips (
			site_id INT NOT NULL, device_id INT NOT NULL DEFAULT 0,
			hostname VARCHAR(40) NOT NULL DEFAULT '', device_name VARCHAR(100) NOT NULL DEFAULT '',
			port_number VARCHAR(30) NOT NULL DEFAULT '', mac_address VARCHAR(20) NOT NULL DEFAULT '',
			ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
			scan_date TIMESTAMP NOT NULL DEFAULT '2000-01-01 00:00:00',
			PRIMARY KEY (scan_date, ip_address, mac_address, site_id)
		) ENGINE=InnoDB");
		$this->db->exec("CREATE TEMPORARY TABLE mac_track_temp_ports (
			site_id INT NOT NULL, device_id INT NOT NULL, mac_address VARCHAR(20) NOT NULL DEFAULT '',
			ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
			scan_date TIMESTAMP NOT NULL DEFAULT '2000-01-01 00:00:00'
		) ENGINE=InnoDB");
	}

	/**
	 * Seed an ARP row.
	 *
	 * @param int         $site Site identifier.
	 * @param string      $mac  MAC address.
	 * @param string      $ip   IP address.
	 * @param string|null $name Host name already stored.
	 * @param string      $date Scan date.
	 *
	 * @return void
	 */
	private function arp(int $site, string $mac, string $ip, ?string $name = null, string $date = self::SCAN): void {
		$this->db->prepare('INSERT INTO mac_track_ips (site_id, mac_address, ip_address, dns_hostname, scan_date) VALUES (?, ?, ?, ?, ?)')->execute([$site, $mac, $ip, $name, $date]);
	}

	/**
	 * Seed a switch port row the resolver has named.
	 *
	 * @param int         $site Site identifier.
	 * @param int         $id   Device identifier.
	 * @param string      $mac  MAC address.
	 * @param string      $ip   IP address.
	 * @param string|null $name Resolved host name.
	 * @param string      $date Scan date.
	 *
	 * @return void
	 */
	private function port(int $site, int $id, string $mac, string $ip, ?string $name, string $date = self::SCAN): void {
		$this->db->prepare('INSERT INTO mac_track_temp_ports VALUES (?, ?, ?, ?, ?, ?)')->execute([$site, $id, $mac, $ip, $name, $date]);
	}

	/**
	 * Run a helper and execute its recorded statements against the fixture.
	 *
	 * @param callable $helper The helper call.
	 *
	 * @return array<string> The first column of the last statement's result.
	 */
	private function execute(callable $helper): array {
		$GLOBALS['__test_db_calls'] = [];
		$helper();
		$result = [];

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			$statement = $this->db->prepare($call['sql']);
			$statement->execute($call['params']);
			$result = $statement->columnCount() ? $statement->fetchAll(PDO::FETCH_COLUMN) : [];
		}

		return $result;
	}

	/**
	 * @return array<string, string|null> Host names keyed by "site/mac/ip/date".
	 */
	private function names(): array {
		$names = [];

		foreach ($this->db->query('SELECT * FROM mac_track_ips')->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$names["{$row['site_id']}/{$row['mac_address']}/{$row['ip_address']}/{$row['scan_date']}"] = $row['dns_hostname'];
		}

		ksort($names);

		return $names;
	}

	/**
	 * @return void
	 */
	public function testCopiesPortNamesOnlyOntoUnnamedArpRowsOfTheSameScanSiteMacAndIp(): void {
		$this->arp(1, 'AA', '10.0.0.1');
		$this->arp(1, 'AA', '10.0.0.1', null, self::LAST);
		$this->arp(1, 'BB', '10.0.0.2', 'kept.example.net');
		$this->arp(1, 'CC', '10.0.0.3', '');
		$this->arp(1, 'DD', '10.0.0.9');
		$this->arp(2, 'AA', '10.0.0.1');

		// the same endpoint seen on an access port and on an uplink
		$this->port(1, 10, 'AA', '10.0.0.1', 'pc1.example.net');
		$this->port(1, 11, 'AA', '10.0.0.1', 'pc1.example.net');
		$this->port(1, 10, 'BB', '10.0.0.2', 'new.example.net');
		$this->port(1, 10, 'CC', '10.0.0.3', '');
		$this->port(1, 10, 'DD', '10.0.0.4', 'dd.example.net');

		$this->execute(fn () => mactrack_ips_copy_hostnames(self::SCAN));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::LAST => null,
			'1/AA/10.0.0.1/' . self::SCAN => 'pc1.example.net',
			'1/BB/10.0.0.2/' . self::SCAN => 'kept.example.net',
			'1/CC/10.0.0.3/' . self::SCAN => '',
			'1/DD/10.0.0.9/' . self::SCAN => null,
			'2/AA/10.0.0.1/' . self::SCAN => null,
		], $this->names());
	}

	/**
	 * @return void
	 */
	public function testIgnoresPortRowsRetainedFromAnEarlierScan(): void {
		$this->arp(1, 'AA', '10.0.0.1');
		$this->arp(1, 'EE', '10.0.0.5');

		// a failed transfer leaves the earlier scan's rows in the temp table
		$this->port(1, 10, 'AA', '10.0.0.1', 'stale.example.net', self::LAST);
		$this->port(1, 10, 'AA', '10.0.0.1', 'fresh.example.net');
		$this->port(1, 10, 'EE', '10.0.0.5', 'stale-only.example.net', self::LAST);

		$this->execute(fn () => mactrack_ips_copy_hostnames(self::SCAN));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::SCAN => 'fresh.example.net',
			'1/EE/10.0.0.5/' . self::SCAN => null,
		], $this->names());
	}

	/**
	 * @return void
	 */
	public function testRescanOfTheSameScanKeepsTheStoredHostName(): void {
		$this->arp(1, 'AA', '10.0.0.1', 'gw.example.net');

		// a device rescan reuses the scan date and rewrites the ARP rows
		$write = $this->db->prepare('INSERT INTO mac_track_ips
			(site_id, device_id, hostname, device_name, port_number, mac_address, ip_address, scan_date)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?) ' . mactrack_ips_on_duplicate());
		$write->execute([
			1, 2, 'core2', 'Core 2', 'Vlan20', 'AA', '10.0.0.1', self::SCAN,
			1, 2, 'core2', 'Core 2', 'Vlan20', 'BB', '10.0.0.2', self::SCAN,
		]);

		$rows = $this->db->query('SELECT mac_address, device_id, hostname, device_name, port_number, dns_hostname FROM mac_track_ips ORDER BY mac_address')->fetchAll(PDO::FETCH_ASSOC);

		$this->assertSame([
			['mac_address' => 'AA', 'device_id' => 2, 'hostname' => 'core2', 'device_name' => 'Core 2', 'port_number' => 'Vlan20', 'dns_hostname' => 'gw.example.net'],
			['mac_address' => 'BB', 'device_id' => 2, 'hostname' => 'core2', 'device_name' => 'Core 2', 'port_number' => 'Vlan20', 'dns_hostname' => null],
		], $rows);
	}

	/**
	 * @return void
	 */
	public function testSiteScanNamesOnlyThatSite(): void {
		foreach ([1, 2] as $site) {
			$this->arp($site, 'AA', '10.0.0.1');
			$this->port($site, $site, 'AA', '10.0.0.1', "pc-$site.example.net");
		}

		$this->execute(fn () => mactrack_ips_copy_hostnames(self::SCAN, 2));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::SCAN => null,
			'2/AA/10.0.0.1/' . self::SCAN => 'pc-2.example.net',
		], $this->names());
	}

	/**
	 * @return void
	 */
	public function testListsAndNamesTheScansUnnamedAddressesOnce(): void {
		// a router interface answering for two MACs, and one with an empty name
		$this->arp(1, 'AA', '10.0.0.1');
		$this->arp(1, 'BB', '10.0.0.1');
		$this->arp(1, 'CC', '10.0.0.2', '');
		$this->arp(1, 'DD', '10.0.0.3', 'named.example.net');
		$this->arp(1, 'EE', '');
		$this->arp(1, 'AA', '10.0.0.1', null, self::LAST);
		$this->arp(2, 'AA', '10.0.0.1');

		$unresolved = $this->execute(fn () => mactrack_ips_unresolved(self::SCAN, 1));
		sort($unresolved);
		$this->assertSame(['10.0.0.1', '10.0.0.2'], $unresolved);

		$this->execute(fn () => mactrack_ips_store_hostname(self::SCAN, '10.0.0.1', 'gw.example.net', 1));
		$this->execute(fn () => mactrack_ips_store_hostname(self::SCAN, '10.0.0.3', 'other.example.net', 1));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::LAST => null,
			'1/AA/10.0.0.1/' . self::SCAN => 'gw.example.net',
			'1/BB/10.0.0.1/' . self::SCAN => 'gw.example.net',
			'1/CC/10.0.0.2/' . self::SCAN => '',
			'1/DD/10.0.0.3/' . self::SCAN => 'named.example.net',
			'1/EE//' . self::SCAN         => null,
			'2/AA/10.0.0.1/' . self::SCAN => null,
		], $this->names());
		$this->assertSame(['10.0.0.2'], $this->execute(fn () => mactrack_ips_unresolved(self::SCAN, 1)));
	}
}
