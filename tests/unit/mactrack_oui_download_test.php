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
 * mactrack_download_oui_database() must tolerate transient IEEE download
 * failures (for example a refused connection) without letting PHP's file()
 * warning escape to Cacti's error handler, which would log an "ERROR PHP
 * WARNING" and fail CI. These tests drive the helper deterministically with
 * local file paths (success) and unreachable paths (failure) so no network
 * access is required, and they confirm retries, fallback ordering, warning
 * capture, and that import_oui_database() routes through the helper.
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

	$this->tempFiles = [];
});

afterEach(function () {
	foreach ($this->tempFiles as $file) {
		if (is_file($file)) {
			unlink($file);
		}
	}

	$this->tempFiles = [];
});

/**
 * Create a readable temp file whose contents file() can return.
 *
 * @param array<int, string> $tempFiles
 * @param string             $contents
 *
 * @return string Absolute path to the temp file.
 */
function mactrack_oui_write_temp_file(array &$tempFiles, string $contents): string {
	$path = tempnam(sys_get_temp_dir(), 'mt_oui_');

	file_put_contents($path, $contents);

	$tempFiles[] = $path;

	return $path;
}

/**
 * An absolute path that cannot be opened, so file() fails with E_WARNING.
 *
 * @return string
 */
function mactrack_oui_unreachable_path(): string {
	return sys_get_temp_dir() . '/mt_oui_missing_' . uniqid('', true) . '/oui.txt';
}

/**
 * Messages passed to the cacti_log() stub during the current test.
 *
 * @return array<int, string>
 */
function mactrack_oui_logged_messages(): array {
	$messages = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'cacti_log') {
			$messages[] = $call['sql'];
		}
	}

	return $messages;
}

/**
 * A two-record OUI fixture in the IEEE oui.txt layout.
 *
 * @param array<int, string> $tempFiles
 *
 * @return string Absolute path to the fixture.
 */
function mactrack_oui_fixture(array &$tempFiles): string {
	return mactrack_oui_write_temp_file(
		$tempFiles,
		"AA-BB-CC   (hex)\t\tExample Vendor Inc.\n" .
		"AABBCC     (base 16)\t\tExample Vendor Inc.\n" .
		"\t\t\t\t123 Example Street\n" .
		"\n"
	);
}

/**
 * A full-size OUI fixture with $count records.
 *
 * @param array<int, string> $tempFiles
 * @param int                $count
 *
 * @return string Absolute path to the fixture.
 */
function mactrack_oui_fixture_of(array &$tempFiles, int $count): string {
	$contents = '';

	for ($n = 0; $n < $count; $n++) {
		$hex       = strtoupper(sprintf('%06x', $n));
		$contents .= substr($hex, 0, 2) . '-' . substr($hex, 2, 2) . '-' . substr($hex, 4, 2) . "   (hex)\t\tVendor $n\n" .
			"$hex     (base 16)\t\tVendor $n\n" .
			"\t\t\t\tStreet $n\n" .
			"\n";
	}

	return mactrack_oui_write_temp_file($tempFiles, $contents);
}

/**
 * SQL passed to db_execute() during the current test.
 *
 * @return array<int, string>
 */
function mactrack_oui_executed_sql(): array {
	$sql = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute') {
			$sql[] = $call['sql'];
		}
	}

	return $sql;
}

/**
 * Number of REPLACE batches written during the current test.
 *
 * @return int
 */
function mactrack_oui_replace_batches(): int {
	return count(array_filter(mactrack_oui_executed_sql(), static function ($sql): bool {
		return strpos($sql, 'REPLACE INTO mac_track_oui_database') !== false;
	}));
}

it('returns file contents on first successful url', function () {
	$path = mactrack_oui_write_temp_file($this->tempFiles, "line one\nline two\n");

	$result = mactrack_download_oui_database([$path]);

	expect($result)->toBe(file($path));
	expect(mactrack_oui_logged_messages())->toBe([]);
});

it('falls back to alternate url when primary fails', function () {
	$bad  = mactrack_oui_unreachable_path();
	$good = mactrack_oui_write_temp_file($this->tempFiles, "aa-bb-cc\n");

	$result = mactrack_download_oui_database([$bad, $good], 1, 0);

	expect($result)->toBe(file($good));

	$messages = mactrack_oui_logged_messages();
	expect($messages)->toHaveCount(1);
	expect($messages[0])
		->toContain($bad)
		->toContain('INFO:');
});

it('retries each url the requested number of times', function () {
	$result = mactrack_download_oui_database([mactrack_oui_unreachable_path()], 3, 0);

	expect($result)->toBeFalse();
	expect(mactrack_oui_logged_messages())->toHaveCount(3);
});

it('returns false when every url and attempt is exhausted', function () {
	$result = mactrack_download_oui_database([mactrack_oui_unreachable_path(), mactrack_oui_unreachable_path()], 2, 0);

	expect($result)->toBeFalse();
	expect(mactrack_oui_logged_messages())->toHaveCount(4);
});

it('filters out empty urls', function () {
	$good = mactrack_oui_write_temp_file($this->tempFiles, "vendor\n");

	$result = mactrack_download_oui_database(['', $good], 1, 0);

	expect($result)->toBe(file($good));
	expect(mactrack_oui_logged_messages())->toBe([]);
});

it('coerces retries below one to a single attempt', function () {
	$result = mactrack_download_oui_database([mactrack_oui_unreachable_path()], 0, 0);

	expect($result)->toBeFalse();
	expect(mactrack_oui_logged_messages())->toHaveCount(1);
});

it('captures the connection warning locally', function () {
	$escaped = false;

	set_error_handler(static function () use (&$escaped): bool {
		$escaped = true;

		return true;
	}, E_WARNING);

	try {
		$result = mactrack_download_oui_database([mactrack_oui_unreachable_path()], 1, 0);
	} finally {
		restore_error_handler();
	}

	expect($result)->toBeFalse();
	expect($escaped)->toBeFalse();

	$messages = mactrack_oui_logged_messages();
	expect($messages)->toHaveCount(1);
	expect(strtolower($messages[0]))->toContain('failed to open stream');
});

it('waits between attempts when delay is configured', function () {
	$start = microtime(true);

	$result = mactrack_download_oui_database([mactrack_oui_unreachable_path()], 2, 1);

	$elapsed = microtime(true) - $start;

	expect($result)->toBeFalse();
	expect(mactrack_oui_logged_messages())->toHaveCount(2);
	expect($elapsed)->toBeGreaterThanOrEqual(1.0);
});

it('routes import_oui_database through downloader', function () {
	$fixture = mactrack_oui_write_temp_file(
		$this->tempFiles,
		"AA-BB-CC   (hex)\t\tExample Vendor Inc.\n" .
		"AABBCC     (base 16)\t\tExample Vendor Inc.\n" .
		"\t\t\t\t123 Example Street\n" .
		"\t\t\t\tCity State 12345\n" .
		"\n"
	);

	ob_start();
	import_oui_database('ui', $fixture);
	$output = ob_get_clean();

	expect($output)->toContain('OUI Database Download from IEEE Complete');

	$replaced = false;

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute' && strpos($call['sql'], 'REPLACE INTO mac_track_oui_database') !== false) {
			$replaced = true;

			break;
		}
	}

	expect($replaced)->toBeTrue();
});

it('reports which url returned the data', function () {
	$bad  = mactrack_oui_unreachable_path();
	$good = mactrack_oui_write_temp_file($this->tempFiles, "aa-bb-cc\n");

	$source = 'stale';
	mactrack_download_oui_database([$bad, $good], 1, 0, $source);
	expect($source)->toBe($good);

	$source = 'stale';
	mactrack_download_oui_database([$bad], 1, 0, $source);
	expect($source)->toBeNull();
});

it('retires missing vendors on full list', function () {
	ob_start();
	import_oui_database('ui', mactrack_oui_fixture_of($this->tempFiles, 1000), mactrack_oui_unreachable_path());
	ob_end_clean();

	expect(mactrack_oui_executed_sql())->toContain('UPDATE mac_track_oui_database SET present=0');
});

it('keeps existing vendors when full list is nearly empty', function () {
	$page = mactrack_oui_write_temp_file($this->tempFiles, "<html><body>Access Denied</body></html>\n");

	ob_start();
	import_oui_database('ui', $page, mactrack_oui_unreachable_path());
	ob_end_clean();

	expect(mactrack_oui_executed_sql())->not->toContain('UPDATE mac_track_oui_database SET present=0');

	$warnings = array_filter(mactrack_oui_logged_messages(), static function ($message): bool {
		return strpos($message, 'found only 0 OUI records') !== false;
	});

	expect($warnings)->toHaveCount(1);
});

it('writes import in batches for every caller', function () {
	$fixture = mactrack_oui_fixture_of($this->tempFiles, 2500);

	ob_start();
	import_oui_database('web', $fixture, mactrack_oui_unreachable_path());
	ob_end_clean();

	expect(mactrack_oui_replace_batches())->toBe(3);
});

it('keeps existing vendors on failed batch', function () {
	$fixture = mactrack_oui_fixture_of($this->tempFiles, 2000);

	mactrack_test_queue_return('db_execute', true);  // UPDATE ... SET present=0
	mactrack_test_queue_return('db_execute', false); // first batch
	mactrack_test_queue_return('db_execute', true);  // second batch

	ob_start();
	import_oui_database('ui', $fixture, mactrack_oui_unreachable_path());
	ob_end_clean();

	$sql = mactrack_oui_executed_sql();

	expect(mactrack_oui_replace_batches())->toBe(2);
	expect($sql)
		->not->toContain('DELETE FROM mac_track_oui_database WHERE present=0')
		->toContain('UPDATE mac_track_oui_database SET present=1 WHERE present=0');

	$warnings = array_filter(mactrack_oui_logged_messages(), static function ($message): bool {
		return strpos($message, 'no vendors were removed') !== false;
	});

	expect($warnings)->toHaveCount(1);
});

it('removes absent vendors on full import', function () {
	ob_start();
	import_oui_database('ui', mactrack_oui_fixture_of($this->tempFiles, 1000), mactrack_oui_unreachable_path());
	ob_end_clean();

	expect(mactrack_oui_executed_sql())->toContain('DELETE FROM mac_track_oui_database WHERE present=0');
});

it('adds the known vendors after the delete in every kind of import', function (string $kind) {
	if ($kind === 'failed') {
		mactrack_test_queue_return_for('db_execute', 'REPLACE INTO mac_track_oui_database', false);
	}

	ob_start();
	import_oui_database('ui', mactrack_oui_fixture_of($this->tempFiles, 1000), $kind === 'partial' ? mactrack_oui_fixture_of($this->tempFiles, 1000) : mactrack_oui_unreachable_path());
	ob_end_clean();

	$calls    = $GLOBALS['__test_db_calls'];
	$vendor   = null;
	$last_sql = null;

	foreach ($calls as $i => $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT IGNORE INTO mac_track_oui_database') !== false) {
			$vendor = $i;
			expect($call['params'])->toBe(['525400', 'Virtual/KVM Host', '']);
		}

		if ($call['fn'] === 'db_execute' && strpos($call['sql'], 'mac_track_oui_database') !== false) {
			$last_sql = $i;
		}
	}

	expect($vendor)->not->toBeNull();
	expect($vendor)->toBeGreaterThan($last_sql);
})->with([
	'full list'             => ['full'],
	'partial fallback list' => ['partial'],
	'failed batch'          => ['failed'],
]);

it('keeps a record the table already holds for known vendors', function () {
	expect(MACTRACK_KNOWN_VENDOR_MACS)->toBe(['525400' => 'Virtual/KVM Host']);

	mactrack_ensure_known_vendor_macs();

	$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));

	expect($calls)->toHaveCount(1);
	expect($calls[0]['sql'])->toContain('INSERT IGNORE INTO mac_track_oui_database');
});

it('parses vendor records', function () {
	$records = mactrack_parse_oui_database(file(mactrack_oui_fixture($this->tempFiles)));

	expect($records)->toBe([[
		'vendor_mac'     => 'AABBCC',
		'vendor_name'    => 'Example Vendor Inc.',
		'vendor_address' => 'Example Vendor Inc., 123 Example Street',
	]]);
});

it('keeps existing vendors on partial fallback list', function () {
	ob_start();
	import_oui_database('ui', mactrack_oui_unreachable_path(), mactrack_oui_fixture($this->tempFiles));
	$output = ob_get_clean();

	expect($output)->toContain('OUI Database Download from IEEE Complete');
	expect(mactrack_oui_executed_sql())->not->toContain('UPDATE mac_track_oui_database SET present=0');

	$replaced = false;

	foreach (mactrack_oui_executed_sql() as $sql) {
		if (strpos($sql, 'REPLACE INTO mac_track_oui_database') !== false) {
			$replaced = true;
		}
	}

	expect($replaced)->toBeTrue();

	$notes = array_filter(mactrack_oui_logged_messages(), static function ($message): bool {
		return strpos($message, 'partial fallback list') !== false;
	});

	expect($notes)->toHaveCount(1);
});

it('strips a leading comma in parser', function () {
	$records = mactrack_parse_oui_database([
		"AA-BB-CC   (hex)\t\t,Leading Comma Ltd\n",
		"AABBCC     (base 16)\t\t,Main Street\n",
		"\n",
	]);

	expect($records[0]['vendor_name'])->toBe('Leading Comma Ltd');
	expect($records[0]['vendor_address'])->toBe('Main Street');
});

it('flushes an unterminated final vendor once in parser', function () {
	$lines = [
		"AA-BB-CC   (hex)\t\tExample Ltd\n",
		"AABBCC     (base 16)\t\tMain Street\n",
	];
	$records = mactrack_parse_oui_database($lines);
	expect($records)->toHaveCount(1);
	expect($records[0]['vendor_mac'])->toBe('AABBCC');
	expect($records[0]['vendor_address'])->toBe('Main Street');
	expect(mactrack_parse_oui_database(array_merge($lines, ["\n"])))->toBe($records);
	expect(mactrack_parse_oui_database([]))->toBe([]);
});

it('always has a timeout for download', function () {
	$options = mactrack_oui_stream_options('', 'user', 'secret');

	expect($options['http']['timeout'])->toBe(30);
	expect($options['http'])
		->not->toHaveKey('proxy')
		->not->toHaveKey('header');
});

it('sends no credentials for proxy without login', function () {
	$options = mactrack_oui_stream_options('tcp://proxy.example:3128', '', '');

	expect($options['http']['proxy'])->toBe('tcp://proxy.example:3128');
	expect($options['http'])->not->toHaveKey('header');
});

it('keeps the proxy when proxy login is set', function () {
	$options = mactrack_oui_stream_options('tcp://proxy.example:3128', 'user', 'secret');

	expect($options['http']['proxy'])->toBe('tcp://proxy.example:3128');
	expect($options['http']['method'])->toBe('GET');
	expect($options['http']['timeout'])->toBe(30);
	expect($options['http']['header'])->toBe('Proxy-Authorization: Basic ' . base64_encode('user:secret'));
});
