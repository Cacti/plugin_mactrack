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
 * mactrack_format_mac() used to fall off the end of its format switch for an
 * unset or unrecognised mt_mac_format, blanking every address. Locks in the
 * fallback-to-raw-hex behavior for that case alongside every known format.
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

it('formats according to mt_mac_format', function (string $format, string $expected) {
	set_config_option('mt_mac_format', $format);

	expect(mactrack_format_mac('aabbccddeeff'))->toBe($expected);
})->with([
	'colon'        => ['aa:bb:cc:dd:ee:ff', 'aa:bb:cc:dd:ee:ff'],
	'dash'         => ['aa-bb-cc-dd-ee-ff', 'aa-bb-cc-dd-ee-ff'],
	'raw'          => ['aabbccddeeff', 'aabbccddeeff'],
	'quad-dash'    => ['aabb-ccdd-eeff', 'aabb-ccdd-eeff'],
	'dot'          => ['aabb.ccdd.eeff', 'aabb.ccdd.eeff'],
	'unset'        => ['', 'aabbccddeeff'],
	'unrecognised' => ['not-a-format', 'aabbccddeeff'],
]);

it('returns short or null address unchanged', function () {
	foreach ([null, '', 'aabbcc'] as $short) {
		expect(mactrack_format_mac($short))->toBe($short);
	}
});
