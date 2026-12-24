<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for lib/mactrack_dashboard.php: the Cacti Site filter
 * (normalization, SQL condition, request handling and markup) and the card
 * renderer shared by the MacTrack Dashboard and the Intropage panels.
 *
 * mactrack_dashboard_counts() caches per site list for the request, so each
 * test that depends on fresh counts uses a site list no other test uses.
 */

require_once __DIR__ . '/../support/fresh_request.php';

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

if (!function_exists('set_user_setting')) {
	/**
	 * Test stub standing in for Cacti core's set_user_setting(). Records the value in $GLOBALS['__test_user_settings'].
	 *
	 * @param string $name  Setting name.
	 * @param mixed  $value Value to store.
	 * @param int    $user  User id; accepted so calls match core's signature.
	 *
	 * @return void
	 */
	function set_user_setting($name, $value, $user = -1) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../lib/mactrack_dashboard.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_user_settings']   = [];
});

/**
 * The aggregate counts row the stubbed database returns.
 *
 * @param array<string, int> $overrides Values to change.
 *
 * @return array<string, int>
 */
function mactrack_dashboard_test_counts(array $overrides = []): array {
	return array_merge([
		'devices'      => 12,
		'enabled'      => 10,
		'disabled'     => 2,
		'up'           => 7,
		'down'         => 1,
		'unknown'      => 1,
		'error'        => 1,
		'ports_total'  => 480,
		'ports_active' => 300,
		'ports_trunk'  => 20,
		'macs_active'  => 1500,
		'ips_total'    => 900,
		'sites'        => 3,
		'device_types' => 40,
		'interfaces'   => 520,
		'oui'          => 30000,
	], $overrides);
}

/**
 * The SQL and parameters of the recorded calls to $fn.
 *
 * @param string     $fn    Stub name.
 * @param array|null $calls A fresh request's calls, or null for the current request.
 *
 * @return array<int, array{fn: string, sql: string, params: array}>
 */
function mactrack_dashboard_test_calls(string $fn, ?array $calls = null): array {
	return array_values(array_filter($calls ?? $GLOBALS['__test_db_calls'], function ($call) use ($fn) {
		return $call['fn'] === $fn;
	}));
}

describe('site filter values', function () {
	it('treats -1, empty and missing values as All Sites', function ($value) {
		expect(mactrack_dashboard_normalize_sites($value))->toBe([]);
	})->with([['-1'], [''], [null], ['3,-1'], [[]], [[-1, 4]]]);

	it('keeps No Site and site ids as a sorted unique list', function ($value, $expected) {
		expect(mactrack_dashboard_normalize_sites($value))->toBe($expected);
	})->with([
		'single legacy value' => ['7', [7]],
		'comma list'          => ['7,0,3,7', [0, 3, 7]],
		'array of ints'       => [[3, '0', 3], [0, 3]],
		'spaces'              => [' 5 , 2 ', [2, 5]],
	]);

	it('drops values that are not non-negative numbers', function () {
		expect(mactrack_dashboard_normalize_sites('4,abc,,-5,1.9'))->toBe([1, 4]);
		expect(mactrack_dashboard_normalize_sites([[2], 6]))->toBe([6]);
	});
});

describe('site SQL condition', function () {
	it('adds no condition for All Sites', function () {
		expect(mactrack_dashboard_site_where([]))->toBe(['', []]);
	});

	it('limits devices to hosts in the selected sites with one placeholder per site', function () {
		[$where, $params] = mactrack_dashboard_site_where([3, 7], 'd');

		expect($where)->toBe('(d.host_id IN (SELECT h.id FROM host AS h WHERE h.site_id IN (?, ?)))');
		expect($params)->toBe([3, 7]);
	});

	it('matches devices without a host or site for No Site', function () {
		[$where, $params] = mactrack_dashboard_site_where([0], 'x');

		expect($where)->toBe('(x.host_id NOT IN (SELECT h.id FROM host AS h INNER JOIN sites AS s ON s.id = h.site_id))');
		expect($params)->toBe([]);
	});

	it('combines No Site with site ids', function () {
		[$where, $params] = mactrack_dashboard_site_where([0, 9]);

		expect($where)->toContain('d.host_id IN (SELECT h.id FROM host AS h WHERE h.site_id IN (?))');
		expect($where)->toContain(' OR d.host_id NOT IN (');
		expect($params)->toBe([9]);
	});
});

describe('site filter request and markup', function () {
	it('validates a posted site list as numeric and remembers it for the user', function () {
		mactrack_test_queue_return('isset_request_var', true);

		expect(mactrack_dashboard_requested_sites())->toBe([]);
		expect($GLOBALS['__test_user_settings'])->toBe(['mactrack_dashboard_site' => '-1']);
	});

	it('falls back to the remembered selection without a posted value', function () {
		expect(mactrack_dashboard_requested_sites())->toBe([]);
		expect($GLOBALS['__test_user_settings'])->toBe([]);
	});

	it('renders All Sites first, then No Site and every Cacti site, marking the selection', function () {
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM sites', [
			['id' => '3', 'name' => 'Branch <A>'],
			['id' => '7', 'name' => 'HQ'],
		]);

		$html = mactrack_dashboard_site_filter([0, 7]);

		expect($html)->toContain('<select id="site" class="mactrackSiteFilter ' . mactrack_dashboard_site_widget_class() . '" multiple');
		expect($html)->toContain('data-select-all-value="-1" data-select-all-text="All Sites"');
		expect($html)->toContain('<option value="-1">All Sites</option><option value="0" selected>No Site</option><option value="3">Branch &lt;A&gt;</option><option value="7" selected>HQ</option></select>');
	});

	it('selects only All Sites when no site is selected', function () {
		$html = mactrack_dashboard_site_filter([]);

		expect($html)->toContain('<option value="-1" selected>All Sites</option><option value="0">No Site</option></select>');
	});

	it('uses Cacti core select2 when the core ships it, otherwise jquery.multiselect', function () {
		$saved = $GLOBALS['config']['base_path'];
		$root  = sys_get_temp_dir() . '/mactrack_select2_' . getmypid();

		mkdir($root . '/include/js', 0777, true);

		$GLOBALS['config']['base_path'] = $root;
		$without                        = mactrack_dashboard_site_widget_class();

		touch($root . '/include/js/select2.js');

		$with = mactrack_dashboard_site_widget_class();

		$GLOBALS['config']['base_path'] = $saved;

		unlink($root . '/include/js/select2.js');
		rmdir($root . '/include/js');
		rmdir($root . '/include');
		rmdir($root);

		expect($without)->toBe('multiselect');
		expect($with)->toBe('select2-multi-count');
	});

	it('lists no sites when the query fails', function () {
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM sites', false);

		expect(mactrack_dashboard_sites())->toBe([]);
	});
});

describe('formatters', function () {
	it('formats byte counts', function () {
		expect(mactrack_dashboard_bytes(512))->toBe('512 B');
		expect(mactrack_dashboard_bytes(1536 * 1024 * 1024))->toBe('1.5 GB');
	});

	it('formats durations', function ($seconds, $expected) {
		expect(mactrack_dashboard_seconds($seconds))->toBe($expected);
	})->with([[0, '0s'], [42, '42s'], [125, '2m 5s'], [7320, '2h 2m']]);

	it('formats empty timestamps as a dash', function () {
		expect(mactrack_dashboard_time(''))->toBe('—');
		expect(mactrack_dashboard_time('0000-00-00 00:00:00'))->toBe('—');
		expect(mactrack_dashboard_time('2026-12-11 10:00:00'))->toBe('2026-12-11 10:00:00');
	});
});

describe('counts', function () {
	it('counts every device and the site and interface catalogues for All Sites', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts());

		$html = mactrack_dashboard_card_body('inventory');

		expect($html)->toContain('<th class="mtdashKvLabel">Sites</th><td>3</td>');
		expect($html)->toContain('<th class="mtdashKvLabel">Interfaces tracked</th><td>520</td>');

		$calls = mactrack_dashboard_test_calls('db_fetch_row_prepared');

		expect($calls)->toHaveCount(1);
		expect($calls[0]['sql'])->toContain('(SELECT COUNT(*) FROM mac_track_sites) AS sites');
		expect($calls[0]['sql'])->not->toContain('WHERE (');
		expect($calls[0]['params'])->toBe([]);

		// Cached for the request: the other count cards do not query again.
		mactrack_dashboard_card_body('address_totals');

		expect(mactrack_dashboard_test_calls('db_fetch_row_prepared'))->toHaveCount(1);
	});

	it('scopes devices, sites and interfaces to the selected Cacti sites', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts(['sites' => 1]));

		$counts = mactrack_dashboard_counts([0, 101]);
		$calls  = mactrack_dashboard_test_calls('db_fetch_row_prepared');

		expect($counts['sites'])->toBe(1);
		expect($calls[0]['sql'])->toContain('COUNT(DISTINCT d.site_id) AS sites');
		expect($calls[0]['sql'])->toContain('INNER JOIN mac_track_devices AS di ON di.device_id = i.device_id WHERE (di.host_id IN');
		expect($calls[0]['sql'])->toContain('WHERE (d.host_id IN');
		expect($calls[0]['params'])->toBe([101, 101]);
	});

	it('treats a failed count query as zero counts', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', false);

		expect(mactrack_dashboard_counts([102]))->toBe([]);
		expect(mactrack_dashboard_card_body('inventory', [102]))->toContain('<th class="mtdashKvLabel">Devices</th><td>0</td>');
	});
});

describe('card state', function () {
	it('reports the Device status severity', function ($overrides, $sites, $expected) {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts($overrides));

		expect(mactrack_dashboard_card_state('device_status', $sites))->toBe($expected);
	})->with([
		'down'    => [['down' => 2, 'error' => 0], [111], 'down'],
		'error'   => [['down' => 0, 'error' => 1], [112], 'down'],
		'unknown' => [['down' => 0, 'error' => 0, 'unknown' => 3], [113], 'warn'],
		'all up'  => [['down' => 0, 'error' => 0, 'unknown' => 0], [114], 'up'],
		'empty'   => [['down' => 0, 'error' => 0, 'unknown' => 0, 'up' => 0], [115], 'none'],
	]);

	it('reports no severity for the informational cards', function () {
		expect(mactrack_dashboard_card_state('inventory'))->toBe('none');
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});
});

describe('card bodies', function () {
	it('renders the device status bars for the selected sites', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts());

		$html = mactrack_dashboard_card_body('device_status', [121]);

		expect($html)->toContain('<div class="mtdashBars">');
		expect($html)->toContain('mtdashBarFill mtdash-up" style="width:70%"');
		expect($html)->toContain('mtdashBarFill mtdash-down" style="width:10%"');
	});

	it('renders the address totals', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts());

		$html = mactrack_dashboard_card_body('address_totals', [122]);

		expect($html)->toContain('<th class="mtdashKvLabel">Active MACs</th><td>1,500</td>');
		expect($html)->toContain('<th class="mtdashKvLabel">Unique OUI vendors</th><td>30,000</td>');
	});

	it('renders the collection settings', function ($timing, $expected) {
		$GLOBALS['__test_config_options'] = [
			'mt_collection_timing' => $timing,
			'mt_processes'         => '4',
			'mt_reverse_dns'       => 'on',
		];

		$html = mactrack_dashboard_card_body('settings', [5]);

		expect($html)->toContain('<th class="mtdashKvLabel">Scanning frequency</th><td>' . $expected . '</td>');
		expect($html)->toContain('<th class="mtdashKvLabel">Concurrent processes</th><td>4</td>');
		expect($html)->toContain('<th class="mtdashKvLabel">Reverse DNS</th><td>Enabled</td>');
	})->with([['disabled', 'Disabled'], ['15', '15 minutes']]);

	it('renders the scan runtimes for every device regardless of site', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS last_scan', ['last_scan' => '2026-12-11 10:00:00', 'avg_dur' => 30, 'max_dur' => 90, 'last_hour' => 5]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'last_runduration DESC', [
			['device_name' => 'core<1>', 'last_runduration' => 90, 'last_rundate' => '2026-12-11 10:00:00'],
		]);

		$html = mactrack_dashboard_card_body('scan_runtimes', [3]);

		expect($html)->toContain('<th class="mtdashKvLabel">Longest duration</th><td>1m 30s</td>');
		expect($html)->toContain('<th scope="row">core&lt;1&gt;</th><td>1m 30s</td>');

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			expect($call['params'])->toBe([]);
		}
	});

	it('renders an empty scan runtimes table', function () {
		expect(mactrack_dashboard_card_body('scan_runtimes'))->toContain('No scan runtimes recorded yet.');
	});

	it('renders the table sizes with proportional bars', function () {
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'information_schema.TABLES', [
			['name' => 'mac_track_ports', 'rows' => 1000, 'bytes' => 2048],
			['name' => 'mac_track_ips', 'rows' => 10, 'bytes' => 1024],
		]);

		$html = mactrack_dashboard_card_body('table_sizes');

		expect($html)->toContain('<th scope="row">mac_track_ports</th><td>1,000</td>');
		expect($html)->toContain('style="width:50%"></span></div>1 KB</td>');
	});

	it('renders an empty table sizes table', function () {
		expect(mactrack_dashboard_card_body('table_sizes'))->toContain('No table statistics available.');
	});

	it('renders the MacWatch activity', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM mac_track_macwatch', ['entries' => 4, 'discovered' => 2, 'last_seen' => '']);

		$html = mactrack_dashboard_card_body('macwatch', [3]);

		expect($html)->toContain('<th class="mtdashKvLabel">Watched MACs</th><td>4</td>');
		expect($html)->toContain('<th class="mtdashKvLabel">Last match</th><td>—</td>');
	});

	it('renders the top vendors for the selected sites', function () {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', mactrack_dashboard_test_counts());
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'dt.vendor AS vendor', [
			['vendor' => 'Cisco & Co', 'devices' => 9],
		]);

		$html  = mactrack_dashboard_card_body('vendors', [123]);
		$calls = mactrack_dashboard_test_calls('db_fetch_assoc_prepared');

		expect($html)->toContain('<th scope="row">Cisco &amp; Co</th><td>9</td>');
		expect($calls[0]['sql'])->toContain('WHERE dt.vendor != "" AND (d.host_id IN');
		expect($calls[0]['params'])->toBe([123]);
	});

	it('renders an empty vendor table for All Sites without a site condition', function () {
		// The vendors card also populates the request's All Sites inventory cache.
		[$html, $queries] = mactrack_test_fresh_request(<<<'PHP'
			require_once dirname($argv[3], 2) . '/lib/mactrack_dashboard.php';
			$html = mactrack_dashboard_card_body('vendors');
			echo json_encode([$html, $GLOBALS['__test_db_calls']]);
			PHP);
		$calls = mactrack_dashboard_test_calls('db_fetch_assoc_prepared', $queries);

		expect($html)->toContain('No vendor data available.');
		expect($calls[0]['sql'])->not->toContain('host_id');
		expect($calls[0]['params'])->toBe([]);
	});

	it('renders nothing for an unknown card', function () {
		expect(mactrack_dashboard_card_body('nope'))->toBe('');
	});
});

/**
 * Queue the scan runtimes data: four summary values and $slow slowest devices.
 *
 * @param int $slow Number of slow device rows.
 *
 * @return void
 */
function mactrack_dashboard_test_scan_runtimes(int $slow): void {
	$rows = [];

	for ($i = 0; $i < $slow; $i++) {
		$rows[] = ['device_name' => 'dev' . $i, 'last_runduration' => 60 - $i, 'last_rundate' => '2026-12-11 10:00:00'];
	}

	mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS last_scan', ['last_scan' => '2026-12-11 10:00:00', 'avg_dur' => 30, 'max_dur' => 60, 'last_hour' => 5]);
	mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'last_runduration DESC', $rows);
}

describe('row budget', function () {
	it('leaves the dashboard body unchanged without a limit or when it fits', function () {
		mactrack_dashboard_test_scan_runtimes(8);

		$full = mactrack_dashboard_card_body('scan_runtimes');

		expect(mactrack_dashboard_card_body('scan_runtimes', [], null))->toBe($full);
		expect(mactrack_dashboard_card_body('scan_runtimes', [], 13))->toBe($full);
		expect($full)->not->toContain('mtdashMore');
		expect(substr_count($full, '<tr>'))->toBe(13);
	});

	it('drops the secondary table first and reports the rows it left out', function () {
		mactrack_dashboard_test_scan_runtimes(8);

		$html = mactrack_dashboard_card_body('scan_runtimes', [], 5);

		expect(substr_count($html, '<tr>'))->toBe(4);
		expect($html)->not->toContain('Slowest devices');
		expect($html)->toEndWith('<div class="mtdashMore"><a href="/cacti/plugins/mactrack/mactrack_view_dashboard.php">+8 more</a></div>');
	});

	it('trims the secondary table to the remaining rows', function () {
		mactrack_dashboard_test_scan_runtimes(8);

		$html = mactrack_dashboard_card_body('scan_runtimes', [], 10);

		// 4 summary rows + header + 4 devices + the "+4 more" line.
		expect(substr_count($html, '<tr>'))->toBe(9);
		expect($html)->toContain('+4 more');
	});

	it('does not count a dropped empty-table placeholder as more rows', function () {
		mactrack_dashboard_test_scan_runtimes(0);

		$html = mactrack_dashboard_card_body('scan_runtimes', [], 5);

		expect(substr_count($html, '<tr>'))->toBe(4);
		expect($html)->not->toContain('mtdashMore');
	});

	it('keeps at least one row of the first section', function () {
		$GLOBALS['__test_config_options'] = ['mt_collection_timing' => '5'];

		$html = mactrack_dashboard_card_body('settings', [], 1);

		expect(substr_count($html, '<tr>'))->toBe(1);
		expect($html)->toContain('+5 more');
	});
});

describe('card chrome', function () {
	it('wraps an expandable card body in the shared card markup', function () {
		$html = mactrack_dashboard_render_card('table_sizes', true, [3]);

		expect($html)->toStartWith('<section class="ccCard ccW4 ccCardExpandable ccCardExpanded" data-card="table_sizes" data-expandable="1" data-expanded="1">');
		expect($html)->toContain('data-tool="expand"');
		expect($html)->toContain('<h2 class="ccTitle">Table sizes</h2>');
		expect($html)->toContain('<div class="ccCardBody"><table class="mtdashTable">');
	});

	it('renders a fixed card without the expand tools', function () {
		$GLOBALS['__test_config_options'] = ['mt_collection_timing' => '5'];

		$html = mactrack_dashboard_render_card('settings');

		expect($html)->toStartWith('<section class="ccCard ccW2" data-card="settings" data-expanded="0">');
		expect($html)->not->toContain('data-tool="expand"');
	});

	it('renders nothing for an unknown card', function () {
		expect(mactrack_dashboard_render_card('nope'))->toBe('');
	});

	it('lists every card in the catalogue', function () {
		expect(mactrack_dashboard_available_cards())->toBe([
			'inventory', 'device_status', 'address_totals', 'settings',
			'scan_runtimes', 'table_sizes', 'macwatch', 'vendors',
		]);
	});
});
