<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Coverage for issue #499: changing any filter on the search views must
 * reset the page to 1, which Cacti core only does for filters flagged
 * 'pageset'. Otherwise a page selected for an earlier, larger result set is
 * kept and the view shows an empty page.
 */

require_once dirname(__DIR__) . '/Support/load_function.php';

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_request_vars']      = array();
	$GLOBALS['__test_validated_filters'] = array();
	$_SESSION                            = array();
});

dataset('search_views', [
	'MAC Addresses' => ['mactrack_view_macs.php', 'mactrack_view_macs_validate_request_vars'],
	'IP Addresses'  => ['mactrack_view_arp.php', 'mactrack_view_arp_validate_request_vars'],
	'IP Ranges'     => ['mactrack_view_ips.php', 'mactrack_view_ips_validate_request_vars'],
	'802.1x'        => ['mactrack_view_dot1x.php', 'mactrack_view_dot1x_validate_request_vars'],
]);

it('resets the page when any search filter changes', function (string $file, string $function) {
	mactrack_test_load_function($file, $function);

	$function();

	$filters = $GLOBALS['__test_validated_filters'];

	expect($filters)->toHaveKey('page');

	foreach (array_diff(array_keys($filters), ['page', 'sort_column', 'sort_direction']) as $variable) {
		expect($filters[$variable]['pageset'] ?? false)->toBeTrue("$file: $variable");
	}
})->with('search_views');
