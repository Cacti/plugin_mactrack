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
 * Issue #276: editing a MAC authorization's address added a second row with
 * the same mac_id instead of changing the existing one.
 */

require_once dirname(__DIR__) . '/Support/load_function.php';

// mactrack_macauth.php renders the page when it is included, so load only the helpers
mactrack_test_load_function('mactrack_macauth.php', 'mactrack_maca_store');
mactrack_test_load_function('mactrack_macauth.php', 'mactrack_maca_set_authorized');

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = array();
	$GLOBALS['__test_next_returns']    = array();
	$GLOBALS['__test_matched_returns'] = array();
});

/**
 * The statements the helpers ran, in order, with whitespace collapsed.
 *
 * @return array<int, array{sql: string, params: array}>
 */
function mactrack_test_maca_writes(): array {
	return array_values(array_map(
		static fn ($call) => ['sql' => preg_replace('/\s+/', ' ', $call['sql']), 'params' => $call['params']],
		array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'db_execute_prepared'
			&& !in_array($call['sql'], ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true))
	));
}

/**
 * The transaction statements the helper ran, in order.
 *
 * @return array<int, string>
 */
function mactrack_test_maca_transaction(): array {
	return array_values(array_map(
		static fn ($call) => $call['sql'],
		array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'db_execute_prepared'
			&& in_array($call['sql'], ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true))
	));
}

it('changes the address of an existing entry in place and moves the authorization', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');             // no entry owns the new address
	mactrack_test_queue_return('db_fetch_cell_prepared', '001122334455'); // the entry's current address

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(7);
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION', 'COMMIT']);

	$writes = mactrack_test_maca_writes();

	// The entry update, then revoke and authorize across the three tables.
	expect($writes)->toHaveCount(11);
	expect($writes[0]['sql'])->toStartWith('UPDATE mac_track_macauth SET mac_address = ?');
	expect($writes[0]['sql'])->toEndWith('WHERE mac_id = ? AND mac_address = ?');
	expect($writes[0]['params'])->toBe(['AABBCCDDEEFF', 'laptop', $writes[0]['params'][2], 3, 7, '001122334455']);
	expect(array_filter($writes, static fn ($w) => str_contains($w['sql'], 'INSERT')))->toBeEmpty();

	$revoke = array_slice($writes, 1, 5);

	foreach ($revoke as $write) {
		expect($write['params'])->toBe(['001122334455%', 1]);
		expect($write['sql'])->toContain('NOT EXISTS');
	}

	expect($revoke[0]['sql'])->toContain('UPDATE mac_track_ports AS p SET p.authorized = 0');
	expect($revoke[1]['sql'])->toContain('UPDATE mac_track_temp_ports AS p SET p.authorized = 0');
	// Aggregated rows merge into an existing twin before the flag flips.
	expect($revoke[2]['sql'])->toContain('t.count_rec = t.count_rec + s.count_rec');
	expect($revoke[2]['sql'])->toContain('t.authorized = 0');
	expect($revoke[3]['sql'])->toStartWith('DELETE s FROM mac_track_aggregated_ports AS s');
	expect($revoke[4]['sql'])->toContain('SET s.authorized = 0, s.date_last = s.date_last');

	foreach (array_slice($writes, 6) as $write) {
		expect($write['params'])->toBe(['AABBCCDDEEFF%', 0]);
		expect($write['sql'])->not->toContain('NOT EXISTS');
	}

	expect($writes[10]['sql'])->toContain('SET s.authorized = 1');
});

it('only re-authorizes when the address is unchanged', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '7');
	mactrack_test_queue_return('db_fetch_cell_prepared', 'AABBCCDDEEFF');

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'renamed', 3))->toBe(7);

	$writes = mactrack_test_maca_writes();

	expect($writes)->toHaveCount(6);
	expect($writes[0]['sql'])->toStartWith('UPDATE mac_track_macauth');
	expect(array_filter($writes, static fn ($w) => str_contains($w['sql'], 'authorized = 0')))->toBeEmpty();
});

it('rejects an address that another entry already authorizes', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '9');
	mactrack_test_queue_return('db_fetch_cell_prepared', '001122334455');

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(0);
	expect(mactrack_test_maca_writes())->toBeEmpty();

	$messages = array_values(array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'raise_message'));

	expect($messages)->toHaveCount(1);
	expect($messages[0]['sql'])->toBe('mactrack_maca_exists');
});

it('inserts a new entry and returns its id', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');   // address not yet authorized
	mactrack_test_queue_return('db_fetch_cell_prepared', '12'); // id of the inserted row

	expect(mactrack_maca_store(0, 'AABBCC', 'vendor range', 3))->toBe(12);

	$writes = mactrack_test_maca_writes();

	expect($writes)->toHaveCount(6);
	expect($writes[0]['sql'])->toStartWith('INSERT INTO mac_track_macauth');
	expect($writes[0]['params'][0])->toBe('AABBCC');
	expect($writes[1]['params'])->toBe(['AABBCC%', 0]);
});

it('treats an edit of a removed entry as a new entry', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');
	mactrack_test_queue_return('db_fetch_cell_prepared', ''); // mac_id 7 no longer exists
	mactrack_test_queue_return('db_fetch_cell_prepared', '13');

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(13);
	expect(mactrack_test_maca_writes()[0]['sql'])->toStartWith('INSERT INTO mac_track_macauth');
});

it('saves nothing and changes no port flags when the entry update fails', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');
	mactrack_test_queue_return('db_fetch_cell_prepared', '001122334455');
	mactrack_test_queue_return('db_execute_prepared', true);  // START TRANSACTION
	mactrack_test_queue_return('db_execute_prepared', false); // entry update

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(0);
	expect(mactrack_test_maca_writes())->toHaveCount(1);
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION', 'ROLLBACK']);
});

it('rolls back when the insert fails', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');
	mactrack_test_queue_return('db_execute_prepared', true);  // START TRANSACTION
	mactrack_test_queue_return('db_execute_prepared', false); // insert

	expect(mactrack_maca_store(0, 'AABBCC', 'vendor range', 3))->toBe(0);
	expect(mactrack_test_maca_writes())->toHaveCount(1);
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION', 'ROLLBACK']);
});

it('rolls back when a port flag update fails', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '7');
	mactrack_test_queue_return('db_fetch_cell_prepared', 'AABBCCDDEEFF');
	mactrack_test_queue_return('db_execute_prepared', true);  // START TRANSACTION
	mactrack_test_queue_return('db_execute_prepared', true);  // entry update
	mactrack_test_queue_return('db_execute_prepared', false); // mac_track_ports

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'renamed', 3))->toBe(0);
	expect(mactrack_test_maca_writes())->toHaveCount(2);
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION', 'ROLLBACK']);
});

it('rolls back when the commit fails', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '7');
	mactrack_test_queue_return('db_fetch_cell_prepared', 'AABBCCDDEEFF');
	mactrack_test_queue_return_for('db_execute_prepared', 'COMMIT', false);

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'renamed', 3))->toBe(0);
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION', 'COMMIT', 'ROLLBACK']);
});

it('writes nothing when the transaction cannot start', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '7');
	mactrack_test_queue_return('db_fetch_cell_prepared', 'AABBCCDDEEFF');
	mactrack_test_queue_return('db_execute_prepared', false);

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'renamed', 3))->toBe(0);
	expect(mactrack_test_maca_writes())->toBeEmpty();
	expect(mactrack_test_maca_transaction())->toBe(['START TRANSACTION']);
});