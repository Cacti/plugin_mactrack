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

/**
 * Evaluate the $filters array declared in a view's request validation.
 *
 * @param string $file Path relative to the plugin root.
 *
 * @return array
 */
function mactrack_test_view_filters(string $file): array {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
	$start  = strpos($source, '_validate_request_vars(): void {');
	$start  = strpos($source, '$filters = [', $start);
	$end    = strpos($source, "\n\t];", $start);

	return eval('return ' . substr($source, $start + 11, $end - $start - 8) . ';');
}

dataset('search_views', [
	'mactrack_view_macs.php',
	'mactrack_view_arp.php',
	'mactrack_view_ips.php',
	'mactrack_view_dot1x.php',
]);

it('resets the page when any search filter changes', function (string $file) {
	$filters = mactrack_test_view_filters($file);

	expect($filters)->toHaveKey('page');

	foreach (array_diff(array_keys($filters), ['page', 'sort_column', 'sort_direction']) as $variable) {
		expect($filters[$variable]['pageset'] ?? false)->toBeTrue("$file: $variable");
	}
})->with('search_views');
