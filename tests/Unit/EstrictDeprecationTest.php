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
*/

/*
 * PHP 8.4 deprecates E_STRICT, and the engine reports the deprecation when a
 * `case E_STRICT:` is evaluated. A level that matches no earlier case walks the
 * whole switch and reaches it, so the handler is loaded and run in a child
 * process whose error handler is installed first, and the deprecations it
 * raised come back as JSON. Before PHP 8.4 nothing is raised either way, so the
 * test can only fail on 8.4 and later.
 *
 * @param int    $level   PHP error level handed to the handler.
 * @param string $message Error message handed to the handler.
 *
 * @return array{raised: string[], logged: string[], backtraces: string[], result: bool}
 */
function mactrack_run_error_handler(int $level, string $message): array {
	$script = <<<'PHP'
		[, $root, $level, $message] = $argv;
		$raised = [];
		set_error_handler(static function (int $number, string $text) use (&$raised): bool {
			$raised[] = $text;

			return true;
		});
		$logged = $backtraces = [];
		function IgnoreErrorHandler($message) { return false; }
		function cacti_log($message) { $GLOBALS['logged'][] = $message; }
		function cacti_debug_backtrace($entry = '') { $GLOBALS['backtraces'][] = $entry; }
		require $root . '/tests/Support/load_function.php';
		mactrack_test_load_function('poller_mactrack.php', 'mactrack_error_handler');
		$phperrors = [E_DEPRECATED => 'DEPRECATED', E_WARNING => 'WARNING', E_NOTICE => 'NOTICE'];
		$result = mactrack_error_handler((int) $level, $message, '/var/www/html/cacti/plugins/mactrack/lib/a.php', 12);
		print json_encode(compact('raised', 'logged', 'backtraces', 'result'));
		PHP;
	$process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=0', '-r', $script, dirname(__DIR__, 2), (string) $level, $message],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	$decoded = json_decode($out, true);
	expect($decoded)->toBeArray($err . $out);

	return $decoded;
}

it('handles an error level that matches no named case without raising a deprecation', function () {
	$run = mactrack_run_error_handler(E_DEPRECATED, 'Something is deprecated');

	expect($run['raised'])->toBe([]);
	expect($run['result'])->toBeFalse();
	expect($run['logged'])->toHaveCount(1);
	expect($run['logged'][0])->toContain("Plugin 'mactrack'")->toContain('Something is deprecated');
	expect($run['backtraces'])->toBe(['PHP ERROR']);
});

it('still logs a warning and stays quiet on a notice', function () {
	$notice = mactrack_run_error_handler(E_NOTICE, 'just a notice');
	expect($notice['raised'])->toBe([]);
	expect($notice['logged'])->toBe([]);

	$warning = mactrack_run_error_handler(E_WARNING, 'a warning');
	expect($warning['logged'])->toHaveCount(1);
	expect($warning['backtraces'])->toBe(['PHP ERROR WARNING']);
});
