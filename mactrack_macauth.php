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

chdir('../../');
require('./include/auth.php');
require_once('./plugins/mactrack/lib/mactrack_functions.php');

$maca_actions = [
	1 => __('Delete', 'mactrack')
];

set_default_action();

switch (get_request_var('action')) {
	case 'save':
		if (!mactrack_require_post()) {
			break;
		}

		form_save();

		break;
	case 'actions':
		if (!mactrack_require_post()) {
			break;
		}

		form_actions();

		break;
	case 'edit':
		top_header();
		mactrack_maca_edit();
		bottom_footer();

		break;
	default:
		top_header();
		mactrack_maca();
		bottom_footer();

		break;
}

/* --------------------------
	The Save Function
   -------------------------- */

/**
 * Validates and saves the MAC authorization edit form's submitted
 * fields via api_mactrack_maca_save(), then redirects back to the edit
 * form for the saved (or original) mac id. Called from this script's
 * main request-dispatch switch when action=save.
 *
 * @return void
 */
function form_save(): void {
	if ((isset_request_var('save_component_maca')) && (isempty_request_var('add_dq_y'))) {
		$mac_id = api_mactrack_maca_save(get_filter_request_var('mac_id'),
			get_nfilter_request_var('mac_address'),
			get_nfilter_request_var('description'));

		header('Location: mactrack_macauth.php?action=edit&mac_id=' . (empty($mac_id) ? get_request_var('mac_id') : $mac_id));
	}
}

/* ------------------------
	The 'actions' function
   ------------------------ */

/**
 * Handles the bulk-action confirmation page/submission for the MAC
 * authorization list: on confirmed submission with selected_items set,
 * performs the requested action (currently delete) for each selected
 * entry; on first display, renders a confirmation box listing the
 * selected entries. Called from this script's main request-dispatch
 * switch when action=actions.
 *
 * @return void
 *
 * @global array $config                     Cacti global configuration
 *                                           array (declared but not
 *                                           used directly here).
 * @global array $maca_actions               Map of drp_action value =>
 *                                           action label, used for the
 *                                           bulk-actions confirmation
 *                                           display.
 * @global array $fields_mactrack_maca_edit  Reserved/declared for
 *                                           parity with other functions
 *                                           in this file; not used
 *                                           directly here.
 */
function form_actions(): void {
	global $config, $maca_actions, $fields_mactrack_maca_edit;

	// ================= input validation =================
	get_filter_request_var('drp_action');
	// ====================================================

	// if we are to save this form, instead of display it
	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_request_var('drp_action') == '1') { // Delete
				for ($i = 0; $i < cacti_sizeof($selected_items); $i++) {
					api_mactrack_maca_remove($selected_items[$i]);
				}

				// The deleted rows may have been the last of some scans.
				mactrack_scan_dates_prune_empty();
			}

			header('Location: mactrack_macauth.php');
			exit;
		}
	}

	// setup some variables
	$maca_list = '';
	$i         = 0;

	// loop through each of the mac authorization items selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$maca_info = db_fetch_cell_prepared('SELECT mac_address
				FROM mac_track_macauth
				WHERE mac_id = ?',
				[$matches[1]]);

			$maca_list .= '<li>' . html_escape($maca_info) . '</li>';
			$maca_array[$i] = $matches[1];
			$i++;
		}
	}

	top_header();

	html_start_box($maca_actions[get_request_var('drp_action')], '60%', '', '3', 'center', '');

	form_start('mactrack_macauth.php');

	if (!isset($maca_array)) {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least one Authorized Mac to delete.', 'mactrack') . "</span></td></tr>\n";
		$save_html = '';
	} else {
		$save_html = "<button type='submit' name='save' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Continue', 'mactrack') . '</button>';

		if (get_request_var('drp_action') == '1') { // Delete
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to delete the following Authorized Mac\'s?', 'mactrack') . "</p>
					<ul>$maca_list</ul>
				</td>
			</tr>";
		}
	}

	print "<tr>
		<td colspan='2' align='right' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($maca_array) ? serialize($maca_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . get_request_var('drp_action') . "'>" . ($save_html != '' ? "
			<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Cancel', 'mactrack') . "</button>
			$save_html" : "<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Return', 'mactrack') . '</button>') . '
		</td>
	</tr>';

	html_end_box();

	bottom_footer();
}

/**
 * Validates and saves a MAC authorization record's fields (MAC address
 * and description), stamping the current user and timestamp as the
 * added_by/added_date, and marks all matching mac_track_ports rows
 * (matched by MAC prefix) as authorized.
 *
 * @param int    $mac_id       The mac authorization record id (0 for a
 *                             new record).
 * @param string $mac_address  The MAC address (or prefix) to
 *                             authorize.
 * @param string $description  A free-form description for the entry.
 *
 * @return int The saved mac_id, or 0 if validation/save failed.
 */
function api_mactrack_maca_save($mac_id, $mac_address, $description): int {
	// stored as the scanners store MACs; a prefix authorizes a range
	$mac_address = mactrack_normalize_mac((string) $mac_address);
	$mac_address = form_input_validate($mac_address, 'mac_address', '^[0-9A-F]{1,12}$', false, 3);
	$description = form_input_validate($description, 'description', '', false, 3);

	$saved = 0;

	if (!is_error_message()) {
		// History is not changed while the port and IP tables are being rebuilt.
		mactrack_partition_history_run(function () use (&$saved, $mac_id, $mac_address, $description): void {
			$saved = mactrack_maca_store((int) $mac_id, (string) $mac_address, (string) $description, (int) $_SESSION['sess_user_id']);

			raise_message($saved ? 1 : 2);
		});
	}

	return $saved;
}

/**
 * Writes one MAC authorization and refreshes the authorized flag on the
 * port history it covers.
 *
 * mac_track_macauth is keyed on mac_address, so an edit that changes the
 * address must update the existing row in place; saving it by address
 * would add a second row that reuses the same mac_id. An address that is
 * already authorized by another entry is rejected. Every write runs in one
 * transaction, and a failed write saves nothing.
 *
 * @param int    $mac_id      Existing entry id, or 0 for a new entry.
 * @param string $mac_address Normalized MAC address or prefix.
 * @param string $description Free-form description.
 * @param int    $user_id     The user saving the entry.
 *
 * @return int The entry's mac_id, or 0 when nothing was saved.
 */
function mactrack_maca_store(int $mac_id, string $mac_address, string $description, int $user_id): int {
	$owner = (int) db_fetch_cell_prepared('SELECT mac_id
		FROM mac_track_macauth
		WHERE mac_address = ?',
		[$mac_address]);

	// Keyed on the primary key too, so ids duplicated before #276 was fixed
	// cannot make the update collide.
	$old_address = $mac_id > 0 ? (string) db_fetch_cell_prepared('SELECT mac_address
		FROM mac_track_macauth
		WHERE mac_id = ?
		LIMIT 1',
		[$mac_id]) : '';

	if ($old_address === '') {
		$mac_id = 0;
	}

	if ($owner > 0 && $owner !== $mac_id) {
		raise_message('mactrack_maca_exists', __('The MAC Address %s is already authorized.', $mac_address, 'mactrack'), MESSAGE_LEVEL_ERROR);

		return 0;
	}

	$added_date = date('Y-m-d H:i:s');

	// Explicit statements: Cacti 1.2.29's db_commit_transaction() only commits
	// on MariaDB.
	if (!db_execute_prepared('START TRANSACTION')) {
		return 0;
	}

	if ($mac_id > 0) {
		$saved = db_execute_prepared('UPDATE mac_track_macauth
			SET mac_address = ?, description = ?, added_date = ?, added_by = ?
			WHERE mac_id = ?
			AND mac_address = ?',
			[$mac_address, $description, $added_date, $user_id, $mac_id, $old_address]);

		// Clear the old address where no remaining entry still authorizes it.
		if ($saved && $old_address !== $mac_address) {
			$saved = mactrack_maca_set_authorized($old_address, 0);
		}
	} else {
		$saved = db_execute_prepared('INSERT INTO mac_track_macauth
			(mac_address, description, added_date, added_by)
			VALUES (?, ?, ?, ?)',
			[$mac_address, $description, $added_date, $user_id]);

		$mac_id = $saved ? (int) db_fetch_cell_prepared('SELECT mac_id
			FROM mac_track_macauth
			WHERE mac_address = ?',
			[$mac_address]) : 0;

		$saved = $saved && $mac_id > 0;
	}

	if ($saved && mactrack_maca_set_authorized($mac_address, 1) && db_execute_prepared('COMMIT')) {
		return $mac_id;
	}

	db_execute_prepared('ROLLBACK');

	return 0;
}

/**
 * Sets the authorized flag on the port, staging and aggregated rows whose
 * MAC address starts with $prefix. When clearing the flag, rows that another
 * MAC authorization entry still covers are left authorized.
 *
 * authorized is part of the mac_track_aggregated_ports unique key, so a row
 * whose flipped twin already exists is merged into that twin (counts added,
 * first and last seen dates widened) instead of being updated. date_last is
 * set explicitly because the column updates itself on every write.
 *
 * @param string $prefix MAC address or prefix, as stored.
 * @param int    $flag   1 to authorize, 0 to revoke.
 *
 * @return bool True when every statement succeeded.
 */
function mactrack_maca_set_authorized(string $prefix, int $flag): bool {
	$from   = $flag ? 0 : 1;
	$params = [$prefix . '%', $from];

	$uncovered = static function (string $alias) use ($flag): string {
		return $flag ? '' : "AND NOT EXISTS (
			SELECT 1
			FROM mac_track_macauth AS mtm
			WHERE $alias.mac_address LIKE CONCAT(mtm.mac_address, '%')
		)";
	};

	foreach (['mac_track_ports', 'mac_track_temp_ports'] as $table) {
		if (!db_execute_prepared("UPDATE $table AS p
			SET p.authorized = $flag
			WHERE p.mac_address LIKE ?
			AND p.authorized = ?
			{$uncovered('p')}", $params)) {
			return false;
		}
	}

	$twin = implode(' AND ', array_map(
		static fn ($c) => "t.$c = s.$c",
		['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id']
	)) . " AND t.authorized = $flag";

	return db_execute_prepared("UPDATE mac_track_aggregated_ports AS t
			INNER JOIN mac_track_aggregated_ports AS s
			ON $twin
			SET t.count_rec = t.count_rec + s.count_rec,
			t.first_scan_date = LEAST(t.first_scan_date, s.first_scan_date),
			t.date_last = GREATEST(t.date_last, s.date_last),
			t.active_last = GREATEST(t.active_last, s.active_last)
			WHERE s.mac_address LIKE ?
			AND s.authorized = ?
			{$uncovered('s')}", $params)
		&& db_execute_prepared("DELETE s
			FROM mac_track_aggregated_ports AS s
			INNER JOIN mac_track_aggregated_ports AS t
			ON $twin
			WHERE s.mac_address LIKE ?
			AND s.authorized = ?
			{$uncovered('s')}", $params)
		&& db_execute_prepared("UPDATE mac_track_aggregated_ports AS s
			SET s.authorized = $flag, s.date_last = s.date_last
			WHERE s.mac_address LIKE ?
			AND s.authorized = ?
			{$uncovered('s')}", $params);
}
/**
 * Deletes a MAC authorization record and its dependent MAC-matched
 * records (mac_track_ips, mac_track_ports, mac_track_aggregated_ports),
 * logging the removal (including the acting user's name) to the Cacti
 * log for audit purposes.
 *
 * @param int $mac_id The mac authorization record id to remove.
 *
 * @return void
 */
function api_mactrack_maca_remove($mac_id): void {
	// History is not changed while the port and IP tables are being rebuilt.
	mactrack_partition_history_run(function () use ($mac_id): void {
		$mac_address = db_fetch_cell_prepared('SELECT mac_address
			FROM mac_track_macauth
			WHERE mac_id = ?',
			[$mac_id]);

		db_execute_prepared('DELETE FROM mac_track_macauth
			WHERE mac_id = ?',
			[$mac_id]);

		db_execute_prepared('DELETE FROM mac_track_ips
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('DELETE FROM mac_track_ports
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('DELETE FROM mac_track_aggregated_ports
			WHERE mac_address = ?',
			[$mac_address]);

		cacti_log('AUDIT: MAC Address `' . $mac_address . '` is deleted from MacAuth by ' .
			db_fetch_cell_prepared('SELECT full_name FROM user_auth WHERE id = ?', [$_SESSION['sess_user_id']]), false, 'MACTRACK');
	});
}

/* ---------------------
	MacAuth Functions
   --------------------- */

/**
 * Builds and executes the SQL query for the MAC authorization list
 * view, applying the current filter text request variable, sort order,
 * and optional row limits.
 *
 * @param string &$sql_where   Receives the generated SQL WHERE clause.
 * @param int    $rows         Number of rows per page, used to compute
 *                            the SQL LIMIT clause when $apply_limits
 *                            is true.
 * @param bool   $apply_limits Whether to apply a SQL LIMIT clause
 *                            (default true).
 *
 * @return array The matching MAC authorization records.
 */
function mactrack_maca_get_maca_records(&$sql_where, $rows, $apply_limits = true): array {
	// form the 'where' clause for our main sql query
	$sql_where = '';

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (mac_address LIKE ' . db_qstr('%' . str_replace(['-', '.', ':'],'',get_request_var('filter')) . '%') . ' OR ' .
			'description LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
	}

	$sql_order = get_order_string();

	if ($apply_limits) {
		$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;
	} else {
		$sql_limit = '';
	}

	$query_string = "SELECT *
		FROM mac_track_macauth
		$sql_where
		$sql_order
		$sql_limit";

	return db_fetch_assoc($query_string);
}

/**
 * Renders the add/edit form for a MAC authorization record (MAC
 * address, description).
 *
 * @return void
 *
 * @global array $fields_mactrack_maca_edit The MAC authorization edit
 *                                         form's field definitions.
 */
function mactrack_maca_edit(): void {
	global $fields_mactrack_maca_edit;

	// ================= input validation =================
	get_filter_request_var('mac_id');
	// ====================================================

	if (!isempty_request_var('mac_id')) {
		$mac_record   = (array) db_fetch_row_prepared('SELECT *
			FROM mac_track_macauth
			WHERE mac_id = ?',
			[get_request_var('mac_id')]);

		$header_label = __('Mactrack MacAuth [edit: %s]', html_escape($mac_record['mac_address']), 'mactrack');
	} else {
		$header_label = __('Mactrack MacAuth [new]', 'mactrack');
	}

	form_start('mactrack_macauth.php', 'mactrack_macauth');

	html_start_box($header_label, '100%', '', '3', 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($fields_mactrack_maca_edit, ($mac_record ?? []))
		]
	);

	html_end_box();

	form_save_button('mactrack_macauth.php', 'return');
}

/**
 * Renders the main MAC authorization list page: validates/stores this
 * view's filter request variables, displays the filter form, then
 * displays a filtered, sorted, paginated table of authorized MAC
 * addresses with a bulk-actions dropdown. Called from this script's
 * main request-dispatch switch as the default view.
 *
 * @return void
 *
 * @global array $maca_actions Map of drp_action value => action label,
 *                            used for the bulk-actions dropdown.
 * @global array $config      Cacti global configuration array (declared
 *                            but not used directly here).
 * @global int   $item_rows   Default number of rows per page from
 *                            Cacti settings.
 */
function mactrack_maca(): void {
	global $maca_actions, $config, $item_rows;

	// ================= input validation and session storage =================
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
			],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'added_date',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
			]
	];

	mactrack_validate_store_request_vars($filters, 'sess_mt_maca');
	// ================= input validation =================

	$rows = plugin_get_rows_per_page();

	html_start_box(__('Mactrack MacAuth Filters', 'mactrack'), '100%', '', '3', 'center', 'mactrack_macauth.php?action=edit');
	mactrack_maca_filter();
	html_end_box();

	$sql_where = '';

	$maca = mactrack_maca_get_maca_records($sql_where, $rows);

	$total_rows = db_fetch_cell("SELECT count(*)
		FROM mac_track_macauth
		$sql_where");

	$display_text = [
		'mac_address'    => [__('Mac Address', 'mactrack'), 'ASC'],
		'nosort'         => [__('Reason', 'mactrack'), 'ASC'],
		'added_date'     => [__('Added/Modified', 'mactrack'), 'ASC'],
		'date_last_seen' => [__('By', 'mactrack'), 'ASC']
	];

	$columns = cacti_sizeof($display_text) + 1;

	$nav = html_nav_bar('mactrack_macauth.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $columns, __('Authorized Mac Addresses', 'mactrack'), 'page', 'main');

	form_start('mactrack_macauth.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));

	if (cacti_sizeof($maca)) {
		foreach ($maca as $mac) {
			form_alternate_row('line' . $mac['mac_id'], true);
			form_selectable_cell(filter_value(mactrack_format_mac($mac['mac_address']), get_request_var('filter'), 'mactrack_macauth.php?action=edit&mac_id=' . $mac['mac_id']), $mac['mac_id']);
			form_selectable_cell(filter_value($mac['description'], get_request_var('filter')), $mac['mac_id']);
			form_selectable_cell($mac['added_date'], $mac['mac_id']);
			form_selectable_cell(html_escape(db_fetch_cell_prepared('SELECT full_name FROM user_auth WHERE id = ?', [$mac['added_by']])), $mac['mac_id']);
			form_checkbox_cell($mac['mac_address'], $mac['mac_id']);
			form_end_row();
		}
	} else {
		print '<tr><td colspan="' . $columns . '"><em>' . __('No Authorized Mac Addresses Found', 'mactrack') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($maca)) {
		print $nav;
	}

	draw_actions_dropdown($maca_actions);
}

/**
 * Renders the search/rows filter form controls for the MAC
 * authorization list view.
 *
 * @return void
 *
 * @global array $item_rows Rows-per-page option list used to populate
 *                         the rows dropdown.
 */
function mactrack_maca_filter(): void {
	global $item_rows;

	?>
	<tr class='even'>
		<td>
			<form id='mactrack'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'mactrack'); ?>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print html_escape_request_var('filter'); ?>'>
					</td>
					<td>
						<?php print __('MAC\'s', 'mactrack'); ?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {?> selected<?php }?>><?php print __('Default', 'mactrack'); ?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'";

									if (get_request_var('rows') == $key) {
										print ' selected';
									} print '>' . $value . '</option>';
								}
							}
	?>
						</select>
					</td>
					<td>
						<span class='nowrap'>
							<button type='submit' id='go' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __esc('Go'); ?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget'><?php print __esc('Clear'); ?></button>
						</span>
					</td>
				</tr>
			</table>
			<input type='hidden' id='page' value='<?php print html_escape_request_var('page'); ?>'>
			</form>
			<script type='text/javascript' <?php print plugin_mactrack_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = urlPath+'plugins/mactrack/mactrack_macauth.php?header=false';
				strURL += '&filter=' + $('#filter').val();
				strURL += '&rows=' + $('#rows').val();
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				strURL  = urlPath+'plugins/mactrack/mactrack_macauth.php?header=false&clear=true';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#rows').on('change', function() {
					applyFilter();
				});

				$('#mactrack').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});

				$('#clear').on('click', function() {
					clearFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php
}
