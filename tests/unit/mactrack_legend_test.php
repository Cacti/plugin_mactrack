<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for mactrack_legend() in lib/mactrack_functions.php: it renders
 * one solid-colour chip per state inside a .mactrackLegend container carrying a
 * --mactrack-chip-min variable sized to the longest label. html_start_box() and
 * html_end_box() are no-op stubs from the bootstrap, so only the chip markup
 * reaches the output buffer.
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

it('renders equal width chips in mactrack_legend', function () {
	$items = [
		'int_up'     => 'Interface Up',
		'int_errors' => 'Errors Present',
		'int_down'   => 'Interface Down',
	];

	ob_start();

	try {
		mactrack_legend($items);
	} finally {
		$output = ob_get_clean();
	}

	$expected = 0;
	foreach ($items as $label) {
		$expected = max($expected, mb_strlen($label));
	}

	expect($output)->toContain('<div class="mactrackLegend" style="--mactrack-chip-min: calc(' . $expected . 'ch + 1.5rem)">');
	expect(substr_count($output, 'mactrackLegendItem'))->toBe(count($items));

	foreach ($items as $class => $label) {
		expect($output)->toContain('<div class="mactrackLegendItem ' . $class . '">' . $label . '</div>');
	}
});
