<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Mutual exclusion through Cacti's process registry (Cacti/plugin_syslog#502).
 * Each site is driven to success, to an early failure return and to an
 * exception, and is run while another process holds its lock, once through
 * the registry and once through the named lock it keeps when the registry is
 * not cluster-safe.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/setup.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/includes/database.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_partitions.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_partition_ops.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_partition_rebuild.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_cacti_log']       = [];
	$GLOBALS['mactrack_task_held']     = [];
	$GLOBALS['mt_tl']                  = ['ready' => true, 'now' => 1000.0, 'paused' => [], 'work' => 0];

	$GLOBALS['mactrack_task_registry_core']     = 'mt_tl_core';
	$GLOBALS['mactrack_task_registry_hostname'] = 'mt_tl_hostname';
	$GLOBALS['mactrack_task_lock_clock']        = 'mt_tl_clock';

	// The insert id of a won registration: its registry row.
	$GLOBALS['__test_insert_id'] = 41;
});

afterEach(function () {
	unset($GLOBALS['mactrack_task_registry_core'], $GLOBALS['mactrack_task_registry_hostname'], $GLOBALS['mactrack_task_lock_clock'], $GLOBALS['__test_insert_id']);

	$GLOBALS['mactrack_task_registry_converted'] = false;
	$GLOBALS['mactrack_task_held']               = [];
	$GLOBALS['__test_cacti_log']                 = [];
});

/** Stands in for cacti_process_registry_ensure_table(). */
function mt_tl_core(): bool {
	return $GLOBALS['mt_tl']['ready'];
}

/** Stands in for cacti_process_registry_hostname(). */
function mt_tl_hostname(): string {
	return 'mt-host';
}

/** A clock that advances by each pause instead of sleeping. */
function mt_tl_clock(int $usec): float {
	if ($usec > 0) {
		$GLOBALS['mt_tl']['paused'][] = $usec;
	}

	return $GLOBALS['mt_tl']['now'] += $usec / 1000000;
}

/** Makes every registration lose, as while another process holds the task. */
function mt_tl_held_elsewhere(): void {
	for ($i = 0; $i < 100; $i++) {
		mactrack_test_queue_return('register_process', false);
	}
}

/** Makes the next cacti_log() call throw. */
function mt_tl_log_throws(): void {
	$GLOBALS['__test_cacti_log'] = new class implements ArrayAccess {
		public function offsetExists(mixed $offset): bool {
			return false;
		}

		public function offsetGet(mixed $offset): mixed {
			return null;
		}

		public function offsetSet(mixed $offset, mixed $value): void {
			throw new RuntimeException('log failed');
		}

		public function offsetUnset(mixed $offset): void {
		}
	};
}

/**
 * Recorded calls of a stub.
 *
 * @return array<int, array{fn: string, sql: string, params: array}>
 */
function mt_tl_calls(string $fn): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === $fn));
}

/**
 * Named lock statements, as [sql, params].
 *
 * @return array<int, array{0: string, 1: array}>
 */
function mt_tl_named(): array {
	$locks = array_filter($GLOBALS['__test_db_calls'], fn ($c) => strpos($c['sql'], '_LOCK(') !== false);

	return array_values(array_map(fn ($c) => [$c['sql'], $c['params']], $locks));
}

/**
 * Parameters of each release of a registry row by its id.
 *
 * @return array<int, array>
 */
function mt_tl_released(): array {
	$release = 'DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?';

	return array_values(array_map(fn ($c) => $c['params'], array_filter(mt_tl_calls('db_execute_prepared'), fn ($c) => preg_replace('/\s+/', ' ', $c['sql']) === $release)));
}

/** Whether any recorded SQL contains $fragment. */
function mt_tl_ran(string $fragment): bool {
	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos((string) preg_replace('/\s+/', ' ', $call['sql']), $fragment) !== false) {
			return true;
		}
	}

	return false;
}

function mt_tl_run_rebuild(string $outcome) {
	set_config_option('mt_aggregated_ports_rebuilt', 'on');
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports_upgrade'", [['t' => 'mac_track_aggregated_ports_upgrade']]);
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['t' => 'mac_track_aggregated_ports']]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?', mt_tl_key_rows(0));
	// Rows left in the source after its scan dates were read are the early return.
	mactrack_test_queue_return_for('db_fetch_cell', 'COUNT(*) FROM mac_track_aggregated_ports_upgrade', $outcome === 'success' ? '0' : '7');

	if ($outcome === 'exception') {
		mt_tl_log_throws();
	}

	return mactrack_rebuild_aggregated_ports();
}

function mt_tl_key_rows(int $non_unique): array {
	$rows = [];

	foreach (['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id', 'authorized'] as $i => $column) {
		$rows[] = ['Key_name' => 'port_number', 'Non_unique' => $non_unique, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
	}

	return $rows;
}

function mt_tl_run_key(string $outcome) {
	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['t' => 'mac_track_aggregated_ports']]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?', mt_tl_key_rows(1));
	mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW INDEXES FROM mac_track_aggregated_ports', mt_tl_key_rows(1));

	if ($outcome === 'failure' || $outcome === 'exception') {
		// The merge fails, which is logged and returned.
		mactrack_test_queue_return('db_execute_prepared', false);
	}

	if ($outcome === 'exception') {
		mt_tl_log_throws();
	}

	return mactrack_repair_aggregated_ports_key();
}

function mt_tl_run_seed(string $outcome) {
	mactrack_test_queue_return('db_fetch_cell_prepared', '0');
	mactrack_test_queue_return('db_fetch_cell_prepared', $outcome === 'success' ? '1' : '0');

	if ($outcome !== 'busy') {
		mactrack_test_queue_return('db_execute_prepared', $outcome === 'success');
	}

	if ($outcome === 'exception') {
		mt_tl_log_throws();
	}

	return mactrack_seed_default_site(2);
}

function mt_tl_run_history(string $outcome) {
	if ($outcome === 'failure') {
		// A rebuild table left behind refuses the change after the lock is taken.
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'information_schema.TABLES', '1');
	}

	return mactrack_partition_history_run(function () use ($outcome) {
		$GLOBALS['mt_tl']['work']++;

		if ($outcome === 'exception') {
			throw new RuntimeException('change failed');
		}
	});
}

function mt_tl_run_scan(string $outcome) {
	if (!mactrack_partition_scan_begin()) {
		return false;
	}

	try {
		$GLOBALS['mt_tl']['work']++;

		if ($outcome === 'exception') {
			throw new RuntimeException('scan date rebuild failed');
		}

		return $outcome === 'success';
	} finally {
		mactrack_partition_scan_end();
	}
}

/*
 * site => [runner, registry task, wait seconds, entry timeout, named GET_LOCK
 * statement and parameters, named RELEASE_LOCK parameters, result while the
 * lock is held elsewhere, log line while it is held, results after success
 * and after the early failure return, whether the work ran]
 */
function mt_tl_sites(): array {
	$rebuild = 'mactrack.aggregated_rebuild.' . substr(hash('sha256', 'cacti'), 0, 32);
	// The names older versions take, written out: sha1 of database 'cacti'.
	$key     = 'mactrack.aggregated.66ddacd2b9db01eebb28ae120cd1fff0654da822';
	$seed    = 'mactrack.default.66ddacd2b9db01eebb28ae120cd1fff0654da822';

	return [
		'aggregated rebuild' => ['mt_tl_run_rebuild', 'aggregated_rebuild', 0, 86400, ['SELECT GET_LOCK(?, ?)', [$rebuild, 0]], [$rebuild], false, null, [true, false], fn () => mt_tl_ran('SELECT DISTINCT date_last')],
		'aggregated key'     => ['mt_tl_run_key', 'aggregated_key', 0, 86400, ['SELECT GET_LOCK(?, ?)', [$key, 0]], [$key], false, null, [true, false], fn () => mt_tl_calls('db_begin_transaction') !== []],
		'default site'       => ['mt_tl_run_seed', 'default_site', 2, 300, ['SELECT GET_LOCK(?, ?)', [$seed, 2]], [$seed], false, 'Unable to acquire the MacTrack Default-site setup lock', [true, false], fn () => mt_tl_ran('INSERT INTO mac_track_sites')],
		'partitions'         => ['mt_tl_run_history', 'partitions', 2, 86400, ['SELECT GET_LOCK(?, 2)', [mactrack_lock_name('partitions')]], [mactrack_lock_name('partitions')], false, null, [true, false], fn () => mt_tl_ran('information_schema.TABLES')],
		'scan'               => ['mt_tl_run_scan', 'scan', 0, 86400, ['SELECT GET_LOCK(?, 0)', [mactrack_lock_name('scan')]], [mactrack_lock_name('scan')], false, null, [true, false], fn () => $GLOBALS['mt_tl']['work'] > 0],
	];
}

/** Site names, readable before the plugin source is loaded. */
function mt_tl_site_names(): array {
	return ['aggregated rebuild', 'aggregated key', 'default site', 'partitions', 'scan'];
}

/** Runs a site, returning [result, exception message]. */
function mt_tl_call(string $site, string $outcome): array {
	try {
		return [mt_tl_sites()[$site][0]($outcome), null];
	} catch (RuntimeException $error) {
		return [null, $error->getMessage()];
	}
}

describe('process registry helper', function () {
	it('leaves a Cacti whose registry is not cluster-safe on its named lock', function () {
		$GLOBALS['mt_tl']['ready'] = false;

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeNull()
			->and(mt_tl_calls('register_process'))->toBe([]);
	});

	it('keeps a core whose registry does not record the host on its named lock', function (string $core, ?array $table) {
		unset($GLOBALS['mactrack_task_registry_hostname'], $GLOBALS['mactrack_task_registry_converted']);
		$GLOBALS['mactrack_task_registry_core'] = $core;

		if ($table !== null) {
			mactrack_test_queue_return_for('db_fetch_row_prepared', 'information_schema.TABLES', $table);
		}

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeNull()
			->and(mt_tl_calls('register_process'))->toBe([])
			->and(mt_tl_calls('db_fetch_row_prepared'))->toBe([])
			->and(mt_tl_ran('INSERT'))->toBeFalse();
	})->with([
		'1.2.x with a converted registry'      => ['mt_tl_core', null],
		'1.2.29 to 1.2.31, converted by hand'  => ['mt_tl_no_such_core', ['engine' => 'InnoDB', 'task_key' => '3']],
	]);

	it('checks the table as the README does', function () {
		$GLOBALS['mactrack_task_registry_core'] = 'mt_tl_no_such_core';
		unset($GLOBALS['mactrack_task_registry_converted']);

		mactrack_task_registry_ready();

		$sql = preg_replace('/\s+/', ' ', mt_tl_calls('db_fetch_row_prepared')[0]['sql']);
		expect($sql)->toContain("s.INDEX_NAME = 'task'", 's.NON_UNIQUE = 0', 't.TABLE_SCHEMA = SCHEMA()', "t.TABLE_NAME = 'processes'");
	});

	it('on Cacti 1.3.0 registers through its host-aware register_process() once the upgrade converted the table', function () {
		$GLOBALS['mactrack_task_registry_core']     = 'mt_tl_no_such_core';
		$GLOBALS['mactrack_task_registry_hostname'] = 'mt_tl_core';
		unset($GLOBALS['mactrack_task_registry_converted']);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'information_schema.TABLES', ['engine' => 'InnoDB', 'task_key' => '3']);

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeTrue()
			->and(array_column(mt_tl_calls('register_process'), 'sql'))->toBe(['mactrack:scan:0'])
			->and(mt_tl_calls('db_execute_prepared'))->toBe([]);

		mactrack_task_unlock('scan', 0);

		expect(mt_tl_released())->toBe([[41, 'mactrack', 'scan', 0]]);
	});

	it('on Cacti 1.3.0 keeps the named lock until the upgrade converted the table', function () {
		$GLOBALS['mactrack_task_registry_core']     = 'mt_tl_no_such_core';
		$GLOBALS['mactrack_task_registry_hostname'] = 'mt_tl_core';
		unset($GLOBALS['mactrack_task_registry_converted']);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'information_schema.TABLES', ['engine' => 'MEMORY', 'task_key' => '0']);

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeNull()
			->and(mt_tl_calls('register_process'))->toBe([]);
	});

	it('registers the task for this process with its timeout', function () {
		expect(mactrack_task_lock('partitions', 0, 0, 86400))->toBeTrue()
			->and(mt_tl_calls('register_process')[0]['sql'])->toBe('mactrack:partitions:0')
			->and(mt_tl_calls('register_process')[0]['params'])->toBe([getmypid(), 86400])
			->and(mactrack_task_held('partitions', 0))->toBeTrue();
	});

	it('tries once when it may not wait', function () {
		mt_tl_held_elsewhere();

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeFalse()
			->and(mt_tl_calls('register_process'))->toHaveCount(1)
			->and($GLOBALS['mt_tl']['paused'])->toBe([])
			->and(mactrack_task_held('scan', 0))->toBeFalse();
	});

	it('waits for the holder until the deadline', function () {
		mt_tl_held_elsewhere();

		expect(mactrack_task_lock('partitions', 0, 1, 86400))->toBeFalse()
			->and($GLOBALS['mt_tl']['now'] - 1000.0)->toBe(1.0)
			->and($GLOBALS['mt_tl']['paused'])->toBe(array_fill(0, 4, 250000))
			->and(mt_tl_calls('register_process'))->toHaveCount(5);
	});

	it('takes the task when the holder finishes during the wait', function () {
		mactrack_test_queue_return('register_process', false);
		mactrack_test_queue_return('register_process', false);

		expect(mactrack_task_lock('partitions', 0, 10, 86400))->toBeTrue()
			->and(mt_tl_calls('register_process'))->toHaveCount(3)
			->and($GLOBALS['mt_tl']['paused'])->toHaveCount(2);
	});

	it('retires a holder that outlived its timeout on age alone', function () {
		mactrack_test_queue_return('register_process', false);
		mactrack_test_queue_return('db_affected_rows', 1);

		expect(mactrack_task_lock('scan', 0, 0, 86400))->toBeTrue()
			->and(mt_tl_calls('register_process'))->toHaveCount(2)
			->and(mt_tl_calls('db_fetch_row_prepared'))->toHaveCount(1);

		$sweep = mt_tl_calls('db_execute_prepared');
		expect($sweep)->toHaveCount(1)
			->and($sweep[0]['sql'])->toStartWith('DELETE FROM processes')->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')->not->toContain('pid = ?')
			->and($sweep[0]['params'])->toBe(['mactrack', 'scan', 0]);
	});

	it('makes one immediate retry per expiry sweep', function () {
		mactrack_test_queue_return('register_process', false);
		mactrack_test_queue_return('register_process', false);
		mactrack_test_queue_return('db_affected_rows', 1);

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeFalse()
			->and(mt_tl_calls('register_process'))->toHaveCount(2);
	});

	it('retires at once the entry of a process on this host that ended without releasing it', function () {
		mactrack_test_queue_return('register_process', false);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SELECT id, pid, hostname', ['id' => '7', 'pid' => '99999999', 'hostname' => 'mt-host']);
		mactrack_test_queue_return('db_affected_rows', 1);

		expect(mactrack_task_lock('scan', 0, 0, 86400))->toBeTrue()
			->and(mt_tl_calls('register_process'))->toHaveCount(2);

		$retire = mt_tl_calls('db_execute_prepared');
		expect($retire)->toHaveCount(1)
			->and(preg_replace('/\s+/', ' ', $retire[0]['sql']))->toBe('DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?')
			->and($retire[0]['params'])->toBe([7, 'mactrack', 'scan', 0, 99999999])
			->and($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: Retiring the scan task of process 99999999, which ended without releasing it');
	});

	it('leaves a holder it cannot show has ended to its timeout', function (array $holder) {
		mt_tl_held_elsewhere();
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SELECT id, pid, hostname', $holder);

		expect(mactrack_task_lock('scan', 0, 0, 86400))->toBeFalse()
			->and(array_filter(mt_tl_calls('db_execute_prepared'), fn ($c) => strpos($c['sql'], 'pid = ?') !== false))->toBe([]);
	})->with([
		'still running on this host' => [['id' => '7', 'pid' => (string) getmypid(), 'hostname' => 'mt-host']],
		'registered by another host' => [['id' => '7', 'pid' => '99999999', 'hostname' => 'other-host']],
		'registered without a host'  => [['id' => '7', 'pid' => '99999999', 'hostname' => '']],
		'no holder row'              => [[]],
	]);

	it('makes one retry when retiring a dead holder loses to another process', function () {
		mt_tl_held_elsewhere();
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SELECT id, pid, hostname', ['id' => '7', 'pid' => '99999999', 'hostname' => 'mt-host']);
		mactrack_test_queue_return('db_affected_rows', 1);

		expect(mactrack_task_lock('scan', 0, 0, 86400))->toBeFalse()
			->and(mt_tl_calls('register_process'))->toHaveCount(2);
	});

	it('probes a process with signal 0', function () {
		expect(mactrack_task_pid_running(getmypid()))->toBeTrue()
			->and(mactrack_task_pid_running(99999999))->toBeFalse();
	});

	it('pauses for the time it is given and reads the time as a float', function () {
		$start = microtime(true);
		$now   = mactrack_task_lock_clock(20000);

		expect($now)->toBeFloat()->toBeGreaterThanOrEqual($start + 0.019);
	});

	it('removes only the row it registered on release, by its insert id', function () {
		mactrack_task_lock('scan', 0, 0, 300);

		// The id comes from the winning insert, not from a lookup by pid.
		expect(mt_tl_calls('db_fetch_cell_prepared'))->toBe([]);

		mactrack_task_unlock('scan', 0);

		// No pid in the release: a successor with the same pid on another host keeps its row.
		expect(mt_tl_released())->toBe([[41, 'mactrack', 'scan', 0]])
			->and(mt_tl_calls('unregister_process'))->toBe([])
			->and(mactrack_task_held('scan', 0))->toBeFalse();

		mactrack_task_unlock('scan', 0);

		expect(mt_tl_released())->toHaveCount(1);
	});

	it('holds nothing and leaves the row to expire without a valid insert id', function ($id) {
		$GLOBALS['__test_insert_id'] = $id;

		expect(mactrack_task_lock('scan', 0, 0, 300))->toBeFalse()
			->and(mactrack_task_held('scan', 0))->toBeFalse()
			->and($GLOBALS['__test_cacti_log'][0])->toContain('scan:0', 'row id is unavailable')
			->and(mt_tl_calls('unregister_process'))->toBe([]);

		mactrack_task_release_all();

		expect(mt_tl_released())->toBe([]);
	})->with([0, '0', '', null, false, -3]);

	it('renews every task it holds by row id', function () {
		mactrack_task_lock('scan', 0, 0, 86400);
		mactrack_task_lock('partitions', 0, 0, 86400);
		mactrack_test_queue_return('db_affected_rows', 1);
		mactrack_test_queue_return('db_affected_rows', 1);

		expect(mactrack_task_renew_all())->toBeTrue()
			->and(mactrack_task_held('scan', 0))->toBeTrue();

		$renewals = array_values(array_filter(mt_tl_calls('db_execute_prepared'), fn ($c) => str_starts_with($c['sql'], 'UPDATE processes')));
		expect($renewals)->toHaveCount(2)
			->and(preg_replace('/\s+/', ' ', $renewals[0]['sql']))->toBe('UPDATE processes SET started = NOW(), last_update = NOW() WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?')
			->and($renewals[0]['params'])->toBe([41, 'mactrack', 'scan', 0])
			->and($renewals[1]['params'])->toBe([41, 'mactrack', 'partitions', 0]);
	});

	it('drops a task whose row was retired, and says so', function (bool $updated) {
		mactrack_task_lock('scan', 0, 0, 86400);
		mactrack_test_queue_return('db_execute_prepared', $updated);

		expect(mactrack_task_renew_all())->toBeFalse()
			->and(mactrack_task_held('scan', 0))->toBeFalse()
			->and($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: The scan task expired and was retired while this process held it');

		mactrack_task_release_all();

		expect(mt_tl_released())->toBe([]);
	})->with(['no row matched' => [true], 'update failed' => [false]]);

	it('renews nothing on the named locks', function () {
		$GLOBALS['mt_tl']['ready'] = false;

		expect(mactrack_task_renew_all())->toBeTrue()
			->and(mt_tl_calls('db_execute_prepared'))->toBe([]);
	});

	it('stops the aggregated rebuild when its task expired during the copy', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'copying');
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports_upgrade'", [['t' => 'mac_track_aggregated_ports_upgrade']]);
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['t' => 'mac_track_aggregated_ports']]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?', mt_tl_key_rows(0));
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2026-11-12 06:15:07'], ['date_last' => '2026-11-12 06:30:07']]);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse()
			->and(array_filter(mt_tl_calls('db_execute_prepared'), fn ($c) => str_starts_with($c['sql'], 'INSERT INTO mac_track_aggregated_ports')))->toHaveCount(1)
			->and(mt_tl_ran('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toBeFalse()
			->and($GLOBALS['__test_config_options']['mt_aggregated_ports_rebuilt'])->toBe('copying')
			->and(mt_tl_released())->toBe([]);
	});

	it('releases what this process still holds when it ends', function () {
		unset($GLOBALS['mactrack_task_held']);
		mactrack_task_lock('scan', 0, 0, 86400);
		mactrack_task_lock('partitions', 0, 0, 86400);

		mactrack_task_release_all();

		expect(mt_tl_released())->toBe([[41, 'mactrack', 'scan', 0], [41, 'mactrack', 'partitions', 0]])
			->and($GLOBALS['mactrack_task_held'])->toBe([]);
	});
});

describe('process registry path', function () {
	it('holds the task in the registry instead of a named lock', function (string $site, string $outcome) {
		[, $task, , $timeout, , , , , $results, $worked] = mt_tl_sites()[$site];

		[$result, $error] = mt_tl_call($site, $outcome);

		expect($error === null)->toBe($outcome !== 'exception')
			->and($result)->toBe(['success' => $results[0], 'failure' => $results[1], 'exception' => null][$outcome])
			->and($worked())->toBeTrue()
			->and(mt_tl_named())->toBe([])
			->and(array_map(fn ($c) => [$c['sql'], $c['params']], mt_tl_calls('register_process')))->toBe([["mactrack:$task:0", [getmypid(), $timeout]]])
			->and(mt_tl_released())->toBe([[41, 'mactrack', $task, 0]])
			->and($GLOBALS['mactrack_task_held'])->toBe([]);
	})->with(mt_tl_site_names())->with(['success', 'failure', 'exception']);

	it('skips the work after the same wait while another process holds the task', function (string $site) {
		[, , $wait, , , , $busy, $log, , $worked] = mt_tl_sites()[$site];
		mt_tl_held_elsewhere();

		expect(mt_tl_call($site, 'busy'))->toBe([$busy, null])
			->and($GLOBALS['mt_tl']['now'] - 1000.0)->toBe((float) $wait)
			->and($worked())->toBeFalse()
			->and(mt_tl_named())->toBe([])
			->and(mt_tl_released())->toBe([]);

		if ($log !== null) {
			expect($GLOBALS['__test_cacti_log'])->toContain($log);
		}
	})->with(mt_tl_site_names());

	it('seeds the default site on its named lock on Cacti 1.2.29 to 1.2.31, even with a converted table', function () {
		unset($GLOBALS['mactrack_task_registry_hostname']);
		$GLOBALS['mactrack_task_registry_core']      = 'mt_tl_no_such_core';
		$GLOBALS['mactrack_task_registry_converted'] = true;

		mt_tl_run_seed('success');

		expect(mt_tl_calls('register_process'))->toBe([])
			->and(mt_tl_ran('GET_LOCK('))->toBeTrue()
			->and(mt_tl_released())->toBe([]);
	});

	it('clears the flag of a conversion that died once the scan task is free', function () {
		$GLOBALS['__test_config_options']['mt_partition_converting'] = '1794464107';

		expect(mactrack_partition_scan_begin())->toBeTrue()
			->and($GLOBALS['__test_config_options']['mt_partition_converting'])->toBe('')
			->and(mactrack_task_held('scan', 0))->toBeTrue();
	});

	it('keeps the flag while a conversion holds the scan task', function () {
		$GLOBALS['__test_config_options']['mt_partition_converting'] = '1794464107';
		mt_tl_held_elsewhere();

		expect(mactrack_partition_scan_begin())->toBeFalse()
			->and($GLOBALS['__test_config_options']['mt_partition_converting'])->toBe('1794464107');
	});

	it('keeps the poller\'s scan task until the poller ends', function () {
		expect(mactrack_partition_scan_begin())->toBeTrue()
			->and(mt_tl_released())->toBe([]);

		mactrack_task_release_all();

		expect(mt_tl_released())->toBe([[41, 'mactrack', 'scan', 0]]);
	});

	it('gives the database upgrade the same scan task as a scan and a conversion', function () {
		$upgrade = plugin_test_read_source('cli/upgrade_database.php');

		expect($upgrade)->toContain('if (!mactrack_partition_scan_lock()) {')
			->and($upgrade)->not->toContain('GET_LOCK')
			->and(mactrack_partition_scan_lock())->toBeTrue()
			->and(array_column(mt_tl_calls('register_process'), 'sql'))->toBe(['mactrack:scan:0']);

		mt_tl_held_elsewhere();

		expect(mactrack_partition_scan_begin())->toBeFalse()
			->and($GLOBALS['mt_tl']['paused'])->toBe([]);
	});

	it('waits as long as the caller asks for the partition task', function () {
		mt_tl_held_elsewhere();

		expect(mactrack_partition_lock())->toBeFalse()
			->and($GLOBALS['mt_tl']['now'] - 1000.0)->toBe(10.0)
			->and(mactrack_partition_lock(-5))->toBeFalse()
			->and($GLOBALS['mt_tl']['now'] - 1000.0)->toBe(10.0);
	});
});

describe('named lock path', function () {
	beforeEach(function () {
		$GLOBALS['mt_tl']['ready'] = false;
	});

	it('skips the work while another process holds the lock', function (string $site) {
		[, , , , $get, , $busy, $log, , $worked] = mt_tl_sites()[$site];
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

		expect(mt_tl_call($site, 'busy'))->toBe([$busy, null])
			->and($worked())->toBeFalse()
			->and(mt_tl_named())->toBe([$get])
			->and(mt_tl_calls('register_process'))->toBe([]);

		if ($log !== null) {
			expect($GLOBALS['__test_cacti_log'])->toContain($log);
		}
	})->with(mt_tl_site_names());

	it('releases the lock after success, an early failure return and an exception', function (string $site, string $outcome) {
		[, , , , $get, $release, , , $results, $worked] = mt_tl_sites()[$site];
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');

		[$result, $error] = mt_tl_call($site, $outcome);

		expect($error === null)->toBe($outcome !== 'exception')
			->and($result)->toBe(['success' => $results[0], 'failure' => $results[1], 'exception' => null][$outcome])
			->and($worked())->toBeTrue()
			->and(mt_tl_named())->toBe([$get, ['SELECT RELEASE_LOCK(?)', $release]])
			->and(mt_tl_calls('register_process'))->toBe([])
			->and(mt_tl_released())->toBe([]);
	})->with(mt_tl_site_names())->with(['success', 'failure', 'exception']);
});
