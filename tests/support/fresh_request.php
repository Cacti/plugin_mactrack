<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * Start a fresh PHP request when optional functions or cached counts would leak
 * from a previous test. Load the same database spies used by the Pest worker.
 *
 * @param string $code Test statements that print one JSON result.
 *
 * @return mixed Decoded result from the probe.
 *
 * @throws RuntimeException If the interpreter exits unsuccessfully.
 * @throws JsonException    If the probe fails to return its result.
 */
function mactrack_test_fresh_request(string $code) {
	$bootstrap = <<<'PHP'
		require $argv[1];
		require $argv[2];
		require $argv[3];
		$GLOBALS['__test_db_calls']       = [];
		$GLOBALS['__test_config_options'] = [];
		$GLOBALS['__test_intropage']      = [];
		PHP;

	$command = [
		PHP_BINARY, '-r', $bootstrap . $code, '--',
		dirname((new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php',
		dirname(__DIR__) . '/bootstrap-unit.php',
		dirname(__DIR__, 2) . '/includes/intropage.php',
	];

	exec(implode(' ', array_map('escapeshellarg', $command)), $output, $status);

	if ($status !== 0) {
		throw new RuntimeException("Test request exited with status $status");
	}

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}
