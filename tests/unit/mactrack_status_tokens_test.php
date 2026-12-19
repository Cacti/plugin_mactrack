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
 * Unit coverage for mactrack_parse_status_tokens() in
 * lib/mactrack_functions.php. This allowlist parser is the sole gate between
 * the 'statuses' request value and the SQL status filter, so these cases pin
 * its contract: only legend classes survive, order is preserved, duplicates
 * collapse, and empty/invalid input yields an empty list (no filtering). The
 * allowlist is derived from mactrack_interface_status_legend(), so adding a
 * legend state without updating these expectations will surface here.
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

it('accepts every legend class', function () {
	$valid = array_keys(mactrack_interface_status_legend());

	expect(mactrack_parse_status_tokens(implode(',', $valid)))->toBe($valid);
});

it('preserves request order', function () {
	expect(mactrack_parse_status_tokens('int_down,int_up,int_errors'))->toBe(
		['int_down', 'int_up', 'int_errors']
	);
});

it('deduplicates while keeping first occurrence', function () {
	expect(mactrack_parse_status_tokens('int_up,int_errors,int_up'))->toBe(
		['int_up', 'int_errors']
	);
});

it('trims surrounding whitespace', function () {
	expect(mactrack_parse_status_tokens(' int_up , int_down '))->toBe(
		['int_up', 'int_down']
	);
});

it('drops unknown tokens', function () {
	expect(mactrack_parse_status_tokens('int_up,bogus,DROP TABLE,int_discards'))->toBe(
		['int_up', 'int_discards']
	);
});

it('returns empty list for empty string', function () {
	expect(mactrack_parse_status_tokens(''))->toBe([]);
});

it('returns empty list for null', function () {
	expect(mactrack_parse_status_tokens(null))->toBe([]);
});

it('returns empty list when all tokens are invalid', function () {
	expect(mactrack_parse_status_tokens('bogus,,int_bogus'))->toBe([]);
});
