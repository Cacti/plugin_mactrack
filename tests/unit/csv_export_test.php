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

require_once dirname(__DIR__) . '/support/fresh_request.php';
require_once dirname(__DIR__) . '/support/load_function.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';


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

it('sends an error instead of a file when nothing was read', function (bool $stored) {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM mactrack_export', false);
	mactrack_csv_export('list.csv', ['name'], function ($store) use ($stored): array {
		$GLOBALS['__test_db_error'] = $stored ? '' : 'Disk full';

		return $stored ? [$store] : [];
	}, target: $this->file);

	expect(file_get_contents($this->file))->toStartWith('"INCOMPLETE: the export stopped after 0 rows.');
	expect(http_response_code(200))->toBe(500);
	expect($GLOBALS['__test_cacti_log'])->toBe(['ERROR: The export list.csv stopped after 0 rows']);
})->with(['the list is not stored' => false, 'the first part is not read' => true]);

it('exports the complete list of each page, or says that the file is not complete', function (string $view, string $export, string $records, string $lost) {
	[$csv, $log, $calls] = mactrack_test_fresh_request('[$view, $export, $records, $lost] = ' . var_export([$view, $export, $records, $lost], true) . ';' . <<<'PHP'

		chdir(dirname($argv[2], 2));
		require 'tests/support/load_function.php';
		require 'lib/mactrack_functions.php';

		function get_order_string() { return 'ORDER BY device_name'; }
		function mactrack_view_macs_validate_request_vars() {}
		function mactrack_view_arp_validate_request_vars() {}
		function mactrack_view_ips_validate_request_vars() {}
		function mactrack_view_dot1x_validate_request_vars() {}

		mactrack_test_load_function("mactrack_view_$view.php", $export);
		mactrack_test_load_function("mactrack_view_$view.php", $records);

		foreach (['mac_filter', 'ip_filter', 'port_name_filter', 'filter', 'statuses', 'access_device_ids'] as $name) {
			set_request_var($name, '');
		}

		foreach (['mac_filter_type_id', 'ip_filter_type_id', 'port_name_filter_type_id', 'scan_date', 'site_id', 'page'] as $name) {
			set_request_var($name, '1');
		}

		foreach (['domain', 'device_id', 'vlan', 'authorized'] as $name) {
			set_request_var($name, '-1');
		}

		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM mactrack_export', function (array $params) use ($lost) {
			$row = ['site_id' => 1, 'device_id' => 1, 'ip_range' => '10.0.0', 'site_name' => 'Rack', 'mac_address' => 'AABBCCDDEE01', 'scan_date' => '2026-12-01 00:00:00'];

			return $params[0] ? ($lost == $params[0] ? false : []) : [['export_id' => 1] + $row, ['export_id' => 2] + $row];
		});
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM mac_track_ports', function () use ($lost) {
			$GLOBALS['__test_db_error'] = $lost == 'ports' ? 'Connection lost' : '';

			return [];
		});

		// The export cannot end this buffer, so that the test can read it.
		error_reporting(E_ALL & ~E_NOTICE);
		ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE);
		$export();
		$csv = ob_get_contents();
		ob_clean();
		print json_encode([$csv, implode($GLOBALS['__test_cacti_log'] ?? []), $GLOBALS['__test_db_calls']]);
		PHP);

	$lines = explode("\n", rtrim($csv, "\n"));

	$create = current(array_filter(array_column($calls, 'sql'), static fn ($sql) => str_starts_with($sql, 'CREATE')));

	expect($create)->toMatch('/^CREATE TEMPORARY TABLE mactrack_export .*FROM mac_track_(ports|ips|dot1x|ip_ranges)\s.*ORDER BY device_name\s*$/s');

	if ($lost == '') {
		expect($lines)->toHaveCount(3);
		expect($csv . $log)->not->toContain('stopped');
	} elseif ($lost == 'ports') {
		expect($csv)->toStartWith('"INCOMPLETE: the export stopped after 0 rows.');
	} else {
		expect($lines)->toHaveCount(4);
		expect($lines[3])->toStartWith('"INCOMPLETE: the export stopped after 2 rows.');
		expect($log)->toContain('stopped after 2 rows');
	}
})->with(function () {
	$pages = [
		['macs', 'mactrack_view_export_macs', 'mactrack_view_get_mac_records'],
		['arp', 'mactrack_view_export_ips', 'mactrack_view_get_ip_records'],
		['dot1x', 'mactrack_view_export_dot1x', 'mactrack_view_get_dot1x_records'],
		['ips', 'mactrack_view_export_ip_ranges', 'mactrack_view_get_ip_range_records'],
	];

	foreach ($pages as $page) {
		yield $page[0] . ', complete' => [...$page, ''];
		yield $page[0] . ', later part not read' => [...$page, '2'];
	}

	yield 'arp, access ports not read' => [...$pages[1], 'ports'];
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
