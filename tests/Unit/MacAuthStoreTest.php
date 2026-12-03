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

// mactrack_macauth.php renders the page when it is included, so load only the helper
mactrack_test_load_function('mactrack_macauth.php', 'mactrack_maca_store');

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = array();
	$GLOBALS['__test_next_returns']    = array();
	$GLOBALS['__test_matched_returns'] = array();
});

/**
 * The SQL of each statement the helper ran, in order.
 *
 * @return array<int, array{sql: string, params: array}>
 */
function mactrack_test_maca_writes(): array {
	return array_values(array_map(
		static fn ($call) => ['sql' => preg_replace('/\s+/', ' ', $call['sql']), 'params' => $call['params']],
		array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'db_execute_prepared')
	));
}

it('changes the address of an existing entry in place', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');             // no entry owns the new address
	mactrack_test_queue_return('db_fetch_cell_prepared', '001122334455'); // the entry's current address

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(7);

	$writes = mactrack_test_maca_writes();

	expect($writes)->toHaveCount(3);
	expect($writes[0]['sql'])->toStartWith('UPDATE mac_track_macauth SET mac_address = ?');
	expect($writes[0]['sql'])->toEndWith('WHERE mac_id = ?');
	expect($writes[0]['params'][0])->toBe('AABBCCDDEEFF');
	expect($writes[0]['params'][4])->toBe(7);
	expect(array_filter($writes, static fn ($w) => str_contains($w['sql'], 'INSERT')))->toBeEmpty();

	// The old address is no longer authorized unless another entry covers it.
	expect($writes[1]['sql'])->toContain('SET mtp.authorized = 0');
	expect($writes[1]['sql'])->toContain('NOT EXISTS');
	expect($writes[1]['params'])->toBe(['001122334455%']);

	expect($writes[2]['sql'])->toContain('SET authorized = 1');
	expect($writes[2]['params'])->toBe(['AABBCCDDEEFF%']);
});

it('keeps the authorized ports when only the description changes', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '7');
	mactrack_test_queue_return('db_fetch_cell_prepared', 'AABBCCDDEEFF');

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'renamed', 3))->toBe(7);

	$writes = mactrack_test_maca_writes();

	expect($writes)->toHaveCount(2);
	expect($writes[0]['sql'])->toStartWith('UPDATE mac_track_macauth');
	expect($writes[1]['sql'])->toContain('SET authorized = 1');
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
	mactrack_test_queue_return('db_fetch_cell_prepared', ''); // address not yet authorized
	mactrack_test_queue_return('db_fetch_cell_prepared', '12'); // id of the inserted row

	expect(mactrack_maca_store(0, 'AABBCC', 'vendor range', 3))->toBe(12);

	$writes = mactrack_test_maca_writes();

	expect($writes)->toHaveCount(2);
	expect($writes[0]['sql'])->toStartWith('INSERT INTO mac_track_macauth');
	expect($writes[0]['params'][0])->toBe('AABBCC');
	expect($writes[1]['params'])->toBe(['AABBCC%']);
});

it('treats an edit of a removed entry as a new entry', function () {
	mactrack_test_queue_return('db_fetch_cell_prepared', '');
	mactrack_test_queue_return('db_fetch_cell_prepared', false); // mac_id 7 no longer exists
	mactrack_test_queue_return('db_fetch_cell_prepared', '13');

	expect(mactrack_maca_store(7, 'AABBCCDDEEFF', 'laptop', 3))->toBe(13);
	expect(mactrack_test_maca_writes()[0]['sql'])->toStartWith('INSERT INTO mac_track_macauth');
});
