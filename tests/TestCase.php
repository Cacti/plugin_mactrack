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

/**
 * Base class for MacTrack tests.
 *
 * Pest's functional tests do not need this directly, but any test that
 * prefers a class-based fixture can `uses(TestCase::class)` to get a clean
 * stub-call log and config-option store per test, plus a helper for loading
 * plugin source once.
 */
abstract class TestCase extends PHPUnit\Framework\TestCase {
	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__test_db_calls']        = array();
		$GLOBALS['__test_config_options']  = array();
		$GLOBALS['__test_next_returns']    = array();
		$GLOBALS['__test_matched_returns'] = array();
		$GLOBALS['__test_graph_calls']     = array();
		$GLOBALS['__test_graph_total']     = 0;
	}

	/**
	 * Load a plugin source file once per process.
	 *
	 * @param string $file File name relative to the plugin root.
	 *
	 * @return void
	 */
	protected static function loadPluginSource($file) {
		mactrack_test_load(dirname(__DIR__) . '/' . $file);
	}

	/**
	 * Connect to the optional MySQL/MariaDB test database named by
	 * MACTRACK_TEST_DSN, MACTRACK_TEST_DB_USER and MACTRACK_TEST_DB_PASSWORD,
	 * or skip the test when none is configured.
	 *
	 * @return PDO
	 */
	protected function connectTestDatabase(): PDO {
		$dsn = getenv('MACTRACK_TEST_DSN');

		if (!$dsn) {
			$this->markTestSkipped('Set MACTRACK_TEST_DSN to run database integration tests.');
		}

		return new PDO($dsn, getenv('MACTRACK_TEST_DB_USER'), getenv('MACTRACK_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
