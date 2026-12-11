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
 * MacTrack Dashboard card rendering, shared by mactrack_view_dashboard.php and
 * the Intropage panels in includes/intropage.php. Nothing here reads the
 * session user or prints directly, so the poller can render a card too.
 */

/**
 * The dashboard's card catalogue: each key maps to a title, a grid column
 * span (out of 8), whether the card can expand to show extra detail and
 * whether its data follows the Cacti Site filter.
 *
 * @return array<string, array{title: string, span: int, expandable: bool, site: bool}> Ordered map of card key => definition.
 */
function mactrack_dashboard_card_meta(): array {
	return [
		'inventory'      => ['title' => __('Inventory', 'mactrack'),                'span' => 2, 'expandable' => false, 'site' => true],
		'device_status'  => ['title' => __('Device status', 'mactrack'),            'span' => 2, 'expandable' => false, 'site' => true],
		'address_totals' => ['title' => __('Address and port totals', 'mactrack'),  'span' => 2, 'expandable' => false, 'site' => true],
		'settings'       => ['title' => __('Collection settings', 'mactrack'),      'span' => 2, 'expandable' => false, 'site' => false],
		'scan_runtimes'  => ['title' => __('Scan runtimes', 'mactrack'),            'span' => 4, 'expandable' => true,  'site' => false],
		'table_sizes'    => ['title' => __('Table sizes', 'mactrack'),              'span' => 4, 'expandable' => true,  'site' => false],
		'macwatch'       => ['title' => __('MacWatch activity', 'mactrack'),        'span' => 2, 'expandable' => false, 'site' => false],
		'vendors'        => ['title' => __('Vendors', 'mactrack'),                  'span' => 2, 'expandable' => true,  'site' => true],
	];
}

/**
 * The card keys available in this environment, in default order.
 *
 * @return string[]
 */
function mactrack_dashboard_available_cards(): array {
	return array_keys(mactrack_dashboard_card_meta());
}

/**
 * Normalizes a Cacti Site filter value to a sorted list of unique site ids.
 *
 * '-1' or an empty value means All Sites and yields an empty list, 0 means
 * No Site and a positive number is a Cacti site id. Values may be combined as
 * a comma list ('3,7,0') or an array; anything that is not a non-negative
 * number is dropped.
 *
 * @param mixed $value The raw filter value (comma string, array or scalar).
 *
 * @return int[] The site ids, or [] for All Sites.
 */
function mactrack_dashboard_normalize_sites($value): array {
	$parts = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
	$sites = [];

	foreach ($parts as $part) {
		$part = is_scalar($part) ? trim((string) $part) : '';

		if ($part === '' || !is_numeric($part)) {
			continue;
		}

		$id = (int) $part;

		if ($id === -1) {
			return [];
		}

		if ($id >= 0) {
			$sites[$id] = $id;
		}
	}

	sort($sites);

	return $sites;
}

/**
 * Builds the SQL condition that limits MacTrack devices to the selected Cacti
 * sites through the device's linked Cacti host (mac_track_devices.host_id).
 *
 * No Site (0) matches devices that are not linked to a Cacti host, whose host
 * no longer exists, or whose host has no site or a site that no longer exists.
 *
 * @param int[]  $sites Normalized site ids; [] means All Sites.
 * @param string $alias The mac_track_devices table alias.
 *
 * @return array{0: string, 1: int[]} The parenthesized condition ('' for All Sites) and its parameters.
 */
function mactrack_dashboard_site_where(array $sites, string $alias = 'd'): array {
	if (!cacti_sizeof($sites)) {
		return ['', []];
	}

	$ids     = array_values(array_filter($sites, function ($id) {
		return $id > 0;
	}));
	$clauses = [];

	if (cacti_sizeof($ids)) {
		$clauses[] = $alias . '.host_id IN (SELECT h.id FROM host AS h WHERE h.site_id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . '))';
	}

	if (in_array(0, $sites, true)) {
		$clauses[] = $alias . '.host_id NOT IN (SELECT h.id FROM host AS h INNER JOIN sites AS s ON s.id = h.site_id)';
	}

	return ['(' . implode(' OR ', $clauses) . ')', $ids];
}

/**
 * The Cacti sites offered by the dashboard's Site filter.
 *
 * @return array<int, array{id: int|string, name: string}> Site rows ordered by name.
 */
function mactrack_dashboard_sites(): array {
	$rows = db_fetch_assoc_prepared('SELECT id, name
		FROM sites
		ORDER BY name',
		[]);

	return is_array($rows) ? $rows : [];
}

/**
 * Resolves the dashboard's Site filter for this request. A posted 'site'
 * value is validated as a numeric list and remembered for the user; without
 * one the user's remembered selection applies.
 *
 * @return int[] Normalized site ids; [] means All Sites.
 */
function mactrack_dashboard_requested_sites(): array {
	if (isset_request_var('site')) {
		$sites = mactrack_dashboard_normalize_sites(get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST));

		set_user_setting('mactrack_dashboard_site', cacti_sizeof($sites) ? implode(',', $sites) : '-1');

		return $sites;
	}

	return mactrack_dashboard_normalize_sites(read_user_setting('mactrack_dashboard_site', '-1'));
}

/**
 * The widget class for the Site filter: Cacti core's select2 "N selected"
 * multi-select (select2-multi-count, initialized by core layout.js) when the
 * core ships select2, otherwise jquery.multiselect.
 *
 * @return string select2-multi-count or multiselect.
 *
 * @global array $config Cacti global configuration array; used for base_path.
 */
function mactrack_dashboard_site_widget_class(): string {
	global $config;

	return file_exists($config['base_path'] . '/include/js/select2.js') ? 'select2-multi-count' : 'multiselect';
}

/**
 * Renders the dashboard's multi-select Cacti Site filter: All Sites (-1)
 * first, then No Site (0) and every Cacti site. All Sites is selected when no
 * site is; js/mactrack_dashboard.js keeps it exclusive of the other options.
 *
 * @param int[] $selected Normalized site ids currently selected; [] means All Sites.
 *
 * @return string The label and select markup.
 */
function mactrack_dashboard_site_filter(array $selected): string {
	$html = '<label class="ccToolbarLabel" for="site">' . __esc('Site', 'mactrack') . '</label>'
		. '<select id="site" class="mactrackSiteFilter ' . mactrack_dashboard_site_widget_class() . '" multiple'
		. ' data-select-all-value="-1"'
		. ' data-select-all-text="' . __esc('All Sites', 'mactrack') . '"'
		. ' data-select-zero-value="0"'
		. ' data-select-zero-text="' . __esc('No Site', 'mactrack') . '"'
		. ' data-select-count-text="' . __esc('Selected', 'mactrack') . '"'
		. ' data-selected-text="' . __esc('# Selected', 'mactrack') . '">';

	$html .= '<option value="-1"' . (cacti_sizeof($selected) ? '' : ' selected') . '>' . __esc('All Sites', 'mactrack') . '</option>';
	$html .= '<option value="0"' . (in_array(0, $selected, true) ? ' selected' : '') . '>' . __esc('No Site', 'mactrack') . '</option>';

	foreach (mactrack_dashboard_sites() as $site) {
		$id    = (int) $site['id'];
		$html .= '<option value="' . $id . '"' . (in_array($id, $selected, true) ? ' selected' : '') . '>' . html_escape($site['name']) . '</option>';
	}

	return $html . '</select>';
}

/**
 * Formats an integer for display with thousands separators.
 *
 * @param mixed $value The raw value.
 *
 * @return string The formatted count.
 */
function mactrack_dashboard_count($value): string {
	return number_format((float) $value, 0);
}

/**
 * Formats a byte count into a human-readable size (KB/MB/GB).
 *
 * @param mixed $bytes The raw byte count.
 *
 * @return string The formatted size.
 */
function mactrack_dashboard_bytes($bytes): string {
	$bytes = (float) $bytes;
	$units = ['B', 'KB', 'MB', 'GB', 'TB'];
	$i     = 0;

	while ($bytes >= 1024 && $i < count($units) - 1) {
		$bytes /= 1024;
		$i++;
	}

	return round($bytes, $i < 2 ? 0 : 1) . ' ' . $units[$i];
}

/**
 * Formats a duration in seconds as a compact human string.
 *
 * @param mixed $seconds The raw seconds.
 *
 * @return string The formatted duration.
 */
function mactrack_dashboard_seconds($seconds): string {
	$seconds = (int) $seconds;

	if ($seconds <= 0) {
		return '0s';
	}

	if ($seconds < 60) {
		return $seconds . 's';
	}

	$minutes = intdiv($seconds, 60);
	$rest    = $seconds % 60;

	if ($minutes < 60) {
		return $minutes . 'm ' . $rest . 's';
	}

	$hours   = intdiv($minutes, 60);
	$minutes = $minutes % 60;

	return $hours . 'h ' . $minutes . 'm';
}

/**
 * Formats a timestamp for display, or a dash when empty.
 *
 * @param mixed $value The raw timestamp.
 *
 * @return string The formatted time, or '—' when empty.
 */
function mactrack_dashboard_time($value): string {
	$value = (string) $value;

	if ($value === '' || $value === '0000-00-00 00:00:00') {
		return '—';
	}

	return $value;
}

/**
 * Builds a two-column key/value table row for a card body.
 *
 * @param string $label The row label.
 * @param string $value The already-formatted value.
 *
 * @return string The <tr> markup.
 */
function mactrack_dashboard_kv_row($label, $value): string {
	return '<tr><th class="mtdashKvLabel">' . html_escape($label) . '</th><td>' . html_escape($value) . '</td></tr>';
}

/**
 * Builds a labelled proportion bar for a card body.
 *
 * @param string $label The bar label.
 * @param int    $value The value represented.
 * @param int    $max   The maximum (full-width) value.
 * @param string $state Severity class suffix (up/warn/down/none).
 *
 * @return string The bar markup.
 */
function mactrack_dashboard_bar($label, $value, $max, $state = 'none'): string {
	$pct = ($max > 0) ? max(0, min(100, round(($value / $max) * 100))) : 0;

	return '<div class="mtdashBarRow">'
		. '<div class="mtdashBarHead"><span>' . html_escape($label) . '</span><span>' . html_escape(mactrack_dashboard_count($value)) . '</span></div>'
		. '<div class="mtdashBar"><span class="mtdashBarFill mtdash-' . html_escape($state) . '" style="width:' . $pct . '%"></span></div>'
		. '</div>';
}

/**
 * Request-scoped device/site/address aggregate counts for the selected sites.
 * Device types and OUI entries are catalogues and are always counted in full.
 *
 * @param int[] $sites Normalized site ids; [] means All Sites.
 *
 * @return array<string, int> The aggregate counts.
 */
function mactrack_dashboard_counts(array $sites = []): array {
	static $cache = [];

	$cache_key = implode(',', $sites);

	if (isset($cache[$cache_key])) {
		return $cache[$cache_key];
	}

	[$where, $params] = mactrack_dashboard_site_where($sites, 'd');

	if ($where === '') {
		$sites_sql      = '(SELECT COUNT(*) FROM mac_track_sites)';
		$interfaces_sql = '(SELECT COUNT(*) FROM mac_track_interfaces)';
		$sql_where      = '';
		$sql_params     = [];
	} else {
		[$inner_where]  = mactrack_dashboard_site_where($sites, 'di');
		$sites_sql      = 'COUNT(DISTINCT d.site_id)';
		$interfaces_sql = '(SELECT COUNT(*) FROM mac_track_interfaces AS i INNER JOIN mac_track_devices AS di ON di.device_id = i.device_id WHERE ' . $inner_where . ')';
		$sql_where      = 'WHERE ' . $where;
		$sql_params     = array_merge($params, $params);
	}

	$row = db_fetch_row_prepared('SELECT
		COUNT(*) AS devices,
		SUM(d.disabled = "") AS enabled,
		SUM(d.disabled = "on") AS disabled,
		SUM(d.disabled = "" AND d.snmp_status = 3) AS up,
		SUM(d.disabled = "" AND d.snmp_status = 1) AS down,
		SUM(d.disabled = "" AND d.snmp_status = 0) AS unknown,
		SUM(d.disabled = "" AND d.snmp_status = 4) AS error,
		SUM(d.ports_total) AS ports_total,
		SUM(d.ports_active) AS ports_active,
		SUM(d.ports_trunk) AS ports_trunk,
		SUM(d.macs_active) AS macs_active,
		SUM(d.ips_total) AS ips_total,
		' . $sites_sql . ' AS sites,
		(SELECT COUNT(*) FROM mac_track_device_types) AS device_types,
		' . $interfaces_sql . ' AS interfaces,
		(SELECT COUNT(*) FROM mac_track_oui_database) AS oui
		FROM mac_track_devices AS d
		' . $sql_where,
		$sql_params);

	$cache[$cache_key] = array_map('intval', is_array($row) ? $row : []);

	return $cache[$cache_key];
}

/**
 * The severity a card's data represents, used for the Intropage alarm color.
 * Only Device status carries a severity; the other cards are informational.
 *
 * @param string $key   The card key.
 * @param int[]  $sites Normalized site ids; [] means All Sites.
 *
 * @return string One of down, warn, up or none.
 */
function mactrack_dashboard_card_state(string $key, array $sites = []): string {
	if ($key !== 'device_status') {
		return 'none';
	}

	$c = mactrack_dashboard_counts($sites);

	if (($c['down'] ?? 0) + ($c['error'] ?? 0) > 0) {
		return 'down';
	}

	if (($c['unknown'] ?? 0) > 0) {
		return 'warn';
	}

	return ($c['up'] ?? 0) > 0 ? 'up' : 'none';
}

/**
 * A key/value table section for a card body.
 *
 * @param string[] $rows The <tr> rows from mactrack_dashboard_kv_row().
 *
 * @return array{open: string, close: string, rows: string[], overhead: int, empty: bool}
 */
function mactrack_dashboard_kv_section(array $rows): array {
	return ['open' => '<table class="mtdashTable mtdashKv"><tbody>', 'close' => '</tbody></table>', 'rows' => $rows, 'overhead' => 0, 'empty' => false];
}

/**
 * A data table section for a card body: a header row plus data rows, or a
 * single placeholder row when there is no data.
 *
 * @param string[] $headings The escaped column headings.
 * @param string[] $rows     The <tr> data rows.
 * @param string   $empty    The escaped placeholder shown without data.
 *
 * @return array{open: string, close: string, rows: string[], overhead: int, empty: bool}
 */
function mactrack_dashboard_table_section(array $headings, array $rows, string $empty): array {
	$open     = '<table class="mtdashTable"><thead><tr><th>' . implode('</th><th>', $headings) . '</th></tr></thead><tbody>';
	$is_empty = !cacti_sizeof($rows);

	if ($is_empty) {
		$rows = ['<tr><td colspan="' . cacti_sizeof($headings) . '" class="mtdashEmpty">' . $empty . '</td></tr>'];
	}

	return ['open' => $open, 'close' => '</tbody></table>', 'rows' => $rows, 'overhead' => 1, 'empty' => $is_empty];
}

/**
 * Renders a card body's sections, optionally within a row budget.
 *
 * Without a limit every section is rendered in full, as on the MacTrack
 * Dashboard. With one, every table, key/value and bar row counts as one line;
 * later (secondary) sections are cut first, the first section keeps at least
 * one data row, and a single "+N more" line linking to the dashboard reports
 * what was left out.
 *
 * @param array<int, array{open: string, close: string, rows: string[], overhead: int, empty: bool}> $sections The sections in priority order.
 * @param int|null                                                                                   $limit    The row budget, or null for no limit.
 *
 * @return string The card body HTML.
 */
function mactrack_dashboard_render_sections(array $sections, ?int $limit = null): string {
	global $config;

	$total = 0;

	foreach ($sections as $section) {
		$total += $section['overhead'] + cacti_sizeof($section['rows']);
	}

	$fits   = $limit === null || $total <= $limit;
	$avail  = $fits ? $total : max(0, $limit - 1);
	$hidden = 0;
	$html   = '';

	foreach ($sections as $i => $section) {
		$count = cacti_sizeof($section['rows']);
		$shown = min($count, $avail - $section['overhead']);

		if ($i === 0) {
			$shown = max(1, $shown);
		}

		$hidden += $section['empty'] ? 0 : $count - max(0, $shown);

		if ($shown < 1) {
			continue;
		}

		$html .= $section['open'] . implode('', array_slice($section['rows'], 0, $shown)) . $section['close'];
		$avail = max(0, $avail - $section['overhead'] - $shown);
	}

	if ($hidden > 0) {
		$html .= '<div class="mtdashMore"><a href="' . html_escape($config['url_path'] . 'plugins/mactrack/mactrack_view_dashboard.php') . '">' . html_escape(__('+%s more', $hidden, 'mactrack')) . '</a></div>';
	}

	return $html;
}

/**
 * Renders the inner HTML body for a single dashboard card.
 *
 * @param string   $key   The card key.
 * @param int[]    $sites Normalized Cacti site ids; [] means All Sites. Cards
 *                        that are not site-aware ignore it.
 * @param int|null $limit The row budget (Intropage panels), or null for the
 *                        full body shown on the MacTrack Dashboard.
 *
 * @return string The card body HTML.
 */
function mactrack_dashboard_card_body(string $key, array $sites = [], ?int $limit = null): string {
	$sections = [];

	switch ($key) {
		case 'inventory':
			$c          = mactrack_dashboard_counts($sites);
			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('Sites', 'mactrack'), mactrack_dashboard_count($c['sites'] ?? 0)),
				mactrack_dashboard_kv_row(__('Devices', 'mactrack'), mactrack_dashboard_count($c['devices'] ?? 0)),
				mactrack_dashboard_kv_row(__('Enabled devices', 'mactrack'), mactrack_dashboard_count($c['enabled'] ?? 0)),
				mactrack_dashboard_kv_row(__('Disabled devices', 'mactrack'), mactrack_dashboard_count($c['disabled'] ?? 0)),
				mactrack_dashboard_kv_row(__('Device types', 'mactrack'), mactrack_dashboard_count($c['device_types'] ?? 0)),
				mactrack_dashboard_kv_row(__('Interfaces tracked', 'mactrack'), mactrack_dashboard_count($c['interfaces'] ?? 0)),
			]);

			break;
		case 'device_status':
			$c          = mactrack_dashboard_counts($sites);
			$max        = max(1, (int) ($c['enabled'] ?? 0));
			$sections[] = ['open' => '<div class="mtdashBars">', 'close' => '</div>', 'overhead' => 0, 'empty' => false, 'rows' => [
				mactrack_dashboard_bar(__('Up', 'mactrack'), (int) ($c['up'] ?? 0), $max, 'up'),
				mactrack_dashboard_bar(__('Down', 'mactrack'), (int) ($c['down'] ?? 0), $max, 'down'),
				mactrack_dashboard_bar(__('Unknown', 'mactrack'), (int) ($c['unknown'] ?? 0), $max, 'warn'),
				mactrack_dashboard_bar(__('Error', 'mactrack'), (int) ($c['error'] ?? 0), $max, 'warn'),
				mactrack_dashboard_bar(__('Disabled', 'mactrack'), (int) ($c['disabled'] ?? 0), max(1, (int) ($c['devices'] ?? 1)), 'none'),
			]];

			break;
		case 'address_totals':
			$c          = mactrack_dashboard_counts($sites);
			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('Active MACs', 'mactrack'), mactrack_dashboard_count($c['macs_active'] ?? 0)),
				mactrack_dashboard_kv_row(__('IP addresses', 'mactrack'), mactrack_dashboard_count($c['ips_total'] ?? 0)),
				mactrack_dashboard_kv_row(__('Total ports', 'mactrack'), mactrack_dashboard_count($c['ports_total'] ?? 0)),
				mactrack_dashboard_kv_row(__('Active ports', 'mactrack'), mactrack_dashboard_count($c['ports_active'] ?? 0)),
				mactrack_dashboard_kv_row(__('Trunk ports', 'mactrack'), mactrack_dashboard_count($c['ports_trunk'] ?? 0)),
				mactrack_dashboard_kv_row(__('Unique OUI vendors', 'mactrack'), mactrack_dashboard_count($c['oui'] ?? 0)),
			]);

			break;
		case 'settings':
			$frequency  = read_config_option('mt_collection_timing');
			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('Scanning frequency', 'mactrack'), $frequency === 'disabled' || $frequency === '' ? __('Disabled', 'mactrack') : $frequency . ' ' . __('minutes', 'mactrack')),
				mactrack_dashboard_kv_row(__('Concurrent processes', 'mactrack'), (string) (read_config_option('mt_processes') ?: '—')),
				mactrack_dashboard_kv_row(__('Scanner max runtime', 'mactrack'), (read_config_option('mt_script_runtime') ?: '—') . ' ' . __('minutes', 'mactrack')),
				mactrack_dashboard_kv_row(__('MAC retention', 'mactrack'), (read_config_option('mt_data_retention') ?: '—') . ' ' . __('days', 'mactrack')),
				mactrack_dashboard_kv_row(__('IP retention', 'mactrack'), (read_config_option('mt_data_retention_ip') ?: '—') . ' ' . __('days', 'mactrack')),
				mactrack_dashboard_kv_row(__('Reverse DNS', 'mactrack'), read_config_option('mt_reverse_dns') != '' ? __('Enabled', 'mactrack') : __('Disabled', 'mactrack')),
			]);

			break;
		case 'scan_runtimes':
			$run = db_fetch_row_prepared('SELECT
				MAX(last_rundate) AS last_scan,
				AVG(last_runduration) AS avg_dur,
				MAX(last_runduration) AS max_dur,
				SUM(last_rundate >= DATE_SUB(NOW(), INTERVAL 1 HOUR)) AS last_hour
				FROM mac_track_devices
				WHERE disabled = ""',
				[]);

			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('Most recent scan', 'mactrack'), mactrack_dashboard_time($run['last_scan'] ?? '')),
				mactrack_dashboard_kv_row(__('Average duration', 'mactrack'), mactrack_dashboard_seconds($run['avg_dur'] ?? 0)),
				mactrack_dashboard_kv_row(__('Longest duration', 'mactrack'), mactrack_dashboard_seconds($run['max_dur'] ?? 0)),
				mactrack_dashboard_kv_row(__('Scanned in last hour', 'mactrack'), mactrack_dashboard_count($run['last_hour'] ?? 0)),
			]);

			$slow = db_fetch_assoc_prepared('SELECT device_name, last_runduration, last_rundate
				FROM mac_track_devices
				WHERE disabled = "" AND last_runduration > 0
				ORDER BY last_runduration DESC
				LIMIT 8',
				[]);

			$rows = [];

			foreach (is_array($slow) ? $slow : [] as $d) {
				$rows[] = '<tr><th scope="row">' . html_escape($d['device_name']) . '</th><td>' . html_escape(mactrack_dashboard_seconds($d['last_runduration'])) . '</td><td>' . html_escape(mactrack_dashboard_time($d['last_rundate'])) . '</td></tr>';
			}

			$sections[] = mactrack_dashboard_table_section(
				[__esc('Slowest devices', 'mactrack'), __esc('Duration', 'mactrack'), __esc('Last scan', 'mactrack')],
				$rows,
				__esc('No scan runtimes recorded yet.', 'mactrack')
			);

			break;
		case 'table_sizes':
			$tables = db_fetch_assoc_prepared('SELECT TABLE_NAME AS name, TABLE_ROWS AS `rows`,
				(DATA_LENGTH + INDEX_LENGTH) AS bytes
				FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE "mac\\_track%"
				ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC
				LIMIT 12',
				[]);

			$tables = is_array($tables) ? $tables : [];
			$rows   = [];
			$max    = 1;

			foreach ($tables as $t) {
				$max = max($max, (int) $t['bytes']);
			}

			foreach ($tables as $t) {
				$pct    = round(((int) $t['bytes'] / $max) * 100);
				$rows[] = '<tr><th scope="row">' . html_escape($t['name']) . '</th>'
					. '<td>' . html_escape(mactrack_dashboard_count($t['rows'])) . '</td>'
					. '<td><div class="mtdashInlineBar"><span class="mtdashBarFill mtdash-none" style="width:' . $pct . '%"></span></div>' . html_escape(mactrack_dashboard_bytes($t['bytes'])) . '</td></tr>';
			}

			$sections[] = mactrack_dashboard_table_section(
				[__esc('Table', 'mactrack'), __esc('Rows', 'mactrack'), __esc('Size', 'mactrack')],
				$rows,
				__esc('No table statistics available.', 'mactrack')
			);

			break;
		case 'macwatch':
			$mw = db_fetch_row_prepared('SELECT COUNT(*) AS entries,
				SUM(discovered) AS discovered,
				MAX(date_last_seen) AS last_seen
				FROM mac_track_macwatch',
				[]);

			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('Watched MACs', 'mactrack'), mactrack_dashboard_count($mw['entries'] ?? 0)),
				mactrack_dashboard_kv_row(__('Discovered', 'mactrack'), mactrack_dashboard_count($mw['discovered'] ?? 0)),
				mactrack_dashboard_kv_row(__('Last match', 'mactrack'), mactrack_dashboard_time($mw['last_seen'] ?? '')),
			]);

			break;
		case 'vendors':
			$c          = mactrack_dashboard_counts($sites);
			$sections[] = mactrack_dashboard_kv_section([
				mactrack_dashboard_kv_row(__('OUI database entries', 'mactrack'), mactrack_dashboard_count($c['oui'] ?? 0)),
			]);

			[$where, $params] = mactrack_dashboard_site_where($sites, 'd');

			$top = db_fetch_assoc_prepared('SELECT dt.vendor AS vendor, COUNT(*) AS devices
				FROM mac_track_devices AS d
				INNER JOIN mac_track_device_types AS dt
				ON d.device_type_id = dt.device_type_id
				WHERE dt.vendor != ""' . ($where !== '' ? ' AND ' . $where : '') . '
				GROUP BY dt.vendor
				ORDER BY devices DESC
				LIMIT 8',
				$params);

			$rows = [];

			foreach (is_array($top) ? $top : [] as $v) {
				$rows[] = '<tr><th scope="row">' . html_escape($v['vendor']) . '</th><td>' . html_escape(mactrack_dashboard_count($v['devices'])) . '</td></tr>';
			}

			$sections[] = mactrack_dashboard_table_section(
				[__esc('Vendor', 'mactrack'), __esc('Devices', 'mactrack')],
				$rows,
				__esc('No vendor data available.', 'mactrack')
			);

			break;
	}

	return mactrack_dashboard_render_sections($sections, $limit);
}
/**
 * Renders a complete dashboard card (header + tools + body) for the given key.
 *
 * @param string $key      The card key.
 * @param bool   $expanded Whether the card starts expanded.
 * @param int[]  $sites    Normalized Cacti site ids; [] means All Sites.
 *
 * @return string The card HTML, or '' when the key is unknown.
 */
function mactrack_dashboard_render_card(string $key, bool $expanded = false, array $sites = []): string {
	$meta = mactrack_dashboard_card_meta();

	if (!isset($meta[$key])) {
		return '';
	}

	$def = $meta[$key];

	$tools = '';

	if ($def['expandable']) {
		$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'mactrack') . '" title="' . __esc('Show more', 'mactrack') . '"><i class="fa fa-chevron-down" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'mactrack') . '" title="' . __esc('Show less', 'mactrack') . '"><i class="fa fa-chevron-up" aria-hidden="true"></i></button>';
	}

	$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'mactrack') . '" title="' . __esc('Open in a dialog', 'mactrack') . '"><i class="fa fa-window-maximize" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'mactrack') . '" title="' . __esc('Refresh', 'mactrack') . '"><i class="fa fa-sync-alt" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'mactrack') . '" title="' . __esc('Remove from page', 'mactrack') . '"><i class="fa fa-times" aria-hidden="true"></i></button>';

	$classes = 'ccCard ccW' . (int) $def['span'];

	if ($def['expandable']) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '"'
		. ($def['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'mactrack') . '"><i class="fa fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($def['title']) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . mactrack_dashboard_card_body($key, $sites) . '</div>'
		. '</section>';
}
