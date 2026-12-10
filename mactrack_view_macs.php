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

$guest_account = true;
chdir('../../');
require('./include/auth.php');
require_once('./plugins/mactrack/lib/mactrack_functions.php');

$title = __('Mactrack - MAC to IP Report View', 'mactrack');

$mactrack_view_macs_actions = [
	1 => __('Authorize', 'mactrack'),
	2 => __('Revoke', 'mactrack')
];

$mactrack_view_agg_macs_actions = [
	3 => __('Delete', 'mactrack')
];

set_default_action();

switch (get_request_var('action')) {
	case 'actions':
		if (!mactrack_require_post()) {
			break;
		}

		if (get_nfilter_request_var('drp_action') !== '3') {
			form_actions();
		} else {
			form_aggregated_actions();
		}

		break;
	default:
		if (isset_request_var('export')) {
			mactrack_view_export_macs();
		} else {
			general_header();

			mactrack_view_macs_validate_request_vars();

			if (isset_request_var('scan_date') && get_nfilter_request_var('scan_date') == 3) {
				mactrack_view_aggregated_macs();
			} elseif (isset_request_var('scan_date')) {
				mactrack_view_macs();
			} else {
				if (isset($_SESSION['sess_mtv_macs_rowstoshow']) && ($_SESSION['sess_mtv_macs_rowstoshow'] != 3)) {
					mactrack_view_macs();
				} else {
					mactrack_view_aggregated_macs();
				}
			}

			bottom_footer();
		}

		break;
}

/* ------------------------
	The 'actions' function
   ------------------------ */

/**
 * Handles the bulk-action confirmation page/submission for the MACs
 * list (Authorize/Revoke): on confirmed submission with selected_items
 * set, validates each selected MAC/IP pair and performs the requested
 * action via api_mactrack_authorize_mac_addresses() or
 * api_mactrack_revoke_mac_addresses(); on first display, renders a
 * confirmation box listing the selected MAC addresses. Called from
 * this script's main request-dispatch switch when action=actions.
 *
 * @return void
 *
 * @global array $config                      Cacti global
 *                                            configuration array
 *                                            (declared but not used
 *                                            directly here).
 * @global array $mactrack_view_macs_actions  Map of drp_action value =>
 *                                            action label, used for the
 *                                            bulk-actions confirmation
 *                                            display.
 */
function form_actions(): void {
	global $config, $mactrack_view_macs_actions;

	// ================= input validation =================
	get_filter_request_var('drp_action');
	// ====================================================

	// if we are to save this form, instead of display it
	if (isset_request_var('selected_items')) {
		if (!api_plugin_user_realm_auth('mactrack_macauth.php')) {
			raise_message('mactrack_macauth_denied', __('You are not permitted to change Mac Authorizations.', 'mactrack'), MESSAGE_LEVEL_ERROR);
			header('Location: mactrack_view_macs.php');
			exit;
		}

		$selected_items = json_decode(get_nfilter_request_var('selected_items'), true);

		if (!is_array($selected_items)) {
			header('Location: mactrack_view_macs.php');
			exit;
		}

		foreach ($selected_items as $mac=>$ip) {
			if (!filter_var($mac, FILTER_VALIDATE_MAC)) {
				unset($selected_items[$mac]);
			} elseif (!filter_var($ip, FILTER_VALIDATE_IP)) {
				unset($selected_items[$mac]);
			}
		}

		if (!cacti_sizeof($selected_items)) {
			raise_message('mactrack_macs_invalid', __('None of the selected MAC Addresses were valid, so no action was taken.', 'mactrack'), MESSAGE_LEVEL_ERROR);
		} elseif (get_request_var('drp_action') == '1') { // Authorize
			foreach ($selected_items as $mac=>$ip) {
				api_mactrack_authorize_mac_addresses($mac, $ip);
			}
		} elseif (get_request_var('drp_action') == '2') { // Revoke
			// one lookup for the whole selection instead of one per MAC; the
			// column compares case-insensitively, so the lookup keys do too
			$macs       = array_map('strval', array_keys($selected_items));
			$authorized = array_flip(array_map('strtoupper', array_column(db_fetch_assoc_prepared('SELECT mac_address
				FROM mac_track_macauth
				WHERE mac_address IN (' . implode(',', array_fill(0, count($macs), '?')) . ')',
				$macs), 'mac_address')));

			$errors = [];

			foreach ($macs as $mac) {
				if (isset($authorized[strtoupper($mac)])) {
					api_mactrack_revoke_mac_addresses($mac);
				} else {
					$errors[] = mactrack_format_mac($mac);
				}
			}

			if (cacti_sizeof($errors)) {
				raise_message('mactrack_macs_revoke', __('The following MAC Addresses Could not be revoked because they are members of Group Authorizations %s', implode(', ', $errors), 'mactrack'), MESSAGE_LEVEL_WARN);
			}
		}

		header('Location: mactrack_view_macs.php');
		exit;
	}

	// setup some variables
	$mac_address_list = '';

	// loop through each of the device types selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (substr($var,0,4) == 'chk_') {
			$matches = substr($var,4);

			// clean up the mac_address
			if ($matches != '') {
				$matches = sanitize_search_string($matches);
				$parts   = explode('-', $matches);
				$mac     = str_replace('_', '', $parts[0]);
				$ip      = str_replace('_', '.', $parts[1]);

				if (filter_var($mac, FILTER_VALIDATE_MAC) && filter_var($ip, FILTER_VALIDATE_IP) && !isset($mac_address_array[$mac])) {
					$mac_address_list .= '<li>' . html_escape(mactrack_format_mac($mac)) . '</li>';
					$mac_address_array[$mac] = $ip;
				}
			}
		}
	}

	general_header();

	form_start('mactrack_view_macs.php');

	html_start_box($mactrack_view_macs_actions[get_request_var('drp_action')], '60%', '', '3', 'center', '');

	if (get_request_var('drp_action') == '1') { // Authorize Macs
		print "<tr>
			<td class='textArea'>
				<p>" . __('Click \'Continue\' to Authorize the following MAC Addresses.', 'mactrack') . "</p>
				<div class='itemlist'><ul>$mac_address_list</ul></div>
			</td>
		</tr>";
	} elseif (get_request_var('drp_action') == '2') { // Revoke Macs
		print "<tr>
			<td class='textArea'>
				<p>" . __('Click \'Continue\' to Revoke the following MAC Addresses.', 'mactrack') . "</p>
				<div class='itemlist'><ul>$mac_address_list</ul></div>
			</td>
		</tr>";
	}

	if (!isset($mac_address_array)) {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least one MAC Address.', 'mactrack') . '</span></td></tr>';
		$save_html = '';
	} elseif (!api_plugin_user_realm_auth('mactrack_macauth.php')) {
		print "<tr><td class='even'><span class='textError'>" . __('You are not permitted to change Mac Authorizations.', 'mactrack') . '</span></td></tr>';
		$save_html = '';
	} else {
		$save_html = "<button type='submit' name='save' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Continue', 'mactrack') . '</button>';
	}

	print "<tr>
		<td colspan='2' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($mac_address_array) ? html_escape(json_encode($mac_address_array)) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape((string) get_request_var('drp_action')) . "'>" . ($save_html != '' ? "
			<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Cancel', 'mactrack') . "</button>
			$save_html" : "<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Return', 'mactrack') . '</button>') . '
		</td>
	</tr>';

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Normalizes a list of raw id values (e.g. from decoded JSON) to a
 * re-indexed array of positive integers via intval() conversion,
 * discarding any entry that converts to zero or a negative number
 * (note: a value like '1abc' converts to the positive int 1 and is
 * kept, since intval() is not strict numeric validation).
 *
 * @param array $ids The raw id values to normalize.
 *
 * @return array The filtered, re-indexed list of positive integer ids.
 */
function mactrack_normalize_ids(array $ids): array {
	return array_values(array_filter(array_map('intval', $ids), static function ($id) {
		return $id > 0;
	}));
}

/**
 * Handles the bulk-action confirmation page/submission for the
 * aggregated MACs list (currently only Delete): on confirmed
 * submission with selected_items set, deletes the selected
 * mac_track_aggregated_ports rows; on first display, renders a
 * confirmation box listing the selected rows' details. Called from
 * this script's main request-dispatch switch when action=actions.
 *
 * @return void
 *
 * @global array $config                          Cacti global
 *                                                configuration array
 *                                                (declared but not used
 *                                                directly here).
 * @global array $mactrack_view_agg_macs_actions  Map of drp_action
 *                                                value => action
 *                                                label, used for the
 *                                                bulk-actions
 *                                                confirmation display.
 */
function form_aggregated_actions(): void {
	global $config, $mactrack_view_agg_macs_actions;

	// ================= input validation =================
	get_filter_request_var('drp_action');
	// ====================================================

	// if we are to save this form, instead of display it
	if (isset_request_var('selected_items')) {
		if (!api_plugin_user_realm_auth('mactrack_macauth.php')) {
			raise_message('mactrack_macauth_denied', __('You are not permitted to delete rows.', 'mactrack'), MESSAGE_LEVEL_ERROR);
			header('Location: mactrack_view_macs.php');
			exit;
		}

		$selected_items = mactrack_normalize_ids((array) json_decode(get_nfilter_request_var('selected_items'), true));

		if (cacti_sizeof($selected_items)) {
			if (get_request_var('drp_action') == '3') { // Delete
				$placeholders = implode(',', array_fill(0, cacti_sizeof($selected_items), '?'));
				db_execute_prepared('DELETE FROM mac_track_aggregated_ports WHERE row_id IN(' . $placeholders . ')', $selected_items);
			}

			header('Location: mactrack_view_macs.php');
			exit;
		}
	}

	// setup some variables
	$row_array        = [];
	$mac_address_list = '';
	$row_list         = '';
	$i                = 0;
	$row_ids          = '';

	// loop through each of the ports selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$row_array[] = $matches[1];
		}
	}

	if (cacti_sizeof($row_array)) {
		$row_ids   = implode(',', $row_array);
		$rows_info = db_fetch_assoc('SELECT device_name, mac_address, ip_address, port_number, count_rec
			FROM mac_track_aggregated_ports
			WHERE row_id IN (' . implode(',', $row_array) . ')');

		if (isset($rows_info)) {
			foreach ($rows_info as $row_info) {
				$row_list .= '<li>' . __('Dev.:%s IP.:%s MAC.:%s PORT.:%s Count.: [%s]', html_escape($row_info['device_name']), html_escape($row_info['ip_address']), html_escape(mactrack_format_mac($row_info['mac_address'])), html_escape($row_info['port_number']), html_escape($row_info['count_rec']), 'mactrack') . '</li>';
			}
		}
	}

	general_header();

	form_start('mactrack_view_macs.php');

	html_start_box($mactrack_view_agg_macs_actions[get_request_var('drp_action')], '60%', '', '3', 'center', '');

	if (!cacti_sizeof($row_array)) {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least one Row.', 'mactrack') . "</span></td></tr>\n";
		$save_html = '';
	} elseif (!api_plugin_user_realm_auth('mactrack_macauth.php')) {
		print "<tr><td class='even'><span class='textError'>" . __('You are not permitted to delete rows.', 'mactrack') . "</span></td></tr>\n";
		$save_html = '';
	} else {
		$save_html = "<button type='submit' name='save' class='ui-button ui-corner-all ui-widget'>" . __esc('Continue', 'mactrack') . '</button>';

		if (get_request_var('drp_action') == '3') { // Delete Macs
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to Delete the following rows from Aggregated table.', 'mactrack') . "</p>
					<ul>$row_list</ul>
				</td>
			</tr>";
		}
	}

	print "<tr>
		<td colspan='2' align='right' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . html_escape(json_encode($row_array)) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape((string) get_request_var('drp_action')) . "'>" . ($save_html != '' ? "
			<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Cancel', 'mactrack') . "</button>
			$save_html" : "<button type='button' class='ui-button ui-corner-all ui-widget mactrackReturn'>" . __esc('Return', 'mactrack') . '</button>') . '
		</td>
	</tr>';

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Marks a MAC address as authorized: flags all matching
 * mac_track_ports, mac_track_aggregated_ports, and mac_track_temp_ports
 * rows as authorized, and adds/updates a corresponding
 * mac_track_macauth entry, logging the action (with the acting user's
 * name) to the Cacti log for audit purposes.
 *
 * @param string $mac_address The MAC address to authorize.
 * @param string $ip_address  The IP address associated with this MAC,
 *                           recorded in the macauth description.
 *
 * @return void
 */
function api_mactrack_authorize_mac_addresses($mac_address, $ip_address): void {
	// History is not changed while the port and IP tables are being rebuilt.
	mactrack_partition_history_run(function () use ($mac_address, $ip_address): void {
		db_execute_prepared('UPDATE mac_track_ports
			SET authorized=1
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('UPDATE mac_track_aggregated_ports
			SET authorized=1
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('UPDATE mac_track_temp_ports
			SET authorized=1
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('REPLACE INTO mac_track_macauth
			(mac_address, description, added_by)
			VALUES (?, ?, ?)',
			[$mac_address, 'Added from MacView: ' . $ip_address, $_SESSION['sess_user_id']]);

		cacti_log('AUDIT: MAC Address `' . $mac_address . '` is authorized by ' .
			db_fetch_cell_prepared('SELECT full_name FROM user_auth WHERE id = ?', [$_SESSION['sess_user_id']]), false, 'MACTRACK');
	});
}

/**
 * Marks a MAC address as revoked (unauthorized): flags all matching
 * mac_track_ports and mac_track_aggregated_ports rows as
 * unauthorized, and removes its mac_track_macauth entry, logging the
 * action (with the acting user's name) to the Cacti log for audit
 * purposes.
 *
 * @param string $mac_address The MAC address to revoke.
 *
 * @return void
 */
function api_mactrack_revoke_mac_addresses($mac_address): void {
	// History is not changed while the port and IP tables are being rebuilt.
	mactrack_partition_history_run(function () use ($mac_address): void {
		db_execute_prepared('UPDATE mac_track_ports
			SET authorized=0
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('UPDATE mac_track_aggregated_ports
			SET authorized=0
			WHERE mac_address = ?',
			[$mac_address]);

		db_execute_prepared('DELETE FROM mac_track_macauth
			WHERE mac_address = ?',
			[$mac_address]);

		cacti_log('AUDIT: MAC Address `' . $mac_address . '` is revoked by ' .
			db_fetch_cell_prepared('SELECT full_name FROM user_auth WHERE id = ?', [$_SESSION['sess_user_id']]), false, 'MACTRACK');
	});
}

/**
 * Validates and stores this view's filter request variables (rows,
 * page, site id, device id, VLAN, MAC/port-name/IP filter type and
 * text, authorized flag, scan date, sort column/direction) into the
 * session for the MACs list view.
 *
 * @return void
 */
function mactrack_view_macs_validate_request_vars(): void {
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
		'site_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'device_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'vlan' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'mac_filter_type_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '1'
			],
		'port_name_filter_type_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '1'
			],
		'ip_filter_type_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '1'
			],
		'authorized' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'ip_filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'mac_filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'port_name_filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'mactrack_sanitize_port_name_filter']
			],
		'scan_date' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '2',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'site_name',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
			]
	];

	mactrack_validate_store_request_vars($filters, 'sess_mtv_macs');
	// ================= input validation =================
}

/**
 * Exports the current filtered MAC results (site, hostname, device,
 * VLAN, MAC, vendor, IP, DNS hostname, port, scan date) as a
 * downloaded CSV file. Called from this script's main
 * request-dispatch switch when action=export.
 *
 * @return void
 */
function mactrack_view_export_macs(): void {
	mactrack_view_macs_validate_request_vars();

	$sql_where  = '';
	$sql_params = [];

	$port_results = mactrack_view_get_mac_records($sql_where, $sql_params, 0, false);

	$xport_array = [];
	$columns = [
		'site_name', 'hostname', 'device_name', 'vlan_id', 'vlan_name', 'mac_address',
		'vendor_name', 'ip_address', 'dns_hostname', 'port_number', 'port_name', 'scan_date',
	];
	$xport_array[] = mactrack_csv_row($columns);

	if (cacti_sizeof($port_results)) {
		foreach ($port_results as $port_result) {
			if (get_request_var('scan_date') == 1) {
				$scan_date = $port_result['scan_date'];
			} else {
				$scan_date = $port_result['scan_date'];
			}

			$xport_array[] = mactrack_csv_row($port_result, $columns);
		}
	}

	header('Content-type: application/csv');
	header('Content-Disposition: attachment; filename=cacti_port_macs_xport.csv');

	foreach ($xport_array as $xport_line) {
		print $xport_line . "\n";
	}
}

/**
 * Builds and executes the prepared SQL query for the MACs list view,
 * applying the current VLAN, MAC/port-name/IP filters, authorized
 * flag, site, device, and scan date request variables, sort order, and
 * optional row limits. Returns an empty result set if no WHERE clause
 * could be constructed (avoiding an unfiltered full table scan).
 *
 * @param string &$sql_where   Receives the generated SQL WHERE clause.
 * @param array  &$sql_params  Receives the bound parameter values for
 *                            the prepared statement.
 * @param int    $rows         Number of rows per page, used to compute
 *                            the SQL LIMIT clause when $apply_limits
 *                            is true.
 * @param bool   $apply_limits Whether to apply a SQL LIMIT clause
 *                            (default true).
 *
 * @return array The matching MAC/port records.
 */
function mactrack_view_get_mac_records(&$sql_where, &$sql_params, $rows, $apply_limits = true): array {
	$sql_params = [];

	// form the 'where' clause for our main sql query
	if (get_request_var('mac_filter') != '') {
		$mac_filter = str_replace(':', '', (string) get_request_var('mac_filter'));
		$mac_filter = str_replace('-', '', $mac_filter);
		$mac_filter = str_replace('.', '', $mac_filter);

		switch (get_request_var('mac_filter_type_id')) {
			case '1': // do not filter
				break;
			case '2': // matches
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.mac_address = ' . db_qstr($mac_filter);

				break;
			case '3': // contains
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.mac_address LIKE ' . db_qstr('%' . $mac_filter . '%');

				break;
			case '4': // begins with
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.mac_address LIKE ' . db_qstr($mac_filter . '%');

				break;
			case '5': // does not contain
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.mac_address NOT LIKE ' . db_qstr('%' . $mac_filter . '%');

				break;
			case '6': // does not begin with
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.mac_address NOT LIKE ' . db_qstr($mac_filter . '%');
		}
	}

	if ((get_request_var('ip_filter') != '') || (get_request_var('ip_filter_type_id') > 6)) {
		switch (get_request_var('ip_filter_type_id')) {
			case '1': // do not filter
				break;
			case '2': // matches
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address = ' . db_qstr(get_request_var('ip_filter'));

				break;
			case '3': // contains
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address LIKE ' . db_qstr('%' . get_request_var('ip_filter') . '%');

				break;
			case '4': // begins with
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address LIKE ' . db_qstr(get_request_var('ip_filter') . '%');

				break;
			case '5': // does not contain
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address NOT LIKE ' . db_qstr('%' . get_request_var('ip_filter') . '%');

				break;
			case '6': // does not begin with
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address NOT LIKE ' . db_qstr(get_request_var('ip_filter') . '%');

				break;
			case '7': // is null
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address = ""';

				break;
			case '8': // is not null
				$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.ip_address != ""';
		}
	}

	if ((get_request_var('port_name_filter') != '') || (get_request_var('port_name_filter_type_id') > 6)) {
		[$port_clause, $port_params] = mactrack_port_name_filter_clause(
			'mtp.port_name',
			get_request_var('port_name_filter_type_id'),
			get_request_var('port_name_filter')
		);

		if ($port_clause !== '') {
			$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . $port_clause;
			$sql_params = array_merge($sql_params, $port_params);
		}
	}

	if (get_request_var('filter') != '') {
		if (read_config_option('mt_reverse_dns') != '') {
			$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
				' (mtp.dns_hostname LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				'mtp.device_name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				'mtp.hostname LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				mactrack_vendor_name_sql('mtp.mac_address') . ' LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				'mtp.vlan_name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
		} else {
			$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
				' (mtp.device_name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				'mtp.hostname LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				mactrack_vendor_name_sql('mtp.mac_address') . ' LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR ' .
				'mtp.vlan_name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
		}
	}

	if (get_request_var('authorized') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.authorized = ' . get_filter_request_var('authorized');
	}

	if (get_request_var('site_id') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.site_id = ' . get_filter_request_var('site_id');
	}

	if (get_request_var('vlan') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.vlan_id = ' . get_filter_request_var('vlan');
	}

	if (get_request_var('device_id') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.device_id = ' . get_filter_request_var('device_id');
	}

	if ((get_request_var('scan_date') != '1') && (get_request_var('scan_date') != '2') && (get_request_var('scan_date') != '3')) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' mtp.scan_date = ' . db_qstr(get_request_var('scan_date'));
	}

	// prevent table scans, either a device or site must be selected
	if (get_request_var('site_id') == -1 && get_request_var('device_id') == -1) {
		if ($sql_where == '') {
			return [];
		}
	}

	$sql_order  = get_order_string();
	$vendor_sql = mactrack_vendor_name_sql('mtp.mac_address');

	if ($apply_limits && $rows != 999999) {
		$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;
	} else {
		$sql_limit = '';
	}

	$ports_table = mactrack_ports_table_for((string) get_request_var('scan_date'));

	if (get_request_var('scan_date') == 3) {
		$query_string = "SELECT
			row_id, site_name, device_id, device_name, hostname, mtp.mac_address,
			$vendor_sql AS vendor_name, ip_address, dns_hostname, port_number,
			port_name, vlan_id, vlan_name, MAX(date_last) AS scan_date, count_rec, MAX(active_last) AS active_last, mtm.mac_id
			FROM mac_track_aggregated_ports AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_macauth AS mtm
			ON mtm.mac_address = mtp.mac_address
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where
			GROUP BY device_id, ip_address, mtp.mac_address
			$sql_order
			$sql_limit";
	} elseif ((get_request_var('scan_date') != 2)) {
		$query_string = "SELECT
			site_name, device_id, device_name, hostname, mtp.mac_address,
			$vendor_sql AS vendor_name, ip_address, dns_hostname, port_number,
			port_name, vlan_id, vlan_name, scan_date, mtm.mac_id
			FROM $ports_table AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_macauth AS mtm
			ON mtm.mac_address = mtp.mac_address
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where
			$sql_order
			$sql_limit";
	} else {
		$query_string = "SELECT
			site_name, device_id, device_name, hostname, mtp.mac_address,
			$vendor_sql AS vendor_name, ip_address, dns_hostname, port_number,
			port_name, vlan_id, vlan_name, MAX(scan_date) AS scan_date, mtm.mac_id
			FROM $ports_table AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_macauth AS mtm
			ON mtm.mac_address = mtp.mac_address
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where
			GROUP BY device_id, mtp.mac_address, port_number, ip_address
			$sql_order
			$sql_limit";
	}

	if ($sql_where == '') {
		return [];
	} else {
		return db_fetch_assoc_prepared($query_string, $sql_params) ?: [];
	}
}

/**
 * Renders the main MAC results list page: displays the tab bar and MAC
 * filter form, then displays a filtered, sorted, paginated table of
 * MAC/port records with an authorize/revoke bulk-actions dropdown
 * (shown only to permitted users). Called from this script's main
 * request-dispatch switch as the default view.
 *
 * @return void
 *
 * @global string $title                      The page title, set for
 *                                            the surrounding page
 *                                            chrome.
 * @global string $report                     Reserved/declared for
 *                                            parity with other
 *                                            functions in this file;
 *                                            not used directly here.
 * @global array  $mactrack_search_types      Filter-type option list
 *                                            used by the MAC filter
 *                                            form.
 * @global array  $rows_selector              Reserved/declared for
 *                                            parity with other
 *                                            functions in this file;
 *                                            not used directly here.
 * @global array  $config                     Cacti global configuration
 *                                            array.
 * @global array  $mactrack_view_macs_actions Map of drp_action value =>
 *                                            action label, used for the
 *                                            bulk-actions dropdown.
 * @global array  $item_rows                  Default number of rows
 *                                            per page from Cacti
 *                                            settings.
 */
function mactrack_view_macs(): void {
	global $title, $report, $mactrack_search_types, $rows_selector, $config;
	global $mactrack_view_macs_actions, $item_rows;

	mactrack_tabs();
	mactrack_partition_rebuild_notice();

	html_start_box($title, '100%', '', '3', 'center', '');
	mactrack_mac_filter();
	html_end_box();

	$sql_where  = '';
	$sql_params = [];

	$rows = plugin_get_rows_per_page();

	$port_results = mactrack_view_get_mac_records($sql_where, $sql_params, $rows, true);

	$ports_table = mactrack_ports_table_for((string) get_request_var('scan_date'));

	// prevent table scans, either a device or site must be selected
	if ($sql_where == '') {
		$total_rows = 0;
	} elseif (get_request_var('scan_date') == 1) {
		$rows_query_string = "SELECT
			COUNT(mtp.device_id)
			FROM $ports_table AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where";

		$total_rows = db_fetch_cell_prepared($rows_query_string, $sql_params);
	} else {
		$rows_query_string = "SELECT
			COUNT(DISTINCT device_id, mac_address, port_number, ip_address)
			FROM $ports_table AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where";

		$total_rows = db_fetch_cell_prepared($rows_query_string, $sql_params);
	}

	$display_text1 = [
		'nosort' => [
			'display' => __('Actions', 'mactrack'),
		],
		'site_name' => [
			'display' => __('Site Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'device_name' => [
			'display' => __('Switch Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'hostname' => [
			'display' => __('Switch Hostname', 'mactrack'),
			'sort'    => 'ASC'
		],
		'ip_address' => [
			'display' => __('ED IP Address', 'mactrack'),
			'sort'    => 'ASC'
		]
	];

	$display_text2 = [];

	if (read_config_option('mt_reverse_dns') != '') {
		$display_text2 = [
			'dns_hostname' => [
				'display' => __('ED DNS Hostname', 'mactrack'),
				'sort'    => 'ASC'
			]
		];
	}

	$display_text3 = [
		'mac_address' => [
			'display' => __('ED MAC Address', 'mactrack'),
			'sort'    => 'ASC'
		],
		'authorized' => [
			'display' => __('Authorized', 'mactrack'),
			'sort'    => 'ASC'
		],
		'vendor_name' => [
			'display' => __('Vendor Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'port_number' => [
			'display' => __('Port Number', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		],
		'port_name' => [
			'display' => __('Port Name', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'ASC'
		],
		'vlan_id' => [
			'display' => __('VLAN ID', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		],
		'vlan_name' => [
			'display' => __('VLAN Name', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'ASC'
		],
		'scan_date' => [
			'display' => __('Last Scan Date', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		]
	];

	$display_text = array_merge($display_text1, $display_text2, $display_text3);

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		$columns = cacti_sizeof($display_text) + 1;
	} else {
		$columns = cacti_sizeof($display_text);
	}

	$nav = html_nav_bar('mactrack_view_macs.php?report=macs', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $columns, __('MAC Addresses', 'mactrack'), 'page', 'main');

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		form_start('mactrack_view_macs.php');
	}

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));
	} else {
		html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));
	}

	if (cacti_sizeof($port_results)) {
		foreach ($port_results as $port_result) {
			if (get_request_var('scan_date') != 2) {
				$scan_date = $port_result['scan_date'];
			} else {
				$scan_date = $port_result['scan_date'];
			}

			$key =  $port_result['mac_address'] . '-' . $port_result['ip_address'] . '-' .
				$port_result['device_id'] . '-' . $port_result['port_number'] . '-' . strtotime($scan_date);

			form_alternate_row('line' . $key, true);
			form_selectable_cell(mactrack_interface_actions($port_result['device_id'], $port_result['port_number'], false), $key, '1%');
			form_selectable_ecell($port_result['site_name'], $key);
			form_selectable_ecell($port_result['device_name'], $key);
			form_selectable_ecell($port_result['hostname'], $key);
			form_selectable_cell(filter_value($port_result['ip_address'], get_request_var('filter')), $key);

			if (read_config_option('mt_reverse_dns') == 'on') {
				form_selectable_cell(filter_value($port_result['dns_hostname'], get_request_var('filter')), $key);
			}

			// View glue: pill markup is unit-tested via mactrack_mac_auth_pill().
			// @codeCoverageIgnoreStart
			$auth = mactrack_mac_auth_pill($port_result['mac_id'] > 0);
			// @codeCoverageIgnoreEnd

			// echo get_request_var('filter') . "<br/>";
			form_selectable_cell(filter_value(mactrack_format_mac($port_result['mac_address']), get_request_var('filter')), $key);
			form_selectable_cell($auth, $key);
			form_selectable_cell(filter_value($port_result['vendor_name'], get_request_var('filter')), $key);
			form_selectable_cell($port_result['port_number'], $key, '', 'left');
			form_selectable_cell(filter_value($port_result['port_name'], get_request_var('filter')), $key, '', 'left');
			form_selectable_cell($port_result['vlan_id'], $key, '', 'left');
			form_selectable_cell(filter_value($port_result['vlan_name'], get_request_var('filter')), $key, '', 'left');
			form_selectable_cell($scan_date, $key, '', 'left');

			if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
				form_checkbox_cell($port_result['mac_address'], $key);
			}

			form_end_row();
		}
	} else {
		if (get_request_var('site_id') == -1 && get_request_var('device_id') == -1) {
			print "<tr><td colspan='$columns'><em>" . __('You must choose a Site, Device or other search criteria.', 'mactrack') . '</em></td></tr>';
		} else {
			print "<tr><td colspan='$columns'><em>" . __('No Mactrack Port Results Found', 'mactrack') . '</em></td></tr>';
		}
	}

	html_end_box(false);

	if (cacti_sizeof($port_results)) {
		print $nav;
	}

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		draw_actions_dropdown($mactrack_view_macs_actions);

		form_end();
	}
}

/**
 * Renders the aggregated MAC results list page: displays the tab bar
 * and MAC filter form, then displays a filtered, sorted, paginated
 * table of aggregated MAC/port records with a delete bulk-actions
 * dropdown (shown only to permitted users). Called from this script's
 * main request-dispatch switch when action=aggregated.
 *
 * @return void
 *
 * @global string $title                         The page title, set
 *                                               for the surrounding
 *                                               page chrome.
 * @global string $report                        Reserved/declared for
 *                                               parity with other
 *                                               functions in this file;
 *                                               not used directly here.
 * @global array  $mactrack_search_types         Filter-type option
 *                                               list used by the MAC
 *                                               filter form.
 * @global array  $rows_selector                 Reserved/declared for
 *                                               parity with other
 *                                               functions in this file;
 *                                               not used directly here.
 * @global array  $config                        Cacti global
 *                                               configuration array.
 * @global array  $mactrack_view_agg_macs_actions Map of drp_action
 *                                               value => action label,
 *                                               used for the
 *                                               bulk-actions dropdown.
 * @global array  $item_rows                     Default number of rows
 *                                               per page from Cacti
 *                                               settings.
 */
function mactrack_view_aggregated_macs(): void {
	global $title, $report, $mactrack_search_types, $rows_selector, $config;
	global $mactrack_view_agg_macs_actions, $item_rows;

	mactrack_tabs();
	mactrack_partition_rebuild_notice();

	html_start_box($title, '100%', '', '3', 'center', '');
	mactrack_mac_filter();
	html_end_box();

	$sql_where  = '';
	$sql_params = [];

	$rows = plugin_get_rows_per_page();

	$port_results = mactrack_view_get_mac_records($sql_where, $sql_params, $rows, true);

	// prevent table scans, either a device or site must be selected
	if ($sql_where == '') {
		$total_rows = 0;
	} else {
		$rows_query_string = "SELECT
			COUNT(DISTINCT device_id, ip_address, mtp.mac_address)
			FROM mac_track_aggregated_ports AS mtp
			LEFT JOIN mac_track_sites AS mts
			ON mtp.site_id = mts.site_id
			LEFT JOIN mac_track_macauth AS mtm
			ON mtm.mac_address = mtp.mac_address
			LEFT JOIN mac_track_oui_database AS mtod
			ON mtod.vendor_mac = mtp.vendor_mac
			$sql_where";

		$total_rows = db_fetch_cell_prepared($rows_query_string, $sql_params);
	}

	$display_text = [
		'site_name' => [
			'display' => __('Site Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'device_name' => [
			'display' => __('Switch Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'hostname'    => [
			'display' => __('Switch Hostname', 'mactrack'),
			'sort'    => 'ASC'
		],
		'ip_address'  => [
			'display' => __('ED IP Address', 'mactrack'),
			'sort'    => 'ASC'
		]
	];

	if (read_config_option('mt_reverse_dns') == 'on') {
		$display_text['dns_hostname'] = [
			'display' => __('ED DNS Hostname', 'mactrack'),
			'sort'    => 'ASC'
		];
	}

	$display_text = array_merge($display_text, [
		'mac_address' => [
			'display' => __('ED MAC Address', 'mactrack'),
			'sort'    => 'ASC'
		],
		'authorized' => [
			'display' => __('Authorized', 'mactrack'),
			'sort'    => 'ASC'
		],
		'vendor_name' => [
			'display' => __('Vendor Name', 'mactrack'),
			'sort'    => 'ASC'
		],
		'port_number' => [
			'display' => __('Port Number', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		],
		'port_name'   => [
			'display' => __('Port Name', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'ASC'
		],
		'vlan_id'     => [
			'display' => __('VLAN ID', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		],
		'vlan_name'   => [
			'display' => __('VLAN Name', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'ASC'
		]
	]);

	if (get_request_var('rows') == 1) {
		$display_text['scan_date'] = [
			'display' => __('Last Scan Date', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		];
	} else {
		$display_text['scan_date'] = [
			'display' => __('Last Scan Date', 'mactrack'),
			'align'   => 'left',
			'sort'    => 'DESC'
		];
	}

	if (get_request_var('scan_date') == 3) {
		$display_text['count_rec'] = [
			'display' => __('Count', 'mactrack'),
			'align'   => 'right',
			'sort'    => 'ASC'
		];
	}

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		$columns = cacti_sizeof($display_text) + 1;
	} else {
		$columns = cacti_sizeof($display_text);
	}

	$nav = html_nav_bar('mactrack_view_macs.php?report=macs&scan_date=3', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $columns, __('MAC Addresses', 'mactrack'), 'page', 'main');

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		form_start('mactrack_view_macs.php');
	}

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));
	} else {
		html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));
	}

	$i           = 0;
	$latest_scan = read_config_option('mt_scan_date');

	if (cacti_sizeof($port_results)) {
		foreach ($port_results as $port_result) {

			$key =  $port_result['mac_address'] . '-' . $port_result['device_id'] .
					$port_result['port_number'] . '-' . $port_result['scan_date'];

			$key = $port_result['row_id'];

			form_alternate_row('line' . $key, true);
			form_selectable_cell(filter_value($port_result['site_name'], get_request_var('filter')), $key);
			form_selectable_cell(filter_value($port_result['device_name'], get_request_var('filter')), $key);
			form_selectable_cell(filter_value($port_result['hostname'], get_request_var('filter')), $key);
			form_selectable_cell(filter_value($port_result['ip_address'], get_request_var('filter')), $key);

			if (read_config_option('mt_reverse_dns') != '') {
				form_selectable_cell(filter_value($port_result['dns_hostname'], get_request_var('filter')), $key);
			}

			// View glue: pill markup is unit-tested via mactrack_mac_auth_pill().
			// @codeCoverageIgnoreStart
			$auth = mactrack_mac_auth_pill($port_result['mac_id'] > 0);
			// @codeCoverageIgnoreEnd

			form_selectable_cell(filter_value(mactrack_format_mac($port_result['mac_address']), get_request_var('filter')), $key);
			form_selectable_cell($auth, $key);
			form_selectable_cell(filter_value($port_result['vendor_name'], get_request_var('filter')), $key);
			form_selectable_cell($port_result['port_number'], $key, '', 'left');
			form_selectable_cell(filter_value($port_result['port_name'], get_request_var('filter')), $key, '', 'left');
			form_selectable_cell($port_result['vlan_id'], $key, '', 'left');
			form_selectable_cell(filter_value($port_result['vlan_name'], get_request_var('filter')), $key, '', 'left');
			form_selectable_cell(mactrack_aggregate_last_seen($port_result['scan_date'], $latest_scan, (int) $port_result['active_last']), $key, '', 'left');
			form_selectable_cell($port_result['count_rec'], $key, '', 'right');

			if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
				form_checkbox_cell($port_result['mac_address'], $key);
			}

			form_end_row();
		}
	} else {
		if (get_request_var('site_id') == -1 && get_request_var('device_id') == -1) {
			print "<tr><td colspan='10'><em>" . __('You must first choose a Site, Device or other search criteria.', 'mactrack') . '</em></td></tr>';
		} else {
			print "<tr><td colspan='10'><em>" . __('No Mactrack Port Results Found', 'mactrack') . '</em></td></tr>';
		}
	}

	html_end_box(false);

	if (cacti_sizeof($port_results)) {
		print $nav;
		mactrack_display_stats();
	}

	if (api_plugin_user_realm_auth('mactrack_macauth.php')) {
		// draw the dropdown containing a list of available actions for this form
		draw_actions_dropdown($mactrack_view_agg_macs_actions);

		form_end();
	}
}

/**
 * Renders the search/site/device/VLAN/MAC/port-name/IP/authorized/
 * scan-date filter form controls for the MACs list view.
 *
 * @return void
 *
 * @global array $item_rows              Rows-per-page option list used
 *                                       to populate the rows dropdown.
 * @global array $rows_selector          Reserved/declared for parity
 *                                       with other functions in this
 *                                       file; not used directly here.
 * @global array $mactrack_search_types  Filter-type option list (e.g.
 *                                       matches/contains/begins with)
 *                                       used to populate the MAC/port
 *                                       name/IP filter type dropdowns.
 */
function mactrack_mac_filter(): void {
	global $item_rows, $rows_selector, $mactrack_search_types;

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
						<?php print __('Site', 'mactrack'); ?>
					</td>
					<td>
						<select id='site_id'>
							<option value='-1'<?php if (get_request_var('site_id') == '-1') {?> selected<?php }?>><?php print __('N/A', 'mactrack'); ?></option>
							<?php
							$sites = db_fetch_assoc('SELECT site_id,site_name FROM mac_track_sites ORDER BY site_name');

	if (cacti_sizeof($sites)) {
		foreach ($sites as $site) {
			print '<option value="' . $site['site_id'] . '"';

			if (get_request_var('site_id') == $site['site_id']) {
				print ' selected';
			} print '>' . html_escape($site['site_name']) . '</option>';
		}
	}
	?>
						</select>
					</td>
					<td>
						<?php print __('Device', 'mactrack'); ?>
					</td>
					<td>
						<select id='device_id'>
							<option value='-1'<?php if (get_request_var('device_id') == '-1') {?> selected<?php }?>><?php print __('All', 'mactrack'); ?></option>
							<?php
	if (get_request_var('site_id') == -1) {
		$filter_devices = db_fetch_assoc('SELECT device_id, device_name, hostname
									FROM mac_track_devices
									ORDER BY device_name');
	} else {
		$filter_devices = db_fetch_assoc_prepared('SELECT device_id, device_name, hostname
									FROM mac_track_devices
									WHERE site_id = ?
									ORDER BY device_name',
			[get_request_var('site_id')]);
	}

	if (cacti_sizeof($filter_devices)) {
		foreach ($filter_devices as $filter_device) {
			print '<option value=" ' . $filter_device['device_id'] . '"';

			if (get_request_var('device_id') == $filter_device['device_id']) {
				print ' selected';
			} print '>' . html_escape($filter_device['device_name'] . '(' . $filter_device['hostname'] . ')') . '</option>';
		}
	}
	?>
						</select>
					</td>
					<td>
						<?php print __('MAC\'s', 'mactrack'); ?>
					</td>
					<td>
						<select id='rows'>
							<?php
	if (cacti_sizeof($rows_selector)) {
		foreach ($rows_selector as $key => $value) {
			print '<option value="' . $key . '"';

			if (get_request_var('rows') == $key) {
				print ' selected';
			} print '>' . $value . '</option>\n';
		}
	}
	?>
						</select>
					</td>
					<td>
						<span class='nowrap'>
							<button type='submit' id='go' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __esc('Go', 'mactrack'); ?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget'><?php print __esc('Clear', 'mactrack'); ?></button>
							<button type='button' id='export' class='ui-button ui-corner-all ui-widget'><?php print __esc('Export', 'mactrack'); ?></button>
						</span>
					</td>
				</tr>
			</table>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('IP', 'mactrack'); ?>
					</td>
					<td>
						<select id='ip_filter_type_id'>
							<?php
	for ($i = 1; $i <= cacti_sizeof($mactrack_search_types); $i++) {
		print "<option value='" . $i . "'";

		if (get_request_var('ip_filter_type_id') == $i) {
			print ' selected';
		} print '>' . $mactrack_search_types[$i] . '</option>';
	}
	?>
						</select>
					</td>
					<td>
						<input type='text' id='ip_filter' size='25' value='<?php print html_escape_request_var('ip_filter'); ?>'>
					</td>
					<td>
						<?php print __('VLAN Name', 'mactrack'); ?>
					</td>
					<td>
						<select id='vlan'>
							<option value='-1'<?php if (get_request_var('vlan') == '-1') {?> selected<?php }?>><?php print __('All', 'mactrack'); ?></option>
							<?php
	$sql_where = '';

	if (get_request_var('device_id') != '-1') {
		$sql_where = 'WHERE device_id=' . get_filter_request_var('device_id');
	}

	if (get_request_var('site_id') != '-1') {
		if ($sql_where != '') {
			$sql_where .= ' AND site_id=' . get_filter_request_var('site_id');
		} else {
			$sql_where = 'WHERE site_id=' . get_filter_request_var('site_id');
		}
	}

	$vlans = db_fetch_assoc("SELECT DISTINCT vlan_id, vlan_name
								FROM mac_track_vlans
								$sql_where
								ORDER BY vlan_name ASC");

	if (cacti_sizeof($vlans)) {
		foreach ($vlans as $vlan) {
			print '<option value="' . $vlan['vlan_id'] . '"';

			if (get_request_var('vlan') == $vlan['vlan_id']) {
				print ' selected';
			} print '>' . html_escape($vlan['vlan_name']) . '</option>';
		}
	}
	?>
						</select>
					</td>
					<td>
						<?php print __('Show', 'mactrack'); ?>
					</td>
					<td>
						<select id='scan_date'>
							<option value='1'<?php if (get_request_var('scan_date') == '1') {?> selected<?php }?>><?php print __('All', 'mactrack'); ?></option>
							<option value='2'<?php if (get_request_var('scan_date') == '2') {?> selected<?php }?>><?php print __('Most Recent', 'mactrack'); ?></option>
							<option value='3'<?php if (get_request_var('scan_date') == '3') {?> selected<?php }?>><?php print __('Aggregated', 'mactrack'); ?></option>
							<?php

	$scan_dates = db_fetch_assoc('SELECT scan_date FROM mac_track_scan_dates ORDER BY scan_date DESC');

	if (cacti_sizeof($scan_dates)) {
		foreach ($scan_dates as $scan_date) {
			print '<option value="' . $scan_date['scan_date'] . '"';

			if (get_request_var('scan_date') == $scan_date['scan_date']) {
				print ' selected';
			} print '>' . $scan_date['scan_date'] . '</option>';
		}
	}
	?>
						</select>
					</td>
				</tr>
				<tr>
					<td>
						<?php print __('MAC', 'mactrack'); ?>
					</td>
					<td>
						<select id='mac_filter_type_id'>
							<?php
	for ($i = 1; $i <= cacti_sizeof($mactrack_search_types) - 2; $i++) {
		print "<option value='" . $i . "'";

		if (get_request_var('mac_filter_type_id') == $i) {
			print ' selected';
		} print '>' . $mactrack_search_types[$i] . '</option>';
	}
	?>
						</select>
					</td>
					<td>
						<input type='text' id='mac_filter' size='25' value='<?php print html_escape_request_var('mac_filter'); ?>'>
					</td>
					<td>
						<?php print __('Authorized', 'mactrack'); ?>
					</td>
					<td>
						<select id='authorized'>
							<option value='-1'<?php if (get_request_var('authorized') == '-1') {?> selected<?php }?>><?php print __('All', 'mactrack'); ?></option>
							<option value='1'<?php if (get_request_var('authorized') == '1') {?> selected<?php }?>><?php print __('Yes', 'mactrack'); ?></option>
							<option value='0'<?php if (get_request_var('authorized') == '0') {?> selected<?php }?>><?php print __('No', 'mactrack'); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<td>
						<?php print __('Portname', 'mactrack'); ?>
					</td>
					<td>
						<select id='port_name_filter_type_id'>
							<?php
	for ($i = 1; $i <= cacti_sizeof($mactrack_search_types); $i++) {
		print "<option value='" . $i . "'";

		if (get_request_var('port_name_filter_type_id') == $i) {
			print ' selected';
		} print '>' . $mactrack_search_types[$i] . '</option>';
	}
	?>
						</select>
					</td>
					<td>
						<input type='text' id='port_name_filter' size='25' value='<?php print html_escape_request_var('port_name_filter'); ?>'>
					</td>
					<td colspan='2'>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_mactrack_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = urlPath+'plugins/mactrack/mactrack_view_macs.php?report=macs&header=false';
				strURL += '&site_id=' + $('#site_id').val();
				strURL += '&device_id=' + $('#device_id').val();
				strURL += '&rows=' + $('#rows').val();
				strURL += '&mac_filter_type_id=' + $('#mac_filter_type_id').val();
				strURL += '&mac_filter=' + $('#mac_filter').val();
				strURL += '&filter=' + $('#filter').val();
				strURL += '&ip_filter_type_id=' + $('#ip_filter_type_id').val();
				strURL += '&ip_filter=' + $('#ip_filter').val();
				strURL += '&port_name_filter_type_id=' + $('#port_name_filter_type_id').val();
				// Port descriptions carry '#' and '&', which truncate or extend the query
				// string when concatenated raw.
				strURL += '&port_name_filter=' + encodeURIComponent($('#port_name_filter').val());
				strURL += '&scan_date=' + $('#scan_date').val();
				strURL += '&authorized=' + $('#authorized').val();
				strURL += '&vlan=' + $('#vlan').val();

				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				strURL  = urlPath+'plugins/mactrack/mactrack_view_macs.php?report=macs&header=false&clear=true';
				loadPageNoHeader(strURL);
			}

			function exportRows() {
				strURL  = urlPath+'plugins/mactrack/mactrack_view_macs.php?report=macs&export=true';
				document.location = strURL;
			}

			$(function() {
				$('#site_id, #device_id, #rows, #vlan, #scan_date, #authorized').on('change', function() {
					applyFilter();
				});

				$('#mactrack').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});

				$('#clear').on('click', function() {
					clearFilter();
				});

				$('#export').on('click', function() {
					exportRows();
				});

				// Authorization pill drill-down: set the Authorized filter to the
				// clicked state, then re-apply the filter.
				$('.mactrackPill').off('click').on('click', function() {
					var authorized = $(this).attr('data-mac-authorized');

					if (authorized === undefined || !$('#authorized').length) {
						return;
					}

					$('#authorized').val(authorized);

					applyFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php
}
