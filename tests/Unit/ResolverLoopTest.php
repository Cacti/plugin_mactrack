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

require_once dirname(__DIR__) . '/Support/load_function.php';

/*
 * The resolver runs while the poller collects, resolves only the scanned
 * site, and writes only the host name back.
 */
beforeEach(function () {
	$this->flat = preg_replace('/\s+/', ' ', file_get_contents(dirname(__DIR__, 2) . '/mactrack_resolver.php'));
});

it('stops only when the poller is done and nothing is left', function (bool $running, int $left, bool $stop) {
	mactrack_test_load_function('mactrack_resolver.php', 'mactrack_resolver_idle_stop');

	expect(mactrack_resolver_idle_stop($running, $left))->toBe($stop);
})->with([
	'poller done, nothing left'   => [false, 0, true],
	'poller running, nothing yet' => [true, 0, false],
	'poller done, work left'      => [false, 3, false],
	'poller running, work left'   => [true, 3, false],
]);

it('reads the poller row before the pass and stops at the time limit', function () {
	$read  = strpos($this->flat, "\$poller_running = db_fetch_cell('SELECT COUNT(*) FROM mac_track_processes WHERE device_id = -1') > 0;");
	$fetch = strpos($this->flat, '$unresolved_ips = db_fetch_assoc_prepared(');

	expect($read)->toBeInt()->toBeLessThan($fetch);
	expect($this->flat)->toContain('$break = (time() - $start) > $max_script_runtime;');
	expect($this->flat)->toContain('if (mactrack_resolver_idle_stop($poller_running, cacti_sizeof($unresolved_ips))) {');
	expect($this->flat)->not->toContain('$nothing > 5');
});

it('limits a site scan to that site with a bound id', function () {
	expect($this->flat)->toContain("\$sql_where = 'AND site_id = ?'; \$sql_params = [(int) \$site_id];");
	expect($this->flat)->toContain('AND (dns_hostname = \'\' OR dns_hostname IS NULL) $sql_where", $sql_params);');
	expect($this->flat)->not->toContain("'AND site_id=' . \$site_id");
});

it('writes only the host name, by primary key', function () {
	expect($this->flat)->toContain("db_execute_prepared('UPDATE mac_track_temp_ports SET dns_hostname = ? WHERE port_number = ? AND scan_date = ? AND mac_address = ? AND device_id = ?',");
	expect($this->flat)->not->toContain('vendor_mac = VALUES(vendor_mac)');
	expect($this->flat)->not->toContain('INSERT INTO mac_track_temp_ports');
});

it('names the ARP rows before it stops, within the poller\'s window', function () {
	expect($this->flat)->toContain('if (mactrack_resolver_idle_stop($poller_running, cacti_sizeof($unresolved_ips))) { $deadline = mactrack_resolver_arp_deadline($start, (int) $max_script_runtime, (int) $max_run_duration, (int) read_config_option(\'poller_interval\')); mactrack_resolver_resolve_ips($resolver, $use_resolver, (int) $site_id, $deadline);');
});

it('stops the ARP lookups an interval before the poller stops waiting', function (int $script, int $run, int $interval, int $deadline) {
	mactrack_test_load_function('mactrack_resolver.php', 'mactrack_resolver_arp_deadline');

	expect(mactrack_resolver_arp_deadline(1000, $script, $run, $interval))->toBe($deadline);
})->with([
	'15 minute scans on a 5 minute poller' => [1200, 720, 300, 1420],
	'scanner limit is shorter'             => [300, 3270, 300, 1300],
	'no room left'                         => [1200, 200, 300, 1000],
]);

describe('mactrack_resolver_resolve_ips', function () {
	beforeEach(function () {
		mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
		require_once dirname(__DIR__, 2) . '/lib/mactrack_dns_resolution.php';
		mactrack_test_load_function('mactrack_resolver.php', 'mactrack_resolver_resolve_ips');

		$GLOBALS['__test_db_calls']       = [];
		$GLOBALS['__test_next_returns']   = [];
		$GLOBALS['__test_config_options'] = ['mt_scan_date' => '2026-12-11 06:00:00'];

		$this->lookup = fn (string $ip) => $ip === '10.0.0.1' ? 'core-vlan10.example.net' : false;
	});

	it('copies the port names, then looks up only the addresses still unnamed', function () {
		mactrack_test_queue_return('db_fetch_assoc_prepared', [['ip_address' => '10.0.0.1'], ['ip_address' => '10.0.0.2']]);

		expect(mactrack_resolver_resolve_ips(false, false, 3, time() + 60, $this->lookup))->toBe(2);

		$calls = mt_resolver_db_calls();

		expect($calls)->toHaveCount(4);
		expect($calls[0]['sql'])->toContain('INNER JOIN mac_track_temp_ports');
		expect($calls[0]['params'])->toBe(['2026-12-11 06:00:00', 3]);
		expect($calls[1]['fn'])->toBe('db_fetch_assoc_prepared');
		expect(array_column(array_slice($calls, 2), 'params'))->toBe([
			['core-vlan10.example.net', '2026-12-11 06:00:00', '10.0.0.1', 3],
			['10.0.0.2', '2026-12-11 06:00:00', '10.0.0.2', 3],
		]);
	});

	it('starts no lookup past the deadline', function () {
		mactrack_test_queue_return('db_fetch_assoc_prepared', [['ip_address' => '10.0.0.1']]);

		expect(mactrack_resolver_resolve_ips(false, false, 0, time() - 1, $this->lookup))->toBe(0);
		expect(array_column(mt_resolver_db_calls(), 'fn'))->toBe(['db_execute_prepared', 'db_fetch_assoc_prepared']);
	});

	it('does nothing before any scan has run', function () {
		$GLOBALS['__test_config_options'] = ['mt_scan_date' => ''];

		expect(mactrack_resolver_resolve_ips(false, false, 0, time() + 60, $this->lookup))->toBe(0);
		expect(mt_resolver_db_calls())->toBe([]);
	});
});

/**
 * The recorded database calls, without the log lines mactrack_debug() adds.
 *
 * @return array<int, array<string, mixed>>
 */
function mt_resolver_db_calls(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn (array $call) => str_starts_with($call['fn'], 'db_')));
}
