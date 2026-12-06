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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Mutual exclusion through Cacti's process registry (Cacti/plugin_syslog#502).
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes, or a proxy
 * that spreads connections over them, can grant the same named lock twice,
 * and a failover forgets it. The registry is a table in the Cacti database:
 * once it is InnoDB with a unique task key, one insert wins across a cluster.
 * Where it is not, mactrack_task_lock() returns null and the caller keeps its
 * named lock. See the README, "Locks and high availability".
 *
 * Unit test seams: $GLOBALS['mactrack_task_registry_core'] names the Cacti
 * function that makes the registry cluster-safe, $GLOBALS['mactrack_task_registry_hostname']
 * the one of Cacti's host-aware registry, $GLOBALS['mactrack_task_registry_converted']
 * caches the table check (unset it to check again) and
 * $GLOBALS['mactrack_task_lock_clock'] replaces mactrack_task_lock_clock().
 */

/**
 * The Cacti function that converts the registry to InnoDB with the unique
 * `task` key and reports whether it is. Present from Cacti 1.2.32.
 *
 * @return string
 */
function mactrack_task_registry_core(): string {
	return $GLOBALS['mactrack_task_registry_core'] ?? 'cacti_process_registry_ensure_table';
}

/**
 * Whether the registry can admit exactly one holder across a cluster.
 *
 * @return bool
 */
function mactrack_task_registry_ready(): bool {
	global $config;

	// Every holder must decide alike, and a web request may not have the registry functions loaded yet.
	function_exists('unregister_process') || include_once($config['base_path'] . '/lib/poller.php');

	$core = mactrack_task_registry_core();

	if (function_exists($core)) {
		return (bool) $core();
	}

	// Cacti 1.3.0 once its upgrade, and 1.2.29 to 1.2.31 once an administrator, converted the table.
	return mactrack_task_registry_converted();
}

/**
 * Whether Cacti's register_process() reports its own INSERT IGNORE: Cacti
 * 1.2.32 and later 1.2.x (with cacti_process_registry_ensure_table()) and
 * 1.3.0 (whose host-aware registry records the host with each row).
 *
 * @return bool
 */
function mactrack_task_core_registers(): bool {
	$host = $GLOBALS['mactrack_task_registry_hostname'] ?? 'cacti_process_registry_hostname';

	return function_exists(mactrack_task_registry_core()) || function_exists($host);
}

/**
 * Whether the `processes` table is InnoDB with the unique `task` key, the
 * check the README gives. Read once per process.
 *
 * @return bool
 */
function mactrack_task_registry_converted(): bool {
	if (!isset($GLOBALS['mactrack_task_registry_converted'])) {
		$table = db_fetch_row_prepared("SELECT t.ENGINE AS engine,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = 'task'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = 'processes'");

		$engine = is_array($table) ? (string) ($table['engine'] ?? '') : '';
		$key    = is_array($table) ? (int) ($table['task_key'] ?? 0) : 0;

		$GLOBALS['mactrack_task_registry_converted'] = strcasecmp($engine, 'InnoDB') === 0 && $key === 3;
	}

	return $GLOBALS['mactrack_task_registry_converted'];
}

/**
 * Registers a MacTrack task for this process.
 *
 * @param string $task    Task name.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool True only when this insert won.
 */
function mactrack_task_register(string $task, int $taskid, int $timeout): bool {
	if (mactrack_task_core_registers()) {
		return (bool) register_process('mactrack', $task, $taskid, (int) getmypid(), $timeout);
	}

	// On 1.2.29 to 1.2.31 register_process() neither ignores a duplicate nor reports the outcome.
	db_execute_prepared('INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
		VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
		['mactrack', $task, $taskid, (int) getmypid(), $timeout]);

	return db_affected_rows() > 0;
}

/**
 * Holds a MacTrack task in Cacti's process registry instead of a named lock.
 *
 * A holder is never signalled. An entry older than $timeout seconds is
 * retired, so $timeout must exceed the longest legitimate run, except that
 * with $pid_is_local an expired entry is kept while its process still runs.
 * $pid_is_local is only for command line tasks whose $taskid is this host's
 * poller id; a task a web request can take expires on age alone, because a
 * PHP-FPM worker's pid outlives the request.
 *
 * A task that is taken is released when this process ends, if the caller has
 * not released it, the way the server frees a named lock with its connection.
 *
 * @param string $task         Task name, at most 40 characters.
 * @param int    $taskid       Task id.
 * @param int    $wait         Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout      Seconds after which the entry counts as abandoned.
 * @param bool   $pid_is_local Retire an expired entry only once its process has exited.
 *
 * @return bool|null Whether the task was taken, or null when the caller must
 *                   use its named lock.
 */
function mactrack_task_lock(string $task, int $taskid, int $wait, int $timeout, bool $pid_is_local = false): ?bool {
	if (!mactrack_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['mactrack_task_lock_clock'] ?? 'mactrack_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (mactrack_task_register($task, $taskid, $timeout)) {
			return mactrack_task_held_add($task, $taskid);
		}

		if ($pid_is_local) {
			$holder = db_fetch_row_prepared('SELECT id, pid
				FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['mactrack', $task, $taskid]);

			$swept = is_numeric($holder['id'] ?? null) && is_numeric($holder['pid'] ?? null)
				&& !mactrack_task_pid_running((int) $holder['pid'])
				&& db_execute_prepared('DELETE FROM processes
					WHERE id = ?
					AND tasktype = ?
					AND taskname = ?
					AND taskid = ?
					AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
					[(int) $holder['id'], 'mactrack', $task, $taskid]);
		} else {
			$swept = db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['mactrack', $task, $taskid]);
		}

		if ($swept && db_affected_rows() > 0 && mactrack_task_register($task, $taskid, $timeout)) {
			return mactrack_task_held_add($task, $taskid);
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Whether a process on this host still runs: a signal-0 probe, where EPERM
 * also means running. Without posix_kill() nothing can be shown to have
 * exited, so the process counts as running.
 *
 * @param int $pid Process id.
 *
 * @return bool
 */
function mactrack_task_pid_running(int $pid): bool {
	return !function_exists('posix_kill') || posix_kill($pid, 0) || posix_get_last_error() === 1;
}

/**
 * Pauses, then reads the time, for mactrack_task_lock().
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function mactrack_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Records the registry row of a task this process just registered, and
 * releases it at exit. The row's id is the insert id of the winning insert on
 * this connection, so release, renewal and any later check go by it, and a
 * successor on another host with the same pid is never touched.
 *
 * Call it straight after a registration that won, before anything else is
 * inserted on this connection.
 *
 * @param string $task   Task name.
 * @param int    $taskid Task id.
 *
 * @return bool False when no row id is known; the row is then left to expire.
 */
function mactrack_task_held_add(string $task, int $taskid): bool {
	// The id of this connection's own insert: a read back could see a successor's row.
	$id = db_fetch_insert_id();

	if (!is_numeric($id) || (int) $id < 1) {
		cacti_log("WARNING: MacTrack task $task:$taskid was registered, but its process registry row id is unavailable; it is left to expire", false, 'MACTRACK');

		return false;
	}

	if (!isset($GLOBALS['mactrack_task_held'])) {
		$GLOBALS['mactrack_task_held'] = [];

		register_shutdown_function('mactrack_task_release_all');
	}

	$GLOBALS['mactrack_task_held']["$task:$taskid"] = [$task, $taskid, (int) $id];

	return true;
}

/**
 * Whether this process holds a task through the registry.
 *
 * @param string $task   Task name.
 * @param int    $taskid Task id.
 *
 * @return bool
 */
function mactrack_task_held(string $task, int $taskid): bool {
	return isset($GLOBALS['mactrack_task_held']["$task:$taskid"]);
}

/**
 * Releases a task taken by mactrack_task_lock(). Only the row this process
 * registered is removed, by its id, so a holder whose entry was retired
 * cannot release its successor, even one with the same pid on another host.
 *
 * @param string $task   Task name passed to mactrack_task_lock().
 * @param int    $taskid Task id passed to mactrack_task_lock().
 *
 * @return void
 */
function mactrack_task_unlock(string $task, int $taskid): void {
	$held = $GLOBALS['mactrack_task_held']["$task:$taskid"] ?? null;

	unset($GLOBALS['mactrack_task_held']["$task:$taskid"]);

	if ($held !== null) {
		db_execute_prepared('DELETE FROM processes
			WHERE id = ?
			AND tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			[$held[2], 'mactrack', $task, $taskid]);
	}
}

/**
 * Renews every task this process holds, by row id, so a long run keeps its
 * entries from expiring. A task whose row is gone was retired as expired and
 * may have a new holder: it is no longer held, and the caller must stop.
 *
 * @return bool False when any task was lost.
 */
function mactrack_task_renew_all(): bool {
	$kept = true;

	foreach ($GLOBALS['mactrack_task_held'] ?? [] as $key => [$task, $taskid, $id]) {
		$renewed = db_execute_prepared('UPDATE processes
			SET started = NOW(), last_update = NOW()
			WHERE id = ?
			AND tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			[$id, 'mactrack', $task, $taskid]);

		// Cacti's connection reports matched rows, so a renewal within the same second still counts one.
		if (!$renewed || db_affected_rows() < 1) {
			unset($GLOBALS['mactrack_task_held'][$key]);

			cacti_log("MACTRACK: The $task task expired and was retired while this process held it", false, 'MACTRACK');

			$kept = false;
		}
	}

	return $kept;
}

/**
 * Releases every task this process still holds. Runs at shutdown.
 *
 * @return void
 */
function mactrack_task_release_all(): void {
	foreach ($GLOBALS['mactrack_task_held'] ?? [] as [$task, $taskid]) {
		mactrack_task_unlock($task, $taskid);
	}
}
