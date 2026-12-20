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
 * Issue #276 left installs with MAC authorization rows that share a mac_id.
 * The upgrade gives each its own id and then makes the key unique.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = array();
	$GLOBALS['__test_cacti_log']       = array();
	$GLOBALS['__test_next_returns']    = array();
	$GLOBALS['__test_matched_returns'] = array();

	mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_macauth'", [['t' => 'mac_track_macauth']]);
});

/**
 * The SQL and params of each call to $fn, whitespace collapsed.
 *
 * @param string $fn Stub name.
 *
 * @return array<int, array{sql: string, params: array}>
 */
function mactrack_test_macauth_calls(string $fn): array {
	return array_values(array_map(
		static fn ($call) => ['sql' => preg_replace('/\s+/', ' ', $call['sql']), 'params' => $call['params']],
		array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === $fn)
	));
}

it('leaves a unique mac_id key alone', function () {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_macauth', [['Non_unique' => '0']]);

	expect(mactrack_unique_macauth_ids())->toBeTrue();
	expect(mactrack_test_macauth_calls('db_execute_prepared'))->toBeEmpty();
});

it('renumbers every later copy of a shared id and makes the key unique', function () {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_macauth', [['Non_unique' => '1']]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'HAVING COUNT(*) > 1', [
		['mac_address' => '001122334455', 'mac_id' => '5'],
		['mac_address' => 'AABBCCDDEEFF', 'mac_id' => '5'],
		['mac_address' => 'AABBCC000000', 'mac_id' => '5'],
		['mac_address' => '0A0B0C0D0E0F', 'mac_id' => '8'],
		['mac_address' => '0A0B0C0D0E10', 'mac_id' => '8'],
	]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'MAX(mac_id)', '20');

	expect(mactrack_unique_macauth_ids())->toBeTrue();

	$renumbered = array_values(array_filter(mactrack_test_macauth_calls('db_execute_prepared'), static fn ($c) => str_starts_with($c['sql'], 'UPDATE')));

	expect(array_column($renumbered, 'params'))->toBe([[21, 'AABBCCDDEEFF'], [22, 'AABBCC000000'], [23, '0A0B0C0D0E10']]);
	expect($renumbered[0]['sql'])->toContain('added_date = added_date');

	$alter = array_values(array_filter(mactrack_test_macauth_calls('db_execute_prepared'), static fn ($c) => str_starts_with($c['sql'], 'ALTER')));

	expect($alter)->toHaveCount(1);
	expect($alter[0]['sql'])->toBe('ALTER TABLE mac_track_macauth DROP INDEX `mac_id`, ADD UNIQUE INDEX `mac_id` (`mac_id`)');
});

it('adds the unique key when the mac_id index is missing', function () {

	expect(mactrack_unique_macauth_ids())->toBeTrue();
	expect(mactrack_test_macauth_calls('db_execute_prepared')[0]['sql'])->toBe('ALTER TABLE mac_track_macauth ADD UNIQUE INDEX `mac_id` (`mac_id`)');
});

it('keeps the key non-unique when a duplicate cannot be renumbered', function () {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_macauth', [['Non_unique' => '1']]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'HAVING COUNT(*) > 1', [
		['mac_address' => '001122334455', 'mac_id' => '5'],
		['mac_address' => 'AABBCCDDEEFF', 'mac_id' => '5'],
	]);
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'MAX(mac_id)', '5');
	mactrack_test_queue_return('db_execute_prepared', false);

	expect(mactrack_unique_macauth_ids())->toBeFalse();
	expect(mactrack_test_macauth_calls('db_execute_prepared'))->toHaveCount(1);
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Could not renumber a duplicate MAC authorization id');
});

it('reports a shared mac_id as pending upgrade work on an install at the current version', function (array $index, bool $pending) {
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_macauth', $index);

	expect(mactrack_database_upgrade_pending('5.1', ['version' => '5.1']))->toBe($pending);
})->with([
	'non-unique key' => [[['Non_unique' => '1']], true],
	'missing key'    => [[], true],
	'unique key'     => [[['Non_unique' => '0']], false],
]);
