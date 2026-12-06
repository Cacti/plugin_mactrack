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
 * Database-facing partition steps for mac_track_ports: the named lock,
 * DDL with a short metadata-lock wait, the status record, creating each
 * scan's partition and exchanging the stage table into it. The SQL comes
 * from lib/mactrack_partitions.php, which validates every name.
 */

include_once(__DIR__ . '/mactrack_task_lock.php');

/**
 * Names a MacTrack advisory lock for this database. GET_LOCK names are
 * shared by every database on the server, so two Cacti installs on one
 * server would otherwise block each other.
 *
 * @param string $purpose scan or partitions.
 *
 * @return string At most 52 characters, under the 64-character limit.
 */
function mactrack_lock_name(string $purpose): string {
	global $database_default;

	return 'mactrack.' . $purpose . '.' . substr(hash('sha256', (string) $database_default), 0, 32);
}

/**
 * Takes the lock that serializes partition DDL between the poller,
 * maintenance and Utilities: the `partitions` task in Cacti's process
 * registry when it is cluster-safe, else a named lock.
 *
 * @param int $wait Seconds to wait for the lock.
 *
 * @return bool True when the lock was taken within $wait seconds.
 */
function mactrack_partition_lock(int $wait = 10): bool {
	// A conversion holds it for its whole run, which can take hours.
	$registered = mactrack_task_lock('partitions', 0, max(0, $wait), 86400);

	return $registered ?? (string) db_fetch_cell_prepared('SELECT GET_LOCK(?, ' . max(0, $wait) . ')', [mactrack_lock_name('partitions')]) === '1';
}

/**
 * Releases the partition lock.
 *
 * @return void
 */
function mactrack_partition_unlock(): void {
	if (mactrack_task_held('partitions', 0)) {
		mactrack_task_unlock('partitions', 0);
	} else {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [mactrack_lock_name('partitions')]);
	}
}

/**
 * Reclaims space only in the partition containing the latest observation.
 * Call while holding the scan lock, so the selected partition stays hot.
 *
 * @return array Database result rows for the Utilities action.
 */
function mactrack_partition_optimize(): array {
	if (!mactrack_partition_lock()) {
		return [['Msg_type' => 'error', 'Msg_text' => 'Partition maintenance is running. Try again later.']];
	}

	try {
		$layout = mactrack_partition_state()['layout'];

		if ($layout['state'] === 'none') {
			return (array) db_fetch_assoc_prepared('OPTIMIZE TABLE mac_track_ports');
		}

		if ($layout['state'] !== 'range' && $layout['state'] !== 'legacy') {
			return [['Msg_type' => 'error', 'Msg_text' => 'Convert the port table to timestamp partitions before optimizing a partition.']];
		}

		// MAX(scan_date) can use the date index. Partition ordinals alone are
		// insufficient: maintenance creates empty future partitions ahead.
		// The legacy daily layout is bounded by TO_DAYS(scan_date) instead.
		$latest = db_fetch_cell_prepared($layout['state'] === 'legacy'
			? 'SELECT TO_DAYS(MAX(scan_date)) FROM mac_track_ports'
			: 'SELECT UNIX_TIMESTAMP(MAX(scan_date)) FROM mac_track_ports');

		if ($latest === null || $latest === '') {
			return [['Msg_type' => 'status', 'Msg_text' => 'The port table is empty; no partition needs rebuilding.']];
		}

		if (!is_numeric($latest)) {
			return [['Msg_type' => 'error', 'Msg_text' => 'Could not read the latest port observation.']];
		}

		$name = 'dMaxValue';

		foreach ($layout['partitions'] as $partition) {
			if ($partition['bound'] !== null && (int) $latest >= $partition['bound']) {
				continue;
			}

			$name = $partition['name'];

			break;
		}

		// The range layout checked every name; the legacy one did not.
		if (!mactrack_partition_name_valid($name)) {
			return [['Msg_type' => 'error', 'Msg_text' => 'The port table has a partition name MacTrack does not build.']];
		}

		// OPTIMIZE PARTITION rebuilds the entire InnoDB table on both
		// MySQL and MariaDB. REBUILD and ANALYZE target only this partition.
		if (!mactrack_partition_ddl("ALTER TABLE `mac_track_ports` REBUILD PARTITION `$name`", 1, 0)) {
			return [['Msg_type' => 'error', 'Msg_text' => "Could not rebuild partition $name."]];
		}

		return (array) db_fetch_assoc_prepared("ALTER TABLE `mac_track_ports` ANALYZE PARTITION `$name`");
	} finally {
		mactrack_partition_unlock();
	}
}

/**
 * Takes the scan lock: the `scan` task in Cacti's process registry when it
 * is cluster-safe, else a named lock. A registry entry is released when
 * this process ends, as the server frees a named lock with its connection.
 * cli/upgrade_database.php takes it here too, so the upgrade, a scan and a
 * conversion exclude each other.
 *
 * @return bool False when another process holds the lock.
 */
function mactrack_partition_scan_lock(): bool {
	// A conversion or a database upgrade holds it for its whole run, up to a day.
	$registered = mactrack_task_lock('scan', 0, 0, 86400);

	return $registered ?? (string) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [mactrack_lock_name('scan')]) === '1';
}

/**
 * Takes the scan lock that keeps a scan and a table conversion apart.
 *
 * The poller calls this before any scan or maintenance and keeps the lock
 * until it exits; cli/upgrade_partitioning.php holds it for its whole run.
 * The lock is released when its process ends, so when the lock is free
 * while mt_partition_converting is still set, the conversion died, and the
 * flag is cleared.
 *
 * @return bool False when another process holds the lock.
 */
function mactrack_partition_scan_begin(): bool {
	if (!mactrack_partition_scan_lock()) {
		return false;
	}

	if ((string) read_config_option('mt_partition_converting', true) !== '') {
		cacti_log('MACTRACK: A partitioning rebuild stopped without finishing; run cli/upgrade_partitioning.php again to resume it.', false, 'MACTRACK');
		set_config_option('mt_partition_converting', '');
	}

	return true;
}

/**
 * Releases the scan lock taken by mactrack_partition_scan_begin(). The
 * poller never calls it: its lock ends with its process. A web request
 * that took the lock for one action releases it at once, because Cacti
 * may keep the connection open.
 *
 * @return void
 */
function mactrack_partition_scan_end(): void {
	if (mactrack_task_held('scan', 0)) {
		mactrack_task_unlock('scan', 0);
	} else {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [mactrack_lock_name('scan')]);
	}
}

/**
 * Runs one statement on Cacti's own connection without Cacti's retries.
 *
 * Cacti's database layer retries lock-wait timeouts (error 1205) up to 30
 * times, which would turn a 2 second metadata-lock wait into a minute of
 * stalled readers. Partition DDL therefore goes to the PDO connection
 * directly, and mactrack_partition_ddl() decides how often to retry.
 * Without a Cacti connection (the profiling harness), the Cacti API is used.
 *
 * @param string $sql Statement to run.
 *
 * @return string Empty on success, otherwise "<error code> <message>".
 */
function mactrack_partition_exec(string $sql): string {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$conn = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	if (!is_object($conn)) {
		return db_execute_prepared($sql, [], false) !== false ? '' : 'error';
	}

	try {
		if ($conn->exec($sql) !== false) {
			return '';
		}

		$info = $conn->errorInfo();

		return trim(($info[1] ?? '') . ' ' . ($info[2] ?? ''));
	} catch (PDOException $e) {
		return $e->getCode() . ' ' . $e->getMessage();
	}
}

/**
 * Runs one partition DDL statement with a 2 second metadata-lock wait.
 *
 * While a DDL statement waits for the metadata lock, every new reader of
 * mac_track_ports queues behind it, so the wait is kept short and the
 * statement is retried instead. The session's previous lock_wait_timeout
 * is restored whatever happens.
 *
 * @param string $sql      Statement from a mactrack_partition_*_sql() builder.
 * @param int    $attempts Tries before giving up.
 * @param int    $pause    Seconds between tries.
 *
 * @return bool True when the statement succeeded.
 */
function mactrack_partition_ddl(string $sql, int $attempts = 3, int $pause = 1): bool {
	$old   = (string) db_fetch_cell_prepared('SELECT @@SESSION.lock_wait_timeout');
	$error = 'not run';

	db_execute_prepared('SET SESSION lock_wait_timeout = 2');

	for ($i = 1; $i <= $attempts && $error !== ''; $i++) {
		if ($i > 1 && $pause > 0) {
			sleep($pause);
		}

		$error = mactrack_partition_exec($sql);
	}

	// A system variable cannot take a bound string, so the checked integer
	// is written into the statement.
	if (ctype_digit($old)) {
		db_execute_prepared('SET SESSION lock_wait_timeout = ' . (int) $old);
	} else {
		db_execute_prepared('SET SESSION lock_wait_timeout = DEFAULT');
	}

	$ok = $error === '';

	if (!$ok) {
		cacti_log("MACTRACK: Partition DDL failed after $attempts attempts ($error): $sql", false, 'MACTRACK');
	}

	return $ok;
}

/**
 * Merges fields into the partition status record (config option
 * mt_partition_status, JSON) and stamps the time.
 *
 * @param array<string, mixed> $fields Fields to set.
 *
 * @return void
 */
function mactrack_partition_status(array $fields): void {
	$status = json_decode((string) read_config_option('mt_partition_status', true), true);

	if (!is_array($status)) {
		$status = [];
	}

	set_config_option('mt_partition_status', json_encode(array_merge($status, $fields, ['time' => time()])));
}

/**
 * Reads the partition layout of a scan-date table and the server version.
 *
 * @param string $table mac_track_ports or mac_track_ips.
 *
 * @return array{layout: array, server: array{mariadb: bool, version: string}}
 */
function mactrack_partition_state(string $table = 'mac_track_ports'): array {
	global $database_default;

	mactrack_partition_assert_table($table);

	$rows = db_fetch_assoc_prepared('SELECT PARTITION_NAME, PARTITION_ORDINAL_POSITION, PARTITION_METHOD,
		PARTITION_EXPRESSION, PARTITION_DESCRIPTION, TABLE_ROWS
		FROM information_schema.PARTITIONS
		WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
		[$database_default, $table]);

	$layout = mactrack_partition_layout(is_array($rows) ? $rows : []);

	try {
		$server = mactrack_partition_server((string) db_fetch_cell_prepared('SELECT VERSION()'));
	} catch (InvalidArgumentException $e) {
		// Without the version there is no safe cap or exchange syntax, so no DDL.
		$server = ['mariadb' => false, 'version' => '0.0.0'];

		if ($layout['state'] === 'range') {
			$layout = ['state' => 'invalid', 'reason' => $e->getMessage(), 'partitions' => $layout['partitions']];
		}
	}

	return ['layout' => $layout, 'server' => $server];
}

/**
 * Chooses the effective granularity from the settings: the wanted size,
 * or a coarser one when the wanted size would pass the server's cap.
 *
 * @param array{mariadb: bool, version: string} $server From mactrack_partition_server().
 *
 * @return array{granularity: string, projected: int, fell_back: bool}
 */
function mactrack_partition_granularity(array $server): array {
	$wanted   = (string) read_config_option('mt_partition_granularity');
	$wanted   = in_array($wanted, ['scan', 'hour', 'day', 'week'], true) ? $wanted : 'week';
	$interval = (int) read_config_option('mt_collection_timing') * 60;
	$days     = (int) read_config_option('mt_data_retention');

	return mactrack_partition_choose($wanted, $interval >= 60 ? $interval : 900, $days >= 1 ? $days : 14, mactrack_partition_cap($server));
}

/**
 * Creates the partition for a scan before any of its rows are written.
 *
 * Runs only on the range layout. Rows that an earlier failure left in
 * dMaxValue are first moved into a recovery partition (named r<newest scan
 * date>), the only split allowed to move rows. Then the scan's period is
 * split off the now empty dMaxValue, or, for a per-scan partition, carved
 * off the front of the empty daily slot created ahead that covers the
 * scan, so no row moves. Per-scan partitions are filled by
 * exchanging the stage table; hourly and daily ones hold several scans, so
 * their rows are loaded straight into mac_track_ports. Any failure also
 * sends the scan straight into mac_track_ports, where its rows land in the
 * partition that covers them or in dMaxValue, and the reason is recorded.
 * The plan's mode is exchange (load the stage table and exchange it into
 * partition) or direct (load into mac_track_ports).
 *
 * @param string $scan_date The scan's scan_date, as the poller stores it.
 *
 * @return array{mode: string, partition: string|null, reason: string, granularity: string|null, scan_date: string}
 */
function mactrack_partition_prepare_scan(string $scan_date): array {
	$direct = function (string $reason, ?string $granularity = null, ?string $partition = null) use ($scan_date): array {
		if ($reason !== '') {
			mactrack_partition_status(['reason' => $reason]);
		}

		return ['mode' => 'direct', 'partition' => $partition, 'reason' => $reason, 'granularity' => $granularity, 'scan_date' => $scan_date];
	};

	$state  = mactrack_partition_state();
	$layout = $state['layout'];

	if ($layout['state'] !== 'range') {
		return $direct(trim("layout {$layout['state']} {$layout['reason']}"));
	}

	// The server's own reading of the stored value, so the bound matches it.
	$epoch = (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(?)', [$scan_date]);

	if ($epoch < 1) {
		return $direct("scan date $scan_date has no epoch");
	}

	$cap    = mactrack_partition_cap($state['server']);
	$choice = mactrack_partition_granularity($state['server']);
	$size   = $choice['granularity'];

	mactrack_partition_status([
		'layout'      => 'range',
		'granularity' => $size,
		'fell_back'   => $choice['fell_back'],
		'projected'   => $choice['projected'],
		'reason'      => '',
	]);

	$count = count($layout['partitions']);

	if ($count >= $cap) {
		return $direct("partition cap $cap reached", $size);
	}

	if (!mactrack_partition_lock()) {
		return $direct('partition lock busy', $size);
	}

	try {
		$bounded  = array_values(array_filter($layout['partitions'], fn ($p) => $p['bound'] !== null));
		$last     = $bounded === [] ? 0 : end($bounded)['bound'];
		$covering = null;

		foreach ($bounded as $p) {
			if ($p['bound'] > $epoch) {
				$covering = $p['name'];

				break;
			}
		}
		$stranded = db_fetch_cell_prepared('SELECT MAX(UNIX_TIMESTAMP(scan_date)) FROM `mac_track_ports` PARTITION (`dMaxValue`)');

		if (is_numeric($stranded) && (int) $stranded > 0) {
			$name = 'r' . gmdate('YmdHis', (int) $stranded);

			cacti_log("MACTRACK: Recovering rows in dMaxValue into partition '$name'", false, 'SYSTEM');

			if (!mactrack_partition_ddl(mactrack_partition_split_sql($name, (int) $stranded + 1))) {
				return $direct('recovery split failed', $size);
			}

			$count++;

			$last     = (int) $stranded + 1;
			$covering = $covering ?? ($last > $epoch ? $name : null);
		}

		$from = null;

		if ($last > $epoch) {
			foreach ($bounded as $p) {
				if ($size === 'scan' && $p['name'] === $covering && $p['name'][0] === 'a') {
					$from = $p;

					break;
				}
			}

			// A per-scan partition is carved only from an empty slot created
			// ahead, so no row moves and the new partition is empty for the
			// exchange. Otherwise the covering partition may hold other rows.
			if ($from === null || (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM (SELECT 1 FROM `mac_track_ports` PARTITION (`{$from['name']}`) LIMIT 1) AS used") > 0) {
				return $direct('', $size, $covering);
			}
		}

		// Each split adds a partition, so the cap is checked before each one.
		if ($count >= $cap) {
			return $direct("partition cap $cap reached", $size);
		}

		$name   = mactrack_partition_name($size, $epoch);
		$period = mactrack_partition_period($size, $epoch);
		$sql    = $from === null
			? mactrack_partition_split_sql($name, $period['bound'])
			: mactrack_partition_carve_sql($from['name'], $from['bound'], $name, $period['bound']);

		if (!mactrack_partition_ddl($sql)) {
			return $direct('split failed', $size);
		}

		if ($size !== 'scan') {
			return $direct('', $size, $name);
		}

		return ['mode' => 'exchange', 'partition' => $name, 'reason' => '', 'granularity' => $size, 'scan_date' => $scan_date];
	} finally {
		mactrack_partition_unlock();
	}
}

/**
 * Makes sure mac_track_ports_stage can be exchanged with a partition of
 * mac_track_ports.
 *
 * An exchange needs both tables to have the same columns and indexes, and
 * the stage table must not be partitioned. The stage table is recreated
 * when it is missing or differs, for example after an upgrade changed
 * mac_track_ports. It only ever holds one scan, so nothing is lost.
 *
 * @return bool True when the stage table matches mac_track_ports.
 */
function mactrack_partition_stage_ensure(): bool {
	global $database_default;

	$shape = function (string $table) use ($database_default): array {
		// EXCHANGE needs identical definitions, collations included.
		$columns = db_fetch_assoc_prepared('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
			CHARACTER_SET_NAME, COLLATION_NAME
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
			ORDER BY ORDINAL_POSITION',
			[$database_default, $table]);

		$indexes = db_fetch_assoc_prepared('SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
			FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
			ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			[$database_default, $table]);

		$table = db_fetch_assoc_prepared('SELECT ENGINE, TABLE_COLLATION
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
			[$database_default, $table]);

		return [is_array($columns) ? $columns : [], is_array($indexes) ? $indexes : [], is_array($table) ? $table : []];
	};

	$want = $shape('mac_track_ports');
	$have = $shape('mac_track_ports_stage');

	if ($have[0] !== [] && $have == $want) {
		return true;
	}

	return db_execute_prepared('DROP TABLE IF EXISTS `mac_track_ports_stage`') !== false
		&& db_execute_prepared('CREATE TABLE `mac_track_ports_stage` LIKE `mac_track_ports`') !== false
		&& db_execute_prepared('ALTER TABLE `mac_track_ports_stage` REMOVE PARTITIONING') !== false;
}

/**
 * Exchanges the stage table into an empty partition of mac_track_ports,
 * under the partition lock.
 *
 * @param string                                $partition Partition to fill.
 * @param array{mariadb: bool, version: string} $server    From mactrack_partition_server().
 *
 * @return bool True when the exchange succeeded.
 */
function mactrack_partition_exchange(string $partition, array $server): bool {
	$sql = mactrack_partition_exchange_sql($partition, mactrack_partition_without_validation($server));

	if (!mactrack_partition_lock()) {
		return false;
	}

	try {
		// EXCHANGE swaps both ways. A populated destination may be a completed
		// exchange whose pending flag survived a crash; use the copy fallback.
		$occupied = db_fetch_cell_prepared("SELECT EXISTS(SELECT 1 FROM `mac_track_ports` PARTITION (`$partition`) LIMIT 1)");

		if (!in_array($occupied, [0, '0'], true)) {
			return false;
		}

		return mactrack_partition_ddl($sql);
	} finally {
		mactrack_partition_unlock();
	}
}

/**
 * Loads the scan's rows from mac_track_temp_ports as the plan from
 * mactrack_partition_prepare_scan() says.
 *
 * An exchange left pending by an earlier scan is retried first, because its
 * rows are still in the stage table and are not visible until it succeeds.
 * While it keeps failing, scans load straight into mac_track_ports and the
 * stage rows are kept for the next try.
 *
 * @param array{mode?: string, partition: string|null, scan_date: string} $plan From mactrack_partition_prepare_scan().
 *
 * @return int|false Rows read, or false when a load failed.
 */
function mactrack_partition_load_scan(array $plan): int|false {
	$mode    = $plan['mode'] ?? 'direct';
	$pending = (string) read_config_option('mt_partition_pending', true);
	$server  = null;

	if ($pending !== '' && !mactrack_partition_name_valid($pending)) {
		cacti_log('MACTRACK: Ignoring an invalid pending partition exchange', false, 'MACTRACK');
		set_config_option('mt_partition_pending', '');
		$pending = '';
	}

	if ($pending !== '' || $mode === 'exchange') {
		$server = mactrack_partition_server((string) db_fetch_cell_prepared('SELECT VERSION()'));
	}

	if ($pending !== '') {
		if (mactrack_partition_exchange($pending, $server)) {
			set_config_option('mt_partition_pending', '');
			mactrack_partition_status(['pending' => '']);
		} else {
			// The retry failed too, so the exchange is not going to work: the
			// table changed, or retention dropped the partition. The rows go
			// in directly; they leave the stage table only once all are in.
			$failed = 0;

			mactrack_ports_load('mac_track_ports', 1000, null, true, 'mac_track_ports_stage', $failed);

			if ($failed === 0 && db_execute_prepared('TRUNCATE TABLE `mac_track_ports_stage`') !== false) {
				set_config_option('mt_partition_pending', '');
				mactrack_partition_status(['pending' => '', 'reason' => "pending exchange $pending failed; its rows were inserted directly"]);
			} else {
				mactrack_partition_status(['pending' => $pending, 'reason' => "pending exchange $pending failed; its rows are still in the stage table"]);
			}

			$mode = 'direct';
		}
	}

	if ($mode === 'exchange' && !mactrack_partition_stage_ensure()) {
		mactrack_partition_status(['reason' => 'stage table unavailable']);
		$mode = 'direct';
	}

	$failed = 0;

	if ($mode !== 'exchange') {
		$rows = mactrack_ports_load('mac_track_ports', 1000, null, true, 'mac_track_temp_ports', $failed);

		return $failed === 0 ? $rows : false;
	}

	if (db_execute_prepared('TRUNCATE TABLE `mac_track_ports_stage`') === false) {
		return false;
	}

	// Only this scan's rows go into its partition. Rows left in the temp
	// table with an earlier date (a device rescan, or a run that stopped
	// before the temp table was cleared) go straight into the partitions
	// that cover their dates, as they do without an exchange.
	$rows = mactrack_ports_load('mac_track_ports_stage', 1000, $plan['scan_date'], true, 'mac_track_temp_ports', $failed);

	// Keep the complete source in temp until every batch has been copied.
	// An incomplete stage must never be exchanged or marked pending.
	if ($failed !== 0) {
		return false;
	}

	if (!mactrack_partition_exchange($plan['partition'], $server)) {
		set_config_option('mt_partition_pending', $plan['partition']);
		mactrack_partition_status(['pending' => $plan['partition'], 'reason' => 'exchange failed']);
	}

	$rows += mactrack_ports_load('mac_track_ports', 1000, $plan['scan_date'], false, 'mac_track_temp_ports', $failed);

	return $failed === 0 ? $rows : false;
}

/**
 * Retention and ahead creation for the scan-date layout.
 *
 * Drops every partition whose upper bound is at or before the retention
 * cutoff, except dMaxValue and the newest bounded partition, then prunes
 * the scan dates below the highest dropped bound. Then creates partitions
 * through MACTRACK_PARTITION_AHEAD past now, so a full day stays created
 * ahead until the next run and the poller never moves rows: hourly or
 * daily partitions, or, for per-scan partitions, daily slots named
 * aYYYYMMDD that each scan carves its partition from. Nothing is created
 * while dMaxValue holds rows: the next scan's recovery split moves those
 * first. The IP and 802.1x tables have no scan exchange to move them, so
 * maintenance splits them into a recovery partition itself. Other layouts are left to their own
 * maintenance.
 *
 * @param int      $days  Retention in days; below 1 drops nothing.
 * @param int|null $now   Current time, for tests.
 * @param string   $table History table.
 *
 * @return array{dropped: string[], created: string[], reason: string}
 */
function mactrack_partition_maintain(int $days, ?int $now = null, string $table = 'mac_track_ports'): array {
	$now    = $now ?? time();
	$result = ['dropped' => [], 'created' => [], 'reason' => ''];
	$state  = mactrack_partition_state($table);
	$layout = $state['layout'];

	if ($layout['state'] !== 'range') {
		$result['reason'] = trim("layout {$layout['state']} {$layout['reason']}");
	} elseif (!mactrack_partition_lock()) {
		$result['reason'] = 'partition lock busy';
	} else {
		try {
			$result = mactrack_partition_maintain_locked($layout['partitions'], $state['server'], $days, $now, $table);
		} finally {
			mactrack_partition_unlock();
		}
	}

	$status_key = ['mac_track_ports' => 'maintenance', 'mac_track_ips' => 'maintenance_ips', 'mac_track_dot1x' => 'maintenance_dot1x'][$table];
	mactrack_partition_status([$status_key => $result + ['time' => time()]]);

	return $result;
}

/**
 * The part of mactrack_partition_maintain() that runs under the lock.
 *
 * @param array<int, array{name: string, bound: int|null, rows: int}> $partitions From mactrack_partition_layout().
 * @param array{mariadb: bool, version: string}                       $server     From mactrack_partition_server().
 * @param int                                                         $days       Retention in days.
 * @param int                                                         $now        Current time.
 * @param string                                                      $table      History table.
 *
 * @return array{dropped: string[], created: string[], reason: string}
 */
function mactrack_partition_maintain_locked(array $partitions, array $server, int $days, int $now, string $table = 'mac_track_ports'): array {
	mactrack_partition_assert_table($table);

	$ports   = $table === 'mac_track_ports';
	$result  = ['dropped' => [], 'created' => [], 'reason' => ''];
	$bounded = array_values(array_filter($partitions, fn ($p) => $p['bound'] !== null));
	$count   = count($partitions);

	if ($days > 0 && count($bounded) > 1) {
		$cutoff  = $now - $days * 86400;
		$expired = array_values(array_filter(array_slice($bounded, 0, -1), fn ($p) => $p['bound'] <= $cutoff));

		if ($expired !== []) {
			$names = array_column($expired, 'name');

			if (!mactrack_partition_ddl(mactrack_partition_drop_sql($names, $table))) {
				return ['reason' => 'drop failed'] + $result;
			}

			cacti_log("MACTRACK: Dropped expired $table partitions " . implode(', ', $names), false, 'SYSTEM');

			$result['dropped'] = $names;
			$count -= count($names);

			if ($ports) {
				// The server's own reading of the bound, as scan_date was stored.
				mactrack_scan_dates_prune((string) db_fetch_cell_prepared('SELECT FROM_UNIXTIME(?)', [max(array_column($expired, 'bound'))]));
			}
		}
	}

	$size = mactrack_partition_granularity($server)['granularity'];

	// Per-scan partitions cannot be created before their scan_date is
	// known, so daily slots are created ahead and each scan carves its
	// partition off the front of the empty slot that covers it. The IP
	// and 802.1x tables only have daily and weekly partitions.
	$ahead = $size === 'scan' || ($size === 'hour' && !$ports) ? 'day' : $size;

	if (!$ports) {
		$size = $ahead;
	}

	$stranded = db_fetch_cell_prepared('SELECT MAX(UNIX_TIMESTAMP(scan_date)) FROM `' . $table . '` PARTITION (`dMaxValue`)');
	$cap      = mactrack_partition_cap($server);
	$last     = $bounded === [] ? 0 : end($bounded)['bound'];

	if (is_numeric($stranded) && (int) $stranded > 0) {
		if ($ports) {
			return ['reason' => 'dMaxValue holds rows'] + $result;
		}

		$name = 'r' . gmdate('YmdHis', (int) $stranded);

		if ($count >= $cap || !mactrack_partition_ddl(mactrack_partition_split_sql($name, (int) $stranded + 1, $table))) {
			return ['reason' => 'recovery split failed'] + $result;
		}

		cacti_log("MACTRACK: Recovered $table rows in dMaxValue into partition '$name'", false, 'SYSTEM');

		$result['created'][] = $name;
		$last                = (int) $stranded + 1;
		$count++;
	}

	for ($i = 0, $ts = $now; $i < 2 || $ts <= $now + MACTRACK_PARTITION_AHEAD; $i++) {
		$period = mactrack_partition_period($ahead, $ts);
		$ts     = $period['bound'];

		if ($period['bound'] <= $last) {
			continue;
		}

		if ($count >= $cap) {
			return ['reason' => "partition cap $cap reached"] + $result;
		}

		$name = $size === 'scan' ? 'a' . gmdate('Ymd', $period['start']) : mactrack_partition_name($ahead, $period['start']);

		if (!mactrack_partition_ddl(mactrack_partition_split_sql($name, $period['bound'], $table))) {
			return ['reason' => 'split failed'] + $result;
		}

		$result['created'][] = $name;
		$last                = $period['bound'];
		$count++;
	}

	return $result;
}

/**
 * Gathers what the Utilities partition status page shows.
 *
 * @return array{layout: string, reason: string, partitions: int, cap: int,
 *               oldest: string|null, newest: string|null, covered_until: int|null,
 *               granularity: string, fell_back: bool, projected: int, pending: string,
 *               load_path: string, last_scan_reason: string, maintenance: array|null,
 *               conversion_needed: bool, converting: int|null, conversion: array|null}
 */
function mactrack_partition_report(): array {
	$state   = mactrack_partition_state();
	$layout  = $state['layout'];
	$bounded = array_values(array_filter($layout['partitions'], fn ($p) => $p['bound'] !== null));
	$choice  = mactrack_partition_granularity($state['server']);
	$status  = json_decode((string) read_config_option('mt_partition_status', true), true);
	$status  = is_array($status) ? $status : [];
	// Set to the start time while cli/upgrade_partitioning.php runs.
	$converting = (string) read_config_option('mt_partition_converting', true);

	return [
		'layout'            => $layout['state'],
		'reason'            => $layout['reason'],
		'partitions'        => count($layout['partitions']),
		'cap'               => mactrack_partition_cap($state['server']),
		'oldest'            => $bounded === [] ? null : $bounded[0]['name'],
		'newest'            => $bounded === [] ? null : end($bounded)['name'],
		// TO_DAYS bounds of the legacy layout are not epoch seconds.
		'covered_until'     => $bounded === [] || $layout['state'] !== 'range' ? null : end($bounded)['bound'],
		'granularity'       => $choice['granularity'],
		'fell_back'         => $choice['fell_back'],
		'projected'         => $choice['projected'],
		'pending'           => (string) read_config_option('mt_partition_pending', true),
		'load_path'         => 'php',
		'last_scan_reason'  => (string) ($status['reason'] ?? ''),
		'maintenance'       => is_array($status['maintenance'] ?? null) ? $status['maintenance'] : null,
		'conversion_needed' => $layout['state'] === 'legacy',
		'converting'        => ctype_digit($converting) ? (int) $converting : null,
		'conversion'        => is_array($status['conversion'] ?? null) ? $status['conversion'] : null,
	];
}

/**
 * Names the partition of mac_track_ports that holds one scan date.
 *
 * Reads of one known scan name this partition as well as filtering on
 * scan_date, so they read a single partition even where the server's
 * pruning would not apply.
 *
 * @param string $scan_date A scan_date value.
 *
 * @return string|null The partition, or null when the table does not use
 *                     the scan-date layout or the server cannot read the date.
 */
function mactrack_partition_for_scan(string $scan_date): ?string {
	$layout = mactrack_partition_state()['layout'];

	if ($layout['state'] !== 'range') {
		return null;
	}

	$epoch = (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(?)', [$scan_date]);

	if ($epoch < 1) {
		return null;
	}

	$name = null;

	// The range layout ends with dMaxValue, whose bound is null, so a
	// partition is always found.
	foreach ($layout['partitions'] as $p) {
		if ($p['bound'] === null || $p['bound'] > $epoch) {
			$name = $p['name'];

			break;
		}
	}

	return $name;
}
