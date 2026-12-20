<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Covers launching the background database-upgrade CLI. exec_background()
 * returns nothing and does nothing for a missing binary, so a launch that
 * could not start used to leave the "upgrading in the background" notice up
 * with nothing running and nothing logged.
 */

beforeAll(function () {
	mactrack_test_load(dirname(__DIR__, 2) . '/includes/database.php');
	mactrack_test_load(dirname(__DIR__, 2) . '/setup.php');
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_graph_calls']     = [];
	$GLOBALS['__test_graph_total']     = 0;

	$this->base = sys_get_temp_dir() . '/mactrack-launch-' . getmypid();

	if (!is_dir($this->base . '/plugins/mactrack/cli')) {
		mkdir($this->base . '/plugins/mactrack/cli', 0700, true);
	}

	$this->script = $this->base . '/plugins/mactrack/cli/upgrade_database.php';
	file_put_contents($this->script, '<?php');

	$this->saved_base               = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $this->base;
	$GLOBALS['__test_cacti_log']    = [];

	// No processes table, so no upgrade is registered as running.
	mactrack_test_queue_return('db_table_exists', false);
});

afterEach(function () {
	$GLOBALS['config']['base_path'] = $this->saved_base;

	if (is_file($this->script)) {
		unlink($this->script);
	}

	rmdir($this->base . '/plugins/mactrack/cli');
	rmdir($this->base . '/plugins/mactrack');
	rmdir($this->base . '/plugins');
	rmdir($this->base);
});

function mactrack_bg_upgrade_calls(string $fn): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === $fn));
}

it('reports no problem when the binary and script exist', function () {
	expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, $this->script))->toBe('');
});

it('reports a problem for an unset binary', function () {
	expect(mactrack_background_upgrade_launch_problem('', $this->script))->toContain('path_php_binary');
});

it('reports a problem for a missing binary', function () {
	$missing = $this->base . '/no-such-php';

	expect(mactrack_background_upgrade_launch_problem($missing, $this->script))->toContain($missing);
});

it('reports a problem for a missing script', function () {
	unlink($this->script);

	expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, $this->script))->toContain('upgrade_database.php');
});

it('reports a problem for a disabled spawn function', function () {
	// A function in disable_functions is not defined, like this missing name.
	expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, $this->script, 'mactrack_no_such_spawn'))->toContain('mactrack_no_such_spawn()');
});

it('starts a launchable upgrade and raises the running notice', function () {
	set_config_option('path_php_binary', PHP_BINARY);

	mactrack_launch_background_upgrade();

	expect(mactrack_bg_upgrade_calls('exec_background'))->toHaveCount(1);
	expect(mactrack_bg_upgrade_calls('exec_background')[0]['sql'])->toBe(PHP_BINARY);
	expect($GLOBALS['__test_cacti_log'])->toBe([]);

	$messages = mactrack_bg_upgrade_calls('raise_message');
	expect($messages)->toHaveCount(1);
	expect($messages[0]['params'][1])->toBe(MESSAGE_LEVEL_WARN);
	expect($GLOBALS['__test_config_options']['mt_db_upgrade_notified'])->toBe('on');
});

it('logs an unlaunchable upgrade and gives the manual command', function () {
	set_config_option('path_php_binary', '');

	mactrack_launch_background_upgrade();

	expect(mactrack_bg_upgrade_calls('exec_background'))->toBe([]);

	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])
		->toContain('ERROR')
		->toContain('path_php_binary')
		->toContain($this->script);

	$messages = mactrack_bg_upgrade_calls('raise_message');
	expect($messages)->toHaveCount(1);
	expect($messages[0]['params'][1])->toBe(MESSAGE_LEVEL_ERROR);
	expect($messages[0]['params'][0])->not->toContain('upgrading its database in the background');
	expect($GLOBALS['__test_config_options']['mt_db_upgrade_notified'])->toBe('on');
});

it('does not report an unlaunchable upgrade again once notified', function () {
	// A failed launch is reported once, not on every page load.
	set_config_option('path_php_binary', '');
	set_config_option('mt_db_upgrade_notified', 'on');

	mactrack_launch_background_upgrade();

	expect(mactrack_bg_upgrade_calls('exec_background'))->toBe([]);
	expect($GLOBALS['__test_cacti_log'])->toBe([]);
	expect(mactrack_bg_upgrade_calls('raise_message'))->toBe([]);
});
