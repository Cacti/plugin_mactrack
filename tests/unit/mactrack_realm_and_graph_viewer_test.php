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
 * Unit coverage for three regressions seen after upgrading:
 *
 * - The Dashboard returned "401 Permission Denied" because its realm file was
 *   only written on a version change. mactrack_realms_are_stale() lets the
 *   upgrade check heal an install whose realm file lists lag the code.
 * - The Graphs tab fataled with "Call to undefined function
 *   graph_view_has_untemplated_graphs()" because Cacti 1.2.x defines that
 *   helper in graph_view.php, which plugin pages never load.
 * - The MacTrack tab script rewrote whichever main tab was selected instead of
 *   only its own, which could repoint the Console tab at a MacTrack page.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/setup.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_graph_calls']     = [];
	$GLOBALS['__test_graph_total']     = 0;
});

/**
 * Runs mactrack_check_upgrade() from the Console page against a throwaway
 * base_path whose INFO reports version 9.9.9 and whose include files are
 * empty, so nothing outside the stubs can run.
 *
 * @param array<string, mixed> $plugin_config The plugin_config row to report.
 * @param array<int, array<string, string>> $registered The plugin_realms rows to report.
 *
 * @return void
 */
function mactrack_realm_run_check_upgrade(array $plugin_config, array $registered): void {
	mactrack_test_queue_return('get_current_page', 'index.php');
	mactrack_test_queue_return('db_fetch_row', $plugin_config);
	mactrack_test_queue_return('db_fetch_assoc_prepared', $registered);

	$restore = $GLOBALS['config']['base_path'];
	$base    = sys_get_temp_dir() . '/mactrack-realm-' . uniqid();

	mkdir($base . '/plugins/mactrack/includes', 0777, true);
	mkdir($base . '/plugins/mactrack/lib', 0777, true);
	file_put_contents($base . '/plugins/mactrack/INFO', "[info]\nversion = 9.9.9\nname = mactrack\nlongname = MacTrack\nauthor = x\nhomepage = x\n");
	file_put_contents($base . '/plugins/mactrack/includes/database.php', "<?php\n");
	file_put_contents($base . '/plugins/mactrack/lib/mactrack_functions.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		mactrack_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}
}

/**
 * @param string $fn The recorded stub function name.
 *
 * @return array<int, array<string, mixed>>
 */
function mactrack_realm_calls_to(string $fn): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($fn) {
		return $call['fn'] === $fn;
	}));
}

/**
 * @return array<int, array<string, string>>
 */
function mactrack_realm_registered_rows(): array {
	$rows = [];

	foreach (mactrack_realm_definitions() as $files) {
		$rows[] = ['file' => $files];
	}

	return $rows;
}

it('protects the dashboard under the viewer realm', function () {
	$realms = mactrack_realm_definitions();

	expect($realms)->toHaveKey('Mactrack Viewer');
	expect($realms['Mactrack Viewer'])
		->toContain('mactrack_view_dashboard.php')
		->toContain('mactrack_view_graphs.php');
	expect($realms['Mactrack Administrator'])->toContain('mactrack_devices.php');
});

it('registers every realm on install', function () {
	plugin_mactrack_install(false);

	$registered = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'api_plugin_register_realm') {
			$registered[$call['sql']] = $call['params'][0];
		}
	}

	expect($registered)->toBe(mactrack_realm_definitions());
});

it('satisfies the cacti entrypoint check with realm helper name', function () {
	expect((new ReflectionFunction('mactrack_install_realms'))->getName())->toMatch('/(install|upgrade|setup)/i');
});

it('grants new realms on install', function () {
	plugin_mactrack_install(false);

	foreach (mactrack_realm_calls_to('api_plugin_register_realm') as $call) {
		expect($call['params'][1])->toBeTrue();
	}
});

it('registers realms without granting access on same-version repair', function () {
	mactrack_realm_run_check_upgrade(['version' => '9.9.9', 'status' => 1], []);

	$realms = mactrack_realm_calls_to('api_plugin_register_realm');

	expect($realms)->toHaveCount(count(mactrack_realm_definitions()));

	foreach ($realms as $call) {
		expect($call['params'][1])->toBeFalse();
	}
});

it('skips the full upgrade on same-version repair', function () {
	mactrack_realm_run_check_upgrade(['version' => '9.9.9', 'status' => 1], []);

	expect(mactrack_realm_calls_to('api_plugin_register_hook'))->toBe([]);

	foreach (mactrack_realm_calls_to('db_execute_prepared') as $call) {
		expect($call['sql'])->not->toContain('UPDATE plugin_config');
	}
});

it('registers nothing when same version has current realms', function () {
	mactrack_realm_run_check_upgrade(['version' => '9.9.9', 'status' => 1], mactrack_realm_registered_rows());

	expect(mactrack_realm_calls_to('api_plugin_register_realm'))->toBe([]);
});

it('ignores a disabled plugin during same-version repair', function () {
	mactrack_realm_run_check_upgrade(['version' => '9.9.9', 'status' => 0], []);

	expect(mactrack_realm_calls_to('api_plugin_register_realm'))->toBe([]);
});

it('reports realms as stale when the dashboard file is unregistered', function () {
	$rows            = mactrack_realm_registered_rows();
	$rows[0]['file'] = str_replace('mactrack_view_dashboard.php,', '', $rows[0]['file']);

	mactrack_test_queue_return('db_fetch_assoc_prepared', $rows);

	expect(mactrack_realms_are_stale())->toBeTrue();
});

it('reports realms as current when every file is registered', function () {
	mactrack_test_queue_return('db_fetch_assoc_prepared', mactrack_realm_registered_rows());

	expect(mactrack_realms_are_stale())->toBeFalse();
});

it('reports realms as stale when none are registered', function () {
	mactrack_test_queue_return('db_fetch_assoc_prepared', []);

	expect(mactrack_realms_are_stale())->toBeTrue();
});

it('reports true from untemplated graph helper when a graph exists', function () {
	$GLOBALS['__test_graph_total'] = 3;

	expect(graph_view_has_untemplated_graphs('gt.id IN (1,2)'))->toBeTrue();
	expect($GLOBALS['__test_graph_calls'][0])->toBe(['(gl.graph_template_id = 0) AND gt.id IN (1,2)', '', '1']);
});

it('reports false from untemplated graph helper without a restriction', function () {
	expect(graph_view_has_untemplated_graphs())->toBeFalse();
	expect($GLOBALS['__test_graph_calls'][0])->toBe(['(gl.graph_template_id = 0)', '', '1']);
});

it('only repoints the mactrack tab in tab script', function () {
	ob_start();
	mactrack_tabs();
	$html = (string) ob_get_clean();

	expect($html)
		->toContain('plugins/mactrack/mactrack_view_')
		->not->toContain('.maintabs a.selected');
});
