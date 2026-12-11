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

it('sleeps between checks while it waits for the resolver', function () {
	$src  = file_get_contents(dirname(__DIR__, 2) . '/poller_mactrack.php');
	$loop = substr($src, strpos($src, "WHERE device_id = 0');"), 900);

	expect(substr($loop, 0, strpos($loop, '// transfer temp port results into permanent table')))->toContain('sleep(1);');
});

it('names the ARP rows after the resolver and before the temp ports are moved', function () {
	$src  = file_get_contents(dirname(__DIR__, 2) . '/poller_mactrack.php');
	$wait = strpos($src, "WHERE device_id = 0');");
	$copy = strpos($src, 'mactrack_ips_copy_hostnames($scan_date, (int) $site_id);');
	$load = strpos($src, '$loaded = mactrack_partition_load_scan($partition_plan);');

	expect($copy)->toBeInt()->toBeGreaterThan($wait)->toBeLessThan($load);
});
