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

it('binds its scope to both writes on site scan', function () {
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00', 7))->toBeTrue();
	$calls = $GLOBALS['__test_db_calls'];
	expect($calls)->toHaveCount(4);
	expect($calls[0]['sql'])->toBe('START TRANSACTION');
	expect($calls[1]['params'])->toBe(['2026-11-13 01:00:00', '2026-11-13 01:00:00', HOST_UP, 7]);
	expect($calls[2]['params'])->toBe(['2026-11-13 01:00:00', '2026-11-13 01:00:00', 7]);
	expect($calls[1]['sql'])->toContain('AND p.site_id = ?');
	expect($calls[2]['sql'])->toContain('AND p.site_id = ?');
	expect($calls[3]['sql'])->toBe('COMMIT');
});

it('does not add a site filter on global scan', function () {
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00'))->toBeTrue();
	$calls = $GLOBALS['__test_db_calls'];
	expect($calls[1]['params'])->toHaveCount(3);
	expect($calls[2]['params'])->toHaveCount(2);
	expect($calls[1]['sql'])->not->toContain('AND p.site_id = ?');
	expect($calls[2]['sql'])->not->toContain('AND p.site_id = ?');
});

it('does not write sightings on begin failure', function () {
	mactrack_test_queue_return('db_execute_prepared', false);
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00'))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
});

it('rolls back without inserting on reset failure', function () {
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', false);
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00'))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(3);
	expect($GLOBALS['__test_db_calls'][2]['sql'])->toBe('ROLLBACK');
});

it('rolls back the reset on insert failure', function () {
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', false);
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00'))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(4);
	expect($GLOBALS['__test_db_calls'][3]['sql'])->toBe('ROLLBACK');
});

it('attempts rollback on commit failure', function () {
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', true);
	mactrack_test_queue_return('db_execute_prepared', false);
	expect(mactrack_update_aggregated_ports('2026-11-13 01:00:00'))->toBeFalse();
	expect($GLOBALS['__test_db_calls'][4]['sql'])->toBe('ROLLBACK');
});

it('emphasizes only current observations', function () {
	$scan = '2026-11-13 01:00:00';
	expect(mactrack_aggregate_last_seen($scan, $scan, 1))->toBe('<strong>' . $scan . '</strong>');
	expect(mactrack_aggregate_last_seen('2026-11-12 01:00:00', $scan, 1))->toBe('2026-11-12 01:00:00 (Not observed in latest scan)');
	expect(mactrack_aggregate_last_seen($scan, $scan, 0))->toBe($scan . ' (Not observed in latest scan)');
	expect(mactrack_aggregate_last_seen('<script>', $scan, 1))->not->toContain('<script>');
});
