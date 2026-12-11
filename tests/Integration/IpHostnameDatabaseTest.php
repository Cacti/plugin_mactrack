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
	private PDO $db;
	private const PREVIOUS = '2026-12-10 06:00:00';
	private const CURRENT  = '2026-12-11 06:00:00';

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('lib/mactrack_functions.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$dsn = getenv('MACTRACK_TEST_DSN');

		if (!$dsn) {
			$this->markTestSkipped('Set MACTRACK_TEST_DSN to run database integration tests.');
		}

		$this->db = new PDO($dsn, getenv('MACTRACK_TEST_DB_USER'), getenv('MACTRACK_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$this->db->exec("CREATE TEMPORARY TABLE mac_track_ips (
			site_id INT NOT NULL, mac_address VARCHAR(20) NOT NULL DEFAULT '',
			ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
			scan_date TIMESTAMP NOT NULL DEFAULT '2000-01-01 00:00:00',
			PRIMARY KEY (scan_date, ip_address, mac_address, site_id)
		) ENGINE=InnoDB");
		$this->db->exec("CREATE TEMPORARY TABLE mac_track_temp_ports (
			site_id INT NOT NULL, device_id INT NOT NULL, mac_address VARCHAR(20) NOT NULL DEFAULT '',
			ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL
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
	private function arp(int $site, string $mac, string $ip, ?string $name = null, string $date = self::CURRENT): void {
		$this->db->prepare('INSERT INTO mac_track_ips VALUES (?, ?, ?, ?, ?)')->execute([$site, $mac, $ip, $name, $date]);
	}

	/**
	 * Seed a switch port row the resolver has named.
	 *
	 * @param int         $site Site identifier.
	 * @param int         $id   Device identifier.
	 * @param string      $mac  MAC address.
	 * @param string      $ip   IP address.
	 * @param string|null $name Resolved host name.
	 *
	 * @return void
	 */
	private function port(int $site, int $id, string $mac, string $ip, ?string $name): void {
		$this->db->prepare('INSERT INTO mac_track_temp_ports VALUES (?, ?, ?, ?, ?)')->execute([$site, $id, $mac, $ip, $name]);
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
		$this->arp(1, 'AA', '10.0.0.1', null, self::PREVIOUS);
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

		$this->execute(fn () => mactrack_ips_copy_hostnames(self::CURRENT));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::PREVIOUS => null,
			'1/AA/10.0.0.1/' . self::CURRENT  => 'pc1.example.net',
			'1/BB/10.0.0.2/' . self::CURRENT  => 'kept.example.net',
			'1/CC/10.0.0.3/' . self::CURRENT  => '',
			'1/DD/10.0.0.9/' . self::CURRENT  => null,
			'2/AA/10.0.0.1/' . self::CURRENT  => null,
		], $this->names());
	}

	/**
	 * @return void
	 */
	public function testSiteScanNamesOnlyThatSite(): void {
		foreach ([1, 2] as $site) {
			$this->arp($site, 'AA', '10.0.0.1');
			$this->port($site, $site, 'AA', '10.0.0.1', "pc-$site.example.net");
		}

		$this->execute(fn () => mactrack_ips_copy_hostnames(self::CURRENT, 2));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::CURRENT => null,
			'2/AA/10.0.0.1/' . self::CURRENT => 'pc-2.example.net',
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
		$this->arp(1, 'AA', '10.0.0.1', null, self::PREVIOUS);
		$this->arp(2, 'AA', '10.0.0.1');

		$unresolved = $this->execute(fn () => mactrack_ips_unresolved(self::CURRENT, 1));
		sort($unresolved);
		$this->assertSame(['10.0.0.1', '10.0.0.2'], $unresolved);

		$this->execute(fn () => mactrack_ips_store_hostname(self::CURRENT, '10.0.0.1', 'gw.example.net', 1));
		$this->execute(fn () => mactrack_ips_store_hostname(self::CURRENT, '10.0.0.3', 'other.example.net', 1));

		$this->assertSame([
			'1/AA/10.0.0.1/' . self::PREVIOUS => null,
			'1/AA/10.0.0.1/' . self::CURRENT  => 'gw.example.net',
			'1/BB/10.0.0.1/' . self::CURRENT  => 'gw.example.net',
			'1/CC/10.0.0.2/' . self::CURRENT  => '',
			'1/DD/10.0.0.3/' . self::CURRENT  => 'named.example.net',
			'1/EE//' . self::CURRENT          => null,
			'2/AA/10.0.0.1/' . self::CURRENT  => null,
		], $this->names());
		$this->assertSame(['10.0.0.2'], $this->execute(fn () => mactrack_ips_unresolved(self::CURRENT, 1)));
	}
}
