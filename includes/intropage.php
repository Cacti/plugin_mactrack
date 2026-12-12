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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Publishes the MacTrack Dashboard cards as Intropage panels through
 * Intropage's registration API. Every call into Intropage is guarded, so
 * MacTrack keeps working when Intropage is absent or disabled.
 */

require_once(__DIR__ . '/../lib/mactrack_dashboard.php');

if (!defined('MACTRACK_INTROPAGE_MAX_BYTES')) {
	// plugin_intropage_panel_data.data is a MySQL TEXT column.
	define('MACTRACK_INTROPAGE_MAX_BYTES', 60000);
}

/**
 * The Intropage panel id prefix; the card key follows it.
 *
 * @return string
 */
function mactrack_intropage_prefix(): string {
	return 'mactrack_fleet_';
}

/**
 * The Intropage panel definitions, one per MacTrack Dashboard card.
 *
 * @return array<int, array<string, mixed>> Registration arrays for intropage_register_panel().
 */
function mactrack_intropage_panels(): array {
	$descriptions = [
		'inventory'      => __('MacTrack sites, devices, device types and tracked interfaces.', 'mactrack'),
		'device_status'  => __('MacTrack device SNMP status: up, down, unknown, error and disabled.', 'mactrack'),
		'address_totals' => __('Active MAC and IP addresses and total, active and trunk ports across MacTrack devices.', 'mactrack'),
		'settings'       => __('MacTrack scanning frequency, processes, runtime and retention settings.', 'mactrack'),
		'scan_runtimes'  => __('Most recent MacTrack scan, scan durations and the slowest devices.', 'mactrack'),
		'table_sizes'    => __('Row counts and sizes of the largest MacTrack tables.', 'mactrack'),
		'macwatch'       => __('MacWatch watched, discovered and last matched MAC addresses.', 'mactrack'),
		'vendors'        => __('OUI database entries and the vendors with the most MacTrack devices.', 'mactrack'),
	];

	$panels = [];

	foreach (mactrack_dashboard_card_meta() as $key => $def) {
		$panels[] = [
			'panel_id'     => mactrack_intropage_prefix() . $key,
			'plugin'       => 'mactrack',
			'name'         => mactrack_intropage_fit($def['title'], 30),
			'description'  => mactrack_intropage_fit($descriptions[$key] ?? '', 200),
			'class'        => 'mactrack',
			'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
			'width'        => 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'mactrack_intropage_update',
			'include_file' => 'plugins/mactrack/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => $def['site'] ? [['name' => 'site', 'type' => mactrack_intropage_site_var_type(), 'required' => false, 'default' => '-1']] : [],
		];
	}

	return $panels;
}

/**
 * Shortens a translated label to Intropage's byte limit without splitting a
 * UTF-8 character, ending it with an ellipsis when it was cut. Intropage
 * checks the limits with strlen(), so multibyte translations can exceed them.
 *
 * @param string $text  The translated label.
 * @param int    $bytes The maximum length in bytes.
 *
 * @return string
 */
function mactrack_intropage_fit(string $text, int $bytes): string {
	if (strlen($text) <= $bytes) {
		return $text;
	}

	return rtrim(mb_strcut($text, 0, $bytes - 3, 'UTF-8')) . '…';
}

/**
 * The request-variable type for the site filter: numeric_list when the
 * installed Intropage supports it, otherwise string, since older Intropage
 * versions reject a registration that declares an unknown type.
 *
 * @return string
 */
function mactrack_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * The fingerprint of the current definitions and plugin version, used to skip
 * re-registering unchanged panels on every poller run.
 *
 * @param array<int, array<string, mixed>> $panels The panel definitions.
 *
 * @return string
 */
function mactrack_intropage_hash(array $panels): string {
	return hash('sha256', (string) json_encode($panels) . mactrack_intropage_version());
}

/**
 * The installed MacTrack version, or '' when setup.php is not loaded.
 *
 * @return string
 */
function mactrack_intropage_version(): string {
	return function_exists('plugin_mactrack_version') ? (string) (plugin_mactrack_version()['version'] ?? '') : '';
}

/**
 * The stylesheet link prefixed to every panel. Intropage only loads the shared
 * Card API stylesheet, so the panels link css/intropage.css, which holds only
 * the .mtdash* rules the card bodies use.
 *
 * @return string The <link> tag.
 *
 * @global array $config Cacti global configuration array; used for url_path.
 */
function mactrack_intropage_css_link(): string {
	global $config;

	$href = $config['url_path'] . 'plugins/mactrack/css/intropage.css?v=' . rawurlencode(mactrack_intropage_version());

	return "<link rel='stylesheet' href='" . html_escape($href) . "'>";
}

/**
 * Registers (or re-registers) the MacTrack panels with Intropage when the
 * definitions changed, a registration is missing, or $force is set, and
 * withdraws panels MacTrack registered earlier that are no longer defined.
 *
 * @param bool $force Register even when the stored fingerprint matches.
 *
 * @return void
 */
function mactrack_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel') || !function_exists('intropage_get_panel_registrations')) {
		return;
	}

	$panels     = mactrack_intropage_panels();
	$hash       = mactrack_intropage_hash($panels);
	$registered = intropage_get_panel_registrations('mactrack');

	if (!$force && read_config_option('mactrack_intropage_sync') === $hash && cacti_sizeof($registered) === cacti_sizeof($panels)) {
		return;
	}

	$ok       = true;
	$existing = array_column($registered, null, 'panel_id');

	foreach ($panels as $panel) {
		$previous = $existing[$panel['panel_id']] ?? null;

		if (is_array($previous)) {
			// Keep a panel an administrator disabled in Intropage disabled.
			if (isset($previous['enabled'])) {
				$panel['enabled'] = (bool) $previous['enabled'];
			}
		}

		$result = intropage_register_panel($panel);

		// Every sync until it succeeds: a partial move of a former system panel
		// is retried even though its registration already carries the new level.
		if ($result === true && (int) $panel['level'] !== 0 && !mactrack_intropage_migrate_system_rows($panel['panel_id'])) {
			$ok = false;

			cacti_log('WARNING: Unable to move the shared Intropage result of ' . $panel['panel_id'] . ' to per-user rows; retrying on the next sync', false, 'MACTRACK');
		}

		if ($result !== true) {
			$ok = false;

			cacti_log('WARNING: Unable to register Intropage panel ' . $panel['panel_id'] . ': ' . (is_array($result) ? implode(' ', $result) : 'unknown error'), false, 'MACTRACK');
		}
	}

	$defined = array_column($panels, 'panel_id');

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $defined, true) && function_exists('intropage_unregister_panel')) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($ok) {
		set_config_option('mactrack_intropage_sync', $hash);
	}
}

/**
 * Moves a former system panel to per-user results. Intropage keeps the shared
 * user 0 result row when a panel is re-registered as PANEL_USER, and users'
 * dashboards place the panel by that row's id. Each user placing it gets a
 * result row of their own (reused when it exists), due at once so the poller
 * fills it through the realm-checked update; their placements move to it
 * keeping their order and height; then the shared row and its cached renders
 * go. A run that finds no shared row has nothing to do and succeeds.
 *
 * @param string $panel_id The panel id.
 *
 * @return bool False when the move could not finish (no placement table, or
 *              a write failed), so the caller retries on the next sync.
 */
function mactrack_intropage_migrate_system_rows(string $panel_id): bool {
	if (!db_table_exists('plugin_intropage_panel_data')) {
		return true;
	}

	if (!db_table_exists('plugin_intropage_panel_dashboard')) {
		return false;
	}

	$shared = db_fetch_assoc_prepared('SELECT *
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]);

	$shared = is_array($shared) ? $shared : [];

	if (!cacti_sizeof($shared)) {
		return true;
	}

	$own = db_fetch_assoc_prepared('SELECT id, user_id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id > 0',
		[$panel_id]);

	$own      = array_column(is_array($own) ? $own : [], 'id', 'user_id');
	$optional = array_values(array_filter(['trend_interval', 'height'], function ($column) {
		return db_column_exists('plugin_intropage_panel_data', $column);
	}));
	$cache    = db_table_exists('plugin_intropage_panel_render_cache');

	foreach ($shared as $row) {
		$users = db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > 0',
			[$row['id']]);

		foreach (is_array($users) ? $users : [] as $user) {
			$user_id = (int) $user['user_id'];

			if (!isset($own[$user_id])) {
				$refresh = (int) ($row['refresh_interval'] ?? 300);
				$columns = array_merge(['panel_id', 'user_id', 'data', 'priority', 'alarm', 'refresh_interval'], $optional);
				$params  = [$panel_id, $user_id, '', (int) ($row['priority'] ?? 0), 'grey', $refresh];

				foreach ($optional as $column) {
					$params[] = $row[$column] ?? ($column === 'height' ? 'normal' : 0);
				}

				$params[] = $refresh + 1;

				$inserted = db_execute_prepared('INSERT INTO plugin_intropage_panel_data
					(' . implode(', ', $columns) . ', last_update)
					VALUES (' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ', DATE_SUB(NOW(), INTERVAL ? SECOND))',
					$params);

				$id = $inserted ? (int) db_fetch_insert_id() : 0;

				if ($id <= 0) {
					return false;
				}

				$own[$user_id] = $id;
			}

			// IGNORE: the user may already place their own row on that dashboard.
			if (!db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[$own[$user_id], $row['id'], $user_id])) {
				return false;
			}
		}

		if (!db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?',
			[$row['id']])) {
			return false;
		}

		if ($cache && !db_execute_prepared('DELETE FROM plugin_intropage_panel_render_cache
			WHERE panel_data_id = ?',
			[$row['id']])) {
			return false;
		}

		if (!db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[$row['id']])) {
			return false;
		}
	}

	return true;
}
/**
 * Whether a user holds the Mactrack Viewer realm (the realm that protects
 * mactrack_view_dashboard.php), directly or through a user group. Works
 * without a session, so the poller can check any user.
 *
 * @param int $user_id The user to check.
 *
 * @return bool
 */
function mactrack_intropage_realm_allowed(int $user_id): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND FIND_IN_SET(?, file) > 0',
		['mactrack', 'mactrack_view_dashboard.php']);

	if ($realm <= 0 || $user_id <= 0) {
		return false;
	}

	// Plugin realms are stored in the auth tables offset by 100.
	return (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * Withdraws every MacTrack panel from Intropage and forgets the stored
 * fingerprint so a reinstall registers again.
 *
 * @return void
 */
function mactrack_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('mactrack');
	}

	db_execute_prepared('DELETE FROM settings WHERE name = ?', ['mactrack_intropage_sync']);
}

/**
 * Maps a card severity to an Intropage alarm color.
 *
 * @param string $state The card severity.
 *
 * @return string red, yellow, green or grey.
 */
function mactrack_intropage_alarm(string $state): string {
	switch ($state) {
		case 'crit':
		case 'down':
		case 'error':
			return 'red';
		case 'warn':
			return 'yellow';
		case 'ok':
		case 'up':
			return 'green';
		default:
			return 'grey';
	}
}

/**
 * The number of rows a panel body may use: Intropage's per-user "Number of
 * lines" setting scaled by the panel height, as Intropage's own panels do.
 *
 * @param array<string, mixed> $panel   The Intropage panel row.
 * @param int                  $user_id The Intropage user id.
 *
 * @return int
 */
function mactrack_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? get_panel_lines_count((string) ($panel['height'] ?? 'normal'), (int) $user_id) : 5;
}

/**
 * Intropage update callback shared by every MacTrack panel: renders the
 * matching dashboard card body for a user who holds the Mactrack Viewer
 * realm (a short notice otherwise) and stores it with save_panel_result().
 * MacTrack has no per-user device permissions, so the data is fleet-wide.
 *
 * @param array<string, mixed> $panel   The Intropage panel row merged with its definition.
 * @param int                  $user_id The Intropage user id; user 0 holds no realm and gets the notice.
 *
 * @return void
 */
function mactrack_intropage_update(array $panel, int $user_id): void {
	$prefix = mactrack_intropage_prefix();
	$key    = substr((string) ($panel['panel_id'] ?? ''), strlen($prefix));
	$meta   = mactrack_dashboard_card_meta();

	if (strpos((string) ($panel['panel_id'] ?? ''), $prefix) !== 0 || !isset($meta[$key])) {
		$panel['data']  = '<p>' . __esc('This MacTrack panel is no longer available.', 'mactrack') . '</p>';
		$panel['alarm'] = 'grey';

		save_panel_result($panel, $user_id);

		return;
	}

	if (!mactrack_intropage_realm_allowed($user_id)) {
		$panel['data']  = '<p>' . __esc('You do not have permission to view the MacTrack Dashboard.', 'mactrack') . '</p>';
		$panel['alarm'] = 'grey';

		save_panel_result($panel, $user_id);

		return;
	}

	$sites = $meta[$key]['site'] ? mactrack_dashboard_normalize_sites($panel['vars']['site'] ?? '-1') : [];
	$html  = mactrack_intropage_css_link() . mactrack_dashboard_card_body($key, $sites, mactrack_intropage_lines($panel, $user_id));

	if (strlen($html) > MACTRACK_INTROPAGE_MAX_BYTES) {
		$html = mactrack_intropage_css_link() . '<p>' . __esc('This panel has too much data to show here. Open the MacTrack Dashboard to see it.', 'mactrack') . '</p>';
	}

	$panel['data']  = $html;
	$panel['alarm'] = mactrack_intropage_alarm(mactrack_dashboard_card_state($key, $sites));

	save_panel_result($panel, $user_id);
}
