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

uses(TestCase::class);

if (!function_exists('get_order_string')) {
	function get_order_string() {
		return 'ORDER BY device_name ASC';
	}
}

require_once dirname(__DIR__) . '/support/load_function.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';

mactrack_test_load_function('mactrack_view_macs.php', 'mactrack_view_get_mac_records');
mactrack_test_load_function('mactrack_view_arp.php', 'mactrack_view_get_ip_records');
mactrack_test_load_function('mactrack_view_dot1x.php', 'mactrack_view_get_dot1x_records');
mactrack_test_load_function('mactrack_view_ips.php', 'mactrack_view_get_ip_range_records');

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_cacti_log']       = [];
	$GLOBALS['__test_matched_returns'] = [];

	$this->file = (string) tempnam(sys_get_temp_dir(), 'mtx');
});

afterEach(function () {
	unlink($this->file);
	unset($GLOBALS['__test_db_error']);
});

/**
 * Answers the reads of the export with generated rows.
 *
 * @param int $total The number of rows in the list.
 */
function mt_csv_rows(int $total): void {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM mactrack_export', function (array $params) use ($total): array {
		$part = [];

		for ($id = $params[0] + 1; $id <= min($total, $params[0] + 10000); $id++) {
			$part[] = ['export_id' => $id, 'name' => 'device, ' . $id, 'mac_address' => 'AABBCCDDEE01', 'other' => str_repeat('x', 200)];
		}

		return $part;
	});
}

it('exports every row once, in order, and keeps the memory flat', function () {
	$total = 200000;
	mt_csv_rows($total);

	memory_reset_peak_usage();
	$before = memory_get_usage();

	mactrack_csv_export('list.csv', ['mac_address', 'name'], fn ($store) => [$store], 'mactrack_format_mac_column', target: $this->file);

	expect(memory_get_peak_usage() - $before)->toBeLessThan(32 * 1024 * 1024);

	$lines = new SplFileObject($this->file);
	$mac   = mactrack_format_mac('AABBCCDDEE01');
	expect($lines->fgets())->toBe("\"mac_address\",\"name\"\n");

	for ($id = 1; $id <= $total; $id++) {
		if ($lines->fgets() !== "\"$mac\",\"device, $id\"\n") {
			break;
		}
	}

	expect($id)->toBe($total + 1);
	expect($lines->fgets())->toBe('');
	expect(end($GLOBALS['__test_db_calls'])['sql'])->toBe('DROP TEMPORARY TABLE IF EXISTS mactrack_export');
});

it('sends only the header when the list needs a filter first', function () {
	mt_csv_rows(5);
	mactrack_csv_export('list.csv', ['name'], fn () => [], target: $this->file);

	expect(file_get_contents($this->file))->toBe("\"name\"\n");
});

it('sends no file when the list cannot be stored', function () {
	mactrack_csv_export('list.csv', ['name'], function (): array {
		$GLOBALS['__test_db_error'] = 'Disk full';

		return [];
	}, target: $this->file);

	expect(file_get_contents($this->file))->toBe('');
	expect(http_response_code(200))->toBe(500);
});

it('stores the list of an export without locking the scan tables', function (bool $created) {
	mactrack_test_queue_return_for('db_execute_prepared', 'CREATE TEMPORARY TABLE', $created);

	expect(mactrack_store_list('mt_list', 'SELECT 1 WHERE 1 = ? ORDER BY 1', [1]))->toBe($created ? ['mt_list'] : []);
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe([
		'DROP TEMPORARY TABLE IF EXISTS mt_list', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED',
		'CREATE TEMPORARY TABLE mt_list (export_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) SELECT 1 WHERE 1 = ? ORDER BY 1',
	]);
	expect(end($GLOBALS['__test_db_calls'])['params'])->toBe([1]);
})->with([true, false]);

it('exports rows with an equal sort value once while a scan changes the table', function () {
	$db     = $this->connectTestDatabase();
	$scan   = $this->connectTestDatabase();
	$answer = static function (array $params) use ($db) {
		$query = $db->prepare(end($GLOBALS['__test_db_calls'])['sql']);
		$query->execute($params);

		return $query->columnCount() ? $query->fetchAll(PDO::FETCH_ASSOC) : true;
	};

	mactrack_test_queue_return_for('db_execute_prepared', 'TEMPORARY TABLE', $answer);
	mactrack_test_queue_return_for('db_execute_prepared', 'SET TRANSACTION', $answer);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM mactrack_export', $answer);

	$scan->exec('DROP TABLE IF EXISTS mt_export_source');
	$scan->exec('CREATE TABLE mt_export_source (id INT PRIMARY KEY, device_name VARCHAR(20)) ENGINE=InnoDB');
	$scan->exec('INSERT INTO mt_export_source VALUES (' . implode(", 'switch'), (", range(1, 23)) . ", 'switch')");

	mactrack_csv_export('list.csv', ['id'], fn ($store) => mactrack_store_list($store, 'SELECT id, device_name FROM mt_export_source ORDER BY device_name'), function (array $rows) use ($scan): array {
		$scan->exec('DELETE FROM mt_export_source ORDER BY id LIMIT 4');
		$scan->exec("INSERT INTO mt_export_source SELECT MAX(id) + 1, 'a' FROM mt_export_source");

		return $rows;
	}, 5, $this->file);

	$scan->exec('DROP TABLE mt_export_source');

	$ids = array_map(static fn ($line) => (int) trim($line, '"'), array_slice(file($this->file, FILE_IGNORE_NEW_LINES), 1));
	sort($ids);

	expect($ids)->toBe(range(1, 23));
});

it('stores the complete list of each page for its export', function (string $function, string $table, bool $with_params) {
	foreach (['mac_filter', 'ip_filter', 'port_name_filter', 'filter', 'statuses', 'access_device_ids'] as $name) {
		set_request_var($name, '');
	}

	foreach (['mac_filter_type_id', 'ip_filter_type_id', 'port_name_filter_type_id', 'scan_date', 'site_id', 'page'] as $name) {
		set_request_var($name, '1');
	}

	foreach (['domain', 'device_id', 'vlan', 'authorized'] as $name) {
		set_request_var($name, '-1');
	}

	$where  = '';
	$params = [];

	expect($with_params ? $function($where, $params, 0, false, 'mt_list') : $function($where, 0, false, 'mt_list'))->toBe(['mt_list']);

	$sql = preg_replace('/\s+/', ' ', trim(end($GLOBALS['__test_db_calls'])['sql']));

	expect($sql)->toStartWith('CREATE TEMPORARY TABLE mt_list ');
	expect($sql)->toContain("FROM $table ");
	expect($sql)->toEndWith(get_order_string());
})->with([
	['mactrack_view_get_mac_records', 'mac_track_ports', true],
	['mactrack_view_get_ip_records', 'mac_track_ips', false],
	['mactrack_view_get_dot1x_records', 'mac_track_dot1x', true],
	['mactrack_view_get_ip_range_records', 'mac_track_ip_ranges', false],
]);
