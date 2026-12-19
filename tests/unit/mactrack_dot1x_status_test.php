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
 * Unit coverage for the 802.1x status helpers in lib/mactrack_functions.php:
 * the status legend map, the failure-status set, the failure predicate, and
 * the 'statuses' request-value token parser. These drive the dot1x multi-select
 * Status filter and the failure-only status pills, so a future status-code or
 * failure-set change surfaces here.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_graph_calls']     = [];
	$GLOBALS['__test_graph_total']     = 0;
});

it('exposes the seven status codes in legend', function () {
	expect(array_map('intval', array_keys(mactrack_dot1x_status_legend())))->toBe([1, 2, 3, 4, 5, 6, 7]);
});

it('defines the two failed states as failure statuses', function () {
	expect(mactrack_dot1x_failure_statuses())->toBe([5, 7]);
});

it('returns status_is_failure true for failed states', function () {
	expect(mactrack_dot1x_status_is_failure(5))->toBeTrue();
	expect(mactrack_dot1x_status_is_failure(7))->toBeTrue();
	expect(mactrack_dot1x_status_is_failure('5'))->toBeTrue();
});

it('returns status_is_failure false for other states', function () {
	foreach ([0, 1, 2, 3, 4, 6, 99] as $status) {
		expect(mactrack_dot1x_status_is_failure($status))->toBeFalse();
	}
});

it('accepts every status code when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens('1,2,3,4,5,6,7'))->toBe([1, 2, 3, 4, 5, 6, 7]);
});

it('preserves request order when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens('7,5,3'))->toBe([7, 5, 3]);
});

it('deduplicates while keeping first occurrence when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens('5,7,5'))->toBe([5, 7]);
});

it('trims surrounding whitespace when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens(' 1 , 7 '))->toBe([1, 7]);
});

it('drops out of range and non-numeric tokens when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens('0,8,99,bogus,5'))->toBe([5]);
});

it('returns empty list for empty string when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens(''))->toBe([]);
});

it('returns empty list for null when parsing', function () {
	expect(mactrack_parse_dot1x_status_tokens(null))->toBe([]);
});

it('returns empty list when all tokens are invalid', function () {
	expect(mactrack_parse_dot1x_status_tokens('bogus,,0,9'))->toBe([]);
});
