<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/intropage.php: the MacTrack Dashboard cards
 * published as Intropage panels. The API stubs record their calls in
 * $GLOBALS['__test_intropage'].
 */

if (!function_exists('save_panel_result')) {
	/**
	 * Test stub standing in for Intropage's save_panel_result(). Records the panel and user.
	 *
	 * @param array $panel   The panel with data and alarm set.
	 * @param int   $user_id The user id.
	 *
	 * @return void
	 */
	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['__test_intropage']['saved'][] = ['panel' => $panel, 'user_id' => $user_id];
	}
}

/**
 * Declare stubs for Intropage's registration API.
 *
 * @return void
 */
function mactrack_intropage_test_declare_api(): void {
	require_once __DIR__ . '/../support/intropage_api.php';
}

/**
 * The registrations Intropage would hold for the current definitions.
 *
 * @return array<int, array{panel_id: string}>
 */
function mactrack_intropage_test_existing(): array {
	return array_map(function ($panel) {
		return ['panel_id' => $panel['panel_id']];
	}, mactrack_intropage_panels());
}

/**
 * Queue the lookups that make the next realm check pass for a user.
 *
 * @return void
 */
function mactrack_intropage_test_grant_realm(): void {
	mactrack_test_queue_return_for('db_fetch_cell_prepared', 'FROM plugin_realms', '12');
	mactrack_test_queue_return('is_realm_allowed', true);
}

require_once __DIR__ . '/../support/fresh_request.php';

beforeAll(function () {
	require_once __DIR__ . '/../../includes/intropage.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']        = [];
	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_cacti_log']       = [];
	$GLOBALS['__test_intropage']       = [];
	$GLOBALS['__test_realm_calls']     = [];
});

describe('without Intropage', function () {
	it('does nothing on sync when the registration API is absent', function () {
		if (function_exists('intropage_register_panel')) {
			[$calls, $state] = mactrack_test_fresh_request(<<<'PHP'
				mactrack_intropage_sync(true);
				echo json_encode([$GLOBALS['__test_db_calls'], $GLOBALS['__test_config_options']]);
				PHP);
		} else {
			mactrack_intropage_sync(true);
			$calls = $GLOBALS['__test_db_calls'];
			$state = $GLOBALS['__test_config_options'];
		}

		expect($calls)->toBe([])
			->and($state)->toBe([]);
	});

	it('budgets five rows when Intropage cannot report the line count', function () {
		$value = function_exists('get_panel_lines_count')
			? mactrack_test_fresh_request('echo json_encode(mactrack_intropage_lines([\'height\' => \'double\'], 3));')
			: mactrack_intropage_lines(['height' => 'double'], 3);

		expect($value)->toBe(5);
	});
});

describe('panel definitions', function () {
	it('defines one panel per dashboard card within the registration limits', function () {
		$panels = mactrack_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect($panels)->toHaveCount(cacti_sizeof(mactrack_dashboard_card_meta()));
		expect(array_unique($ids))->toBe($ids);

		foreach ($panels as $panel) {
			expect($panel['panel_id'])->toMatch('/^[a-z0-9_]{1,50}$/');
			expect(is_numeric($panel['panel_id']))->toBeFalse();
			expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['description']))->toBeGreaterThan(0)->toBeLessThanOrEqual(200);
			expect(strlen($panel['class']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['width']))->toBeLessThanOrEqual(20);
			expect($panel['update_func'])->toBe('mactrack_intropage_update');
			expect($panel['include_file'])->toBe('plugins/mactrack/includes/intropage.php');
			expect($panel['level'])->toBe(1);
			expect($panel['refresh'])->toBe(300);
			expect($panel['trefresh'])->toBe(0);
		}
	});

	it('shortens multibyte translations to the byte limits without splitting a character', function () {
		$russian = 'Состояние устройств MacTrack';
		$fitted  = mactrack_intropage_fit($russian, 30);

		expect(strlen($russian))->toBeGreaterThan(30);
		expect(strlen($fitted))->toBeLessThanOrEqual(30);
		expect(mb_check_encoding($fitted, 'UTF-8'))->toBeTrue();
		expect($fitted)->toEndWith('…');
		expect(mactrack_intropage_fit('Inventory', 30))->toBe('Inventory');
	});

	it('uses the one-column panel width and the normal height for every card', function () {
		$panels = array_column(mactrack_intropage_panels(), null, 'panel_id');

		expect(array_unique(array_column($panels, 'width')))->toBe(['quarter-panel']);
		expect(array_unique(array_column($panels, 'height')))->toBe(['normal']);
	});

	it('declares the site variable only on site-aware panels', function () {
		$panels = array_column(mactrack_intropage_panels(), 'request_vars', 'panel_id');

		expect($panels['mactrack_fleet_device_status'])->toBe([['name' => 'site', 'type' => mactrack_intropage_site_var_type(), 'required' => false, 'default' => '-1']]);
		expect($panels['mactrack_fleet_table_sizes'])->toBe([]);
	});

	it('declares the site variable as string when Intropage is absent', function () {
		$value = function_exists('intropage_registration_request_var_types')
			? mactrack_test_fresh_request('echo json_encode(mactrack_intropage_site_var_type());')
			: mactrack_intropage_site_var_type();

		expect($value)->toBe('string');
	});

	it('declares the site variable as numeric_list only when Intropage supports it', function () {
		mactrack_intropage_test_declare_api();

		$GLOBALS['__test_intropage']['types'] = ['integer' => '', 'string' => ''];

		expect(mactrack_intropage_site_var_type())->toBe('string');

		$GLOBALS['__test_intropage']['types']['numeric_list'] = '';

		expect(mactrack_intropage_site_var_type())->toBe('numeric_list');
		expect(array_column(mactrack_intropage_panels(), 'request_vars', 'panel_id')['mactrack_fleet_vendors'][0]['type'])->toBe('numeric_list');
	});
});

describe('alarm mapping', function () {
	it('maps card severities to Intropage alarm colors', function ($state, $alarm) {
		expect(mactrack_intropage_alarm($state))->toBe($alarm);
	})->with([
		['crit', 'red'], ['down', 'red'], ['error', 'red'],
		['warn', 'yellow'],
		['ok', 'green'], ['up', 'green'],
		['none', 'grey'], ['unknown', 'grey'],
	]);
});

describe('sync', function () {
	beforeEach(function () {
		mactrack_intropage_test_declare_api();
	});

	it('registers every panel and stores the fingerprint when forced', function () {
		$GLOBALS['__test_intropage']['existing']                     = mactrack_intropage_test_existing();
		$GLOBALS['__test_config_options']['mactrack_intropage_sync'] = mactrack_intropage_hash(mactrack_intropage_panels());

		mactrack_intropage_sync(true);

		expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column(mactrack_intropage_panels(), 'panel_id'));
		expect($GLOBALS['__test_config_options']['mactrack_intropage_sync'])->toBe(mactrack_intropage_hash(mactrack_intropage_panels()));
	});

	it('skips registration when the fingerprint and registrations are current', function () {
		$GLOBALS['__test_intropage']['existing']                     = mactrack_intropage_test_existing();
		$GLOBALS['__test_config_options']['mactrack_intropage_sync'] = mactrack_intropage_hash(mactrack_intropage_panels());

		mactrack_intropage_sync();

		expect($GLOBALS['__test_intropage'])->not->toHaveKey('registered');
	});

	it('registers again when a registration is missing', function () {
		$GLOBALS['__test_intropage']['existing']                     = array_slice(mactrack_intropage_test_existing(), 1);
		$GLOBALS['__test_config_options']['mactrack_intropage_sync'] = mactrack_intropage_hash(mactrack_intropage_panels());

		mactrack_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(cacti_sizeof(mactrack_intropage_panels()));
	});

	it('registers again when the definitions changed and withdraws panels no longer defined', function () {
		$GLOBALS['__test_intropage']['existing']                     = array_merge(mactrack_intropage_test_existing(), [['panel_id' => 'mactrack_fleet_retired']]);
		$GLOBALS['__test_config_options']['mactrack_intropage_sync'] = 'stale';

		mactrack_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(cacti_sizeof(mactrack_intropage_panels()));
		expect($GLOBALS['__test_intropage']['unregistered'])->toBe(['mactrack_fleet_retired']);
		expect($GLOBALS['__test_config_options']['mactrack_intropage_sync'])->toBe(mactrack_intropage_hash(mactrack_intropage_panels()));
	});

	it('moves placements of a former system panel onto per-user rows and drops the shared row', function ($cache) {
		$GLOBALS['__test_intropage']['existing'] = [['panel_id' => 'mactrack_fleet_inventory', 'level' => 0, 'enabled' => 1]];

		mactrack_test_queue_return_for('db_table_exists', 'plugin_intropage_panel_render_cache', $cache);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT * FROM plugin_intropage_panel_data', [
			['id' => '41', 'panel_id' => 'mactrack_fleet_inventory', 'user_id' => '0', 'priority' => '3', 'refresh_interval' => '300', 'trend_interval' => '0', 'height' => 'double'],
		]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT id, user_id', [['id' => '77', 'user_id' => '6']]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT DISTINCT user_id', [['user_id' => '5'], ['user_id' => '6']]);
		mactrack_test_queue_return('db_column_exists', true);
		mactrack_test_queue_return('db_column_exists', true);
		mactrack_test_queue_return('db_fetch_insert_id', 90);

		expect(mactrack_intropage_migrate_system_rows('mactrack_fleet_inventory'))->toBeTrue();

		$writes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		}));
		$sql = array_map(function ($call) {
			return preg_replace('/\s+/', ' ', $call['sql']);
		}, $writes);

		expect($sql[0])->toBe('INSERT INTO plugin_intropage_panel_data (panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval, height, last_update) VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))');
		expect($writes[0]['params'])->toBe(['mactrack_fleet_inventory', 5, '', 3, 'grey', 300, '0', 'double', 301]);

		// Only the placement's data row changes; its priority and height stay.
		expect($sql[1])->toBe('UPDATE IGNORE plugin_intropage_panel_dashboard SET panel_id = ? WHERE panel_id = ? AND user_id = ?');
		expect($writes[1]['params'])->toBe([90, '41', 5]);
		expect($writes[2]['params'])->toBe(['77', '41', 6]);
		expect($sql[3])->toBe('DELETE FROM plugin_intropage_panel_dashboard WHERE panel_id = ?');

		if ($cache) {
			expect($sql[4])->toBe('DELETE FROM plugin_intropage_panel_render_cache WHERE panel_data_id = ?');
			expect($writes[4]['params'])->toBe(['41']);
		}

		expect(end($sql))->toBe('DELETE FROM plugin_intropage_panel_data WHERE id = ?');
		expect(end($writes)['params'])->toBe(['41']);
		expect($writes)->toHaveCount($cache ? 6 : 5);
	})->with(['with the render cache' => [true], 'without the render cache' => [false]]);

	it('changes nothing once the shared row is gone, for panels already per-user, or without the Intropage tables', function ($existing, $tables) {
		$GLOBALS['__test_intropage']['existing'] = [$existing];

		mactrack_test_queue_return_for('db_table_exists', 'plugin_intropage_panel_dashboard', $tables);

		mactrack_intropage_sync();

		$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		});

		expect($writes)->toBe([]);
		expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(cacti_sizeof(mactrack_intropage_panels()));
	})->with([
		'second run'       => [['panel_id' => 'mactrack_fleet_inventory', 'level' => 0, 'enabled' => 1], true],
		'already per-user' => [['panel_id' => 'mactrack_fleet_inventory', 'level' => 1, 'enabled' => 1], true],
		'older Intropage'  => [['panel_id' => 'mactrack_fleet_inventory', 'level' => 0, 'enabled' => 1], false],
	]);
	it('leaves the fingerprint unsaved without the placement table and saves it once a later sync can move the rows', function () {
		$GLOBALS['__test_intropage']['existing'] = [['panel_id' => 'mactrack_fleet_inventory', 'level' => 0, 'enabled' => 1]];

		mactrack_test_queue_return_for('db_table_exists', 'plugin_intropage_panel_dashboard', false);

		mactrack_intropage_sync();

		expect($GLOBALS['__test_config_options'])->not->toHaveKey('mactrack_intropage_sync');
		expect($GLOBALS['__test_cacti_log'][0])->toBe('WARNING: Unable to move the shared Intropage result of mactrack_fleet_inventory to per-user rows; retrying on the next sync');

		$GLOBALS['__test_matched_returns'] = [];

		mactrack_intropage_sync();

		expect($GLOBALS['__test_config_options']['mactrack_intropage_sync'])->toBe(mactrack_intropage_hash(mactrack_intropage_panels()));
	});

	it('leaves the fingerprint unsaved when a write fails and retries the move once the panel is already per-user', function ($failing) {
		$GLOBALS['__test_intropage']['existing'] = [['panel_id' => 'mactrack_fleet_vendors', 'level' => 0, 'enabled' => 1]];

		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT * FROM plugin_intropage_panel_data', [['id' => '51', 'user_id' => '0', 'priority' => '2', 'refresh_interval' => '300']]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT DISTINCT user_id', [['user_id' => '8']]);
		mactrack_test_queue_return_for('db_execute_prepared', $failing, false);
		$GLOBALS['__test_insert_id'] = 95;

		mactrack_intropage_sync();

		// The shared result row (stubbed for every panel) could not be moved for any of them.
		expect($GLOBALS['__test_config_options'])->not->toHaveKey('mactrack_intropage_sync');
		expect(cacti_sizeof($GLOBALS['__test_cacti_log']))->toBe(cacti_sizeof(mactrack_intropage_panels()));

		// The registration now carries the new level; the move still runs and finishes.
		$GLOBALS['__test_intropage']['existing']                    = [['panel_id' => 'mactrack_fleet_vendors', 'level' => 1, 'enabled' => 1]];
		$GLOBALS['__test_matched_returns']['db_execute_prepared']   = [];
		$GLOBALS['__test_db_calls']                                 = [];

		mactrack_intropage_sync();

		$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));

		expect($sql)->toContain('DELETE FROM plugin_intropage_panel_data');
		expect($GLOBALS['__test_config_options']['mactrack_intropage_sync'])->toBe(mactrack_intropage_hash(mactrack_intropage_panels()));

		unset($GLOBALS['__test_insert_id']);
	})->with([
		'new row insert'    => ['INSERT INTO plugin_intropage_panel_data'],
		'placement move'    => ['UPDATE IGNORE plugin_intropage_panel_dashboard'],
		'placement cleanup' => ['DELETE FROM plugin_intropage_panel_dashboard'],
		'render cache'      => ['DELETE FROM plugin_intropage_panel_render_cache'],
		'shared row'        => ['DELETE FROM plugin_intropage_panel_data WHERE id'],
	]);

	it('treats a missing new row id as a failed move', function () {
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT * FROM plugin_intropage_panel_data', [['id' => '61', 'refresh_interval' => '300']]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SELECT DISTINCT user_id', [['user_id' => '4']]);
		mactrack_test_queue_return('db_fetch_insert_id', 0);
		mactrack_test_queue_return('db_fetch_insert_id', 66);

		expect(mactrack_intropage_migrate_system_rows('mactrack_fleet_macwatch'))->toBeFalse();
		expect(mactrack_intropage_migrate_system_rows('mactrack_fleet_macwatch'))->toBeTrue();
	});

	it('has nothing to move without the panel data table', function () {
		mactrack_test_queue_return_for('db_table_exists', 'plugin_intropage_panel_data', false);

		expect(mactrack_intropage_migrate_system_rows('mactrack_fleet_macwatch'))->toBeTrue();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('keeps a panel an administrator disabled in Intropage disabled', function () {
		$GLOBALS['__test_intropage']['existing'] = [['panel_id' => 'mactrack_fleet_macwatch', 'level' => 1, 'enabled' => '0']];

		mactrack_intropage_sync();

		$panels = array_column($GLOBALS['__test_intropage']['panels'], 'enabled', 'panel_id');

		expect($panels['mactrack_fleet_macwatch'])->toBeFalse();
		expect($panels['mactrack_fleet_inventory'])->toBeTrue();
	});

	it('logs a failed registration and keeps the fingerprint unset so the poller retries', function ($errors, $message) {
		$GLOBALS['__test_intropage']['errors'] = ['mactrack_fleet_vendors' => $errors];

		mactrack_intropage_sync();

		expect($GLOBALS['__test_config_options'])->not->toHaveKey('mactrack_intropage_sync');
		expect($GLOBALS['__test_cacti_log'])->toBe(['WARNING: Unable to register Intropage panel mactrack_fleet_vendors: ' . $message]);
	})->with([
		'validation errors' => [['The \'name\' attribute is required.'], 'The \'name\' attribute is required.'],
		'other failure'     => [false, 'unknown error'],
	]);

	it('fingerprints the plugin version with the definitions', function () {
		require_once __DIR__ . '/../../setup.php';

		$panels = mactrack_intropage_panels();

		expect(mactrack_intropage_hash($panels))->toBe(hash('sha256', json_encode($panels) . plugin_mactrack_version()['version']));
	});
});

describe('panel stylesheet', function () {
	it('links the scoped panel stylesheet under url_path with a version cache-buster', function () {
		require_once __DIR__ . '/../../setup.php';

		$saved                          = $GLOBALS['config']['url_path'];
		$GLOBALS['config']['url_path']  = '/monitor/';

		$link = mactrack_intropage_css_link();

		$GLOBALS['config']['url_path'] = $saved;

		expect($link)->toBe("<link rel='stylesheet' href='/monitor/plugins/mactrack/css/intropage.css?v=" . plugin_mactrack_version()['version'] . "'>");
	});

	it('scopes every rule in the linked stylesheet to a MacTrack class', function () {
		$css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(__DIR__ . '/../../css/intropage.css'));

		preg_match_all('/([^{}]+)\{/', $css, $matches);

		expect($matches[1])->not->toBeEmpty();

		foreach ($matches[1] as $selectors) {
			foreach (explode(',', $selectors) as $selector) {
				expect(trim($selector))->toMatch('/^\.mtdash/');
			}
		}
	});
});

describe('unregister', function () {
	it('withdraws every MacTrack panel and forgets the fingerprint', function () {
		mactrack_intropage_test_declare_api();

		mactrack_intropage_unregister();

		expect($GLOBALS['__test_intropage']['unregistered_plugin'])->toBe(['mactrack']);
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toBe('DELETE FROM settings WHERE name = ?');
		expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(['mactrack_intropage_sync']);
	});
});

describe('update', function () {
	it('renders the card body fleet-wide with the card severity as the alarm', function () {
		mactrack_intropage_test_grant_realm();
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', ['enabled' => 4, 'up' => 3, 'down' => 1]);

		mactrack_intropage_update(['id' => 9, 'panel_id' => 'mactrack_fleet_device_status', 'vars' => ['site' => [201]]], 7);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect($saved['user_id'])->toBe(7);
		expect($saved['panel']['id'])->toBe(9);
		expect($saved['panel']['alarm'])->toBe('red');
		expect($saved['panel']['data'])->toStartWith(mactrack_intropage_css_link() . '<div class="mtdashBars">');
		expect(substr_count($saved['panel']['data'], '<link'))->toBe(1);
		expect($saved['panel']['data'])->not->toContain('ccCard');
		expect($GLOBALS['__test_db_calls'][1]['params'])->toBe([201, 201]);
	});

	it('scopes a site-aware panel by the site variable as a numeric_list array or a string comma list', function ($site, $params) {
		mactrack_intropage_test_grant_realm();

		mactrack_intropage_update(['id' => 6, 'panel_id' => 'mactrack_fleet_address_totals', 'vars' => ['site' => $site]], 7);

		expect($GLOBALS['__test_db_calls'][1]['params'])->toBe($params);
		expect($GLOBALS['__test_db_calls'][1]['sql'])->toContain('d.host_id NOT IN (');
	})->with([
		'numeric_list array' => [[0, 203, 204], [203, 204, 203, 204]],
		'string comma list'  => ['205,0', [205, 205]],
	]);

	it('ignores the site variable on panels that are not site-aware', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'FROM plugin_realms', '12');

		mactrack_intropage_update(['id' => 3, 'panel_id' => 'mactrack_fleet_table_sizes', 'vars' => ['site' => '5']], 7);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect($GLOBALS['__test_realm_calls'])->toBe([[112, 7]]);
		expect($saved['user_id'])->toBe(7);
		expect($saved['panel']['alarm'])->toBe('grey');
		expect($saved['panel']['data'])->toContain('No table statistics available.');
	});

	it('shows a grey permission notice to a user without the Mactrack Viewer realm', function ($realm, $allowed) {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'FROM plugin_realms', $realm);
		mactrack_test_queue_return('is_realm_allowed', $allowed);

		mactrack_intropage_update(['id' => 7, 'panel_id' => 'mactrack_fleet_scan_runtimes'], 9);

		$saved = $GLOBALS['__test_intropage']['saved'][0];
		$calls = array_column($GLOBALS['__test_db_calls'], 'sql');

		expect($saved['user_id'])->toBe(9);
		expect($saved['panel']['alarm'])->toBe('grey');
		expect($saved['panel']['data'])->toBe('<p>You do not have permission to view the MacTrack Dashboard.</p>');
		expect(implode(' ', $calls))->not->toContain('mac_track_devices');
		expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(['mactrack', 'mactrack_view_dashboard.php']);
	})->with([
		'realm denied'     => ['12', false],
		'realm not found'  => ['', true],
	]);

	it('refuses user 0 with the permission notice and reads no fleet data', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'FROM plugin_realms', '12');

		mactrack_intropage_update(['id' => 2, 'panel_id' => 'mactrack_fleet_device_status', 'vars' => ['site' => '-1']], 0);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect($saved['user_id'])->toBe(0);
		expect($saved['panel']['alarm'])->toBe('grey');
		expect($saved['panel']['data'])->toBe('<p>You do not have permission to view the MacTrack Dashboard.</p>');
		expect(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toContain('mac_track_devices');
		expect($GLOBALS['__test_realm_calls'])->toBe([]);
	});

	it('renders a notice for a panel id it does not know', function ($panel_id) {
		mactrack_intropage_update(['id' => 4, 'panel_id' => $panel_id], 0);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect($saved['panel']['alarm'])->toBe('grey');
		expect($saved['panel']['data'])->toContain('no longer available');
	})->with([['mactrack_fleet_retired'], ['other_fleet_inventory']]);

	it('falls back to a short notice when the card is too large for the panel', function () {
		mactrack_intropage_test_grant_realm();
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'AS devices', []);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'dt.vendor AS vendor', [
			['vendor' => str_repeat('v', MACTRACK_INTROPAGE_MAX_BYTES), 'devices' => 1],
		]);

		mactrack_intropage_update(['id' => 5, 'panel_id' => 'mactrack_fleet_vendors', 'vars' => ['site' => '202']], 7);

		$saved = $GLOBALS['__test_intropage']['saved'][0];

		expect(strlen($saved['panel']['data']))->toBeLessThan(MACTRACK_INTROPAGE_MAX_BYTES);
		expect($saved['panel']['data'])->toContain('Open the MacTrack Dashboard');
		expect(substr_count($saved['panel']['data'], '<link'))->toBe(1);
	});
});

describe('row budget', function () {
	it('scales the user line count by the panel height', function ($height, $lines) {
		mactrack_intropage_test_declare_api();

		$GLOBALS['__test_intropage']['lines'] = 4;

		expect(mactrack_intropage_lines(['height' => $height], 7))->toBe($lines);
		expect($GLOBALS['__test_intropage']['lines_user'])->toBe(7);
	})->with([
		'normal'  => ['normal', 4],
		'double'  => ['double', 8],
		'triple'  => ['triple', 12],
		'missing' => [null, 4],
	]);

	it('fits a table panel at normal height and links the rest from the dashboard', function () {
		mactrack_intropage_test_declare_api();

		$tables = [];

		for ($i = 1; $i <= 12; $i++) {
			$tables[] = ['name' => 'mac_track_t' . $i, 'rows' => $i, 'bytes' => 1024 * $i];
		}

		mactrack_intropage_test_grant_realm();
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'information_schema.TABLES', $tables);

		mactrack_intropage_update(['id' => 8, 'panel_id' => 'mactrack_fleet_table_sizes', 'height' => 'normal'], 7);

		$data = $GLOBALS['__test_intropage']['saved'][0]['panel']['data'];

		// Header + 3 data rows + the "+N more" line = 5 rows.
		expect(substr_count($data, '<tr>'))->toBe(4);
		expect($data)->toContain('<div class="mtdashMore"><a href="/cacti/plugins/mactrack/mactrack_view_dashboard.php">+9 more</a></div>');
		expect(substr_count($data, 'mtdashMore'))->toBe(1);
	});
});
