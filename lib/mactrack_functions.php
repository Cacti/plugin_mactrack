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

// Partition helpers used by the poller and by database maintenance. These
// run when the file is first loaded, before any test starts measuring.
// @codeCoverageIgnoreStart
include_once(__DIR__ . '/mactrack_partitions.php');
include_once(__DIR__ . '/mactrack_partition_ops.php');
include_once(__DIR__ . '/mactrack_partition_rebuild.php');
include_once(__DIR__ . '/mactrack_activity.php');
// @codeCoverageIgnoreEnd

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The `nonce="..."` attribute when supported, otherwise ''.
 */
function plugin_mactrack_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

if (!function_exists('graph_view_has_untemplated_graphs')) {
	/**
	 * Polyfill for the helper Cacti 1.2.x defines in graph_view.php and calls
	 * from html_graph_preview_filter() (lib/html_graph.php). Plugin pages such
	 * as the MacTrack Graphs tab render that filter without loading
	 * graph_view.php, so the call would otherwise be a fatal "undefined
	 * function". Declared only when core has not already defined it.
	 *
	 * @param string $templates_where Device restriction for the current filter.
	 *
	 * @return bool True when an allowed graph without a Graph Template exists.
	 */
	function graph_view_has_untemplated_graphs(string $templates_where = ''): bool {
		$sql_where  = '(gl.graph_template_id = 0)' . ($templates_where != '' ? ' AND ' . $templates_where : '');
		$total_rows = 0;

		get_allowed_graphs($sql_where, '', '1', $total_rows);

		return ($total_rows > 0);
	}
}

// register these scanning functions
global $mactrack_scanning_functions;

$mactrack_scanning_functions ??= [];
array_push($mactrack_scanning_functions, 'get_generic_dot1q_switch_ports', 'get_generic_switch_ports', 'get_generic_wireless_ports');

global $mactrack_scanning_functions_ip;

$mactrack_scanning_functions_ip ??= [];
array_push($mactrack_scanning_functions_ip, 'get_standard_arp_table', 'get_netscreen_arp_table');

global $mactrack_device_status;

$mactrack_device_status ??= [
		1 => __('Idle', 'mactrack'),
		2 => __('Running', 'mactrack'),
		3 => __('No method', 'mactrack'),
		4 => __('Authentication Success', 'mactrack'),
		5 => __('Authentication Failed', 'mactrack'),
		6 => __('Authorization Success', 'mactrack'),
		7 => __('Authorization Failed', 'mactrack')
	];

/**
 * plugin_get_rows_per_page - resolve rows-per-page from request vars
 *
 * @return int
 */
function plugin_get_rows_per_page(): int {
	$rows = get_request_var('rows');

	if ($rows == -1) {
		return read_config_option('num_rows_table');
	}

	if ($rows == -2) {
		return 999999;
	}

	return $rows;
}

/**
 * Logs a MacTrack debug/informational message to the Cacti log,
 * auto-prefixing plain messages with 'DEBUG:' and escalating to low
 * verbosity for messages containing 'ERROR:' or when global debug mode
 * is enabled. Also echoes the message directly to the browser when
 * running in web/CLI-web-simulation context (and it isn't a raw SQL
 * dump).
 *
 * @param string $message The message to log.
 *
 * @return void
 *
 * @global bool  $debug  Whether debug output is enabled.
 * @global bool  $web    Whether this is running in a web-output
 *                       context.
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function mactrack_debug($message): void {
	global $debug, $web, $config;

	$print_output = !(isset($web) && $web);

	if (isset($web) && $web && is_string($message) && !substr_count($message, 'SQL')) {
		print(html_escape($message) . '<br>');
	}

	$debug_level = POLLER_VERBOSITY_HIGH;

	if (substr_count($message, 'ERROR:') || $debug) {
		$debug_level = POLLER_VERBOSITY_LOW;
	}

	if (!preg_match('~(\w): .*~',$message)) {
		$message = 'DEBUG: ' . $message;
	}

	cacti_log($message, $print_output, 'MACTRACK', $debug_level);
}

/**
 * Rebuilds the cached list of registered vendor scanning functions
 * (port, ARP/IP, and 802.1x scanners) in the mac_track_scanning_functions
 * table, truncating and repopulating it from the currently loaded
 * mactrack_vendors.php definitions plus "Not Applicable" placeholder
 * entries for each scan type.
 *
 * @return void
 *
 * @global array $config                              Cacti global
 *                                                    configuration
 *                                                    array; used to
 *                                                    locate the vendor
 *                                                    definitions file.
 * @global array $mactrack_scanning_functions_ip       Registered
 *                                                    ARP/IP scanning
 *                                                    function names.
 * @global array $mactrack_scanning_functions          Registered port
 *                                                    scanning function
 *                                                    names.
 * @global array $mactrack_scanning_functions_dot1x    Registered 802.1x
 *                                                    scanning function
 *                                                    names.
 */
function mactrack_rebuild_scanning_funcs(): void {
	global $config, $mactrack_scanning_functions_ip, $mactrack_scanning_functions, $mactrack_scanning_functions_dot1x;

	if (defined('CACTI_BASE_PATH')) {
		$config['base_path'] = CACTI_BASE_PATH;
	}

	db_execute('TRUNCATE TABLE mac_track_scanning_functions');

	require_once($config['base_path'] . '/plugins/mactrack/lib/mactrack_vendors.php');

	// store the list of registered mactrack scanning functions
	db_execute("REPLACE INTO mac_track_scanning_functions
		(scanning_function,type)
		VALUES ('Not Applicable - Router', '1')");

	if (isset($mactrack_scanning_functions)) {
		foreach ($mactrack_scanning_functions as $scanning_function) {
			db_execute_prepared('REPLACE INTO mac_track_scanning_functions
				(scanning_function, type)
				VALUES (?, ?)',
				[$scanning_function, 1]);
		}
	}

	db_execute("REPLACE INTO mac_track_scanning_functions
		(scanning_function,type)
		VALUES ('Not Applicable - Switch/Hub', '2')");

	if (isset($mactrack_scanning_functions_ip)) {
		foreach ($mactrack_scanning_functions_ip as $scanning_function) {
			db_execute_prepared('REPLACE INTO mac_track_scanning_functions
				(scanning_function, type)
				VALUES (?, ?)',
				[$scanning_function, 2]);
		}
	}

	db_execute("REPLACE INTO mac_track_scanning_functions
		(scanning_function,type)
		VALUES ('Not Applicable', '3')");

	if (isset($mactrack_scanning_functions_dot1x)) {
		foreach ($mactrack_scanning_functions_dot1x as $scanning_function) {
			db_execute_prepared('REPLACE INTO mac_track_scanning_functions
				(scanning_function, type)
				VALUES (?, ?)',
				[$scanning_function, 3]);
		}
	}
}

/**
 * Strips leading/trailing alphabetic characters and bracket/brace/
 * parenthesis characters from a string, typically used to clean up
 * SNMP-returned type/status strings that mix a numeric value with
 * descriptive text.
 *
 * @param string $string The string to strip (default '').
 *
 * @return string The trimmed string.
 */
function mactrack_strip_alpha($string = ''): string {
	return trim($string, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ()[]{}');
}

/**
 * Checks whether the current user is permitted to access the given
 * Cacti permission realm.
 *
 * @param int $realm_id The realm id to check.
 *
 * @return bool True if access is allowed, false otherwise.
 */
function mactrack_check_user_realm($realm_id): bool {
	return is_realm_allowed($realm_id);
}

/**
 * Validates that a device is reachable via SNMP, first trying its
 * configured default read string, and if that fails, searching its
 * configured alternate read strings for one that works; updates the
 * device's snmp_status and, when a different working read string is
 * found, its snmp_readstring.
 *
 * @param array &$device The device record to validate; updated in
 *                       place with the detected SNMP status and
 *                       working read string.
 *
 * @return bool True if the device responded to SNMP (host is up),
 *              false otherwise.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function valid_snmp_device(&$device): bool {
	global $config;

	// initialize variable
	$host_up               = false;
	$device['snmp_status'] = HOST_DOWN;

	// force php to return numeric oid's
	cacti_oid_numeric_format();

	// if the first read did not work, loop until found
	$snmp_sysObjectID = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
		'.1.3.6.1.2.1.1.2.0', $device['snmp_version'],
		$device['snmp_username'], $device['snmp_password'],
		$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
		$device['snmp_priv_protocol'], $device['snmp_context'],
		$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

	$snmp_sysObjectID = str_replace('enterprises', '.1.3.6.1.4.1', $snmp_sysObjectID);
	$snmp_sysObjectID = str_replace('OID: ', '', $snmp_sysObjectID);
	$snmp_sysObjectID = str_replace('.iso', '.1', $snmp_sysObjectID);

	if ($snmp_sysObjectID != '' &&
		$snmp_sysObjectID    != 'U' &&
		(!substr_count($snmp_sysObjectID, 'No Such Object')) &&
		(!substr_count($snmp_sysObjectID, 'Error In'))) {
		$snmp_sysObjectID      = trim(str_replace('"','', $snmp_sysObjectID));
		$host_up               = true;
		$device['snmp_status'] = HOST_UP;
	} else {
		// loop through the default and then other common for the correct answer
		$snmp_options = db_fetch_assoc_prepared('SELECT * from mac_track_snmp_items WHERE snmp_id = ? ORDER BY sequence', [$device['snmp_options']]);

		if (cacti_sizeof($snmp_options)) {
			foreach ($snmp_options as $snmp_option) {
				// update $device for later db update via db_update_device_status
				$device['snmp_readstring']      = $snmp_option['snmp_readstring'];
				$device['snmp_version']         = $snmp_option['snmp_version'];
				$device['snmp_username']        = $snmp_option['snmp_username'];
				$device['snmp_password']        = $snmp_option['snmp_password'];
				$device['snmp_auth_protocol']   = $snmp_option['snmp_auth_protocol'];
				$device['snmp_priv_passphrase'] = $snmp_option['snmp_priv_passphrase'];
				$device['snmp_priv_protocol']   = $snmp_option['snmp_priv_protocol'];
				$device['snmp_context']         = $snmp_option['snmp_context'];
				$device['snmp_port']            = $snmp_option['snmp_port'];
				$device['snmp_timeout']         = $snmp_option['snmp_timeout'];
				$device['snmp_retries']         = $snmp_option['snmp_retries'];

				$snmp_sysObjectID = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
					'.1.3.6.1.2.1.1.2.0', $device['snmp_version'],
					$device['snmp_username'], $device['snmp_password'],
					$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
					$device['snmp_priv_protocol'], $device['snmp_context'],
					$device['snmp_port'], $device['snmp_timeout'],
					$device['snmp_retries']);

				$snmp_sysObjectID = str_replace('enterprises', '.1.3.6.1.4.1', $snmp_sysObjectID);
				$snmp_sysObjectID = str_replace('OID: ', '', $snmp_sysObjectID);
				$snmp_sysObjectID = str_replace('.iso', '.1', $snmp_sysObjectID);

				if ($snmp_sysObjectID != '' &&
					$snmp_sysObjectID    != 'U' &&
					(!substr_count($snmp_sysObjectID, 'No Such Object')) &&
					(!substr_count($snmp_sysObjectID, 'Error In'))) {
					$snmp_sysObjectID          = trim(str_replace("'", '', $snmp_sysObjectID));
					$device['snmp_readstring'] = $snmp_option['snmp_readstring'];
					$device['snmp_status']     = HOST_UP;
					$host_up                   = true;
					// update cacti device, if required
					sync_mactrack_to_cacti($device);
					// update to mactrack itself is done by db_update_device_status in mactrack_scanner.php
					// TODO: if db_update_device_status would use api_mactrack_device_save, there would be no need to call sync_mactrack_to_cacti here
					// but currently the parameter set doesn't match
					mactrack_debug('Result found on Option Set (' . $snmp_option['snmp_id'] . ') Sequence (' . $snmp_option['sequence'] . '): ' . $snmp_sysObjectID);

					break; // no need to continue if we have a match
				} else {
					$device['snmp_status'] = HOST_DOWN;
					$host_up               = false;
				}
			}
		}
	}

	if ($host_up) {
		$device['snmp_sysObjectID'] = $snmp_sysObjectID;

		// get system name
		$snmp_sysName = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
			'.1.3.6.1.2.1.1.5.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		if ($snmp_sysName != '') {
			$snmp_sysName           = trim(strtr($snmp_sysName,'"',' '));
			$device['snmp_sysName'] = $snmp_sysName;
		}

		// get system location
		$snmp_sysLocation = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
			'.1.3.6.1.2.1.1.6.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		if ($snmp_sysLocation != '') {
			$snmp_sysLocation           = trim(strtr($snmp_sysLocation,'"',' '));
			$device['snmp_sysLocation'] = $snmp_sysLocation;
		}

		// get system contact
		$snmp_sysContact = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
			'.1.3.6.1.2.1.1.4.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		if ($snmp_sysContact != '') {
			$snmp_sysContact           = trim(strtr($snmp_sysContact,'"',' '));
			$device['snmp_sysContact'] = $snmp_sysContact;
		}

		// get system description
		$snmp_sysDescr = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
			'.1.3.6.1.2.1.1.1.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		if ($snmp_sysDescr != '') {
			$snmp_sysDescr           = trim(strtr($snmp_sysDescr,'"',' '));
			$device['snmp_sysDescr'] = $snmp_sysDescr;
		}

		// get system uptime
		$snmp_sysUptime = @cacti_snmp_get($device['hostname'], $device['snmp_readstring'],
			'.1.3.6.1.2.1.1.3.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		if ($snmp_sysUptime != '') {
			$snmp_sysUptime           = trim(strtr($snmp_sysUptime,'"',' '));
			$device['snmp_sysUptime'] = $snmp_sysUptime;
		}
	}

	return $host_up;
}

/**
 * mactrack_snmp_pattern_match - Return true when $value satisfies the device
 * type match $pattern.
 *
 * A '*' in the pattern is treated as a wildcard that splits it into tokens;
 * every non-empty token must appear somewhere in $value (logical AND). Without
 * a '*' the whole pattern must appear in $value as a substring. An empty
 * pattern imposes no requirement and returns true.
 *
 * @param string $pattern Device type match string (sysDescr_match or sysObjectID_match).
 * @param string $value   The value read from the device (snmp_sysDescr or snmp_sysObjectID).
 *
 * @return bool
 */
function mactrack_snmp_pattern_match(string $pattern, string $value): bool {
	if ($pattern === '') {
		return true;
	}

	if (strpos($pattern, '*') !== false) {
		$parts = explode('*', $pattern);

		foreach ($parts as $part) {
			if ($part === '') {
				continue;
			}

			if (substr_count($value, $part) === 0) {
				return false;
			}
		}

		return true;
	}

	return (substr_count($value, $pattern) > 0);
}

/**
 * find_scanning_function - This function scans the mac_track_device_type database
 * for a valid scanning function and then returns an array with the current device
 * type and it's characteristics for the main mac_track_scanner function to call.
 * @param mixed $device
 * @param mixed $device_types
 */
function find_scanning_function(&$device, &$device_types): array {
	// scan all device_types to determine the function to call
	if (cacti_sizeof($device_types)) {
		foreach ($device_types as $device_type) {
			$sysDescr_pattern    = (string) $device_type['sysDescr_match'];
			$sysObjectID_pattern = (string) $device_type['sysObjectID_match'];

			$has_sysDescr    = ($sysDescr_pattern !== '');
			$has_sysObjectID = ($sysObjectID_pattern !== '');

			// A device type that supplies neither a sysDescr nor a sysObjectID
			// match has no criteria to identify a device, so it can never be a
			// positive match. Skipping it also prevents such an "empty" type
			// from acting as a catch-all that steals devices from more specific
			// device types later in the list.
			if (!$has_sysDescr && !$has_sysObjectID) {
				continue;
			}

			$sysDescr_match    = $has_sysDescr ? mactrack_snmp_pattern_match($sysDescr_pattern, (string) $device['snmp_sysDescr']) : false;
			$sysObjectID_match = $has_sysObjectID ? mactrack_snmp_pattern_match($sysObjectID_pattern, (string) $device['snmp_sysObjectID']) : false;

			// When both match patterns are supplied the device must satisfy
			// both of them. When only one is supplied the device only has to
			// satisfy that one.
			if ($has_sysDescr && $has_sysObjectID) {
				$matched = ($sysDescr_match && $sysObjectID_match);
			} elseif ($has_sysDescr) {
				$matched = $sysDescr_match;
			} else {
				$matched = $sysObjectID_match;
			}

			if ($matched) {
				$device['device_type_id'] = $device_type['device_type_id'];
				$device['scan_type']      = $device_type['device_type'];

				return $device_type;
			}
		}
	}

	return [];
}

/**
 * port_list_to_array - Takes a text list of ports and builds a trimmed array of
 * the resulting array.  Returns the array.  With the delimiter setting on Auto
 * Detect the list is also accepted when separated by pipes, commas or whitespace,
 * because port names such as the 1:5 of a stacked switch contain the ':' delimiter.
 *
 * @param mixed $port_list
 * @param mixed $delimiter
 *
 * @return array
 */
function port_list_to_array($port_list, $delimiter = ':'): array {
	$port_list  = (string) $port_list;
	$configured = (string) read_config_option('mt_ignorePorts_delim');
	$auto       = ($configured === '' || $configured === '-1');

	if ($auto) {
		// find the delimiter
		$t1 = cacti_sizeof(explode(':', $port_list));
		$t2 = cacti_sizeof(explode('|', $port_list));
		$t3 = cacti_sizeof(explode(' ', $port_list));

		if ($t1 > $t2 && $t1 > $t3) {
			$delimiter = ':';
		} elseif ($t2 > $t1 && $t2 > $t3) {
			$delimiter = '|';
		} elseif ($t3 > $t1 && $t3 > $t2) {
			$delimiter = ' ';
		}
	} else {
		$delimiter = $configured;
	}

	$ports = explode($delimiter, $port_list);

	if ($auto) {
		$ports = array_merge($ports, (array) preg_split('/[|,\s]+/', trim($port_list)));
	}

	$port_array = [];

	foreach ($ports as $port) {
		$port = trim($port);

		if ($port !== '') {
			$port_array[$port] = $port;
		}
	}

	return array_values($port_array);
}

/**
 * get_standard_arp_table - This function reads a devices ARP table for a site and stores
 * the IP address and MAC address combinations in the mac_track_ips table.
 * @param mixed $site
 * @param mixed $device
 */
function get_standard_arp_table($site, &$device): void {
	global $debug, $scan_date;

	$atEntries   = [];

	// get the atifIndexes for the device
	$atifIndexes = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.1', $device);

	if (cacti_sizeof($atifIndexes)) {
		mactrack_debug('atifIndexes data collection complete');
		$atPhysAddress = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.2', $device);
		mactrack_debug('atPhysAddress data collection complete');
		$atNetAddress  = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.3', $device);
		mactrack_debug('atNetAddress data collection complete');
	} else {
		// second attempt for Force10 Gear
		$atifIndexes   = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.1', $device);
		mactrack_debug('atifIndexes data collection complete');
		$atPhysAddress = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.2', $device, '', true);
		mactrack_debug('atPhysAddress data collection complete');
		$atNetAddress = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.3', $device);
		mactrack_debug('atNetAddress data collection complete');
	}

	$atifNames = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.1', $device);
	mactrack_debug('ifNames data collection complete. \'' . cacti_sizeof($atifNames) . '\' rows found!');

	// convert the mac address if necessary
	$keys = array_keys($atPhysAddress);
	$i    = 0;

	if (cacti_sizeof($atPhysAddress)) {
		foreach ($atPhysAddress as $atAddress) {
			$atPhysAddress[$keys[$i]] = xform_mac_address($atAddress);
			$i++;
		}
	}
	mactrack_debug('atPhysAddress MAC Address Conversion Completed');

	// get the ifNames for the device
	$keys = array_keys($atifIndexes);
	$i    = 0;

	if (cacti_sizeof($atifIndexes)) {
		foreach ($atifIndexes as $atifIndex) {
			$atEntries[$i]['atifName']      = isset($atifNames[$atifIndex]) ? $atifNames[$atifIndex] : '';
			$atEntries[$i]['atPhysAddress'] = isset($atPhysAddress[$keys[$i]]) ? $atPhysAddress[$keys[$i]] : '';
			$atEntries[$i]['atNetAddress']  = isset($atNetAddress[$keys[$i]]) ? xform_net_address($atNetAddress[$keys[$i]]) : '';
			$i++;
		}
	}
	mactrack_debug('atEntries assembly complete.');

	// output details to database, in batches rather than a row at a time
	if (cacti_sizeof($atEntries)) {
		foreach (array_chunk($atEntries, 500) as $batch) {
			$rows   = [];
			$params = [];

			foreach ($batch as $atEntry) {
				// check the mac_track_arp table if no IP address is found
				if ($atEntry['atNetAddress'] == '' && $atEntry['atPhysAddress'] !== '') {
					$atEntry['atNetAddress'] = db_check_for_ip($atEntry['atPhysAddress'], $device['site_id']);
					mactrack_debug('atNetAddress ****:' . $atEntry['atPhysAddress'] . '(' . $atEntry['atNetAddress'] . ')');
				}

				$rows[] = '(?, ?, ?, ?, ?, ?, ?, ?)';

				array_push($params,
					$device['site_id'],
					$device['device_id'],
					$device['hostname'],
					$device['device_name'],
					$atEntry['atifName'],
					$atEntry['atPhysAddress'],
					$atEntry['atNetAddress'],
					$scan_date);
			}

			db_execute_prepared('INSERT INTO mac_track_ips
				(site_id, device_id, hostname, device_name, port_number, mac_address, ip_address, scan_date)
				VALUES ' . implode(', ', $rows) . ' ' . mactrack_ips_on_duplicate(),
				$params);
		}
	}

	// save ip information for the device
	$device['ips_total'] = cacti_sizeof($atEntries);
	db_execute_prepared('UPDATE mac_track_devices
		SET ips_total = ?
		WHERE device_id = ?',
		[$device['ips_total'], $device['device_id']]);

	mactrack_debug('HOST: ' . $device['hostname'] . ', IP address information collection complete');
}

/**
 * build_InterfacesTable - This is a basic function that will scan Interfaces table
 * and return data.  It also stores data in the mac_track_interfaces table.  Some of the
 * data is also used for scanning purposes.
 * @param mixed $device
 * @param mixed $ifIndexes
 * @param mixed $getLinkPorts
 * @param mixed $getAlias
 */
function build_InterfacesTable(&$device, &$ifIndexes, $getLinkPorts = false, $getAlias = false): array {
	// initialize the interfaces array
	$ifInterfaces = [];

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete. \'' . cacti_sizeof($ifIndexes) . '\' rows found!');

	$ifTypes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.3', $device);

	if (cacti_sizeof($ifTypes)) {
		foreach ($ifTypes as $key => $value) {
			if (!is_numeric($value)) {
				$parts = explode('(', $value);

				if (isset($parts[1])) {
					$piece         = $parts[1];
					$ifTypes[$key] = str_replace(')', '', trim($piece));
				} else {
					$ifTypes[$key] = 'N/A';
				}
			}
		}
	}
	mactrack_debug('ifTypes data collection complete. \'' . cacti_sizeof($ifTypes) . '\' rows found!');

	$ifNames = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.1', $device);
	mactrack_debug('ifNames data collection complete. \'' . cacti_sizeof($ifNames) . '\' rows found!');

	// get ports names through use of ifAlias
	if ($getAlias) {
		$ifAliases = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.18', $device);
		mactrack_debug('ifAlias data collection complete. \'' . cacti_sizeof($ifAliases) . '\' rows found!');
	}

	// get ports that happen to be link ports
	if ($getLinkPorts) {
		$link_ports = get_link_port_status($device);
		mactrack_debug("ipAddrTable scanning for link ports data collection complete. '" . cacti_sizeof($link_ports) . "' rows found!");
	}

	// required only for interfaces table
	$db_data = db_fetch_assoc_prepared('SELECT * FROM mac_track_interfaces WHERE device_id = ? ORDER BY ifIndex', [$device['device_id']]);

	if (cacti_sizeof($db_data)) {
		foreach ($db_data as $interface) {
			$db_interface[$interface['ifIndex']] = $interface;
		}
	}

	// mark all interfaces as not present
	db_execute_prepared('UPDATE mac_track_interfaces
		SET present=0
		WHERE device_id= ?',
		[$device['device_id']]);

	$insert_prefix = 'INSERT INTO mac_track_interfaces (site_id, device_id, sysUptime,
		ifIndex, ifType, ifName, ifAlias, linkPort, vlan_id,
		vlan_name, vlan_trunk_status, ifSpeed, ifHighSpeed, ifDuplex,
		ifDescr, ifMtu, ifPhysAddress, ifAdminStatus, ifOperStatus, ifLastChange,
		ifInOctets, ifOutOctets, ifHCInOctets, ifHCOutOctets, ifInUcastPkts, ifOutUcastPkts,
		ifInDiscards, ifInErrors, ifInUnknownProtos, ifOutDiscards, ifOutErrors,
		ifInMulticastPkts, ifOutMulticastPkts, ifInBroadcastPkts, ifOutBroadcastPkts,
		int_ifInOctets, int_ifOutOctets, int_ifHCInOctets, int_ifHCOutOctets,
		int_ifInUcastPkts, int_ifOutUcastPkts, int_ifInDiscards, int_ifInErrors,
		int_ifInUnknownProtos, int_ifOutDiscards, int_ifOutErrors, int_ifInMulticastPkts,
		int_ifOutMulticastPkts, int_ifInBroadcastPkts, int_ifOutBroadcastPkts,
		int_discards_present, int_errors_present, last_down_time, last_up_time,
		stateChanges, present) VALUES ';

	$insert_suffix = ' ON DUPLICATE KEY UPDATE
		sysUptime=VALUES(sysUptime),
		ifType=VALUES(ifType),
		ifName=VALUES(ifName),
		ifAlias=VALUES(ifAlias),
		linkPort=VALUES(linkPort),
		vlan_id=VALUES(vlan_id),
		vlan_name=VALUES(vlan_name),
		vlan_trunk_status=VALUES(vlan_trunk_status),
		ifSpeed=VALUES(ifSpeed),
		ifHighSpeed=VALUES(ifHighSpeed),
		ifDuplex=VALUES(ifDuplex),
		ifDescr=VALUES(ifDescr),
		ifMtu=VALUES(ifMtu),
		ifPhysAddress=VALUES(ifPhysAddress),
		ifAdminStatus=VALUES(ifAdminStatus),
		ifOperStatus=VALUES(ifOperStatus),
		ifLastChange=VALUES(ifLastChange),
		ifInOctets=VALUES(ifInOctets),
		ifOutOctets=VALUES(ifOutOctets),
		ifHCInOctets=VALUES(ifHCInOctets),
		ifHCOutOctets=VALUES(ifHCOutOctets),
		ifInUcastPkts=VALUES(ifInUcastPkts),
		ifOutUcastPkts=VALUES(ifOutUcastPkts),
		ifInDiscards=VALUES(ifInDiscards),
		ifInErrors=VALUES(ifInErrors),
		ifInUnknownProtos=VALUES(ifInUnknownProtos),
		ifOutDiscards=VALUES(ifOutDiscards),
		ifOutErrors=VALUES(ifOutErrors),
		ifInMulticastPkts=VALUES(ifInMulticastPkts),
		ifOutMulticastPkts=VALUES(ifOutMulticastPkts),
		ifInBroadcastPkts=VALUES(ifInBroadcastPkts),
		ifOutBroadcastPkts=VALUES(ifOutBroadcastPkts),
		int_ifInOctets=VALUES(int_ifInOctets),
		int_ifOutOctets=VALUES(int_ifOutOctets),
		int_ifHCInOctets=VALUES(int_ifHCInOctets),
		int_ifHCOutOctets=VALUES(int_ifHCOutOctets),
		int_ifInUcastPkts=VALUES(int_ifInUcastPkts),
		int_ifOutUcastPkts=VALUES(int_ifOutUcastPkts),
		int_ifInDiscards=VALUES(int_ifInDiscards),
		int_ifInErrors=VALUES(int_ifInErrors),
		int_ifInUnknownProtos=VALUES(int_ifInUnknownProtos),
		int_ifOutDiscards=VALUES(int_ifOutDiscards),
		int_ifOutErrors=VALUES(int_ifOutErrors),
		int_ifInMulticastPkts=VALUES(int_ifInMulticastPkts),
		int_ifOutMulticastPkts=VALUES(int_ifOutMulticastPkts),
		int_ifInBroadcastPkts=VALUES(int_ifInBroadcastPkts),
		int_ifOutBroadcastPkts=VALUES(int_ifOutBroadcastPkts),
		int_discards_present=VALUES(int_discards_present),
		int_errors_present=VALUES(int_errors_present),
		last_down_time=VALUES(last_down_time),
		last_up_time=VALUES(last_up_time),
		stateChanges=VALUES(stateChanges),
		present="1"';

	$insert_vals   = '';
	$insert_params = [];

	$ifSpeed = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.5', $device);
	mactrack_debug("ifSpeed data collection complete. '" . cacti_sizeof($ifSpeed) . "' rows found!");

	$ifHighSpeed = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.15', $device);
	mactrack_debug("ifHighSpeed data collection complete. '" . cacti_sizeof($ifHighSpeed) . "' rows found!");

	$ifDuplex = xform_standard_indexed_data('.1.3.6.1.2.1.10.7.2.1.19', $device);
	mactrack_debug("ifDuplex data collection complete. '" . cacti_sizeof($ifDuplex) . "' rows found!");

	$ifDescr = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.2', $device);
	mactrack_debug("ifDescr data collection complete. '" . cacti_sizeof($ifDescr) . "' rows found!");

	$ifMtu = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.4', $device);
	mactrack_debug("ifMtu data collection complete. '" . cacti_sizeof($ifMtu) . "' rows found!");

	$ifPhysAddress = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.6', $device, '', true);
	mactrack_debug("ifPhysAddress data collection complete. '" . cacti_sizeof($ifPhysAddress) . "' rows found!");

	$ifAdminStatus = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.7', $device);

	if (cacti_sizeof($ifAdminStatus)) {
		foreach ($ifAdminStatus as $key => $value) {
			if ((substr_count(strtolower($value), 'up')) || ($value == '1')) {
				$ifAdminStatus[$key] = 1;
			} else {
				$ifAdminStatus[$key] = 0;
			}
		}
	}
	mactrack_debug("ifAdminStatus data collection complete. '" . cacti_sizeof($ifAdminStatus) . "' rows found!");

	$ifOperStatus = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.8', $device);

	if (cacti_sizeof($ifOperStatus)) {
		foreach ($ifOperStatus as $key=>$value) {
			if ((substr_count(strtolower($value), 'up')) || ($value == '1')) {
				$ifOperStatus[$key] = 1;
			} else {
				$ifOperStatus[$key] = 0;
			}
		}
	}
	mactrack_debug("ifOperStatus data collection complete. '" . cacti_sizeof($ifOperStatus) . "' rows found!");

	$ifLastChange = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.9', $device);
	mactrack_debug("ifLastChange data collection complete. '" . cacti_sizeof($ifLastChange) . "' rows found!");

	// get timing for rate information
	$prev_octets_time = strtotime($device['last_rundate']);
	$cur_octets_time  = time();

	if ($prev_octets_time == 0) {
		$divisor = false;
	} else {
		$divisor = $cur_octets_time - $prev_octets_time;
	}

	// if the device is snmpv2 use high speed and don't bother with the low speed stuff
	$ifInOctets = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.10', $device);
	mactrack_debug("ifInOctets data collection complete. '" . cacti_sizeof($ifInOctets) . "' rows found!");

	$ifOutOctets = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.16', $device);
	mactrack_debug("ifOutOctets data collection complete. '" . cacti_sizeof($ifOutOctets) . "' rows found!");

	if ($device['snmp_version'] > 1) {
		$ifHCInOctets = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.6', $device);
		mactrack_debug("ifHCInOctets data collection complete. '" . cacti_sizeof($ifHCInOctets) . "' rows found!");

		$ifHCOutOctets = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.10', $device);
		mactrack_debug("ifHCOutOctets data collection complete. '" . cacti_sizeof($ifHCOutOctets) . "' rows found!");
	}

	$ifInMulticastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.2', $device);
	mactrack_debug("ifInMulticastPkts data collection complete. '" . cacti_sizeof($ifInMulticastPkts) . "' rows found!");

	$ifOutMulticastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.4', $device);
	mactrack_debug("ifOutMulticastPkts data collection complete. '" . cacti_sizeof($ifOutMulticastPkts) . "' rows found!");

	$ifInBroadcastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.3', $device);
	mactrack_debug("ifInBroadcastPkts data collection complete. '" . cacti_sizeof($ifInBroadcastPkts) . "' rows found!");

	$ifOutBroadcastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.31.1.1.1.5', $device);
	mactrack_debug("ifOutBroadcastPkts data collection complete. '" . cacti_sizeof($ifOutBroadcastPkts) . "' rows found!");

	$ifInUcastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.11', $device);
	mactrack_debug("ifInUcastPkts data collection complete. '" . cacti_sizeof($ifInUcastPkts) . "' rows found!");

	$ifOutUcastPkts = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.17', $device);
	mactrack_debug("ifOutUcastPkts data collection complete. '" . cacti_sizeof($ifOutUcastPkts) . "' rows found!");

	// get information on error conditions
	$ifInDiscards = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.13', $device);
	mactrack_debug("ifInDiscards data collection complete. '" . cacti_sizeof($ifInDiscards) . "' rows found!");

	$ifInErrors = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.14', $device);
	mactrack_debug("ifInErrors data collection complete. '" . cacti_sizeof($ifInErrors) . "' rows found!");

	$ifInUnknownProtos = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.15', $device);
	mactrack_debug("ifInUnknownProtos data collection complete. '" . cacti_sizeof($ifInUnknownProtos) . "' rows found!");

	$ifOutDiscards = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.19', $device);
	mactrack_debug("ifOutDiscards data collection complete. '" . cacti_sizeof($ifOutDiscards) . "' rows found!");

	$ifOutErrors = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.20', $device);
	mactrack_debug("ifOutErrors data collection complete. '" . cacti_sizeof($ifOutErrors) . "' rows found!");

	$vlan_id    = '';
	$vlan_name  = '';
	$vlan_trunk = '';

	$i = 0;

	foreach ($ifIndexes as $ifIndex) {
		$ifInterfaces[$ifIndex]['ifIndex'] = $ifIndex;
		$ifInterfaces[$ifIndex]['ifName']  = (isset($ifNames[$ifIndex]) ? $ifNames[$ifIndex] : '');
		$ifInterfaces[$ifIndex]['ifType']  = (isset($ifTypes[$ifIndex]) ? $ifTypes[$ifIndex] : '');

		if ($getLinkPorts) {
			$ifInterfaces[$ifIndex]['linkPort'] = (isset($link_ports[$ifIndex]) ? $link_ports[$ifIndex] : '');
			$linkPort                           = (isset($link_ports[$ifIndex]) ? $link_ports[$ifIndex] : '');
		} else {
			$linkPort = 0;
		}

		if (($getAlias) && (cacti_sizeof($ifAliases))) {
			$ifInterfaces[$ifIndex]['ifAlias'] = (isset($ifAliases[$ifIndex]) ? $ifAliases[$ifIndex] : '');
			$ifAlias                           = (isset($ifAliases[$ifIndex]) ? $ifAliases[$ifIndex] : '');
		} else {
			$ifAlias = '';
		}

		// update the last up/down status
		if (!isset($db_interface[$ifIndex])) {
			if (isset($ifOperStatus[$ifIndex]) && $ifOperStatus[$ifIndex] == 1) {
				$last_up_time   = date('Y-m-d H:i:s');
				$stateChanges   = 0;
				$last_down_time = 0;
			} else {
				$stateChanges   = 0;
				$last_up_time   = 0;
				$last_down_time = date('Y-m-d H:i:s');
			}
		} else {
			$last_up_time   = $db_interface[$ifIndex]['last_up_time'];
			$last_down_time = $db_interface[$ifIndex]['last_down_time'];
			$stateChanges   = $db_interface[$ifIndex]['stateChanges'];

			if ($db_interface[$ifIndex]['ifOperStatus'] == 0) { // interface previously not up
				if (isset($ifOperStatus[$ifIndex]) && $ifOperStatus[$ifIndex] == 1) {
					// the interface just went up, mark the time
					$last_up_time = date('Y-m-d H:i:s');
					$stateChanges += 1;

					// if the interface has never been marked down before, make it the current time
					if ($db_interface[$ifIndex]['last_down_time'] == '0000-00-00 00:00:00') {
						$last_down_time = $last_up_time;
					}
				} else {
					// if the interface has never been down, make the current time
					$last_down_time = date('Y-m-d H:i:s');

					// if the interface stayed down, set the last up time if not set before
					if ($db_interface[$ifIndex]['last_up_time'] == '0000-00-00 00:00:00') {
						$last_up_time = date('Y-m-d H:i:s');
					}
				}
			} else {
				if (isset($ifOperStatus[$ifIndex]) && $ifOperStatus[$ifIndex] == 0) {
					// the interface just went down, mark the time
					$last_down_time = date('Y-m-d H:i:s');
					$stateChanges += 1;

					// if the interface has never been up before, mark it the current time
					if ($db_interface[$ifIndex]['last_up_time'] == '0000-00-00 00:00:00') {
						$last_up_time = date('Y-m-d H:i:s');
					}
				} else {
					$last_up_time = date('Y-m-d H:i:s');

					if ($db_interface[$ifIndex]['last_down_time'] == '0000-00-00 00:00:00') {
						$last_down_time = date('Y-m-d H:i:s');
					}
				}
			}
		}

		// do the in octets
		$int_ifInOctets = get_link_int_value('ifInOctets', $ifIndex, $ifInOctets, $db_interface, $divisor, 'traffic');

		// do the out octets
		$int_ifOutOctets = get_link_int_value('ifOutOctets', $ifIndex, $ifOutOctets, $db_interface, $divisor, 'traffic');

		$int_ifHCInOctets  = '';
		$int_ifHCOutOctets = '';

		if ($device['snmp_version'] > 1) {
			// do the in octets
			$int_ifHCInOctets = get_link_int_value('ifHCInOctets', $ifIndex, $ifHCInOctets, $db_interface, $divisor, 'traffic', '64');

			// do the out octets
			$int_ifHCOutOctets = get_link_int_value('ifHCOutOctets', $ifIndex, $ifHCOutOctets, $db_interface, $divisor, 'traffic', '64');
		}

		// accommodate values in high speed octets for interfaces that don't support 64 bit
		if (isset($ifInOctets[$ifIndex])) {
			if (!isset($ifHCInOctets[$ifIndex])) {
				$ifHCInOctets[$ifIndex] = isset($ifInOctets[$ifIndex]) ? $ifInOctets[$ifIndex] : '';
				$int_ifHCInOctets       = $int_ifInOctets;
			}
		}

		if (isset($ifOutOctets[$ifIndex])) {
			if (!isset($ifHCOutOctets[$ifIndex])) {
				$ifHCOutOctets[$ifIndex] = isset($ifOutOctets[$ifIndex]) ? $ifOutOctets[$ifIndex] : '';
				$int_ifHCOutOctets       = $int_ifOutOctets;
			}
		}

		$int_ifInMulticastPkts  = get_link_int_value('ifInMulticastPkts', $ifIndex, $ifInMulticastPkts, $db_interface, $divisor, 'traffic');
		$int_ifOutMulticastPkts = get_link_int_value('ifOutMulticastPkts', $ifIndex, $ifOutMulticastPkts, $db_interface, $divisor, 'traffic');
		$int_ifInBroadcastPkts  = get_link_int_value('ifInBroadcastPkts', $ifIndex, $ifInBroadcastPkts, $db_interface, $divisor, 'traffic');
		$int_ifOutBroadcastPkts = get_link_int_value('ifOutBroadcastPkts', $ifIndex, $ifOutBroadcastPkts, $db_interface, $divisor, 'traffic');
		$int_ifInUcastPkts      = get_link_int_value('ifInUcastPkts', $ifIndex, $ifInUcastPkts, $db_interface, $divisor, 'traffic');
		$int_ifOutUcastPkts     = get_link_int_value('ifOutUcastPkts', $ifIndex, $ifOutUcastPkts, $db_interface, $divisor, 'traffic');

		// see if in error's have been increasing
		$int_ifInErrors         = get_link_int_value('ifInErrors', $ifIndex, $ifInErrors, $db_interface, $divisor, 'errors');

		// see if out error's have been increasing
		$int_ifOutErrors        = get_link_int_value('ifOutErrors', $ifIndex, $ifOutErrors, $db_interface, $divisor, 'errors');

		if ($int_ifInErrors > 0 || $int_ifOutErrors > 0) {
			$int_errors_present = true;
		} else {
			$int_errors_present = false;
		}

		// see if in discards's have been increasing
		$int_ifInDiscards    = get_link_int_value('ifInDiscards', $ifIndex, $ifInDiscards, $db_interface, $divisor, 'errors');

		// see if out discards's have been increasing
		$int_ifOutDiscards   = get_link_int_value('ifOutDiscards', $ifIndex, $ifOutDiscards, $db_interface, $divisor, 'errors');

		if ($int_ifInDiscards > 0 || $int_ifOutDiscards > 0) {
			$int_discards_present = true;
		} else {
			$int_discards_present = false;
		}

		// see if in discards's have been increasing
		$int_ifInUnknownProtos = get_link_int_value('ifInUnknownProtos', $ifIndex, $ifInUnknownProtos, $db_interface, $divisor, 'errors');

		// format the update packet
		if ($i == 0) {
			$insert_vals .= ' ';
		} else {
			$insert_vals .= ',';
		}

		if (isset($ifTypes[$ifIndex])) {
			$type = $ifTypes[$ifIndex];
		} else {
			$type = 'Undefined';
		}

		if (isset($ifNames[$ifIndex])) {
			$name = $ifNames[$ifIndex];
		} else {
			$name = 'Undefined';
		}

		if (isset($ifSpeed[$ifIndex])) {
			$speed = $ifSpeed[$ifIndex];
		} else {
			$speed = 0;
		}

		if (isset($ifDescr[$ifIndex])) {
			$desc = $ifDescr[$ifIndex];
		} else {
			$desc = '';
		}

		if (isset($ifLastChange[$ifIndex]) && strpos($ifLastChange[$ifIndex], ':') !== false) {
			$ifLastChange[$ifIndex] = mactrack_timetics_to_seconds($ifLastChange[$ifIndex]);
		}

		$mac_address = isset($ifPhysAddress[$ifIndex]) ? xform_mac_address($ifPhysAddress[$ifIndex]) : '';

		$insert_row = [
			$device['site_id'], $device['device_id'],
			$device['snmp_sysUptime'] ?? '', $ifIndex,
			$type, $name,
			$ifAlias, $linkPort,
			$vlan_id, $vlan_name,
			$vlan_trunk, $speed,
			(isset($ifHighSpeed[$ifIndex]) ? $ifHighSpeed[$ifIndex] : ''),
			(isset($ifDuplex[$ifIndex]) ? $ifDuplex[$ifIndex] : ''),
			$desc,
			(isset($ifMtu[$ifIndex]) ? $ifMtu[$ifIndex] : ''),
			$mac_address,
			(isset($ifAdminStatus[$ifIndex]) ? $ifAdminStatus[$ifIndex] : ''),
			(isset($ifOperStatus[$ifIndex]) ? $ifOperStatus[$ifIndex] : ''),
			(isset($ifLastChange[$ifIndex]) ? $ifLastChange[$ifIndex] : ''),
			(isset($ifInOctets[$ifIndex]) ? $ifInOctets[$ifIndex] : ''),
			(isset($ifOutOctets[$ifIndex]) ? $ifOutOctets[$ifIndex] : ''),
			(isset($ifHCInOctets[$ifIndex]) ? $ifHCInOctets[$ifIndex] : ''),
			(isset($ifHCOutOctets[$ifIndex]) ? $ifHCOutOctets[$ifIndex] : ''),
			(isset($ifInUcastPkts[$ifIndex]) ? $ifInUcastPkts[$ifIndex] : ''),
			(isset($ifOutUcastPkts[$ifIndex]) ? $ifOutUcastPkts[$ifIndex] : ''),
			(isset($ifInDiscards[$ifIndex]) ? $ifInDiscards[$ifIndex] : ''),
			(isset($ifInErrors[$ifIndex]) ? $ifInErrors[$ifIndex] : ''),
			(isset($ifInUnknownProtos[$ifIndex]) ? $ifInUnknownProtos[$ifIndex] : ''),
			(isset($ifOutDiscards[$ifIndex]) ? $ifOutDiscards[$ifIndex] : ''),
			(isset($ifOutErrors[$ifIndex]) ? $ifOutErrors[$ifIndex] : ''),
			(isset($ifInMulticastPkts[$ifIndex]) ? $ifInMulticastPkts[$ifIndex] : ''),
			(isset($ifOutMulticastPkts[$ifIndex]) ? $ifOutMulticastPkts[$ifIndex] : ''),
			(isset($ifInBroadcastPkts[$ifIndex]) ? $ifInBroadcastPkts[$ifIndex] : ''),
			(isset($ifOutBroadcastPkts[$ifIndex]) ? $ifOutBroadcastPkts[$ifIndex] : ''),
			@$int_ifInOctets, @$int_ifOutOctets,
			@$int_ifHCInOctets, @$int_ifHCOutOctets,
			@$int_ifInUcastPkts, @$int_ifOutUcastPkts,
			@$int_ifInDiscards, @$int_ifInErrors,
			@$int_ifInUnknownProtos, @$int_ifOutDiscards,
			@$int_ifOutErrors, @$int_ifInMulticastPkts,
			@$int_ifOutMulticastPkts, @$int_ifInBroadcastPkts,
			@$int_ifOutBroadcastPkts, @$int_discards_present,
			$int_errors_present, $last_down_time,
			$last_up_time, $stateChanges, '1'
		];

		$insert_vals .= '(' . implode(', ', array_fill(0, cacti_sizeof($insert_row), '?')) . ')';

		array_push($insert_params, ...$insert_row);

		$i++;
	}

	mactrack_debug('ifInterfaces assembly complete: ' . strlen($insert_prefix . $insert_vals . $insert_suffix));

	if ($insert_vals != '') {
		// add/update records in the database
		db_execute_prepared($insert_prefix . $insert_vals . $insert_suffix, $insert_params);

		// remove all obsolete records from the database
		db_execute_prepared('DELETE FROM mac_track_interfaces
			WHERE present=0
			AND device_id = ?',
			[$device['device_id']]);

		// set the percent utilized fields, you can't do this for vlans
		db_execute_prepared('UPDATE mac_track_interfaces
			SET inBound=(int_ifHCInOctets*8)/(ifHighSpeed*10000), outBound=(int_ifHCOutOctets*8)/(ifHighSpeed*10000)
			WHERE ifHighSpeed>0
			AND ifName NOT LIKE "Vl%"
			AND device_id = ?',
			[$device['device_id']]);

		mactrack_debug('Adding IfInterfaces Records');
	}

	if ($device['host_id'] > 0) {
		mactrack_find_host_graphs($device['device_id'], $device['host_id']);
	}

	return $ifInterfaces;
}

/**
 * Converts an SNMP timeticks-style duration string (either
 * "days:hours:minutes:seconds" or "hours:minutes:seconds") into a
 * total number of seconds.
 *
 * @param string $timetics The colon-delimited duration string.
 *
 * @return int The total duration in seconds.
 */
function mactrack_timetics_to_seconds($timetics): int {
	$time  = 0;
	$parts = explode(':', $timetics);

	if (cacti_sizeof($parts) == 4) {
		$time += (int) $parts[0] * 86400;
		$time += (int) $parts[1] * 3600;
		$time += (int) $parts[2] * 60;
		$time += (int) round((float) $parts[3], 0);
	} elseif (cacti_sizeof($parts) == 3) {
		$time += (int) $parts[0] * 3600;
		$time += (int) $parts[1] * 60;
		$time += (int) round((float) $parts[2],0);
	}

	return $time;
}

/**
 * Finds and updates the mac_track_interface_graphs table with the
 * Cacti graphs currently associated with a device's interfaces
 * (matched via the ifName SNMP field on the host's data sources),
 * marking previously-linked-but-no-longer-present graphs for removal.
 *
 * @param int $device_id The MacTrack device id to update graph links
 *                       for.
 * @param int $host_id   The linked Cacti host id whose data
 *                       sources/graphs are inspected.
 *
 * @return void
 */
function mactrack_find_host_graphs($device_id, $host_id): void {
	$field_name = 'ifName';

	$local_data_ids = db_fetch_assoc_prepared('SELECT dl.*,
		hsc.field_name, hsc.field_value
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dl.id=dtd.local_data_id
		LEFT JOIN data_input AS di
		ON di.id=dtd.data_input_id
		LEFT JOIN data_template AS dt
		ON dl.data_template_id=dt.id
		LEFT JOIN host_snmp_cache AS hsc
		ON hsc.snmp_query_id=dl.snmp_query_id
		AND hsc.host_id=dl.host_id
		AND hsc.snmp_index=dl.snmp_index
		WHERE dl.id=dtd.local_data_id
		AND hsc.host_id = ?
		AND field_name = ?',
		[$host_id, $field_name]);

	$output_array    = [];

	if (cacti_sizeof($local_data_ids)) {
		foreach ($local_data_ids as $local_data_id) {
			$local_graph_ids = array_rekey(
				db_fetch_assoc_prepared('SELECT DISTINCT gtg.local_graph_id AS id, gtg.graph_template_id
					FROM graph_templates_graph AS gtg
					INNER JOIN graph_templates_item AS gti
					ON gtg.local_graph_id=gti.local_graph_id
					INNER JOIN data_template_rrd AS dtr
					ON gti.task_item_id=dtr.id
					WHERE gtg.local_graph_id>0
					AND dtr.local_data_id = ?',
					[$local_data_id['id']]),
				'id', 'graph_template_id'
			);

			if (cacti_sizeof($local_graph_ids)) {
				foreach ($local_graph_ids as $local_graph_id => $graph_template_id) {
					$output_array[$local_data_id['field_value']][$local_graph_id] = [$graph_template_id, $local_data_id['snmp_query_id']];
				}
			}
		}
	}

	$sql    = '';
	$params = [];
	$found  = 0;

	if (cacti_sizeof($output_array)) {
		$interfaces = array_rekey(
			db_fetch_assoc("SELECT device_id, ifIndex, $field_name
				FROM mac_track_interfaces
				WHERE device_id=$device_id"),
			$field_name, ['device_id', 'ifIndex']
		);

		if (cacti_sizeof($interfaces)) {
			foreach ($interfaces as $key => $data) {
				if (isset($output_array[$key])) {
					foreach ($output_array[$key] as $local_graph_id => $graph_details) {
						$sql .= ($sql != '' ? ', ' : '') . '(?, ?, ?, ?, ?, ?, ?, ?, ?, 1)';

						array_push($params,
							$data['ifIndex'],
							$key,
							$local_graph_id,
							$device_id,
							$host_id,
							$graph_details[1],
							$graph_details[0],
							$key,
							$field_name);

						$found++;
					}
				}
			}
		}
	}

	if ($found) {
		// let's make sure we mark everything gone first
		db_execute_prepared('UPDATE mac_track_interface_graphs
			SET present = 0
			WHERE device_id = ?
			AND host_id = ?',
			[$device_id, $host_id]);

		db_execute_prepared("INSERT INTO mac_track_interface_graphs
			(ifIndex, ifName, local_graph_id, device_id, host_id, snmp_query_id, graph_template_id, field_value, field_name, present)
			VALUES $sql
			ON DUPLICATE KEY UPDATE
				snmp_query_id=VALUES(snmp_query_id),
				graph_template_id=VALUES(graph_template_id),
				field_value=VALUES(field_value),
				field_name=VALUES(field_name),
				present=VALUES(present)", $params);

		db_execute_prepared('DELETE FROM mac_track_interface_graphs
			WHERE present = 0
			AND device_id = ?
			AND host_id = ?',
			[$device_id, $host_id]);
	}
}

/**
 * Computes the per-collection-interval delta for a 32-bit or 64-bit
 * SNMP interface counter (e.g. errors/discards), accounting for
 * counter overflow/rollover (both the "rolls to 0" and "counts
 * backward from overflow" styles) and for counter resets (where the
 * new value is smaller than the old value but not a plausible
 * rollover).
 *
 * @param string $snmp_oid      The interface counter OID/key used to
 *                             index $db_interface.
 * @param int    $ifIndex       The interface index being processed.
 * @param array  &$snmp_array   The newly collected SNMP values, keyed
 *                             by ifIndex.
 * @param array  &$db_interface The previously stored interface values,
 *                             keyed by ifIndex then $snmp_oid.
 * @param int|false $divisor    Value to divide the computed delta by
 *                             (e.g. to convert to a per-second rate), or
 *                             false when no interval is available.
 * @param string $type          Either 'errors' (default, counts
 *                             backward from overflow on rollover) or
 *                             any other value (counts forward past
 *                             overflow).
 * @param string $bits          Either '32' (default) or '64', selecting
 *                             the overflow/fudge-factor constants used.
 *
 * @return float The computed delta value (possibly divided by
 *               $divisor), or 0 when no prior/new value is available.
 */
function get_link_int_value($snmp_oid, $ifIndex, &$snmp_array, &$db_interface, $divisor, $type = 'errors', $bits = '32'): float {
	// 32bit and 64bit Integer Overflow Value
	if ($bits == '32') {
		$overflow   = 4294967295;
		// fudge factor
		$fudge      = 3000000001;
	} else {
		$overflow = 18446744065119617025;
		// fudge factor
		$fudge      = 300000000001;
	}

	// see if values have been increasing
	$int_value = 0;

	if (!isset($db_interface[$ifIndex][$snmp_oid])) {
		$int_value = 0;
	} elseif (!isset($snmp_array[$ifIndex])) {
		$int_value = 0;
	} elseif ($snmp_array[$ifIndex] != $db_interface[$ifIndex][$snmp_oid]) {
		// account for 2E32 rollover
		// there are two types of rollovers one rolls to 0
		// the other counts backwards.  let's make an educated guess
		if ($db_interface[$ifIndex][$snmp_oid] > $snmp_array[$ifIndex]) {
			// errors count backwards from overflow
			if ($type == 'errors') {
				if (($overflow - $db_interface[$ifIndex][$snmp_oid] + $snmp_array[$ifIndex]) < $fudge) {
					$int_value = $overflow - $db_interface[$ifIndex][$snmp_oid] + $snmp_array[$ifIndex];
				} else {
					$int_value = $db_interface[$ifIndex][$snmp_oid] - $snmp_array[$ifIndex];
				}
			} else {
				$int_value = $overflow - $db_interface[$ifIndex][$snmp_oid] + $snmp_array[$ifIndex];
			}
		} else {
			$int_value = $snmp_array[$ifIndex] - $db_interface[$ifIndex][$snmp_oid];
		}

		// account for counter resets
		$frequency = 0;
		$timing    = read_config_option('mt_collection_timing');

		if ($timing != 'disabled') {
			$frequency = $timing * 60;
		}

		if ($frequency > 0) {
			if ($db_interface[$ifIndex]['ifHighSpeed'] > 0) {
				if ($int_value > ($db_interface[$ifIndex]['ifHighSpeed'] * 1000000 * $frequency * 1.1)) {
					$int_value = $snmp_array[$ifIndex];
				}
			} else {
				if ($int_value > ($db_interface[$ifIndex]['ifSpeed'] * $frequency * 1.1 / 8)) {
					$int_value = $snmp_array[$ifIndex];
				}
			}
		}
	} else {
		$int_value = 0;
	}

	if (!$divisor) {
		return 0;
	} else {
		return $int_value / $divisor;
	}
}

/**
 * get_generic_switch_ports - This is a basic function that will scan the dot1d
 * OID tree for all switch port to MAC address association and stores in the
 * mac_track_temp_ports table for future processing in the finalization steps of the
 * scanning process.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_generic_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, mactrack_port_ignore_configured($device));

	get_base_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', true, $lowPort, $highPort);

	return $device;
}

/**
 * get_generic_dot1q_switch_ports - This is a basic function that will scan the dot1d
 * OID tree for all switch port to MAC address association and stores in the
 * mac_track_temp_ports table for future processing in the finalization steps of the
 * scanning process.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_generic_dot1q_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, mactrack_port_ignore_configured($device));

	get_base_dot1qTpFdbEntry_ports($site, $device, $ifInterfaces, '', true, $lowPort, $highPort);

	return $device;
}

/**
 * get_generic_wireless_ports - This is a basic function that will scan the dot1d
 * OID tree for all switch port to MAC address association and stores in the
 * mac_track_temp_ports table for future processing in the finalization steps of the
 * scanning process.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_generic_wireless_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, false, mactrack_port_ignore_configured($device));

	get_base_wireless_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', true, $lowPort, $highPort);

	return $device;
}

/**
 * get_base_dot1dTpFdbEntry_ports - This function will grab information from the
 * port bridge snmp table and return it to the calling progrem for further processing.
 * This is a foundational function for all vendor data collection functions.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $ifInterfaces
 * @param mixed $snmp_readstring
 * @param mixed $store_to_db
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_base_dot1dTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999, ?array $active_ports_array = null): array {
	global $debug, $scan_date;

	// initialize variables
	$port_keys          = [];
	$return_array       = [];
	$new_port_key_array = [];
	$port_key_array     = [];
	$port_number        = 0;
	$ports_active       = 0;
	$active_ports       = 0;
	$ports_total        = 0;

	// cisco uses a hybrid read string, if one is not defined, use the default
	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	// get the operational status of the ports; a caller scanning one VLAN
	// at a time walks it once and passes it in
	$active_ports_array ??= xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.8', $device);
	$indexes            = array_keys($active_ports_array);

	$i = 0;

	if (cacti_sizeof($active_ports_array)) {
		foreach ($active_ports_array as $port_info) {
			$port_info =  mactrack_strip_alpha($port_info);

			if (isset($indexes[$i]) && isset($ifInterfaces[$indexes[$i]]['ifType'])) {
				if ((($ifInterfaces[$indexes[$i]]['ifType'] >= 6) &&
					 ($ifInterfaces[$indexes[$i]]['ifType'] <= 9)) ||
					($ifInterfaces[$indexes[$i]]['ifType'] == 53) || // vlan
					($ifInterfaces[$indexes[$i]]['ifType'] == 161) || // port-channel
					($ifInterfaces[$indexes[$i]]['ifType'] == 71)) {
					if ($port_info == 1) {
						$ports_active++;
					}
				}
				$ports_total++;
			}

			$i++;
		}
	}
	$device['ports_active'] = $ports_active;

	if ($store_to_db) {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', TOTAL PORTS: ' . $ports_total . ', OPER PORTS: ' . $ports_active);

		$device['ports_total'] = $ports_total;
		$device['macs_active'] = 0;
	}

	if ($ports_active > 0) {
		// get bridge port to ifIndex mapping
		$bridgePortIfIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.17.1.4.1.2', $device, $snmp_readstring);

		$port_status = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.3', $device, $snmp_readstring);

		// get device active port numbers
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.2', $device, $snmp_readstring);

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		if (cacti_sizeof($port_numbers)) {
			foreach ($port_numbers as $key => $port_number) {
				if (($highPort == 0) ||
					(($port_number >= $lowPort) &&
					($port_number <= $highPort))) {
					if (!in_array($port_number, $ignore_ports, true)) {
						if ((isset($port_status[$key]) && $port_status[$key] == '3') ||
							(isset($port_status[$key]) && $port_status[$key] == '5')) {
							$port_key_array[$i]['key']         = $key;
							$port_key_array[$i]['port_number'] = $port_number;

							$i++;
						}
					}
				}
			}
		}

		/* compare the user ports to the bridge port data, store additional
		   relevant data about the port.
		*/
		$i = 0;

		if (cacti_sizeof($port_key_array)) {
			foreach ($port_key_array as $port_key) {
				// map bridge port to interface port and check type
				if ($port_key['port_number'] > 0) {
					if (cacti_sizeof($bridgePortIfIndexes)) {
						/* some hubs do not always return a port number in the bridge table.
						   test for it by isset and substitute the port number from the ifTable
						   if it isnt in the bridge table
						*/
						if (isset($bridgePortIfIndexes[$port_key['port_number']])) {
							$brPortIfIndex = @$bridgePortIfIndexes[$port_key['port_number']];
						} else {
							$brPortIfIndex = @$port_key['port_number'];
						}
						$brPortIfType = (isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '');
					} else {
						$brPortIfIndex = $port_key['port_number'];
						$brPortIfType  = (isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '');
					}

					if ((($brPortIfType >= 6 && $brPortIfType <= 9) ||
						  $brPortIfType == 53 || $brPortIfType == 161) &&
						empty($ifInterfaces[$brPortIfIndex]['linkPort'])) {
						// set some defaults
						$new_port_key_array[$i]['vlan_id']     = 'N/A';
						$new_port_key_array[$i]['vlan_name']   = 'N/A';
						$new_port_key_array[$i]['mac_address'] = 'NOT USER';
						$new_port_key_array[$i]['port_number'] = 'NOT USER';
						$new_port_key_array[$i]['port_name']   = 'N/A';

						// now set the real data
						$new_port_key_array[$i]['key']         = $port_key['key'];
						$new_port_key_array[$i]['port_number'] = $port_key['port_number'];
						// the mapped interface, so callers need not walk the map again
						$new_port_key_array[$i]['ifIndex']     = $bridgePortIfIndexes[$port_key['port_number']] ?? '';
						$new_port_key_array[$i]             += mactrack_interface_names($ifInterfaces, $brPortIfIndex);
						$i++;
					}
				}
			}
		}
		mactrack_debug('Port number information collected.');

		// map mac address
		// only continue if there were user ports defined
		if (cacti_sizeof($new_port_key_array)) {
			// get the bridges active MAC addresses
			$port_macs = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.1', $device, $snmp_readstring, true);

			if (cacti_sizeof($port_macs)) {
				foreach ($port_macs as $key => $port_mac) {
					$port_macs[$key] = xform_mac_address($port_mac);
				}
			}

			if (cacti_sizeof($new_port_key_array)) {
				foreach ($new_port_key_array as $key => $port_key) {
					$new_port_key_array[$key]['mac_address'] = (isset($port_macs[$port_key['key']]) ? $port_macs[$port_key['key']] : '');
					mactrack_debug("INDEX: '" . $key . "' MAC ADDRESS: " . $new_port_key_array[$key]['mac_address']);
				}
			}

			mactrack_debug('Port mac address information collected.');
		} else {
			mactrack_debug('No user ports on this network.');
		}
	} else {
		mactrack_debug('No user ports on this network.');
	}

	if ($store_to_db) {
		if ($ports_active <= 0) {
			$device['last_runmessage'] = 'Data collection completed ok';
		} elseif (cacti_sizeof($new_port_key_array)) {
			$device['last_runmessage'] = 'Data collection completed ok';
			$device['macs_active']     = cacti_sizeof($new_port_key_array);
			db_store_device_port_results($device, $new_port_key_array, $scan_date);
		} else {
			$device['last_runmessage'] = 'WARNING: Poller did not find active ports on this device.';
		}
	} else {
		return $new_port_key_array;
	}

	return $new_port_key_array;
}

/**
 * Obtains ARP table associations for Cisco Catalyst switches with
 * VRF/MPLS routing instances by walking the given ARP-related OID,
 * using a per-VLAN SNMP context when the read string encodes one (for
 * SNMP v3). Currently only tested on 6800-series switches.
 *
 * @param string $oid             The base SNMP OID to walk (e.g. the
 *                                ipNetToMediaPhysAddress OID).
 * @param array  &$device         The device record providing SNMP
 *                                connection details.
 * @param string $snmp_readstring Optional SNMP read community string
 *                                (or VRF/VLAN context string); falls
 *                                back to $device['snmp_readstring']
 *                                when empty.
 * @param bool   $hex             Whether to request hex-formatted
 *                                string output from the SNMP walk
 *                                (default false).
 *
 * @return array Indexed array of ['key' => ..., 'value' => ...]
 *               entries (IP address key, colon-formatted MAC address
 *               value).
 */
function get_ios_vrf_arp_table($oid, &$device, $snmp_readstring = '', $hex = false): array {
	$return_array = [];

	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	if ($device['snmp_version'] == '3' && substr_count($snmp_readstring,'vlan-')) {
		$snmp_context = $snmp_readstring;
	} else {
		$snmp_context = $device['snmp_context'];
	}

	$walk_array = cacti_snmp_walk($device['hostname'], $snmp_readstring,
		$oid, $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$snmp_context, $device['snmp_port'], $device['snmp_timeout'],
		$device['snmp_retries'], $device['max_oids'],
		SNMP_POLLER, $device['snmp_engine_id'],
		($hex ? SNMP_STRING_OUTPUT_HEX : SNMP_STRING_OUTPUT_GUESS));

	$i = 0;

	if (cacti_sizeof($walk_array)) {
		foreach ($walk_array as $walk_item) {
			$key                       = $walk_item['oid'];
			$key                       = preg_replace('/' . $oid . '\.[0-9]+\.1\./', '', $key);
			$return_array[$i]['key']   = $key;
			$return_array[$i]['value'] = str_replace(' ', ':', $walk_item['value']);

			$i++;
		}
	}

	return $return_array;
}

/**
 * get_base_wireless_dot1dTpFdbEntry_ports - This function will grab information from the
 * port bridge snmp table and return it to the calling progrem for further processing.
 * This is a foundational function for all vendor data collection functions.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $ifInterfaces
 * @param mixed $snmp_readstring
 * @param mixed $store_to_db
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_base_wireless_dot1dTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999): array {
	global $debug, $scan_date;

	// initialize variables
	$port_keys          = [];
	$return_array       = [];
	$new_port_key_array = [];
	$port_key_array     = [];
	$port_number        = 0;
	$ports_active       = 0;
	$active_ports       = 0;
	$ports_total        = 0;

	// cisco uses a hybrid read string, if one is not defined, use the default
	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	// get the operational status of the ports
	$active_ports_array = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.8', $device);
	$indexes            = array_keys($active_ports_array);

	$i = 0;

	if (cacti_sizeof($active_ports_array)) {
		foreach ($active_ports_array as $port_info) {
			$port_info =  mactrack_strip_alpha($port_info);

			if (((($ifInterfaces[$indexes[$i]]['ifType'] ?? '') >= 6) &&
				(($ifInterfaces[$indexes[$i]]['ifType'] ?? '') <= 9)) ||
				(($ifInterfaces[$indexes[$i]]['ifType'] ?? '') == 71)) {
				if ($port_info == 1) {
					$ports_active++;
				}
				$ports_total++;
			}
			$i++;
		}
	}

	if ($store_to_db) {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', TOTAL PORTS: ' . $ports_total . ', OPER PORTS: ' . $ports_active);

		$device['ports_active'] = $ports_active;
		$device['ports_total']  = $ports_total;
		$device['macs_active']  = 0;
	}

	if ($ports_active > 0) {
		// get bridge port to ifIndex mapping
		$bridgePortIfIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.17.1.4.1.2', $device, $snmp_readstring);

		$port_status = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.3', $device, $snmp_readstring);

		// get device active port numbers
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.2', $device, $snmp_readstring);

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		// get the bridge root port so we don't capture active ports on it
		$bridge_root_port = @cacti_snmp_get($device['hostname'], $snmp_readstring,
			'.1.3.6.1.2.1.17.2.7.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		if (cacti_sizeof($port_numbers)) {
			foreach ($port_numbers as $key => $port_number) {
				// skip the root port whether or not a port range is set
				if ((($highPort == 0) ||
					(($port_number >= $lowPort) &&
					($port_number <= $highPort))) &&
					($bridge_root_port != $port_number)) {
					if (!in_array($port_number, $ignore_ports, true)) {
						if ((@$port_status[$key] == '3') || (@$port_status[$key] == '5')) {
							$port_key_array[$i]['key']         = $key;
							$port_key_array[$i]['port_number'] = $port_number;

							$i++;
						}
					}
				}
			}
		}

		/* compare the user ports to the bridge port data, store additional
		   relevant data about the port.
		*/
		$i = 0;

		if (cacti_sizeof($port_key_array)) {
			foreach ($port_key_array as $port_key) {
				// map bridge port to interface port and check type
				if ($port_key['port_number'] > 0) {
					if (cacti_sizeof($bridgePortIfIndexes)) {
						$brPortIfIndex = @$bridgePortIfIndexes[$port_key['port_number']];
						$brPortIfType  = (isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '');
					} else {
						$brPortIfIndex = $port_key['port_number'];
						$brPortIfType  = (isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '');
					}

					if ((($brPortIfType >= 6) && ($brPortIfType <= 9)) || ($brPortIfType == 71)) {
						// set some defaults
						$new_port_key_array[$i]['vlan_id']     = 'N/A';
						$new_port_key_array[$i]['vlan_name']   = 'N/A';
						$new_port_key_array[$i]['mac_address'] = 'NOT USER';
						$new_port_key_array[$i]['port_number'] = 'NOT USER';
						$new_port_key_array[$i]['port_name']   = 'N/A';

						// now set the real data
						$new_port_key_array[$i]['key']         = $port_key['key'];
						$new_port_key_array[$i]['port_number'] = $port_key['port_number'];
						$new_port_key_array[$i]             += mactrack_interface_names($ifInterfaces, $brPortIfIndex);
						$i++;
					}
				}
			}
		}
		mactrack_debug('Port number information collected.');

		// map mac address
		// only continue if there were user ports defined
		if (cacti_sizeof($new_port_key_array)) {
			// get the bridges active MAC addresses
			$port_macs = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.1', $device, $snmp_readstring, true);

			if (cacti_sizeof($port_macs)) {
				foreach ($port_macs as $key => $port_mac) {
					$port_macs[$key] = xform_mac_address($port_mac);
				}
			}

			if (cacti_sizeof($new_port_key_array)) {
				foreach ($new_port_key_array as $key => $port_key) {
					$new_port_key_array[$key]['mac_address'] = @$port_macs[$port_key['key']];
					mactrack_debug("INDEX: '" . $key . "' MAC ADDRESS: " . $new_port_key_array[$key]['mac_address']);
				}
			}

			mactrack_debug('Port mac address information collected.');
		} else {
			mactrack_debug('No user ports on this network.');
		}
	} else {
		mactrack_debug('No user ports on this network.');
	}

	if ($store_to_db) {
		if ($ports_active <= 0) {
			$device['last_runmessage'] = 'Data collection completed ok';
		} elseif (cacti_sizeof($new_port_key_array)) {
			$device['last_runmessage'] = 'Data collection completed ok';
			$device['macs_active']     = cacti_sizeof($new_port_key_array);
			db_store_device_port_results($device, $new_port_key_array, $scan_date);
		} else {
			$device['last_runmessage'] = 'WARNING: Poller did not find active ports on this device.';
		}
	} else {
		return $new_port_key_array;
	}

	return $new_port_key_array;
}

/**
 * get_base_dot1qTpFdbEntry_ports - This function will grab information from the
 * port bridge snmp table and return it to the calling progrem for further processing.
 * This is a foundational function for all vendor data collection functions.
 * @param mixed $site
 * @param mixed $device
 * @param mixed $ifInterfaces
 * @param mixed $snmp_readstring
 * @param mixed $store_to_db
 * @param mixed $lowPort
 * @param mixed $highPort
 */
function get_base_dot1qTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999): array {
	global $debug, $scan_date;

	// initialize variables
	$port_keys          = [];
	$return_array       = [];
	$new_port_key_array = [];
	$port_key_array     = [];
	$port_number        = 0;
	$ports_active       = 0;
	$active_ports       = 0;
	$ports_total        = 0;

	// cisco uses a hybrid read string, if one is not defined, use the default
	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	// get the operational status of the ports
	$active_ports_array = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.8', $device);
	$indexes            = array_keys($active_ports_array);

	$i = 0;

	if (cacti_sizeof($active_ports_array)) {
		foreach ($active_ports_array as $port_info) {
			$port_info =  mactrack_strip_alpha($port_info);

			if (((($ifInterfaces[$indexes[$i]]['ifType'] ?? '') >= 6) &&
				(($ifInterfaces[$indexes[$i]]['ifType'] ?? '') <= 9)) ||
				(($ifInterfaces[$indexes[$i]]['ifType'] ?? '') == 71)) {
				if ($port_info == 1) {
					$ports_active++;
				}
				$ports_total++;
			}
			$i++;
		}
	}
	$device['ports_active'] = $ports_active;

	if ($store_to_db) {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', TOTAL PORTS: ' . $ports_total . ', OPER PORTS: ' . $ports_active);

		$device['ports_total'] = $ports_total;
		$device['macs_active'] = 0;
	}

	if ($ports_active > 0) {
		// get bridge port to ifIndex mapping
		$bridgePortIfIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.17.1.4.1.2', $device, $snmp_readstring);

		$port_status = xform_stripped_oid('.1.3.6.1.2.1.17.7.1.2.2.1.3', $device, $snmp_readstring);

		// get device active port numbers
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.17.7.1.2.2.1.2', $device, $snmp_readstring);

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		// get the bridge root port so we don't capture active ports on it
		$bridge_root_port = @cacti_snmp_get($device['hostname'], $snmp_readstring,
			'.1.3.6.1.2.1.17.2.7.0', $device['snmp_version'],
			$device['snmp_username'], $device['snmp_password'],
			$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
			$device['snmp_priv_protocol'], $device['snmp_context'],
			$device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries']);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		if (cacti_sizeof($port_numbers)) {
			foreach ($port_numbers as $key => $port_number) {
				// skip the root port whether or not a port range is set
				if ((($highPort == 0) ||
					(($port_number >= $lowPort) &&
					($port_number <= $highPort))) &&
					($bridge_root_port != $port_number)) {
					if (!in_array($port_number, $ignore_ports, true)) {
						if ((isset($port_status[$key]) && $port_status[$key] == '3') || (isset($port_status[$key]) && $port_status[$key] == '5')) {
							$port_key_array[$i]['key']         = $key;
							$port_key_array[$i]['port_number'] = $port_number;

							$i++;
						}
					}
				}
			}
		}

		/* compare the user ports to the bridge port data, store additional
		   relevant data about the port.
		*/
		$i = 0;

		if (cacti_sizeof($port_key_array)) {
			foreach ($port_key_array as $port_key) {
				$brPortIfIndex = 0;
				$brPortIfType  = 0;

				// map bridge port to interface port and check type
				if ($port_key['port_number'] > 0) {
					if (cacti_sizeof($bridgePortIfIndexes)) {
						if (isset($bridgePortIfIndexes[$port_key['port_number']])) {
							$brPortIfIndex = $bridgePortIfIndexes[$port_key['port_number']];
						}

						if (isset($ifInterfaces[$brPortIfIndex]['ifType'])) {
							$brPortIfType = $ifInterfaces[$brPortIfIndex]['ifType'];
						}
					} else {
						$brPortIfIndex = $port_key['port_number'];

						if (isset($ifInterfaces[$port_key['port_number']]['ifType'])) {
							$brPortIfType = $ifInterfaces[$port_key['port_number']]['ifType'];
						}
					}

					if ((($brPortIfType >= 6) && ($brPortIfType <= 9)) || ($brPortIfType == 71)) {
						// set some defaults
						$new_port_key_array[$i]['vlan_id']     = 'N/A';
						$new_port_key_array[$i]['vlan_name']   = 'N/A';
						$new_port_key_array[$i]['mac_address'] = 'NOT USER';
						$new_port_key_array[$i]['port_number'] = 'NOT USER';
						$new_port_key_array[$i]['port_name']   = 'N/A';

						// now set the real data
						$new_port_key_array[$i]['key']         = $port_key['key'];
						$new_port_key_array[$i]['port_number'] = $port_key['port_number'];
						$new_port_key_array[$i]             += mactrack_interface_names($ifInterfaces, $brPortIfIndex);
						$i++;
					}
				}
			}
		}
		mactrack_debug('Port number information collected.');

		// map mac address
		// only continue if there were user ports defined
		if (cacti_sizeof($new_port_key_array)) {
			// get the bridges active MAC addresses
			$port_macs = xform_stripped_oid('.1.3.6.1.2.1.17.7.1.2.2.1.1', $device, $snmp_readstring, true);

			if (cacti_sizeof($port_macs)) {
				foreach ($port_macs as $key => $port_mac) {
					$port_macs[$key] = xform_mac_address($port_mac);
				}
			}

			if (cacti_sizeof($new_port_key_array)) {
				foreach ($new_port_key_array as $key => $port_key) {
					// dot1qTpFdbAddress is not-accessible in Q-BRIDGE-MIB, so
					// most agents return nothing for it; the MAC is also the
					// last six parts of the index.
					$mac = $port_macs[$port_key['key']] ?? mactrack_index_to_mac((string) $port_key['key']);

					if ($mac !== '') {
						$new_port_key_array[$key]['mac_address'] = $mac;
						mactrack_debug("INDEX: '" . $key . "' MAC ADDRESS: " . $new_port_key_array[$key]['mac_address']);
					} else {
						mactrack_debug("INDEX: '" . $key . "' not found in port_macs array, skipping");
					}
				}
			}

			mactrack_debug('Port mac address information collected.');
		} else {
			mactrack_debug('No user ports on this network.');
		}
	} else {
		mactrack_debug('No user ports on this network.');
	}

	if ($store_to_db) {
		if ($ports_active <= 0) {
			$device['last_runmessage'] = 'Data collection completed ok';
		} elseif (cacti_sizeof($new_port_key_array)) {
			$device['last_runmessage'] = 'Data collection completed ok';
			$device['macs_active']     = cacti_sizeof($new_port_key_array);
			db_store_device_port_results($device, $new_port_key_array, $scan_date);
		} else {
			$device['last_runmessage'] = 'WARNING: Poller did not find active ports on this device.';
		}
	} else {
		return $new_port_key_array;
	}

	return $new_port_key_array;
}

/**
 * Walks the ipAddrTable (ipAdEntIfIndex) for a device to find
 * interfaces that have an IP address assigned (i.e. "link ports"),
 * returning a map of ifIndex to true for each such interface.
 *
 * @param array &$device The device record to query.
 *
 * @return array Map of ifIndex => true for each interface that has an
 *               IP address, re-keyed via array_rekey().
 */
function get_link_port_status(&$device): array {
	$return_array = [];

	$walk_array = cacti_snmp_walk($device['hostname'], $device['snmp_readstring'],
		'.1.3.6.1.2.1.4.20.1.2', $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$device['snmp_context'], $device['snmp_port'], $device['snmp_timeout'],
		$device['snmp_retries'], $device['max_oids']);

	if (cacti_sizeof($walk_array)) {
		foreach ($walk_array as $walk_item) {
			$return_array[$walk_item['value']] = true;
		}
	}

	return $return_array;
}

/*  xform_stripped_oid - This function walks an OID and then strips the seed OID
  from the complete oid.  It returns the stripped oid as the key and the return
  value as the value of the resulting array
*/
/**
 * Returns the part of a walked OID below $base, without a leading dot.
 * Core's PHP SNMP walk drops the leading dot and the snmpwalk binary keeps
 * it, so both must give the same key.
 *
 * @param string $oid  The OID as returned by cacti_snmp_walk().
 * @param string $base The walked table OID, with or without a leading dot.
 *
 * @return string The index below $base, or the whole OID if it is not below.
 */
function mactrack_oid_suffix(string $oid, string $base): string {
	$oid  = ltrim(str_replace('iso', '1', $oid), '.');
	$base = ltrim($base, '.') . '.';

	return strpos($oid, $base) === 0 ? substr($oid, strlen($base)) : $oid;
}

/**
 * Walks an SNMP OID and returns its results re-keyed by the OID suffix
 * (with the base OID and any 'iso' prefix stripped) to value, using a
 * per-VLAN SNMP context when the read string encodes one (for SNMP
 * v3).
 *
 * @param string $oid             The base SNMP OID to walk.
 * @param array  &$device         The device record providing SNMP
 *                                connection details.
 * @param string $snmp_readstring Optional SNMP read community string
 *                                (or VRF/VLAN context string); falls
 *                                back to $device['snmp_readstring']
 *                                when empty.
 * @param bool   $hex             Whether to request hex-formatted
 *                                string output from the SNMP walk
 *                                (default false).
 *
 * @return array Map of OID suffix => value, re-keyed via
 *               array_rekey().
 */
function xform_stripped_oid($oid, &$device, $snmp_readstring = '', $hex = false): array {
	$return_array = [];

	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	if ($device['snmp_version'] == '3' && substr_count($snmp_readstring,'vlan-')) {
		$snmp_context = $snmp_readstring;
	} else {
		$snmp_context = $device['snmp_context'];
	}

	$walk_array = cacti_snmp_walk($device['hostname'], $snmp_readstring,
		$oid, $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$snmp_context, $device['snmp_port'], $device['snmp_timeout'],
		$device['snmp_retries'], $device['max_oids'],
		SNMP_POLLER, $device['snmp_engine_id'],
		($hex ? SNMP_STRING_OUTPUT_HEX : SNMP_STRING_OUTPUT_GUESS));

	$i = 0;

	if (cacti_sizeof($walk_array)) {
		foreach ($walk_array as $walk_item) {
			$return_array[$i]['key']   = mactrack_oid_suffix((string) $walk_item['oid'], $oid);
			$return_array[$i]['value'] = $walk_item['value'];

			$i++;
		}
	}

	return array_rekey($return_array, 'key', 'value');
}

/**
 * Normalizes an IP address value returned by SNMP (which may be a
 * binary-encoded string, hexadecimal octets, or prefixed with the literal
 * text "Network Address:") into standard IPv4 or IPv6 text.
 *
 * @param mixed $ip_address The raw IP address value from SNMP.
 *
 * @return string The normalized IP address.
 */
function xform_net_address($ip_address): string {
	$ip_address = (string) $ip_address;
	$text       = trim(str_replace('Network Address:', '', $ip_address));
	$length     = strlen($ip_address);

	// A raw 4 or 16 byte OctetString is binary, and any of its bytes may be
	// whitespace, so it is converted untrimmed. A 16 character value can also
	// be IPv6 text, or the bare "Network Address:" prefix.
	if (($length == 4 || $length == 16) && strpos($ip_address, 'Network Address:') === false && filter_var($text, FILTER_VALIDATE_IP) === false) {
		return (string) inet_ntop($ip_address);
	}

	$ip_address = $text;

	// valid IPv4 or IPv6 text, including compressed IPv6, is already done
	if (filter_var($ip_address, FILTER_VALIDATE_IP) !== false) {
		return $ip_address;
	}

	// hexadecimal IPv4 octets in the form "0A 09 15 72" or "0A:09:15:72"
	$octets = explode(':', str_replace(' ', ':', $ip_address));

	if (count($octets) == 4) {
		foreach ($octets as $octet) {
			if (strlen($octet) < 1 || strlen($octet) > 2 || !ctype_xdigit($octet)) {
				return $ip_address;
			}
		}

		return implode('.', array_map('hexdec', $octets));
	}

	return $ip_address;
}

/**
 * Reads the MAC address at the end of a bridge table index, such as the
 * fdbId.m1.m2.m3.m4.m5.m6 index of dot1qTpFdbTable.
 *
 * @param string $index The dotted-decimal index.
 *
 * @return string The MAC as twelve uppercase hex digits, as
 *                xform_mac_address() returns it, or '' if the index does
 *                not end in six octets.
 */
function mactrack_index_to_mac(string $index): string {
	$parts = array_slice(explode('.', trim($index, '.')), -6);

	if (count($parts) !== 6) {
		return '';
	}

	foreach ($parts as $part) {
		if (!ctype_digit($part) || (int) $part > 255) {
			return '';
		}
	}

	return implode('', array_map(fn ($part) => sprintf('%02X', (int) $part), $parts));
}

/** xform_mac_address - This function will take a variable that is either formatted as
 * hex or as a string representing hex and convert it to what the mactrack scanning
 * function expects.
 * @param mixed $mac_address
 */
function xform_mac_address($mac_address): string {
	$mac_address = (string) $mac_address;

	// A six-byte SNMP OctetString is binary. Every byte, including whitespace
	// and NUL values, is significant and must reach bin2hex() unchanged.
	if (strlen($mac_address) === 6) {
		// Some agents use an all-zero or all-whitespace OctetString to report
		// that an interface has no hardware address. Do not store those sentinels
		// as synthetic MAC addresses.
		if ($mac_address === str_repeat("\0", 6) || trim($mac_address) === '') {
			return '';
		}
	} else {
		$mac_address = trim($mac_address);
	}

	// An interface with no hardware address stores an empty string, not the
	// placeholder the dead branch below used to build and throw away.
	if ($mac_address === '') {
		return '';
	}

	if (strlen($mac_address) > 10) {
		// ASCII / HEX- form (e.g. "HEX-00:aa:bb:...", "aa-bb-cc-dd-ee-ff")
		$mac_address = str_replace(
			['HEX-00:', 'HEX-:', 'HEX-', '"', ' ', '-'],
			['',        '',      '',     '',  ':', ':'],
			$mac_address
		);

		if (preg_match('/^[0-9a-f]{1,2}(?::[0-9a-f]{1,2}){5}$/iD', $mac_address)) {
			$octets = explode(':', $mac_address);

			foreach ($octets as &$octet) {
				$octet = str_pad($octet, 2, '0', STR_PAD_LEFT);
			}
			unset($octet);
			$mac_address = implode('', $octets);
		}
	} else {
		// Binary hex bytes from SNMP
		$mac = '';

		for ($j = 0; $j < strlen($mac_address); $j++) {
			$mac .= bin2hex($mac_address[$j]) . ':';
		}

		$mac_address = $mac;
	}

	$mac_address = str_replace(':', '', $mac_address);
	$mac_address = strtoupper($mac_address);

	return preg_match('/^[0-9A-F]{12}$/D', $mac_address) === 1 ? $mac_address : '';
}

/**
 * Wraps Cacti's validate_store_request_vars() and keeps text filters made only
 * of zeros ("00", "000", "0.0") intact. Cacti 1.2 compares each request value
 * to '0' loosely, so PHP treats those strings as numeric zero and stores '0'
 * in their place, which made a MAC filter of "00" match any single zero.
 *
 * @param array<string, array<string, mixed>> $filters     The filter definitions.
 * @param string                              $sess_prefix The session prefix.
 *
 * @return void
 */
function mactrack_validate_store_request_vars(array $filters, string $sess_prefix = ''): void {
	$zeros = [];

	foreach ($filters as $variable => $options) {
		if (!isset($options['filter']) || !in_array($options['filter'], [FILTER_CALLBACK, FILTER_DEFAULT], true)) {
			continue;
		}

		$raw = get_nfilter_request_var($variable, null);

		if (is_string($raw) && $raw !== '0' && $raw == '0') {
			$zeros[$variable] = $raw;
		}
	}

	validate_store_request_vars($filters, $sess_prefix);

	if (isset_request_var('clear')) {
		return;
	}

	foreach ($zeros as $variable => $raw) {
		$options = $filters[$variable];
		$value   = (string) (isset($options['options']) ? filter_var($raw, $options['filter'], $options['options']) : filter_var($raw, $options['filter']));

		set_request_var($variable, $value);

		if ($sess_prefix != '') {
			$_SESSION[$options['session'] ?? $sess_prefix . '_' . $variable] = $value;
		}
	}
}

/**
 * Preserve printable port-description punctuation used by switches while
 * rejecting control characters and unbounded request values.
 *
 * @param  mixed  $value
 * @return string
 */
function mactrack_sanitize_port_name_filter($value): string {
	$value = preg_replace('/[\x00-\x1F\x7F]/', '', (string) $value) ?? '';

	return mb_strcut($value, 0, 255, 'UTF-8');
}

/**
 * Build the parameterized port-name predicate used by viewer queries.
 *
 * @param  string $column
 * @param  int    $filter_type
 * @param  string $value
 * @return array
 */
function mactrack_port_name_filter_clause($column, $filter_type, $value): array {
	switch ((int) $filter_type) {
		case 2:
			return ["$column = ?", [$value]];
		case 3:
			return ["$column LIKE ?", ['%' . $value . '%']];
		case 4:
			return ["$column LIKE ?", [$value . '%']];
		case 5:
			return ["$column NOT LIKE ?", ['%' . $value . '%']];
		case 6:
			return ["$column NOT LIKE ?", [$value . '%']];
		case 7:
			return ["$column = ''", []];
		case 8:
			return ["$column != ''", []];
		default:
			return ['', []];
	}
}

/**
 * xform_standard_indexed_data - This function takes an oid, and a device, and
 * optionally an alternate snmp_readstring as input parameters and then walks the
 * oid and returns the data in array[index] = value format.
 * @param mixed $xformOID
 * @param mixed $device
 * @param mixed $snmp_readstring
 * @param mixed $hex
 */
function xform_standard_indexed_data($xformOID, &$device, $snmp_readstring = '', $hex = false): array {
	// get raw index data
	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	if ($device['snmp_version'] == '3' && substr_count($snmp_readstring,'vlan-')) {
		$snmp_context = $snmp_readstring;
	} else {
		$snmp_context = $device['snmp_context'];
	}

	$xformArray = cacti_snmp_walk($device['hostname'], $snmp_readstring,
		$xformOID, $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$snmp_context, $device['snmp_port'], $device['snmp_timeout'],
		$device['snmp_retries'], $device['max_oids'],
		SNMP_POLLER, $device['snmp_engine_id'],
		($hex ? SNMP_STRING_OUTPUT_HEX : SNMP_STRING_OUTPUT_GUESS));

	$i = 0;

	if (cacti_sizeof($xformArray)) {
		foreach ($xformArray as $xformItem) {
			$perPos                = strrpos($xformItem['oid'], '.');
			$xformItemID           = substr($xformItem['oid'], $perPos + 1);
			$xformArray[$i]['oid'] = $xformItemID;
			$i++;
		}
	}

	return array_rekey($xformArray, 'oid', 'value');
}

/**
 * xform_dot1q_vlan_associations - This function takes an OID, and a device, and
 * optionally an alternate snmp_readstring as input parameters and then walks the
 * OID and returns the data in array[index] = value format.
 * @param mixed $device
 * @param mixed $snmp_readstring
 */
function xform_dot1q_vlan_associations(&$device, $snmp_readstring = ''): array {
	// get raw index data
	if ($snmp_readstring == '') {
		$snmp_readstring = $device['snmp_readstring'];
	}

	// initialize the output array
	$output_array = [];

	// obtain vlan associations
	$xformArray = cacti_snmp_walk($device['hostname'], $snmp_readstring,
		'.1.3.6.1.2.1.17.7.1.2.2.1.2', $device['snmp_version'],
		$device['snmp_username'], $device['snmp_password'],
		$device['snmp_auth_protocol'], $device['snmp_priv_passphrase'],
		$device['snmp_priv_protocol'], $device['snmp_context'],
		$device['snmp_port'], $device['snmp_timeout'],
		$device['snmp_retries'], $device['max_oids']);

	$i = 0;

	if (cacti_sizeof($xformArray)) {
		foreach ($xformArray as $xformItem) {
			// peel off the beginning of the OID
			$key = mactrack_oid_suffix((string) $xformItem['oid'], '.1.3.6.1.2.1.17.7.1.2.2.1.2');

			// now grab the VLAN
			$perPos                      = strpos($key, '.');
			$output_array[$i]['vlan_id'] = substr($key,0,(int) $perPos);

			// save the key for association with the dot1d table
			$output_array[$i]['key'] = substr($key, $perPos + 1);
			$i++;
		}
	}

	return array_rekey($output_array, 'key', 'vlan_id');
}

/**
 * xform_cisco_workgroup_port_data - This function is specific to Cisco devices that
 * use the last two OID values from each complete OID string to represent the switch
 * card and port.  The function returns data in the format array[card.port] = value.
 * @param mixed $xformOID
 * @param mixed $device
 */
function xform_cisco_workgroup_port_data($xformOID, &$device): array {
	// get raw index data
	$xformArray = cacti_snmp_walk($device['hostname'], $device['snmp_readstring'],
		$xformOID, $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$device['snmp_context'], $device['snmp_port'],
		$device['snmp_timeout'], $device['snmp_retries'], $device['max_oids']);

	$i = 0;

	if (cacti_sizeof($xformArray)) {
		foreach ($xformArray as $xformItem) {
			$perPos                = strrpos($xformItem['oid'], '.');
			$xformItem_piece1      = substr($xformItem['oid'], $perPos + 1);
			$xformItem_remainder   = substr($xformItem['oid'], 0, (int) $perPos);
			$perPos                = strrpos($xformItem_remainder, '.');
			$xformItem_piece2      = substr($xformItem_remainder, $perPos + 1);
			$xformArray[$i]['oid'] = $xformItem_piece2 . '/' . $xformItem_piece1;

			$i++;
		}
	}

	return array_rekey($xformArray, 'oid', 'value');
}

/**
 * xform_indexed_data - This function is similar to other the other xform_* functions
 * in that it takes the end of each OID and uses the last $xformLevel positions as the
 * index.  Therefore, if $xformLevel = 3, the return value would be as follows:
 * array[1.2.3] = value.
 * @param mixed $xformOID
 * @param mixed $device
 * @param mixed $xformLevel
 * @param mixed $hex
 */
function xform_indexed_data($xformOID, &$device, $xformLevel = 1, $hex = false): array {
	// get raw index data
	$xformArray = cacti_snmp_walk($device['hostname'], $device['snmp_readstring'],
		$xformOID, $device['snmp_version'], $device['snmp_username'],
		$device['snmp_password'], $device['snmp_auth_protocol'],
		$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],
		$device['snmp_context'], $device['snmp_port'],
		$device['snmp_timeout'], $device['snmp_retries'], $device['max_oids'],
		SNMP_POLLER, $device['snmp_engine_id'],
		($hex ? SNMP_STRING_OUTPUT_HEX : SNMP_STRING_OUTPUT_GUESS));

	$i            = 0;
	$output_array = [];

	if (cacti_sizeof($xformArray)) {
		foreach ($xformArray as $xformItem) {
			// break down key
			$OID             = $xformItem['oid'];
			$xformItem_piece = [];

			for ($j = 0; $j < $xformLevel; $j++) {
				$perPos              = strrpos($OID, '.');
				$xformItem_piece[$j] = substr($OID, $perPos + 1);
				$OID                 = substr($OID, 0, (int) $perPos);
			}

			// reassemble key
			$key = '';

			for ($j = $xformLevel - 1; $j >= 0; $j--) {
				$key .= $xformItem_piece[$j];

				if ($j > 0) {
					$key .= '.';
				}
			}

			$output_array[$i]['key']   = $key;
			$output_array[$i]['value'] = $xformItem['value'];

			$i++;
		}
	}

	return array_rekey($output_array, 'key', 'value');
}

/**
 * db_process_add - This function adds a process to the process table with the entry
 * with the device_id as key.
 * @param mixed $device_id
 * @param mixed $storepid
 *
 * @return bool Whether the queue write succeeded or the scanner owns the row.
 */
function db_process_add($device_id, $storepid = false): bool {
	// store the PID if required
	if ($storepid) {
		$pid = getmypid();
	} else {
		$pid = 0;
	}

	if ($device_id > 0) {
		// A queued row may be claimed once. A rescan must not replace a
		// running scanner's PID, and queueing must not erase that ownership.
		if (!db_execute_prepared('INSERT INTO mac_track_processes
			(device_id, process_id, status, start_date)
			VALUES (?, ?, "Running", NOW())
			ON DUPLICATE KEY UPDATE process_id = IF(process_id = 0, VALUES(process_id), process_id)',
			[$device_id, $pid])) {
			return false;
		}

		return !$storepid || (int) db_fetch_cell_prepared('SELECT process_id
			FROM mac_track_processes WHERE device_id = ?', [$device_id]) === $pid;
	}

	return db_execute_prepared('REPLACE INTO mac_track_processes
		(device_id, process_id, status, start_date)
		VALUES (?, ?, "Running", NOW())',
		[$device_id, $pid]);
}

/**
 * db_process_remove - This function removes a devices entry from the processes
 * table indicating that the device is done processing and the next device may start.
 * @param mixed $device_id
 */
function db_process_remove($device_id): void {
	if ($device_id >= 0) {
		// Test scans and losing concurrent scans do not own another PID's row.
		db_execute_prepared('DELETE FROM mac_track_processes
			WHERE device_id = ? AND process_id = ?', [$device_id, getmypid()]);

		return;
	}

	db_execute_prepared('DELETE FROM mac_track_processes
		WHERE device_id = ?',
		[$device_id]);
}

/**
 * Refreshes aggregate sightings without treating a missing scan as a departure.
 * Only devices with current Layer 2 observations can retire older sightings.
 * An empty SNMP walk is not proof of an empty forwarding table.
 *
 * @param string $scan_date Current poller scan timestamp.
 * @param int    $site_id   Site being scanned, or zero for all sites.
 *
 * @return bool Whether both aggregate writes committed.
 */
function mactrack_update_aggregated_ports(string $scan_date, int $site_id = 0): bool {
	$site_filter = $site_id > 0 ? ' AND p.site_id = ?' : '';
	$params      = [$scan_date, $scan_date, HOST_UP];

	if ($site_id > 0) {
		$params[] = $site_id;
	}

	if (!db_execute_prepared('START TRANSACTION')) {
		return false;
	}

	// date_last has ON UPDATE CURRENT_TIMESTAMP. Changing only the flag
	// must not make an old observation look newly collected.
	$updated = db_execute_prepared('UPDATE mac_track_aggregated_ports AS a
		INNER JOIN (
			SELECT DISTINCT p.device_id, p.site_id
			FROM mac_track_temp_ports AS p
			INNER JOIN mac_track_devices AS d
			ON d.device_id = p.device_id AND d.site_id = p.site_id
			WHERE p.scan_date = ? AND d.last_rundate = ?
			AND d.snmp_status = ? AND d.disabled != "on"
			AND p.port_number != ""' . $site_filter . '
		) AS scanned ON scanned.device_id = a.device_id AND scanned.site_id = a.site_id
		SET a.active_last = 0, a.date_last = a.date_last
		WHERE a.active_last = 1', $params);

	// Keep Layer 2 sightings even when there is no address translation in
	// this scan. The join retains multiple current addresses for one MAC.
	$params = [$scan_date, $scan_date];

	if ($site_id > 0) {
		$params[] = $site_id;
	}

	if ($updated) {
		$updated = db_execute_prepared('INSERT INTO mac_track_aggregated_ports
			(site_id, device_id, hostname, device_name,
			vlan_id, vlan_name, mac_address, vendor_mac, ip_address, dns_hostname,
			port_number, port_name, date_last, first_scan_date, count_rec, active_last, authorized)
			SELECT p.site_id, p.device_id, p.hostname, p.device_name,
			p.vlan_id, p.vlan_name, p.mac_address, p.vendor_mac,
			COALESCE(ip.ip_address, ""), p.dns_hostname,
			p.port_number, p.port_name, p.scan_date, p.scan_date, 1, 1, p.authorized
			FROM mac_track_temp_ports AS p
			LEFT JOIN (
				SELECT DISTINCT site_id, mac_address, ip_address
				FROM mac_track_ips WHERE scan_date = ?
			) AS ip ON ip.mac_address = p.mac_address AND ip.site_id = p.site_id
			WHERE p.scan_date = ? AND p.port_number != ""' . $site_filter . '
			ON DUPLICATE KEY UPDATE
			count_rec = mac_track_aggregated_ports.count_rec + IF(mac_track_aggregated_ports.date_last < VALUES(date_last), 1, 0),
			active_last = 1, date_last = VALUES(date_last),
			port_name = VALUES(port_name), vendor_mac = VALUES(vendor_mac)', $params);
	}

	if (!$updated || !db_execute_prepared('COMMIT')) {
		db_execute_prepared('ROLLBACK');

		return false;
	}

	return true;
}

/**
 * Render freshness from the observation time, not the retained active flag.
 * No missing observation establishes that an endpoint has disconnected.
 *
 * @param string $last_seen   Timestamp of the last observation.
 * @param string $scan_date   Latest poller scan timestamp.
 * @param int    $active_last Whether the last collected sighting was active.
 *
 * @return string Escaped date with its observation status.
 */
function mactrack_aggregate_last_seen(string $last_seen, string $scan_date, int $active_last): string {
	$date = html_escape($last_seen);

	if ($active_last == 1 && $last_seen === $scan_date) {
		return '<strong>' . $date . '</strong>';
	}

	return $date . ' (' . __esc('Not observed in latest scan', 'mactrack') . ')';
}

/**
 * db_update_device_status - This function is used by the scanner to save the status
 * of the current device including the number of ports, it's readstring, etc.
 * @param mixed $device
 * @param mixed $host_up
 * @param mixed $scan_date
 * @param mixed $start_time
 */
function db_update_device_status(&$device, $host_up, $scan_date, $start_time): void {
	global $debug;

	$end_time    = microtime(true);
	$runduration = $end_time - $start_time;

	if ($host_up == true) {
		db_execute_prepared('UPDATE mac_track_devices
			SET ports_total = ?, device_type_id = ?, scan_type = ?, vlans_total = ?,
			ports_active = ?, ports_trunk = ?, macs_active = ?, snmp_version = ?,
			snmp_readstring = ?, snmp_port = ?, snmp_timeout = ?, snmp_retries = ?,
			max_oids = ?, snmp_username = ?, snmp_password = ?, snmp_auth_protocol = ?,
			snmp_priv_passphrase = ?, snmp_priv_protocol = ?, snmp_context = ?, snmp_sysName = ?,
			snmp_sysLocation = ?, snmp_sysContact = ?, snmp_sysObjectID = ?, snmp_sysDescr = ?,
			snmp_sysUptime = ?, snmp_status = ?, last_runmessage = ?, last_rundate = ?,
			last_runduration = ?
			WHERE device_id = ?',
			[
				$device['ports_total'], $device['device_type_id'], $device['scan_type'], $device['vlans_total'],
				$device['ports_active'], $device['ports_trunk'], $device['macs_active'], $device['snmp_version'],
				$device['snmp_readstring'],  $device['snmp_port'], $device['snmp_timeout'], $device['snmp_retries'],
				$device['max_oids'],  $device['snmp_username'], $device['snmp_password'], $device['snmp_auth_protocol'],
				$device['snmp_priv_passphrase'], $device['snmp_priv_protocol'],  $device['snmp_context'], $device['snmp_sysName'],
				$device['snmp_sysLocation'], $device['snmp_sysContact'], $device['snmp_sysObjectID'], $device['snmp_sysDescr'],
				$device['snmp_sysUptime'], $device['snmp_status'], $device['last_runmessage'], $scan_date,
				round($runduration,4), $device['device_id']
			]
		);
	} else {
		db_execute_prepared('UPDATE mac_track_devices
			SET snmp_status = ?, device_type_id = ?, scan_type = ?, vlans_total = 0,
			ports_active = 0, ports_trunk = 0, macs_active = 0, last_runmessage = "Device Unreachable",
			last_rundate = ?,  last_runduration = ?
			WHERE device_id =?',
			[
				$device['snmp_status'],
				$device['device_type_id'],
				$device['scan_type'],
				$scan_date,
				round($runduration,4),
				$device['device_id']
			]
		);
	}
}

/**
 * db_store_device_results - This function stores each of the port results into
 * the temporary port results table for future processes once all devices have been
 * scanned.
 * @param mixed $device
 * @param mixed $port_array
 * @param mixed $scan_date
 */
function db_store_device_port_results(&$device, $port_array, $scan_date): void {
	global $debug;

	if (!cacti_sizeof($port_array)) {
		return;
	}

	// Read the authorized entries once per device instead of querying
	// for every MAC, and write the rows in batches.
	$auth = mactrack_macauth_index(array_column(db_fetch_assoc('SELECT mac_address FROM mac_track_macauth'), 'mac_address'));

	$rows   = [];
	$params = [];

	// leave out MACs on ports matching the global, site or device Ignore Ports expressions
	$ignore_patterns = mactrack_get_port_ignore_patterns($device);
	$ignored_ports   = [];
	$skipped         = 0;

	foreach ($port_array as $port_value) {
		if ($port_value['port_number'] != 'NOT USER' && $port_value['mac_address'] != 'NOT USER' && $port_value['mac_address'] != '') {
			if (cacti_sizeof($ignore_patterns)) {
				// scanners that store bridge port numbers also pass the interface name and alias
				$names    = [$port_value['port_number'], $port_value['port_name'] ?? '', $port_value['ifName'] ?? '', $port_value['ifAlias'] ?? ''];
				$port_key = implode("\0", $names);

				if (!isset($ignored_ports[$port_key])) {
					$ignored_ports[$port_key] = mactrack_port_is_ignored($ignore_patterns, $names);
				}

				if ($ignored_ports[$port_key]) {
					$skipped++;

					continue;
				}
			}

			$authorized_mac = mactrack_mac_authorized((string) $port_value['mac_address'], $auth) ? 1 : 0;

			mactrack_debug('MAC Address \'' . $port_value['mac_address'] . '\' on device \'' . $device['device_name'] . '\' is ' . ($authorized_mac ? '' : 'NOT ') . 'Authorized');

			$rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

			array_push($params,
				$device['site_id'],
				$device['device_id'],
				$device['hostname'],
				$device['device_name'],
				$port_value['vlan_id'] ?? 'N/A',
				$port_value['vlan_name'] ?? 'N/A',
				$port_value['mac_address'],
				$port_value['port_number'],
				$port_value['port_name'],
				$scan_date,
				$authorized_mac);

			if (count($rows) == 500) {
				mactrack_store_temp_port_rows($rows, $params);

				$rows   = [];
				$params = [];
			}
		}
	}

	if (cacti_sizeof($rows)) {
		mactrack_store_temp_port_rows($rows, $params);
	}

	if ($skipped > 0) {
		mactrack_debug('Skipped ' . $skipped . ' MAC address(es) on device \'' . ($device['device_name'] ?? '') . '\' because their port matches an Ignore Ports regular expression');

		// scanners count MACs before storing them, and the count feeds the device and site totals
		if (isset($device['macs_active'])) {
			$device['macs_active'] = max(0, (int) $device['macs_active'] - $skipped);
		}
		// the run message column holds 100 characters
		if (strpos((string) ($device['last_runmessage'] ?? ''), 'Data collection completed ok') === 0) {
			$device['last_runmessage'] = 'Data collection completed ok (' . $skipped . ' MACs skipped on ignored ports)';
		}
	}
}

/**
 * Writes a batch of scanned port rows to mac_track_temp_ports.
 *
 * @param array<int, string> $rows   One '(?, ...)' placeholder group per row.
 * @param array<int, mixed>  $params The values for every row, in order.
 *
 * @return void
 */
function mactrack_store_temp_port_rows(array $rows, array $params): void {
	db_execute_prepared('REPLACE INTO mac_track_temp_ports
		(site_id,device_id,hostname,device_name,vlan_id,vlan_name,
		mac_address,port_number,port_name,scan_date,authorized)
		VALUES ' . implode(', ', $rows),
		$params);
}

/**
 * Indexes MacAuth entries by length, so a MAC is checked against every
 * whole-address and prefix entry with one lookup per distinct length.
 *
 * @param array<int, string> $entries The mac_address values of mac_track_macauth.
 *
 * @return array<int, array<string, true>> Entries keyed by length, then value.
 */
function mactrack_macauth_index(array $entries): array {
	$index = [];

	foreach ($entries as $entry) {
		$entry = (string) $entry;

		// an empty entry would authorize every MAC
		if ($entry !== '') {
			$index[strlen($entry)][$entry] = true;
		}
	}

	return $index;
}

/**
 * Reports whether a MAC is a MacAuth entry or starts with one, as the
 * MacAuth save allows a whole MAC or a prefix such as a vendor's OUI.
 *
 * @param string                          $mac_address The scanned MAC.
 * @param array<int, array<string, true>> $index       From mactrack_macauth_index().
 *
 * @return bool True when the MAC is authorized.
 */
function mactrack_mac_authorized(string $mac_address, array $index): bool {
	foreach ($index as $length => $entries) {
		if (isset($entries[substr($mac_address, 0, $length)])) {
			return true;
		}
	}

	return false;
}

/**
 * Puts a MAC address typed by a user in the stored form: separators
 * removed and upper case, as the scanners store it.
 *
 * @param string $mac_address The MAC address or prefix as entered.
 *
 * @return string The address without separators, in upper case.
 */
function mactrack_normalize_mac(string $mac_address): string {
	return strtoupper(str_replace([':', '-', '.', ' '], '', trim($mac_address)));
}

// db_check_auth - This function checks whether the mac address exists in the mac_track+macauth table
/**
 * Checks whether a MAC address has a matching entry in the
 * mac_track_macauth authorization table.
 *
 * @param string|null $mac_address The MAC address to check.
 * @param int|null    $site_id     The site owning the observed device.
 *
 * @return int|false The matching mac_id, or false if not found or
 *                   $mac_address is null/empty.
 */
function db_check_auth($mac_address) {
	if ($mac_address === null || $mac_address === '') {
		return false;
	}

	$query = db_fetch_cell_prepared('SELECT mac_id
		FROM mac_track_macauth
		WHERE mac_address = ?',
		[$mac_address]);

	return $query;
}

/**
 * Checks whether a MAC address has a matching IP address recorded in
 * the mac_track_arp table.
 *
 * @param string|null $mac_address The MAC address to check.
 * @param int|null    $site_id     The site owning the observed device.
 *
 * @return string|false The matching ip_address, or false if not found
 *                      or the MAC address or site is missing.
 */
function db_check_for_ip($mac_address, $site_id = null) {
	if ($mac_address === null || $mac_address === '' || $site_id === null) {
		return false;
	}

	// the newest translation, not whichever row the server reads first
	$query = db_fetch_cell_prepared('SELECT ip_address
		FROM mac_track_arp
		WHERE mac_address = ? AND site_id = ?
		ORDER BY scan_date DESC, ip_address DESC
		LIMIT 1',
		[$mac_address, (int) $site_id]);

	return $query;
}

/**
 * Returns the ON DUPLICATE KEY UPDATE clause for the scanners' ARP writes
 * to mac_track_ips. A device rescan reuses the scan date, so a row can
 * already exist; it takes the new device and port as REPLACE did, but
 * keeps the host name the resolver stored, which the scanners do not know.
 *
 * @return string
 */
function mactrack_ips_on_duplicate(): string {
	return 'ON DUPLICATE KEY UPDATE device_id = VALUES(device_id), hostname = VALUES(hostname),
		device_name = VALUES(device_name), port_number = VALUES(port_number)';
}

/**
 * Copies the host names resolved for a scan's switch ports onto the ARP
 * rows of the same scan, which the IP Addresses view shows. The resolver
 * only names the port rows, so without this the ARP rows of the router
 * that reported them never get a name. A row that already has one keeps it.
 *
 * @param string $scan_date The scan the rows belong to.
 * @param int    $site_id   The scanned site, or 0 for all sites.
 *
 * @return void
 */
function mactrack_ips_copy_hostnames(string $scan_date, int $site_id = 0): void {
	$sql_where  = '';
	$sql_params = [$scan_date];

	if ($site_id > 0) {
		$sql_where    = 'AND mti.site_id = ?';
		$sql_params[] = $site_id;
	}

	db_execute_prepared("UPDATE mac_track_ips AS mti
		INNER JOIN mac_track_temp_ports AS mttp
		ON mttp.scan_date = mti.scan_date
		AND mttp.site_id = mti.site_id
		AND mttp.mac_address = mti.mac_address
		AND mttp.ip_address = mti.ip_address
		SET mti.dns_hostname = mttp.dns_hostname
		WHERE mti.scan_date = ?
		AND (mti.dns_hostname = '' OR mti.dns_hostname IS NULL)
		AND mttp.dns_hostname != ''
		$sql_where",
		$sql_params);
}

/**
 * Returns the addresses of a scan's ARP rows that still have no host name.
 *
 * @param string $scan_date The scan the rows belong to.
 * @param int    $site_id   The scanned site, or 0 for all sites.
 *
 * @return array<string> The distinct IP addresses.
 */
function mactrack_ips_unresolved(string $scan_date, int $site_id = 0): array {
	$sql_where  = '';
	$sql_params = [$scan_date];

	if ($site_id > 0) {
		$sql_where    = 'AND site_id = ?';
		$sql_params[] = $site_id;
	}

	$rows = db_fetch_assoc_prepared("SELECT DISTINCT ip_address
		FROM mac_track_ips
		WHERE scan_date = ?
		AND ip_address != ''
		AND (dns_hostname = '' OR dns_hostname IS NULL)
		$sql_where",
		$sql_params);

	return cacti_sizeof($rows) ? array_column($rows, 'ip_address') : [];
}

/**
 * Stores the host name of an address on the scan's ARP rows that have none.
 *
 * @param string $scan_date    The scan the rows belong to.
 * @param string $ip_address   The resolved address.
 * @param string $dns_hostname Its host name, or the address when it did not resolve.
 * @param int    $site_id      The scanned site, or 0 for all sites.
 *
 * @return void
 */
function mactrack_ips_store_hostname(string $scan_date, string $ip_address, string $dns_hostname, int $site_id = 0): void {
	$sql_where  = '';
	$sql_params = [$dns_hostname, $scan_date, $ip_address];

	if ($site_id > 0) {
		$sql_where    = 'AND site_id = ?';
		$sql_params[] = $site_id;
	}

	db_execute_prepared("UPDATE mac_track_ips
		SET dns_hostname = ?
		WHERE scan_date = ?
		AND ip_address = ?
		AND (dns_hostname = '' OR dns_hostname IS NULL)
		$sql_where",
		$sql_params);
}

/**
 * Adds the switch port each ARP row's endpoint was found on. An ARP row
 * names the router that resolved the address, usually a core switch, while
 * the MAC Addresses view shows the access switch the endpoint is plugged
 * into. The port rows are matched on site, MAC and scan date; the IP is left
 * out because a port row carries only one of a MAC's addresses.
 *
 * When the MAC was seen on several ports, for example on a core to
 * distribution link, a distribution to edge link and the edge port, the
 * port that learned the fewest MACs in the scan is taken as the endpoint's
 * port: an access port carries one or a few, a transit link carries every
 * MAC behind it. On a tie a device other than the router is preferred, then
 * the device and port names, so the router's own port is used when it is the
 * only match, as for an endpoint connected to the core directly.
 *
 * When the view is filtered by access switch, only ports on those switches
 * are considered, so the column names the switch the row was matched on.
 *
 * @param array<int, array<string, mixed>> $ip_rows    Rows of mac_track_ips.
 * @param int[]                            $device_ids Access switches to limit the
 *                                                     ports to; [] for any.
 *
 * @return array<int, array<string, mixed>> The rows, each with access_device_name,
 *                                          access_hostname, access_port_number and
 *                                          access_port_name; empty when not found.
 */
function mactrack_ips_access_ports(array $ip_rows, array $device_ids = []): array {
	$keys = [];

	foreach ($ip_rows as $row) {
		if ($row['mac_address'] != '') {
			$keys[$row['site_id'] . '|' . $row['mac_address'] . '|' . $row['scan_date']] = [(int) $row['site_id'], $row['mac_address'], $row['scan_date']];
		}
	}

	$ports       = [];
	$port_keys   = [];
	$port_counts = [];

	foreach (array_chunk($keys, 500) as $chunk) {
		$rows = db_fetch_assoc_prepared('SELECT site_id, device_id, device_name, hostname,
			mac_address, port_number, port_name, scan_date
			FROM mac_track_ports
			WHERE (site_id, mac_address, scan_date) IN (' . implode(',', array_fill(0, count($chunk), '(?, ?, ?)')) . ')',
			array_merge(...array_values($chunk)));

		foreach ($rows ?: [] as $port) {
			if (cacti_sizeof($device_ids) && !in_array((int) $port['device_id'], $device_ids, true)) {
				continue;
			}

			$ports[$port['site_id'] . '|' . $port['mac_address'] . '|' . $port['scan_date']][] = $port;

			$port_keys[mactrack_ips_port_key($port)] = [(int) $port['site_id'], (int) $port['device_id'], $port['port_number'], $port['scan_date']];
		}
	}

	foreach (array_chunk($port_keys, 500) as $chunk) {
		$rows = db_fetch_assoc_prepared('SELECT site_id, device_id, port_number, scan_date, COUNT(*) AS macs
			FROM mac_track_ports
			WHERE (site_id, device_id, port_number, scan_date) IN (' . implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?)')) . ')
			GROUP BY site_id, device_id, port_number, scan_date',
			array_merge(...array_values($chunk)));

		foreach ($rows ?: [] as $count) {
			$port_counts[mactrack_ips_port_key($count)] = (int) $count['macs'];
		}
	}

	foreach ($ip_rows as $index => $row) {
		$candidates = $ports[$row['site_id'] . '|' . $row['mac_address'] . '|' . $row['scan_date']] ?? [];

		usort($candidates, static fn ($a, $b) => [
			$port_counts[mactrack_ips_port_key($a)] ?? PHP_INT_MAX, $a['device_id'] == $row['device_id'], $a['device_name'], $a['port_number'],
		] <=> [
			$port_counts[mactrack_ips_port_key($b)] ?? PHP_INT_MAX, $b['device_id'] == $row['device_id'], $b['device_name'], $b['port_number'],
		]);

		$found = $candidates[0] ?? null;

		$ip_rows[$index]['access_device_name'] = $found['device_name'] ?? '';
		$ip_rows[$index]['access_hostname']    = $found['hostname'] ?? '';
		$ip_rows[$index]['access_port_number'] = $found['port_number'] ?? '';
		$ip_rows[$index]['access_port_name']   = $found['port_name'] ?? '';
	}

	return $ip_rows;
}

/**
 * Returns the key of the switch port a mac_track_ports row belongs to.
 *
 * @param array<string, mixed> $port A row with site_id, device_id, port_number and scan_date.
 *
 * @return string
 */
function mactrack_ips_port_key(array $port): string {
	return $port['site_id'] . '|' . $port['device_id'] . '|' . $port['port_number'] . '|' . $port['scan_date'];
}

/**
 * Formats the access port of an ARP row as its number, followed by the
 * port's name when it has one that differs.
 *
 * @param array<string, mixed> $row A row from mactrack_ips_access_ports().
 *
 * @return string
 */
function mactrack_ips_access_port_label(array $row): string {
	$number = (string) $row['access_port_number'];
	$name   = (string) $row['access_port_name'];

	return ($name != '' && $name != $number) ? "$number ($name)" : $number;
}

/**
 * Parses the IP Addresses view's Access Switch filter, a comma list of
 * MacTrack device ids, into unique positive ids. An empty list means any
 * switch.
 *
 * @param mixed $value The raw filter value.
 *
 * @return int[] The device ids, ascending.
 */
function mactrack_ips_access_device_ids($value): array {
	$ids = [];

	foreach (explode(',', is_scalar($value) ? (string) $value : '') as $part) {
		$part = trim($part);

		if (ctype_digit($part) && (int) $part > 0) {
			$ids[(int) $part] = (int) $part;
		}
	}

	sort($ids);

	return $ids;
}

/**
 * The request-variable validation for the Access Switch filter: an empty
 * value or a comma list of device ids, kept per page.
 *
 * @return array<string, mixed> A validate_store_request_vars() filter entry.
 */
function mactrack_ips_access_device_ids_filter(): array {
	return [
		'filter'  => FILTER_VALIDATE_REGEXP,
		'pageset' => true,
		'default' => '',
		'options' => ['options' => ['regexp' => '/^([0-9]+(,[0-9]+)*)?$/']]
	];
}

/**
 * The SQL condition limiting mac_track_ips rows to endpoints whose MAC was
 * found on a port of one of the given access switches in the same site and
 * scan, the same port rows the MAC Addresses view lists.
 *
 * @param int[]  $device_ids Access switch device ids from mactrack_ips_access_device_ids().
 * @param string $alias      The mac_track_ips table alias.
 *
 * @return string The condition, or '' when no switch is selected.
 */
function mactrack_ips_access_device_sql(array $device_ids, string $alias = 'mti'): string {
	$device_ids = array_map('intval', $device_ids);

	if (!cacti_sizeof($device_ids)) {
		return '';
	}

	return "EXISTS (SELECT 1 FROM mac_track_ports AS mtap
		WHERE mtap.mac_address = $alias.mac_address
		AND mtap.site_id = $alias.site_id
		AND mtap.scan_date = $alias.scan_date
		AND mtap.device_id IN (" . implode(', ', $device_ids) . '))';
}

/**
 * The widget class for a multi-select filter: Cacti core's select2 "N
 * selected" control, which core initializes itself, on Cacti 1.2.32 and
 * newer, otherwise jquery.multiselect, which the page initializes.
 *
 * @return string select2-multi-count or multiselect.
 */
function mactrack_multiselect_class(): string {
	return defined('CACTI_VERSION') && cacti_version_compare(CACTI_VERSION, '1.2.32', '>=') ? 'select2-multi-count' : 'multiselect';
}

/**
 * Runs a DELETE in batches until a batch comes back short, so a large
 * backlog (tens of millions of rows the first time retention works) never
 * becomes one transaction that holds locks, undo and replica lag for hours.
 *
 * @param string       $sql    A DELETE ending in an ORDER BY on an indexed
 *                             column, so each batch is a range read and the
 *                             LIMIT is deterministic for replication.
 * @param array<mixed> $params Its parameters.
 * @param int          $batch  Rows per batch.
 *
 * @return int The rows deleted.
 */
function mactrack_delete_batched(string $sql, array $params, int $batch = 10000): int {
	$total = 0;

	do {
		if (!db_execute_prepared($sql . ' LIMIT ' . $batch, $params)) {
			break;
		}

		$rows   = (int) db_affected_rows();
		$total += $rows;
	} while ($rows >= $batch);

	return $total;
}

/**
 * perform_mactrack_db_maint - This utility removes stale records from the database.
 *
 * Does nothing while a port table conversion runs: it copies
 * mac_track_ports scan by scan, and rows removed meanwhile would make the
 * row counts differ and the conversion abort.
 *
 * @return void
 */
function perform_mactrack_db_maint(): void {
	$steps = [];

	try {
		mactrack_db_maint_run($steps);
	} finally {
		// An exception leaves a step open; close it so the status page does
		// not show maintenance as running, and keep the timings gathered so far.
		mactrack_maint_step_end($steps);
		mactrack_maint_steps_save($steps);
	}
}

/**
 * Runs the maintenance steps for perform_mactrack_db_maint(), noting each
 * heavy step in $steps as it starts.
 *
 * @param array    $steps Step list that mactrack_maint_step_begin() fills.
 * @param int|null $now   Current time; defaults to the start of maintenance.
 *
 * @return void
 */
function mactrack_db_maint_run(array &$steps, ?int $now = null): void {
	global $database_default;
	$now = $now ?? time();

	if ((string) read_config_option('mt_partition_converting', true) !== '' || mactrack_partition_rebuild_pending() !== []) {
		cacti_log('MACTRACK: Database maintenance skipped while the port and IP tables are repartitioned.', false, 'MACTRACK');

		// The poller runs it as soon as the rebuild is over.
		set_config_option('mt_db_maint_missed', 'on');

		return;
	}

	if ((string) read_config_option('mt_db_maint_missed', true) !== '') {
		set_config_option('mt_db_maint_missed', '');
	}

	// remove stale records from the poller database
	$retention = read_config_option('mt_data_retention');

	if (is_numeric($retention)) {
		$retention_date = date('Y-m-d H:i:s', (int) ($now - ($retention * 86400)));
		$days           = $retention;
	} else {
		switch ($retention) {
			case '2days':
				$retention_date = date('Y-m-d H:i:s', strtotime('-2 Days', $now));

				break;
			case '5days':
				$retention_date = date('Y-m-d H:i:s', strtotime('-5 Days', $now));

				break;
			case '1week':
				$retention_date = date('Y-m-d H:i:s', strtotime('-1 Week', $now));

				break;
			case '2weeks':
				$retention_date = date('Y-m-d H:i:s', strtotime('-2 Week', $now));

				break;
			case '3weeks':
				$retention_date = date('Y-m-d H:i:s', strtotime('-3 Week', $now));

				break;
			case '1month':
				$retention_date = date('Y-m-d H:i:s', strtotime('-1 Month', $now));

				break;
			case '2months':
				$retention_date = date('Y-m-d H:i:s', strtotime('-2 Months', $now));

				break;
			default:
				$retention_date = date('Y-m-d H:i:s', strtotime('-2 Days', $now));
		}

		// Calendar weeks can contain 23- or 25-hour days across DST. Rounding
		// preserves the configured day count instead of adding a retention day.
		$days = (int) round(($now - strtotime($retention_date)) / 86400);
	}

	set_config_option('mt_data_retention', $days);

	mactrack_debug('Started deleting old records from the main database.');

	$layout = mactrack_partition_state()['layout'];

	if ($layout['state'] === 'range') {
		// Scan-date layout: whole partitions expire, no rows are deleted.
		mactrack_maint_step_begin($steps, 'partition_maintenance');

		$result = mactrack_partition_maintain((int) $days);

		mactrack_debug('Dropped ' . count($result['dropped']) . ' and created ' . count($result['created']) . ' partitions' . ($result['reason'] !== '' ? " ({$result['reason']})" : '') . '.');
	} elseif ($layout['state'] !== 'legacy') {
		if ($layout['state'] === 'invalid') {
			mactrack_partition_status(['maintenance' => ['dropped' => [], 'created' => [],
				'reason' => "layout invalid {$layout['reason']}; rows deleted by date", 'time' => time()]]);
		}

		// OPTIMIZE no longer runs here; Utilities has it as its own action.
		if ($retention > 0) {
			mactrack_maint_step_begin($steps, 'delete_ports');

			mactrack_delete_batched('DELETE QUICK FROM mac_track_ports WHERE scan_date < ? ORDER BY scan_date', [$retention_date]);

			mactrack_maint_step_begin($steps, 'prune_scan_dates');

			mactrack_scan_dates_prune($retention_date);
		}
	} else {
		mactrack_maint_step_begin($steps, 'partition_maintenance');

		$syslog_deleted       = 0;
		$number_of_partitions = db_fetch_assoc_prepared('SELECT *
			FROM `information_schema`.`partitions`
			WHERE table_schema = ?
			AND table_name="mac_track_ports"
			ORDER BY partition_ordinal_position',
			[$database_default]);

		/*
		$time     = time();
		$now      = date('Y-m-d', $time);
		$format   = date('Ymd', $time);
		$cur_day  = db_fetch_row("SELECT TO_DAYS('$now') AS today");
		$cur_day  = $cur_day['today'];

		$lday_ts  = read_config_option('mactrack_lastday_timestamp');
		$lnow     = date('Y-m-d', $lday_ts);
		$lformat  = date('Ymd', $lday_ts);
		$last_day = db_fetch_row("SELECT TO_DAYS('$lnow') AS today");
		$last_day = $last_day['today'];
		*/

		$tday_ts  = strtotime('Today');
		$tday     = date('Y-m-d', $tday_ts);
		$tdformat = date('Ymd', $tday_ts);
		$cur_day  = (array) db_fetch_row("SELECT TO_DAYS('$tday') AS today");
		$cur_day  = $cur_day['today'];

		$lday_ts  = strtotime('Yesterday');
		$lday     = date('Y-m-d', $lday_ts);
		$ldformat = date('Ymd', $lday_ts);
		$last_day = (array) db_fetch_row("SELECT TO_DAYS('$lday') AS today");
		$last_day = $last_day['today'];

		mactrack_debug("There are currently '" . cacti_sizeof($number_of_partitions) . "' Mactrack Partitions, We will keep '$days' of them.");
		mactrack_debug("The current day is '$tday($cur_day)', the last day is '$lday($last_day)'");

		if ($cur_day != $last_day) {
			// set_config_option('mactrack_lastday_timestamp', $time); //no use

			if ($lday_ts != '') {
				cacti_log("MACTRACK: Creating new partition 'd" . $ldformat . "'", false, 'SYSTEM');
				mactrack_debug("Creating new partition 'd" . $ldformat . "'");
				db_execute('ALTER TABLE mac_track_ports REORGANIZE PARTITION dMaxValue INTO (
					PARTITION d' . $ldformat . " VALUES LESS THAN ($cur_day),
					PARTITION dMaxValue VALUES LESS THAN MAXVALUE)");

				if ($days > 0) {
					/*
					$user_partitions = cacti_sizeof($number_of_partitions) - 1;
					if ($user_partitions >= $days) {
						$i = 0;
						while ($user_partitions > $days) {
							$oldest = $number_of_partitions[$i];
							cacti_log("MACTRACK: Removing old partition 'd" . $oldest["PARTITION_NAME"] . "'", false, "SYSTEM");
							mactrack_debug("Removing partition '" . $oldest['PARTITION_NAME'] . "'");
							db_execute("ALTER TABLE mac_track_ports DROP PARTITION " . $oldest['PARTITION_NAME']);
							$i++;
							$user_partitions--;
							$mactrack_deleted++;
						}
					}
					*/

					$old_day        = date('Ymd', (int) strtotime("- $days Days"));
					$old_partitions = db_fetch_assoc_prepared('SELECT PARTITION_NAME, PARTITION_DESCRIPTION
						FROM `information_schema`.`partitions`
						WHERE table_schema = ?
						AND table_name="mac_track_ports"
						AND partition_name < ?
						ORDER BY partition_ordinal_position',
						[$database_default, 'd' . $old_day]);

					if (cacti_sizeof($old_partitions) > 0) {
						// Highest TO_DAYS() bound among the dropped partitions:
						// every row below it is gone, every row at or above it stays.
						$dropped_below = 0;

						foreach ($old_partitions as $old_partition) {
							cacti_log("MACTRACK: Removing old partition '" . $old_partition['PARTITION_NAME'] . "'", false, 'SYSTEM');
							mactrack_debug("Removing partition '" . $old_partition['PARTITION_NAME'] . "'");
							db_execute('ALTER TABLE mac_track_ports DROP PARTITION ' . $old_partition['PARTITION_NAME']);

							if (ctype_digit((string) ($old_partition['PARTITION_DESCRIPTION'] ?? ''))) {
								$dropped_below = max($dropped_below, (int) $old_partition['PARTITION_DESCRIPTION']);
							}
						}

						if ($dropped_below > 0) {
							// 719528 is TO_DAYS('1970-01-01').
							mactrack_scan_dates_prune(gmdate('Y-m-d H:i:s', ($dropped_below - 719528) * 86400));
						}
					}
				}
			}
		}
	}

	mactrack_maint_step_begin($steps, 'delete_ips');

	$ip_retention = (int) read_config_option('mt_data_retention_ip');

	if (mactrack_partition_state('mac_track_ips')['layout']['state'] === 'range') {
		// Scan-date layout: whole partitions expire, no rows are deleted.
		$result = mactrack_partition_maintain($ip_retention, $now, 'mac_track_ips');

		mactrack_debug('Dropped ' . count($result['dropped']) . ' and created ' . count($result['created']) . ' IP partitions' . ($result['reason'] !== '' ? " ({$result['reason']})" : '') . '.');
	} else {
		// CURDATE() - n is integer arithmetic on YYYYMMDD (20261112 - 60 is no
		// date at all), so the cutoff needs INTERVAL.
		mactrack_delete_batched('DELETE FROM mac_track_ips
			WHERE scan_date < CURDATE() - INTERVAL ? DAY
			ORDER BY scan_date',
			[$ip_retention]);
	}

	// No OPTIMIZE: it rebuilds the whole table and blocks writes, which takes
	// hours at tens of millions of rows, and InnoDB reuses the pages that the
	// daily DELETE frees.

	// The ARP translations follow the IP retention and the 802.1x sessions
	// the port retention.
	db_execute_prepared('DELETE FROM mac_track_arp
		WHERE scan_date < CURDATE() - INTERVAL ? DAY',
		[$ip_retention]);

	if (mactrack_partition_state('mac_track_dot1x')['layout']['state'] === 'range') {
		$result = mactrack_partition_maintain((int) $days, $now, 'mac_track_dot1x');

		mactrack_debug('Dropped ' . count($result['dropped']) . ' and created ' . count($result['created']) . ' 802.1x partitions' . ($result['reason'] !== '' ? " ({$result['reason']})" : '') . '.');
	} elseif ($days > 0) {
		mactrack_delete_batched('DELETE FROM mac_track_dot1x
			WHERE scan_date < ?
			ORDER BY scan_date',
			[$retention_date]);
	}

	mactrack_maint_step_end($steps);

	mactrack_debug('Finished deleting old records from the main database.');
}

/**
 * Attempts to download the IEEE OUI (vendor MAC prefix) database text
 * file, tolerating transient connectivity problems (for example a
 * refused connection) instead of surfacing them as a raw PHP warning.
 *
 * PHP's file() emits an E_WARNING when it cannot open the stream, which
 * Cacti's error handler records as an "ERROR PHP WARNING" log entry.
 * Those entries fail CI and raise an alert on every transient IEEE
 * hiccup, so the warning is captured by a local error handler here
 * (rather than relying on the @ operator, which Cacti 1.2.x does not
 * honor on PHP 8.0+ because it checks error_reporting() == 0) and
 * replaced with a single informational log message. Each supplied URL
 * is retried, and callers can pass an alternate IEEE endpoint as a
 * fallback.
 *
 * @param array         $urls    Ordered list of candidate URLs to try.
 * @param int           $retries Number of attempts per URL (minimum 1).
 * @param int           $delay   Seconds to wait between attempts on the same URL.
 * @param ?string       $source  Set to the URL that returned the data, or null.
 * @param resource|null $context Stream context for file(), or null for the default.
 *
 * @return array|false Array of file lines on success, or false when
 *                     every attempt failed.
 */
function mactrack_download_oui_database(array $urls, int $retries = 2, int $delay = 3, ?string &$source = null, $context = null) {
	$source  = null;
	$urls    = array_values(array_filter($urls, static function($url): bool {
		return is_string($url) && $url !== '';
	}));
	$retries = max(1, $retries);

	foreach ($urls as $url) {
		for ($attempt = 1; $attempt <= $retries; $attempt++) {
			$captured_error = '';

			// Capture file()'s E_WARNING with a local handler so a refused or
			// otherwise transient connection is never recorded as an
			// "ERROR PHP WARNING" by Cacti's error handler. A local handler
			// works on every supported Cacti branch and PHP version; the @
			// operator does not, because Cacti 1.2.x checks for
			// error_reporting() == 0, which @ never produces on PHP 8.0+.
			set_error_handler(static function($errno, $errstr) use (&$captured_error): bool {
				$captured_error = $errstr;

				return true;
			}, E_WARNING);

			try {
				$oui_database = ($context === null) ? file($url) : file($url, 0, $context);
			} finally {
				restore_error_handler();
			}

			if (is_array($oui_database) && cacti_sizeof($oui_database)) {
				$source = $url;

				return $oui_database;
			}

			$reason = ($captured_error !== '') ? trim($captured_error) : 'no data returned';

			cacti_log(sprintf('INFO: MacTrack could not download the OUI database from %s (attempt %d of %d): %s. This is usually a transient IEEE connectivity issue.',
				$url, $attempt, $retries, $reason), false, 'MACTRACK', POLLER_VERBOSITY_LOW);

			if ($attempt < $retries && $delay > 0) {
				sleep($delay);
			}
		}
	}

	return false;
}

/**
 * Builds the stream context options for the OUI download from the Cacti
 * proxy settings.
 *
 * @param string $proxy          Proxy URI (for example tcp://proxy:3128), or '' for none.
 * @param string $proxy_user     Proxy user name, or '' when the proxy needs no login.
 * @param string $proxy_password Proxy password.
 *
 * @return array Stream context options for the download.
 */
function mactrack_oui_stream_options(string $proxy, string $proxy_user, string $proxy_password): array {
	// bound each attempt so an unresponsive IEEE host does not hold the
	// import for default_socket_timeout on every retry
	$options = [
		'http' => [
			'method'  => 'GET',
			'timeout' => 30,
		]
	];

	if ($proxy == '') {
		return $options;
	}

	$options['http']['proxy'] = $proxy;

	// add the login to the proxy settings rather than replacing them, so the
	// credentials only ever go to the proxy
	if ($proxy_user != '') {
		$options['http']['header'] = 'Proxy-Authorization: Basic ' . base64_encode("$proxy_user:$proxy_password");
	}

	return $options;
}

/**
 * Parses the IEEE OUI text listing into vendor records.
 *
 * Each record starts at a "(hex)" line, takes its address from the
 * "(base 16)" line and the lines after it, and ends at the next blank line.
 *
 * @param array $lines Lines of the IEEE oui.txt listing.
 *
 * @return array List of records with vendor_mac, vendor_name and vendor_address.
 */
function mactrack_parse_oui_database(array $lines): array {
	$records        = [];
	$begin_vendor   = false;
	$vendor_mac     = '';
	$vendor_name    = '';
	$vendor_address = '';
	// Flush the final vendor through the same path as a separator in the file.
	$lines[] = '';

	foreach ($lines as $row) {
		$row = str_replace("\t", ' ', $row);

		if ($begin_vendor && trim($row) == '') {
			if (substr($vendor_address, 0, 1) == ',') {
				$vendor_address = substr($vendor_address, 1);
			}

			if (substr($vendor_name, 0, 1) == ',') {
				$vendor_name = substr($vendor_name, 1);
			}

			$records[] = [
				'vendor_mac'     => $vendor_mac,
				'vendor_name'    => ucwords(strtolower($vendor_name)),
				'vendor_address' => str_replace("\n", ', ', ucwords(strtolower(trim($vendor_address)))),
			];

			$begin_vendor   = false;
			$vendor_mac     = '';
			$vendor_name    = '';
			$vendor_address = '';
		} elseif ($begin_vendor) {
			if (strpos($row, '(base 16)')) {
				$address_start = strpos($row, '(base 16)') + 10;
				$vendor_address .= trim(substr($row, $address_start)) . "\n";
			} else {
				$vendor_address .= trim($row) . "\n";
			}
		} else {
			$vendor_address = '';
		}

		if (substr_count($row, '(hex)')) {
			$begin_vendor = true;
			$vendor_mac   = str_replace('-', '', substr(trim($row), 0, 8));
			$hex_end      = strpos($row, '(hex)') + 5;
			$vendor_name  = trim(substr($row, $hex_end));
		}
	}

	return $records;
}

/**
 * Adds the current scan's date to mac_track_scan_dates. A scan that
 * collected no rows adds nothing, so the list only names scans with
 * results. Call it before mac_track_temp_ports is truncated.
 *
 * @param string $scan_date The scan's 'Y-m-d H:i:s' timestamp.
 *
 * @return bool True when the date was recorded.
 */
function mactrack_scan_dates_record(string $scan_date): bool {
	if (!db_fetch_cell('SELECT 1 FROM mac_track_temp_ports LIMIT 1')) {
		return false;
	}

	db_execute_prepared('INSERT IGNORE INTO mac_track_scan_dates (scan_date) VALUES (?)', [$scan_date]);

	return true;
}

/**
 * Removes scan dates older than the cutoff that retention just applied
 * to mac_track_ports.
 *
 * @param string $before 'Y-m-d H:i:s'; dates strictly earlier are removed.
 *
 * @return void
 */
function mactrack_scan_dates_prune(string $before): void {
	db_execute_prepared('DELETE FROM mac_track_scan_dates
		WHERE scan_date < ?',
		[$before]);
}

/**
 * Removes scan dates that no longer have a row in mac_track_ports, after a
 * delete by device, site or MAC address. Each date costs one lookup on the
 * scan_date index, in that date's partition when the table is partitioned.
 *
 * @return void
 */
function mactrack_scan_dates_prune_empty(): void {
	db_execute_prepared('DELETE FROM mac_track_scan_dates
		WHERE NOT EXISTS (SELECT 1 FROM mac_track_ports AS p WHERE p.scan_date = mac_track_scan_dates.scan_date)');
}

/**
 * The table expression for reading mac_track_ports under the MAC view's
 * scan date filter: one partition when a single scan date is selected and
 * the table uses the scan-date layout, otherwise the whole table.
 *
 * @param string $scan_date_filter The view's scan_date request value: 1
 *                                 (all), 2 (most recent), 3 (aggregated) or
 *                                 one scan date.
 *
 * @return string For use as "FROM <expression> AS mtp".
 */
function mactrack_ports_table_for(string $scan_date_filter): string {
	if (in_array($scan_date_filter, ['', '1', '2', '3'], true)) {
		return 'mac_track_ports';
	}

	$name = mactrack_partition_for_scan($scan_date_filter);

	return $name !== null && mactrack_partition_name_valid($name) ? "mac_track_ports PARTITION (`$name`)" : 'mac_track_ports';
}

/**
 * Rebuilds mac_track_scan_dates from mac_track_ports, reading one
 * partition at a time when the table is partitioned (MariaDB has no
 * global index, so one DISTINCT over the table reads every partition's
 * index in a single statement). Only missing dates are inserted and
 * only stale ones deleted, so the list is never empty while it runs.
 *
 * @return int|false The number of scan dates, or false on an incomplete rebuild.
 */
function mactrack_scan_dates_rebuild(): int|false {
	global $database_default;

	$partitions = db_fetch_assoc_prepared('SELECT PARTITION_NAME
		FROM information_schema.PARTITIONS
		WHERE TABLE_SCHEMA = ?
		AND TABLE_NAME = "mac_track_ports"
		ORDER BY PARTITION_ORDINAL_POSITION',
		[$database_default]);

	if (!is_array($partitions)) {
		return false;
	}

	$names = array_filter(array_column($partitions, 'PARTITION_NAME'), 'is_string');
	$found = [];

	if (!cacti_sizeof($names)) {
		$names = [null];
	}

	foreach ($names as $name) {
		if ($name === null) {
			$sql = 'SELECT DISTINCT scan_date FROM mac_track_ports';
		} elseif (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name)) {
			$sql = 'SELECT DISTINCT scan_date FROM mac_track_ports PARTITION (`' . $name . '`)';
		} else {
			cacti_log("MACTRACK: Cannot read partition '$name' while rebuilding scan dates: not a plain identifier", false, 'MACTRACK');

			return false;
		}

		$rows = db_fetch_assoc($sql);

		if (!is_array($rows)) {
			return false;
		}

		foreach ($rows as $row) {
			$found[$row['scan_date']] = true;
		}
	}

	$existing = db_fetch_assoc('SELECT scan_date FROM mac_track_scan_dates');

	if (!is_array($existing)) {
		return false;
	}

	$existing = array_fill_keys(array_column($existing, 'scan_date'), true);

	foreach (array_chunk(array_keys(array_diff_key($found, $existing)), 1000) as $chunk) {
		if (db_execute_prepared('INSERT IGNORE INTO mac_track_scan_dates (scan_date) VALUES ' .
			implode(', ', array_fill(0, count($chunk), '(?)')),
			$chunk) === false) {
			return false;
		}
	}

	foreach (array_chunk(array_keys(array_diff_key($existing, $found)), 1000) as $chunk) {
		if (db_execute_prepared('DELETE FROM mac_track_scan_dates WHERE scan_date IN (' .
			implode(', ', array_fill(0, count($chunk), '?')) . ')',
			$chunk) === false) {
			return false;
		}
	}

	return count($found);
}

/**
 * Copies the current scan from mac_track_temp_ports into a ports table
 * with multi-row INSERT IGNORE statements.
 *
 * The temp table is read in primary-key order one page at a time on
 * Cacti's own connection, each page continuing after the last key of the
 * previous one, so memory stays flat however large the scan is and no
 * statement reads and writes in one go (no INSERT ... SELECT). The
 * continuation condition is written out instead of as a row comparison,
 * which MariaDB does not always turn into an index range. The temp table
 * and the target share the primary key (port_number, scan_date,
 * mac_address, device_id), so IGNORE only skips rows of a scan that was
 * already loaded; those rows are left as they are.
 *
 * @param string      $table     Target table: mac_track_ports, or
 *                               mac_track_ports_stage for a partition
 *                               exchange.
 * @param int         $batch     Rows per read and per INSERT.
 * @param string|null $scan_date Copy only rows of this scan date (with
 *                               $match true) or only rows of other dates
 *                               (with $match false); null copies all.
 * @param bool        $match     See $scan_date.
 * @param string      $source    mac_track_temp_ports, or mac_track_ports_stage
 *                               to move a failed exchange's rows in.
 * @param int|null    $failed    Set to the number of reads or INSERTs that failed.
 * @param-out int $failed
 *
 * @throws InvalidArgumentException For an unknown table or a batch below 1.
 *
 * @return int Number of temp rows read.
 */
function mactrack_ports_load(string $table = 'mac_track_ports', int $batch = 1000, ?string $scan_date = null, bool $match = true, string $source = 'mac_track_temp_ports', ?int &$failed = null): int {
	if (!in_array($table, ['mac_track_ports', 'mac_track_ports_stage'], true)) {
		throw new InvalidArgumentException("Unknown load target '$table'");
	}

	if (!in_array($source, ['mac_track_temp_ports', 'mac_track_ports_stage'], true) || $source === $table) {
		throw new InvalidArgumentException("Unknown load source '$source'");
	}

	$failed = 0;

	if ($batch < 1) {
		throw new InvalidArgumentException('Batch size must be at least 1');
	}

	$columns = ['site_id', 'device_id', 'hostname', 'dns_hostname', 'device_name',
		'vlan_id', 'vlan_name', 'mac_address', 'vendor_mac', 'ip_address',
		'port_number', 'port_name', 'scan_date', 'authorized'];

	$filter = $scan_date === null ? [] : [$scan_date];
	$where  = $scan_date === null ? '' : ($match ? 'scan_date = ?' : 'scan_date <> ?');
	$select = 'SELECT ' . implode(', ', $columns) . ' FROM `' . $source . '`';
	$order  = ' ORDER BY port_number, scan_date, mac_address, device_id LIMIT ' . $batch;
	$after  = '(port_number > ? OR (port_number = ? AND (scan_date > ? OR (scan_date = ?
		AND (mac_address > ? OR (mac_address = ? AND device_id > ?))))))';
	$tuple  = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
	$insert = 'INSERT IGNORE INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES ';

	$read = 0;
	$last = null;

	while (true) {
		if ($last === null) {
			$rows = db_fetch_assoc_prepared($select . ($where !== '' ? " WHERE $where" : '') . $order, $filter);
		} else {
			$rows = db_fetch_assoc_prepared($select . ' WHERE ' . ($where !== '' ? "$where AND " : '') . $after . $order, array_merge($filter, [
				$last['port_number'], $last['port_number'],
				$last['scan_date'], $last['scan_date'],
				$last['mac_address'], $last['mac_address'],
				$last['device_id'],
			]));
		}

		if (!is_array($rows)) {
			$failed++;

			break;
		}

		if ($rows === []) {
			break;
		}

		$params = [];

		foreach ($rows as $row) {
			foreach ($columns as $column) {
				$params[] = $row[$column];
			}
		}

		if (db_execute_prepared($insert . implode(', ', array_fill(0, count($rows), $tuple)), $params) === false) {
			$failed++;
		}

		$read += count($rows);
		$last  = end($rows);

		if (count($rows) < $batch) {
			break;
		}
	}

	return $read;
}

/**
 * Well known MAC prefixes that no vendor has registered with the IEEE, so no
 * OUI download holds them, keyed by the prefix as the OUI table stores it.
 * 52:54:00 is the prefix QEMU/KVM gives its virtual network cards.
 */
const MACTRACK_KNOWN_VENDOR_MACS = [
	'525400' => 'Virtual/KVM Host',
];

/**
 * Returns the vendor name for a MAC address that no OUI row names: any
 * address whose first octet is 52 is locally administered, and the IEEE
 * registers no vendor for it. 52:54:00 is named by the OUI table.
 *
 * @param string $mac MAC address, with or without separators.
 *
 * @return string The label, or an empty string when the address is not 52.
 */
function mactrack_locally_administered_label(string $mac): string {
	return strncmp($mac, '52', 2) === 0 ? __('Locally Admined MAC', 'mactrack') : '';
}

/**
 * Returns a SQL expression for the vendor name of a MAC address column:
 * the OUI table's name, or the locally administered label for a 52 address
 * the OUI table does not name. The views select it and filter on it, so the
 * label shows and is searchable without storing it on each scan row.
 *
 * @param string $mac_column Column holding the MAC address without separators.
 *
 * @return string SQL expression; the query must join mac_track_oui_database AS mtod.
 */
function mactrack_vendor_name_sql(string $mac_column): string {
	return 'COALESCE(mtod.vendor_name, IF(SUBSTRING(' . $mac_column . ", 1, 2) = '52', "
		. db_qstr(mactrack_locally_administered_label('52')) . ', NULL))';
}

/**
 * Adds the well known unregistered MAC prefixes to the OUI table. A prefix
 * the table already holds, such as one the IEEE registers later, is kept. The
 * upgrade runs this, and so does every OUI import, because a full import
 * deletes the vendors the IEEE list does not hold.
 *
 * @return void
 */
function mactrack_ensure_known_vendor_macs(): void {
	foreach (MACTRACK_KNOWN_VENDOR_MACS as $vendor_mac => $vendor_name) {
		db_execute_prepared('INSERT IGNORE INTO mac_track_oui_database
			(vendor_mac, vendor_name, vendor_address, present)
			VALUES (?, ?, ?, 1)',
			[(string) $vendor_mac, $vendor_name, '']);
	}
}

/**
 * Downloads the IEEE OUI (vendor MAC prefix) database text file and
 * imports its vendor/MAC-prefix/address records into the
 * mac_track_oui_database table (marking all existing rows absent
 * first, then re-marking matched rows present so stale entries can be
 * identified), optionally routing the download through a configured
 * proxy. Prints progress/status messages formatted for either the web
 * UI or CLI output depending on $type.
 *
 * @param string $type          Either 'ui' (default, prints plain-text
 *                              progress lines) or any other value (wraps
 *                              progress lines in HTML table markup for the
 *                              Cacti console).
 * @param string $oui_file      The URL (or local path) to fetch the OUI
 *                              database text file from; defaults to the
 *                              official IEEE standards-oui.ieee.org URL.
 * @param string $oui_alternate Fallback URL (or local path), tried when
 *                              $oui_file fails. Its list is treated as partial.
 *
 * @return void
 */
function import_oui_database($type = 'ui', $oui_file = 'https://standards-oui.ieee.org/oui.txt', $oui_alternate = 'https://services13.ieee.org/RST/standards-ra-web/rest/assignments/download/?registry=MA-L&format=txt'): void {

	if ($type != 'ui') {
		html_start_box(__('Mactrack Device Tracking OUI Database Import Results', 'mactrack'), '100%', '', '1', 'center', '');
		print '<tr><td>' . __('Getting OUI Database from IEEE', 'mactrack') . '</td></tr>';
	} else {
		print __('Getting OUI Database from the IEEE', 'mactrack') . PHP_EOL;
	}

	$proxy          = read_config_option('settings_proxy_server');
	$proxy_user     = read_config_option('settings_proxy_user');
	$proxy_password = read_config_option('settings_proxy_password');

	// use a context for this download only rather than changing the
	// process-wide default stream context
	$context      = stream_context_create(mactrack_oui_stream_options((string) $proxy, (string) $proxy_user, (string) $proxy_password));
	$source       = null;
	$oui_database = mactrack_download_oui_database([$oui_file, $oui_alternate], 2, 3, $source, $context);

	/*
	 * The IEEE REST fallback returns at most 10000 assignments, about a
	 * quarter of the registry. Only a full list may retire vendors that are
	 * missing from it; a partial list only adds and refreshes entries.
	 */
	$complete = ($source !== $oui_alternate);

	if (is_array($oui_database) && !$complete) {
		cacti_log('NOTE: MacTrack could not download the OUI database from the full IEEE list, so it imported the partial fallback list and kept existing vendors', false, 'MACTRACK', POLLER_VERBOSITY_LOW);
	}

	if ($type != 'ui') {
		print '<tr><td>';
	}

	if (is_array($oui_database)) {
		print __('OUI Database Download from IEEE Complete', 'mactrack') . PHP_EOL;
	} else {
		print __('OUI Database Download from IEEE FAILED', 'mactrack') . PHP_EOL;
	}

	if ($type != 'ui') {
		print '</td></tr>';
	}

	if (is_array($oui_database)) {
		$records = mactrack_parse_oui_database($oui_database);
		$i       = cacti_sizeof($records);

		/*
		 * A full download that parses to almost nothing, such as an HTML
		 * error page served with a 200 status, must not retire every vendor.
		 * The IEEE registry holds tens of thousands of assignments.
		 */
		$retire = ($complete && $i >= 1000);

		if ($complete && !$retire) {
			cacti_log(sprintf('WARNING: MacTrack found only %d OUI records in the IEEE download, so it kept existing vendors', $i), false, 'MACTRACK', POLLER_VERBOSITY_LOW);
		}

		if ($retire) {
			db_execute('UPDATE mac_track_oui_database SET present=0');
		}

		if ($type != 'ui') {
			print '<tr><td>';
		}

		// write in bounded batches for both the CLI and the web import
		$failed = false;

		foreach (array_chunk($records, 1000) as $chunk) {
			$values = [];

			foreach ($chunk as $record) {
				$values[] = '(' . db_qstr($record['vendor_mac']) . ', ' . db_qstr($record['vendor_name']) . ', ' . db_qstr($record['vendor_address']) . ', 1)';
			}

			if (db_execute('REPLACE INTO mac_track_oui_database
				(vendor_mac, vendor_name, vendor_address, present)
				VALUES ' . implode(',', $values)) === false) {
				$failed = true;
			}

			// let the user know you are working
			if ($type == 'ui') {
				print '.';
			}
		}

		if ($type != 'ui') {
			print '</td></tr>';
		}

		if ($failed) {
			/*
			 * A failed batch leaves the vendors it was meant to refresh marked
			 * absent, so deleting the absent rows would remove them. Keep every
			 * vendor and mark them present again instead.
			 */
			cacti_log('WARNING: MacTrack could not write part of the OUI database, so no vendors were removed', false, 'MACTRACK', POLLER_VERBOSITY_LOW);

			db_execute('UPDATE mac_track_oui_database SET present=1 WHERE present=0');

			$j = 0;
		} else {
			// count bogus records
			$j = db_fetch_cell('SELECT count(*) FROM mac_track_oui_database WHERE present=0');

			// get rid of old records
			db_execute('DELETE FROM mac_track_oui_database WHERE present=0');
		}

		// set correct format
		db_execute("UPDATE mac_track_oui_database SET vendor_mac = REPLACE(vendor_mac, ':', '')");

		// the import retires vendors the IEEE list does not hold
		mactrack_ensure_known_vendor_macs();

		// report some information
		if ($type != 'ui') {
			print '<tr><td>';
		}
		print PHP_EOL . __('There were \'%d\' Entries Added/Updated in the database.', $i, 'mactrack');

		if ($type != 'ui') {
			print '</td></td><tr><td>';
		}
		print PHP_EOL . __('There were \'%d\' Records Removed from the database.', $j, 'mactrack') . PHP_EOL;

		if ($type != 'ui') {
			print '</td></tr>';
		}

		if ($type != 'ui') {
			html_end_box();
		}
	}
}

/**
 * Reads a NetScreen (Juniper ScreenOS) device's ARP table for a site
 * and stores the IP address and MAC address combinations in the
 * mac_track_ips table, using an alternate ARP-table OID variant
 * depending on which one the device responds with.
 *
 * @param array $site    The site record the device belongs to.
 * @param array &$device The device record being scanned.
 *
 * @return void
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_netscreen_arp_table($site, &$device): void {
	global $debug, $scan_date;

	// get the atifIndexes for the device
	$atifIndexes = xform_indexed_data('.1.3.6.1.2.1.3.1.1.1', $device, 6);

	if (cacti_sizeof($atifIndexes)) {
		$ifIntcount = 1;
	} else {
		$ifIntcount = 0;
	}

	if ($ifIntcount != 0) {
		$atifIndexes = xform_indexed_data('.1.3.6.1.2.1.4.22.1.1', $device, 5);
	}
	mactrack_debug(__('atifIndexes data collection complete', 'mactrack'));

	// get the atPhysAddress for the device
	if ($ifIntcount != 0) {
		$atPhysAddress = xform_indexed_data('.1.3.6.1.2.1.4.22.1.2', $device, 5, true);
	} else {
		$atPhysAddress = xform_indexed_data('.1.3.6.1.2.1.3.1.1.2', $device, 6, true);
	}

	// convert the mac address if necessary
	$keys = array_keys($atPhysAddress);
	$i    = 0;

	if (cacti_sizeof($atPhysAddress)) {
		foreach ($atPhysAddress as $atAddress) {
			$atPhysAddress[$keys[$i]] = xform_mac_address($atAddress);
			$i++;
		}
	}
	mactrack_debug(__('atPhysAddress data collection complete', 'mactrack'));

	// get the atPhysAddress for the device
	if ($ifIntcount != 0) {
		$atNetAddress = xform_indexed_data('.1.3.6.1.2.1.4.22.1.3', $device, 5);
	} else {
		$atNetAddress = xform_indexed_data('.1.3.6.1.2.1.3.1.1.3', $device, 6);
	}
	mactrack_debug(__('atNetAddress data collection complete', 'mactrack'));

	// get the ifNames for the device
	$keys = array_keys($atifIndexes);
	$i    = 0;
	$atEntries = [];

	if (cacti_sizeof($atifIndexes)) {
		foreach ($atifIndexes as $atifIndex) {
			$atEntries[$i]['atifIndex']     = $atifIndex;
			$atEntries[$i]['atPhysAddress'] = $atPhysAddress[$keys[$i]] ?? '';
			$atEntries[$i]['atNetAddress']  = isset($atNetAddress[$keys[$i]]) ? xform_net_address($atNetAddress[$keys[$i]]) : '';
			$i++;
		}
	}
	mactrack_debug(__('atEntries assembly complete.', 'mactrack'));

	// output details to database
	if (cacti_sizeof($atEntries)) {
		foreach ($atEntries as $atEntry) {
			db_execute_prepared('INSERT INTO mac_track_ips
				(site_id,device_id,hostname,device_name,port_number,
				mac_address,ip_address,scan_date)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?) ' . mactrack_ips_on_duplicate(),
				[
					$device['site_id'],
					$device['device_id'],
					$device['hostname'],
					$device['device_name'],
					$atEntry['atifIndex'],
					$atEntry['atPhysAddress'],
					$atEntry['atNetAddress'],
					$scan_date
				]
			);
		}
	}

	// save ip information for the device
	$device['ips_total'] = cacti_sizeof($atEntries);

	db_execute_prepared('UPDATE mac_track_devices
		SET ips_total = ?
		WHERE device_id = ?',
		[$device['ips_total'], $device['device_id']]);

	mactrack_debug(__('HOST: %s, IP address information collection complete', $device['hostname'], 'mactrack'));
}

/**
 * Builds the per-row action icons/links for an interface list row:
 * links to view the device's non-interface and interface-specific
 * Cacti graphs (or a disabled icon when none exist), and an optional
 * rescan trigger icon when the user is permitted and the device isn't
 * disabled.
 *
 * @param int  $device_id   The MacTrack device id the interface
 *                         belongs to.
 * @param mixed $ifIndex     The interface index (or composite key) to
 *                          build the rescan action for.
 * @param bool $show_rescan Whether to include the rescan action icon
 *                         (default true).
 *
 * @return string The HTML markup for the row's action icons/links.
 *
 * @global array $config Cacti global configuration array; used to
 *                       build graph preview URLs.
 */
function mactrack_interface_actions($device_id, $ifIndex, $show_rescan = true): string {
	global $config;

	$row    = '';
	$rescan = '';

	$device = (array) db_fetch_row_prepared('SELECT host_id, disabled
		FROM mac_track_devices
		WHERE device_id = ?',
		[$device_id]);

	if ($show_rescan) {
		if (api_user_realm_auth('mactrack_sites.php')) {
			if ($device['disabled'] == '') {
				$rescan = "<a class='pic rescan' id='r_" . $device_id . '_' . html_escape(str_replace(' ', ':', $ifIndex)) . "' title='" . __esc('Rescan Device', 'mactrack') . "'><i class='mtSync fa fa-sync'></i></a>";
			}
		}
	}

	if ($device['host_id'] != 0) {
		// get non-interface graphs
		$graphs = db_fetch_assoc_prepared('SELECT DISTINCT gl.id AS local_graph_id
			FROM mac_track_interface_graphs AS mtig
			RIGHT JOIN graph_local AS gl
			ON gl.host_id=mtig.host_id
			AND gl.id=mtig.local_graph_id
			WHERE gl.host_id = ?
			AND mtig.device_id IS NULL',
			[$device['host_id']]);

		if (cacti_sizeof($graphs)) {
			$url  = $config['url_path'] . 'plugins/mactrack/mactrack_view_graphs.php?action=preview&report=graphs&style=selective&graph_list=';
			$list = '';

			foreach ($graphs as $graph) {
				$list .= ($list != '' ? ',' : '') . $graph['local_graph_id'];
			}

			$row .= "<a class='pic' href='" . htmlspecialchars($url . $list . '&page=1') . "' title='" . __esc('View Non Interface Graphs', 'mactrack') . "'><i class='mtChart fas fa-chart-line'></i></a>";
		} else {
			$row .= "<i class='mtChartDisabled fas fa-chart-line'  title='" . __esc('No Non Interface Graphs in Cacti', 'mactrack') . "'></i>";
		}

		// get interface graphs
		$graphs = db_fetch_assoc_prepared('SELECT local_graph_id
			FROM mac_track_interface_graphs
			WHERE host_id = ?
			AND ifIndex = ?',
			[$device['host_id'], $ifIndex]);

		if (cacti_sizeof($graphs)) {
			$url  = $config['url_path'] . 'plugins/mactrack/mactrack_view_graphs.php?action=preview&report=graphs&style=selective&graph_list=';
			$list = '';

			foreach ($graphs as $graph) {
				$list .= ($list != '' ? ',' : '') . $graph['local_graph_id'];
			}

			$row .= "<a class='pic' href='" . htmlspecialchars($url . $list . '&page=1') . "' title='" . __esc('View Interface Graphs', 'mactrack') . "'><i class='mtChart fas fa-chart-line'></i></a>";
		} else {
			$row .= "<i class='mcChartDisabled fas fa-chart-line'  title='" . __esc('No Interface Graphs in Cacti', 'mactrack') . "'></i>";
		}
	}

	$row .= $rescan;

	return $row;
}

/**
 * Renders a single interfaces-list table row (action icons, device
 * name/type, interface name/description/alias, bandwidth percentages,
 * octet counters, error/discard counters or rates depending on the
 * 'totals' filter setting, operational status, uptime since last
 * change, and last scan date) as a sequence of `<td>` cells.
 *
 * @param array $stat The interface record to render (joined device and
 *                    SNMP interface counter fields).
 *
 * @return string The HTML markup for the table row's cells.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function mactrack_format_interface_row($stat): string {
	global $config;

	// we will make a row string
	$row = '';

	// calculate a human readable uptime
	if ($stat['ifLastChange'] == 0) {
		$upTime = __('Since Restart', 'mactrack');
	} else {
		if ($stat['ifLastChange'] > $stat['sysUptime']) {
			$upTime = __('Since Restart', 'mactrack');
		} else {
			$time      = $stat['sysUptime'] - $stat['ifLastChange'];
			$days      = intval($time / (60 * 60 * 24 * 100));
			$remainder = $time % (60 * 60 * 24 * 100);
			$hours     = intval($remainder / (60 * 60 * 100));
			$remainder = $remainder % (60 * 60 * 100);
			$minutes   = intval($remainder / (60 * 100));
			$upTime    = $days . 'd:' . $hours . 'h:' . $minutes . 'm';
		}
	}

	ob_start();

	form_selectable_cell(mactrack_interface_actions($stat['device_id'], $stat['ifIndex']), $stat['device_id']);
	form_selectable_ecell($stat['device_name'], $stat['device_id']);
	form_selectable_ecell(strtoupper($stat['device_type']), $stat['device_id']);
	form_selectable_ecell($stat['ifName'], $stat['device_id']);
	form_selectable_ecell($stat['ifDescr'], $stat['device_id']);

	// View glue: the pill markup itself is unit-tested via mactrack_interface_status_pills().
	// @codeCoverageIgnoreStart
	if (mactrack_interfaces_show_issues()) {
		form_selectable_cell(mactrack_interface_status_pills($stat), $stat['device_id']);
	}
	// @codeCoverageIgnoreEnd

	form_selectable_ecell($stat['ifAlias'], $stat['device_id']);
	form_selectable_cell(round($stat['inBound'],1) . ' %', $stat['device_id'], '', 'right');
	form_selectable_cell(round($stat['outBound'],1) . ' %', $stat['device_id'], '', 'right');
	form_selectable_cell(mactrack_display_Octets($stat['int_ifHCInOctets']), $stat['device_id'], '', 'right');
	form_selectable_cell(mactrack_display_Octets($stat['int_ifHCOutOctets']), $stat['device_id'], '', 'right');

	if (get_request_var('totals') == 'true' || get_request_var('totals') == 'on') {
		form_selectable_cell(number_format_i18n($stat['ifInErrors']), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['ifInDiscards']), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['ifInUnknownProtos']), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['ifOutErrors']), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['ifOutDiscards']), $stat['device_id'], '', 'right');
	} else {
		form_selectable_cell(number_format_i18n($stat['int_ifInErrors'], 1), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['int_ifInDiscards'], 1), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['int_ifInUnknownProtos'], 1), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['int_ifOutErrors'], 1), $stat['device_id'], '', 'right');
		form_selectable_cell(number_format_i18n($stat['int_ifOutDiscards'], 1), $stat['device_id'], '', 'right');
	}

	form_selectable_cell($stat['ifOperStatus'] == 1 ? __('Up', 'mactrack') : __('Down', 'mactrack'), $stat['device_id'], '', 'right');

	form_selectable_cell($upTime, $stat['device_id'], '', 'right');
	form_selectable_cell(mactrack_date($stat['last_rundate']), $stat['device_id'], '', 'right');

	return (string) ob_get_clean();
}

/**
 * Determines whether the enhanced interface status detail (the Issues
 * pill column and the multi-select Status filter) should be rendered.
 * These rely on the select2-multi-count filter widget and pill styling
 * available in Cacti 1.2.32 and newer, so they are hidden on older
 * cores.
 *
 * @return bool True when running on Cacti 1.2.32 or newer.
 */
function mactrack_interfaces_show_issues(): bool {
	return defined('CACTI_VERSION') && cacti_version_compare(CACTI_VERSION, '1.2.32', '>=');
}

/**
 * The ordered map of interface status legend classes to their display
 * labels, shared by the interfaces legend, the Issues pill column and
 * the multi-select Status filter so they always stay in sync.
 *
 * @return array Ordered map of legend CSS class => label text.
 */
function mactrack_interface_status_legend(): array {
	return [
		'int_up'          => __('Up', 'mactrack'),
		'int_up_wo_alias' => __('Unaliased', 'mactrack'),
		'int_errors'      => __('Errors', 'mactrack'),
		'int_discards'    => __('Discards', 'mactrack'),
		'int_no_graph'    => __('Graphless', 'mactrack'),
		'int_down'        => __('Down', 'mactrack'),
	];
}

/**
 * Reduces a comma-separated status filter string into a validated,
 * de-duplicated list of known interface status legend classes.
 *
 * @param string|null $value The raw 'statuses' request value.
 *
 * @return array The validated status legend classes, in request order.
 */
function mactrack_parse_status_tokens($value): array {
	$valid = array_keys(mactrack_interface_status_legend());
	$out   = [];

	if ($value === null || $value === '') {
		return $out;
	}

	foreach (explode(',', (string) $value) as $token) {
		$token = trim($token);

		if (in_array($token, $valid, true) && !in_array($token, $out, true)) {
			$out[] = $token;
		}
	}

	return $out;
}

/**
 * Determines whether a given interface currently has any associated
 * Cacti graphs, used to drive the 'No Graphs' status indicator.
 *
 * @param int $host_id The linked Cacti host id.
 * @param int $ifIndex The SNMP interface index.
 *
 * @return bool True when at least one interface graph exists.
 */
function mactrack_interface_has_graphs($host_id, $ifIndex): bool {
	if (empty($host_id)) {
		return false;
	}

	return (bool) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM mac_track_interface_graphs
		WHERE host_id = ?
		AND ifIndex = ?',
		[$host_id, $ifIndex]);
}

/**
 * Builds the set of interface status legend classes that currently
 * apply to a single interface record, used to highlight the active
 * pills in the Issues column.
 *
 * @param array $stat The interface record being rendered.
 *
 * @return array Map of active legend CSS class => true.
 */
function mactrack_int_statuses($stat): array {
	$active = [];

	if ($stat['ifOperStatus'] == 1) {
		$active['int_up'] = true;

		if ($stat['ifAlias'] == '') {
			$active['int_up_wo_alias'] = true;
		}
	} else {
		$active['int_down'] = true;
	}

	if ($stat['int_errors_present'] == 1) {
		$active['int_errors'] = true;
	}

	if ($stat['int_discards_present'] == 1) {
		$active['int_discards'] = true;
	}

	if (array_key_exists('has_graphs', $stat)) {
		$has_graphs = (bool) $stat['has_graphs'];
	} else {
		$has_graphs = mactrack_interface_has_graphs($stat['host_id'], $stat['ifIndex']);
	}

	if (!$has_graphs) {
		$active['int_no_graph'] = true;
	}

	return $active;
}

/**
 * Renders the Issues column for an interface: one clickable pill per
 * exception status that currently applies to the interface
 * (Unaliased, Errors, Discards, Graphless, Down). Healthy interfaces
 * with no exceptions render an empty pill group. Clicking a pill
 * toggles that status in the multi-select Status filter (see
 * mactrack_view_interfaces.php).
 *
 * @param array $stat The interface record being rendered.
 *
 * @return string The HTML markup for the pill group.
 */
function mactrack_interface_status_pills($stat): string {
	$legend = mactrack_interface_status_legend();
	$active = mactrack_int_statuses($stat);

	// Only exception statuses are surfaced as pills, and only when they
	// currently apply to the interface. 'Up' is a healthy state rather
	// than an exception, so it is never shown.
	unset($active['int_up']);

	$pills = '<div class="mactrackPills">';

	foreach ($legend as $class => $label) {
		if (!isset($active[$class])) {
			continue;
		}

		$pills .= '<button type="button" class="mactrackPill ' . $class . ' mactrackPillActive"' .
			' data-status="' . html_escape($class) . '" title="' . html_escape($label) . '">' .
			html_escape($label) . '</button>';
	}

	$pills .= '</div>';

	return $pills;
}

/**
 * Renders the 802.1x status pill shown after the username column. Only
 * failure statuses (Authentication Failed, Authorization Failed) are
 * surfaced as pills so the list highlights exceptions only; every other
 * status renders nothing. The pill is a drill-down control that toggles
 * the clicked status in the multi-select Status filter (see
 * mactrack_view_dot1x.php).
 *
 * @param array $port_result The 802.1x record being rendered.
 *
 * @return string The HTML markup for the status pill, or an empty
 *                string when the status is not a failure.
 *
 * @global array $mactrack_device_status Shared map of status code =>
 *                                       label (defined once near the
 *                                       top of this file).
 */
function mactrack_dot1x_status_pill($port_result): string {
	global $mactrack_device_status;

	$status = (int) $port_result['status'];

	// Only failure statuses are surfaced as pills.
	if (!mactrack_dot1x_status_is_failure($status)) {
		return '';
	}

	$class  = mactrack_dot1x_row_class($port_result);
	$label  = $mactrack_device_status[$status] ?? __('Unknown', 'mactrack');

	return '<div class="mactrackPills">' .
		'<button type="button" class="mactrackPill mactrackPillActive ' . $class . '"' .
		' data-dot1x-status="' . html_escape((string) $status) . '" title="' . html_escape($label) . '">' .
		html_escape($label) . '</button>' .
		'</div>';
}

/**
 * The ordered map of 802.1x status codes to their display labels,
 * shared by the multi-select Status filter and the status pill
 * drill-down so they always stay in sync with the poller status codes.
 *
 * @return array Ordered map of status code => label text.
 *
 * @global array $mactrack_device_status Shared map of status code =>
 *                                       label (defined once near the
 *                                       top of this file).
 */
function mactrack_dot1x_status_legend(): array {
	global $mactrack_device_status;

	return $mactrack_device_status;
}

/**
 * The 802.1x status codes that represent an authentication or
 * authorization failure, used to decide which rows get a status pill
 * and which statuses count as exceptions.
 *
 * @return array The failure status codes.
 */
function mactrack_dot1x_failure_statuses(): array {
	return [5, 7];
}

/**
 * Determines whether an 802.1x status code represents a failure.
 *
 * @param int|string $status The 802.1x status code.
 *
 * @return bool True when the status is a failure status.
 */
function mactrack_dot1x_status_is_failure($status): bool {
	return in_array((int) $status, mactrack_dot1x_failure_statuses(), true);
}

/**
 * Reduces a comma-separated 802.1x status filter string into a
 * validated, de-duplicated list of known status codes, mirroring
 * mactrack_parse_status_tokens() for the interfaces view.
 *
 * @param string|null $value The raw 'statuses' request value.
 *
 * @return array The validated status codes (ints), in request order.
 */
function mactrack_parse_dot1x_status_tokens($value): array {
	$valid = array_map('intval', array_keys(mactrack_dot1x_status_legend()));
	$out   = [];

	if ($value === null || $value === '') {
		return $out;
	}

	foreach (explode(',', (string) $value) as $token) {
		$token = trim($token);

		if ($token === '' || !ctype_digit($token)) {
			continue;
		}

		$code = (int) $token;

		if (in_array($code, $valid, true) && !in_array($code, $out, true)) {
			$out[] = $code;
		}
	}

	return $out;
}

/**
 * Renders the authorization status of a MAC address (the MAC Addresses
 * tab) as a themed status pill: green when authorized, red when not,
 * mirroring the 802.1x status pill styling so the two tabs stay
 * visually consistent. Clicking it drills the Authorized filter down to
 * the clicked state (see mactrack_view_macs.php).
 *
 * @param bool $authorized Whether the MAC address is authorized.
 *
 * @return string The HTML markup for the status pill.
 */
function mactrack_mac_auth_pill($authorized): string {
	$class = $authorized ? 'mac_authorized' : 'mac_unauthorized';
	$label = $authorized ? __('Authorized', 'mactrack') : __('Unauthorized', 'mactrack');
	$value = $authorized ? '1' : '0';

	return '<div class="mactrackPills">' .
		'<button type="button" class="mactrackPill mactrackPillActive ' . $class . '"' .
		' data-mac-authorized="' . $value . '" title="' . html_escape($label) . '">' .
		html_escape($label) . '</button>' .
		'</div>';
}

/**
 * Renders a single 802.1x results-list table row (action icons, device
 * name/hostname, username, IP address, optional DNS hostname, MAC
 * address, interface name, domain, authorization status, scan date) as
 * a sequence of `<td>` cells.
 *
 * @param array $port_result The 802.1x record to render.
 *
 * @return string The HTML markup for the table row's cells.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function mactrack_format_dot1x_row($port_result): string {
	global $config;

	// we will make a row string
	$row = '';

	if (get_request_var('scan_date') != 3) {
		$scan_date = $port_result['scan_date'];
	} else {
		$scan_date = $port_result['max_scan_date'];
	}

	$row .= "<td class='nowrap'>" . mactrack_interface_actions($port_result['device_id'], $port_result['port_number']) . '</td>';
	$row .= '<td><b>' . html_escape($port_result['device_name']) . '</b></td>';
	$row .= '<td>' . html_escape($port_result['hostname']) . '</td>';
	$row .= '<td><b>' . html_escape($port_result['username']) . '</b></td>';
	$row .= '<td>' . mactrack_dot1x_status_pill($port_result) . '</td>';
	$row .= '<td>' . html_escape($port_result['ip_address']) . '</td>';

	if (read_config_option('mt_reverse_dns') != '') {
		$row .= '<td>' . html_escape($port_result['dns_hostname']) . '</td>';
	}

	$row .= '<td>' . html_escape(mactrack_format_mac($port_result['mac_address'])) . '</td>';
	$row .= '<td>' . html_escape($port_result['ifName']) . '</td>';
	$row .= '<td><b>' . ($port_result['domain'] == 2 ? __('Data', 'mactrack') : __('Voice', 'mactrack')) . '</b></td>';
	$row .= "<td class='nowrap'>" . $scan_date . '</td>';

	return $row;
}

/**
 * Formats a raw octet count into a human-readable string with a
 * k/M/G/P magnitude suffix (dividing by 1024 repeatedly), truncated to
 * a fixed display width.
 *
 * @param float $octets The raw octet count.
 *
 * @return string The formatted value with its magnitude suffix (e.g.
 *                "1.234 k").
 */
function mactrack_display_Octets($octets): string {
	$suffix = '';

	while ($octets > 1024) {
		$octets = $octets / 1024;

		switch($suffix) {
			case '':
				$suffix = 'k';

				break;
			case 'k':
				$suffix = 'm';

				break;
			case 'M':
				$suffix = 'G';

				break;
			case 'G':
				$suffix = 'P';

				break 2;
			default:
				$suffix = '';

				break 2;
		}
	}

	$octets = round($octets,4);
	$octets = substr((string) $octets,0,5);

	return $octets . ' ' . $suffix;
}

/**
 * Prepares one value for a double-quoted CSV cell. A text value that starts
 * with a character a spreadsheet treats as the start of a formula (= + - @,
 * tab or carriage return) gets a leading apostrophe so it is read as text,
 * and embedded double quotes are doubled. Numeric values are left as they
 * are, so negative and signed numbers keep their meaning.
 *
 * @param mixed $value The cell value.
 *
 * @return string The value to place between the cell's double quotes.
 */
function mactrack_csv_cell($value): string {
	$value = (string) $value;

	if ($value !== '' && !is_numeric($value) && strpos("=+-@\t\r", $value[0]) !== false) {
		$value = "'" . $value;
	}

	return str_replace('"', '""', $value);
}

/**
 * Format ordered values as one quoted CSV record.
 */
function mactrack_csv_row(array $fields, array $columns = []): string {
	if ($columns) {
		$fields = array_map(static fn ($column) => $fields[$column], $columns);
	}

	return '"' . implode('","', array_map('mactrack_csv_cell', $fields)) . '"';
}

/**
 * Formats the MAC address of every row, as mactrack_format_mac() does.
 *
 * @param array<int, array<string, mixed>> $rows Rows with a mac_address.
 *
 * @return array<int, array<string, mixed>>
 */
function mactrack_format_mac_column(array $rows): array {
	return array_map(static fn ($row) => ['mac_address' => mactrack_format_mac($row['mac_address'])] + $row, $rows);
}

/**
 * Stores the rows of a list in a temporary table of this connection, in the
 * order of the list.
 *
 * @param string $table  The name of the temporary table.
 * @param string $sql    The query of the list, with its order.
 * @param array  $params The bound values of the query.
 *
 * @return array{0?: string} The name of the table, or an empty array when it was not created.
 */
function mactrack_store_list(string $table, string $sql, array $params = []): array {
	db_execute_prepared("DROP TEMPORARY TABLE IF EXISTS $table");

	// This level reads without locks, so a scan can store its result meanwhile.
	db_execute_prepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

	$stored = db_execute_prepared("CREATE TEMPORARY TABLE $table (export_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) $sql", $params);

	return $stored ? [$table] : [];
}

/**
 * Sends a list as a CSV file. The list is stored in a temporary table first and
 * then read and sent in parts, so that its size does not decide how much memory
 * is needed, and a scan that ends meanwhile cannot shift the parts.
 *
 * The file is sent while it is read, because a long list can take longer than a
 * proxy waits for the first byte. When a read fails after that, the last line of
 * the file says that it is incomplete. Before that, an error is sent.
 *
 * @param string                  $filename The name of the downloaded file.
 * @param array<int, string>      $columns  The columns, which are also the header.
 * @param callable(string): array $store    Stores the list in the named table, see
 *                                          mactrack_store_list().
 * @param callable|null           $prepare  Changes the rows of a part before they are sent.
 * @param int                     $rows     The number of rows of a part.
 * @param string                  $target   Where the file is sent.
 */
function mactrack_csv_export(string $filename, array $columns, callable $store, ?callable $prepare = null, int $rows = 10000, string $target = 'php://output'): void {
	$error  = db_error();
	$stored = cacti_sizeof($store('mactrack_export')) > 0;
	$file   = null;
	$sent   = 0;

	do {
		$part = $stored ? db_fetch_assoc_prepared("SELECT * FROM mactrack_export WHERE export_id > ? ORDER BY export_id LIMIT $rows", [$sent]) : [];
		$last = $part ? end($part)['export_id'] : $sent;

		if ($part && $prepare) {
			$part = $prepare($part);
		}

		// The parts are read by other queries too, which report a failure only here.
		$failed = $part === false || db_error() !== $error;

		if ($file === null) {
			// A buffer would hold the complete file in memory.
			while ($target == 'php://output' && ob_get_level() > 0 && ob_end_clean());

			$file = fopen($target, 'w');

			if ($failed) {
				http_response_code(500);
				header('Content-type: text/plain; charset=UTF-8');
			} else {
				header('Content-type: application/csv');
				header('Content-Disposition: attachment; filename=' . $filename);
				fwrite($file, mactrack_csv_row($columns) . "\n");
			}
		}

		if ($failed) {
			cacti_log("ERROR: The export $filename stopped after $sent rows", false, 'MACTRACK');
			fwrite($file, mactrack_csv_row([__('INCOMPLETE: the export stopped after %d rows. See the Cacti log.', $sent, 'mactrack')]) . "\n");

			break;
		}

		foreach ($part as $row) {
			fwrite($file, mactrack_csv_row($row, $columns) . "\n");
		}

		$sent = $last;
	} while ($part && !connection_aborted());

	db_execute('DROP TEMPORARY TABLE IF EXISTS mactrack_export');
}

/**
 * Rejects an admin AJAX action that did not arrive as a POST.
 *
 * Cacti's csrf-magic checks the token on POST only, so a state change
 * reachable over GET would skip that check.
 *
 * @return bool True for a POST, false after sending a 405 response.
 */
function mactrack_require_post(): bool {
	if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
		return true;
	}

	http_response_code(405);
	header('Allow: POST');
	header('Content-Type: application/json; charset=utf-8');

	print json_encode(['error' => 'POST required']);

	return false;
}

/**
 * Whether a device type may name this scanning function.
 *
 * The scanner calls only a function that a vendor library registered for
 * the column. Storing is also allowed for values that name no function,
 * such as the "Not Applicable" placeholders in any language, '0' and ''.
 * Names are compared without regard to letter case, as PHP resolves
 * function names.
 *
 * @param string $function The function name.
 * @param string $column   scanning_function, ip_scanning_function or dot1x_scanning_function.
 * @param bool   $callable Whether the scanner is about to call the function.
 *
 * @return bool True when the name is allowed.
 */
function mactrack_scanning_function_allowed(string $function, string $column, bool $callable = false): bool {
	$registries = [
		'scanning_function'       => 'mactrack_scanning_functions',
		'ip_scanning_function'    => 'mactrack_scanning_functions_ip',
		'dot1x_scanning_function' => 'mactrack_scanning_functions_dot1x',
	];

	if (!isset($registries[$column])) {
		return false;
	}

	foreach ((array) ($GLOBALS[$registries[$column]] ?? []) as $registered) {
		if (is_string($registered) && strcasecmp($function, $registered) === 0) {
			return true;
		}
	}

	return !$callable && !function_exists($function);
}

/**
 * Says why the scanner did not call a device type's scanning function.
 *
 * The scanner calls a function only when it is defined and registered by
 * a vendor library, so a defined function was refused by the allowlist.
 *
 * @param string $function The function name stored on the device type.
 *
 * @return string The reason, for the scanner's warning.
 */
function mactrack_scanning_function_refusal(string $function): string {
	return function_exists($function) ? 'Is Not a Registered Scanning Function' : 'Does Not Exist';
}

/**
 * Records on a device that the scanner did not call one of its device
 * type's scanning functions, and logs the reason.
 *
 * @param string $site     The site name, for the log.
 * @param array  $device   The device being scanned; its last run message and status are set.
 * @param string $function The function name stored on the device type.
 * @param string $label    The kind of function, such as 'IP Address Scanning Function'.
 *
 * @return void
 */
function mactrack_scanning_function_refused(string $site, array &$device, string $function, string $label): void {
	$message = $label . " '" . $function . "' " . mactrack_scanning_function_refusal($function) . '.';

	mactrack_debug('WARNING: SITE: ' . $site . ', IP: ' . $device['hostname'] . ', TYPE: ' . (isset($device['snmp_sysDescr']) ? substr($device['snmp_sysDescr'], 0, 40) : 'N/A') . ', ERROR: ' . $message);

	$device['last_runmessage'] = 'WARNING: ' . $message;
	$device['snmp_status']     = HOST_ERROR;
}

/**
 * Triggers an ad hoc rescan of a single device (invoked via AJAX from
 * the interface/device views), logging the action and running the
 * poller script as a synchronous subprocess for just that device,
 * then returns the captured output as a JSON response.
 *
 * @param bool $web Whether to pass the --web flag to the poller
 *                  subprocess so its output is formatted for browser
 *                  display (default false).
 *
 * @return void Prints a JSON response and does not return a value.
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the poller script's command line.
 */
function mactrack_rescan($web = false): void {
	global $config;

	if (!mactrack_require_post()) {
		return;
	}

	$device_id = get_filter_request_var('device_id');
	$ifIndex   = get_filter_request_var('ifIndex');

	$dbinfo = (array) db_fetch_row_prepared('SELECT *
		FROM mac_track_devices
		WHERE device_id = ?',
		[$device_id]);

	$data = [];

	if (cacti_sizeof($dbinfo)) {
		if ($dbinfo['disabled'] == '') {
			// log the transaction to the database
			mactrack_log_action(__('Device Rescan \'%s\'', $dbinfo['hostname'], 'mactrack'));

			// create the command script
			$command_string = $config['base_path'] . '/plugins/mactrack/mactrack_scanner.php';
			$extra_args     = ' -id=' . cacti_escapeshellarg($dbinfo['device_id']) . ($web ? ' --web' : '');

			// print out the type, and device_id
			$data['device_id'] = $device_id;
			$data['ifIndex']   = $ifIndex;

			// time the scan so the results can report how long it took
			$scan_start = microtime(true);

			// add the cacti header
			ob_start();

			// execute the command, and show the results
			$command = cacti_escapeshellcmd(read_config_option('path_php_binary')) . ' -q ' . cacti_escapeshellarg($command_string) . $extra_args;
			passthru($command, $exit_code);

			$output  = (string) ob_get_clean();
			$elapsed = microtime(true) - $scan_start;

			if (trim($output) == '') {
				$output = '<p>' . __esc('The rescan produced no output.', 'mactrack') . '</p>';
			}

			if ($exit_code !== 0) {
				$data['error'] = 'rescan process exited with code ' . intval($exit_code);
				$output .= '<p class="textError">' . html_escape('Subprocess error: exit code ' . intval($exit_code)) . '</p>';
			} else {
				// close the detailed results with a completion/timing summary
				$output .= '<p class="textInfo">' . __('Device \'%s\' rescan completed in %0.2f seconds.', html_escape($dbinfo['hostname']), round($elapsed, 2), 'mactrack') . '</p>';
			}

			$data['content'] = $output;
		}
	}

	header('Content-Type: application/json; charset=utf-8');

	print json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Triggers an ad hoc rescan of an entire site (invoked via AJAX from
 * the sites view), logging the action and running the poller script as
 * a subprocess scoped to that site, then returns the captured output
 * as a JSON response.
 *
 * @param bool $web Whether to pass the --web flag to the poller
 *                  subprocess so its output is formatted for browser
 *                  display (default false).
 *
 * @return void Prints a JSON response and does not return a value.
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the poller script's command line.
 */
function mactrack_site_scan($web = false): void {
	global $config;

	if (!mactrack_require_post()) {
		return;
	}

	get_filter_request_var('site_id');

	$site_id = get_filter_request_var('site_id');

	$dbinfo  = (array) db_fetch_row_prepared('SELECT *
		FROM mac_track_sites
		WHERE site_id = ?',
		[$site_id]);

	$data = [];

	if (cacti_sizeof($dbinfo)) {
		// log the transaction to the database
		mactrack_log_action(__('Site scan \'%s\'', $dbinfo['site_name'], 'mactrack'));

		// create the command script
		$command_string = $config['base_path'] . '/plugins/mactrack/poller_mactrack.php';
		$extra_args     = ' -sid=' . cacti_escapeshellarg($dbinfo['site_id']) . ($web ? ' --web' : '');

		// print out the type, and device_id
		$data['site_id'] = $site_id;

		// time the scan so the results can report how long it took
		$scan_start = microtime(true);

		// add the cacti header
		ob_start();

		// execute the command, and show the results
		$command = cacti_escapeshellcmd(read_config_option('path_php_binary')) . ' -q ' . cacti_escapeshellarg($command_string) . $extra_args;
		passthru($command, $exit_code);

		$data['content'] = ob_get_clean();

		$elapsed = microtime(true) - $scan_start;

		if ($exit_code !== 0) {
			$data['error']    = 'site_scan process exited with code ' . intval($exit_code);
			$data['content'] .= '<p class="textError">' . html_escape('Subprocess error: exit code ' . intval($exit_code)) . '</p>';
		} else {
			// close the detailed results with a completion/timing summary
			$data['content'] .= '<p class="textInfo">' . __('Site \'%s\' scan completed in %0.2f seconds.', html_escape($dbinfo['site_name']), round($elapsed, 2), 'mactrack') . '</p>';
		}
	}

	header('Content-Type: application/json; charset=utf-8');

	print json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Re-enables a previously disabled device (invoked via AJAX from the
 * devices view), logging the action, clearing its disabled flag, and
 * returning the device row's re-rendered HTML as a JSON response.
 *
 * @return void Prints a JSON response and does not return a value.
 */
function mactrack_enable(): void {
	if (!mactrack_require_post()) {
		return;
	}

	// ================= input validation =================
	get_filter_request_var('device_id');
	// ====================================================

	$dbinfo = (array) db_fetch_row_prepared('SELECT *
		FROM mac_track_devices
		WHERE device_id = ?',
		[get_request_var('device_id')]);

	$data = [];

	// log the transaction to the database
	mactrack_log_action(__('Device Enable \'%s\'', $dbinfo['hostname'], 'mactrack'));

	db_execute_prepared('UPDATE mac_track_devices
		SET disabled = ""
		WHERE device_id = ?',
		[get_request_var('device_id')]);

	// re-fetch the joined row so the rendered status and site reflect the update
	$dbinfo = (array) db_fetch_row_prepared('SELECT mtdt.description AS device_type, mtd.*, mts.site_name
		FROM mac_track_sites AS mts
		RIGHT JOIN mac_track_devices AS mtd
		ON mtd.site_id = mts.site_id
		LEFT JOIN mac_track_device_types AS mtdt
		ON mtd.device_type_id = mtdt.device_type_id
		WHERE mtd.device_id = ?',
		[get_request_var('device_id')]);

	// get the new html
	ob_start();
	mactrack_format_device_row($dbinfo);
	$html = ob_get_clean();

	// send the response back to the browser
	$data['device_id'] = get_request_var('device_id');
	$data['content']   = $html;

	header('Content-Type: application/json; charset=utf-8');

	print json_encode($data);
}

/**
 * Disables a device (invoked via AJAX from the devices view), logging
 * the action, setting its disabled flag, and returning the device
 * row's re-rendered HTML as a JSON response.
 *
 * @return void Prints a JSON response and does not return a value.
 */
function mactrack_disable(): void {
	if (!mactrack_require_post()) {
		return;
	}

	// ================= input validation =================
	get_filter_request_var('device_id');
	// ====================================================

	$dbinfo = (array) db_fetch_row_prepared('SELECT hostname
		FROM mac_track_devices
		WHERE device_id = ?',
		[get_request_var('device_id')]);

	$data = [];

	// log the transaction to the database
	mactrack_log_action(__('Device Disable \'%s\'', $dbinfo['hostname'], 'mactrack'));

	db_execute_prepared('UPDATE mac_track_devices
		SET disabled="on"
		WHERE device_id = ?',
		[get_request_var('device_id')]);

	// re-fetch the joined row so the rendered status and site reflect the update
	$dbinfo = (array) db_fetch_row_prepared('SELECT mtdt.description AS device_type, mtd.*, mts.site_name
		FROM mac_track_sites AS mts
		RIGHT JOIN mac_track_devices AS mtd
		ON mtd.site_id = mts.site_id
		LEFT JOIN mac_track_device_types AS mtdt
		ON mtd.device_type_id = mtdt.device_type_id
		WHERE mtd.device_id = ?',
		[get_request_var('device_id')]);

	// get the new html
	ob_start();
	mactrack_format_device_row($dbinfo);
	$html = ob_get_clean();

	// send the response back to the browser
	$data['device_id'] = get_request_var('device_id');
	$data['content']   = $html;

	header('Content-Type: application/json; charset=utf-8');

	print json_encode($data);
}

/**
 * Logs a MacTrack administrative action (e.g. rescan, enable/disable)
 * to the Cacti log, attributing it to the currently logged-in user.
 *
 * @param string $message The action description to log.
 *
 * @return void
 */
function mactrack_log_action($message): void {
	$user = (array) db_fetch_row_prepared('SELECT username, full_name
		FROM user_auth
		WHERE id = ?',
		[$_SESSION['sess_user_id']]);

	cacti_log('MACTRACK: ' . $message . ", by '" . $user['full_name'] . '(' . $user['username'] . ")'", false, 'SYSTEM');
}

/**
 * Shortens a date string by dropping its leading year portion when the
 * year matches the current year (e.g. "2026-01-02 03:04:05" becomes
 * "01-02 03:04:05" in the current year).
 *
 * @param string $date The date string to shorten.
 *
 * @return string The shortened (or unmodified) date string.
 */
function mactrack_date($date): string {
	$year = date('Y');

	return (substr_count($date, $year) ? substr($date,5) : $date);
}

/**
 * Determines the CSS row-highlight class for an interfaces-list row
 * based on its error/discard/up-without-alias/operational-status
 * flags.
 *
 * @param array $stat The interface record to classify.
 *
 * @return string The CSS class name for the row.
 */
function mactrack_int_row_class($stat): string {
	if ($stat['int_errors_present'] == '1') {
		return 'int_errors';
	}

	if ($stat['int_discards_present'] == '1') {
		return 'int_discards';
	}

	if ($stat['ifOperStatus'] == '1' && $stat['ifAlias'] == '') {
		return 'int_up_wo_alias';
	}

	if ($stat['ifOperStatus'] == '0') {
		return 'int_down';
	} else {
		return 'int_up';
	}
}

/**
 * Determines the CSS row-highlight class for an 802.1x results-list
 * row based on its authorization status code.
 *
 * @param array $port_result The 802.1x record to classify.
 *
 * @return string The CSS class name for the row.
 */
function mactrack_dot1x_row_class($port_result): string {
	if ($port_result['status'] == '7') {
		return 'dot1x_authn_failed';
	}

	if ($port_result['status'] == '5') {
		return 'dot1x_auth_failed';
	}

	if ($port_result['status'] == '3') {
		return 'dot1x_auth_no_method';
	}

	if ($port_result['status'] == '2') {
		return 'dot1x_running';
	}

	if ($port_result['status'] == '1') {
		return 'dot1x_idle';
	}

	if ($port_result['status'] == '4') {
		return 'dot1x_auth_success';
	} else {
		return 'dot1x_authn_success';
	}
}

/** mactrack_create_sql_filter - this routine will take a filter string and process it into a
 * sql where clause that will be returned to the caller with a formatted SQL where clause
 * that can then be integrated into the overall where clause.
 * The filter takes the following forms.  The default is to find occurrence that match "all"
 * Any string prefixed by a "-" will mean "exclude" this search string.  Boolean expressions
 * are currently not supported.
 * @arg $filter - (string) The filter provided by the user
 * @arg $fields - (array) A list of field names to include in the where clause. They can also
 * contain the table name in cases where joins are important.
 * @param mixed $filter
 * @param mixed $fields
 * @returns - (string) The formatted SQL syntax */
function mactrack_create_sql_filter($filter, $fields): string {
	$query = '';

	// field names are required
	if (!cacti_sizeof($fields)) {
		return '';
	}

	// the filter must be non-blank
	if ($filter == '') {
		return '';
	}

	$elements = explode(' ', $filter);

	foreach ($elements as $element) {
		if (substr($element, 0, 1) == '-') {
			$filter   = substr($element, 1);
			$type     = 'NOT';
			$operator = 'AND';
		} else {
			$filter   = $element;
			$type     = '';
			$operator = 'OR';
		}

		$field_no = 1;

		foreach ($fields as $field) {
			if ($field_no == 1 && $query != '') {
				$query .= ') AND (';
			} elseif ($field_no == 1) {
				$query .= '(';
			}

			$query .= ($field_no == 1 ? '' : " $operator ") . "($field $type LIKE " . db_qstr('%' . $filter . '%') . ')';

			$field_no++;
		}
	}

	return $query . ')';
}

/**
 * Formats a duration given in minutes into a human-readable string
 * using the largest applicable unit (minutes, hours, days, or weeks).
 *
 * @param int|string $value The duration in minutes, or '' /
 *                         'disabled' for not-applicable.
 *
 * @return string The formatted duration string (e.g. "3 Hours"), or
 *                'N/A' when disabled/empty.
 */
function mactrack_display_hours($value): string {
	if ($value == '' || $value == 'disabled') {
		return __('N/A', 'mactrack');
	}

	$value = (float) $value;

	if ($value < 60) {
		return __('%d Minutes', round($value,0), 'mactrack');
	} else {
		$value = $value / 60;

		if ($value < 24) {
			return __('%d Hours', round($value,0), 'mactrack');
		} else {
			$value = $value / 24;

			if ($value < 7) {
				return __('%d Days', round($value,0), 'mactrack');
			} else {
				$value = $value / 7;

				return __('%d Weeks', round($value,0), 'mactrack');
			}
		}
	}
}

/**
 * Parses the "Key:value Key:value" string the poller stores in the
 * stats_mactrack setting into a key => value map. Splitting on any run of
 * whitespace tolerates the trailing space older pollers wrote.
 *
 * @param string $stats The stored stats string.
 *
 * @return array<string, string> The parsed values keyed by stat name.
 */
function mactrack_parse_stats(string $stats): array {
	$values = [];

	foreach (preg_split('/\s+/', trim($stats), -1, PREG_SPLIT_NO_EMPTY) as $pair) {
		$parts = explode(':', $pair, 2);

		if (count($parts) == 2 && $parts[0] !== '') {
			$values[$parts[0]] = $parts[1];
		}
	}

	return $values;
}

/**
 * Restores mac_track_vlans rows for VLANs that stored MAC history still uses.
 * The poller used to drop a VLAN as soon as one scan missed it, which left
 * those VLANs out of the MAC view's VLAN filter. Runs once per install.
 *
 * @return void
 */
function mactrack_backfill_vlans(): void {
	if (read_config_option('mt_vlans_backfilled', true) == 'on') {
		return;
	}

	foreach (['mac_track_ports', 'mac_track_aggregated_ports'] as $table) {
		$result = db_execute('INSERT IGNORE INTO mac_track_vlans
			(vlan_id, site_id, device_id, vlan_name, present)
			SELECT vlan_id, site_id, device_id, MAX(vlan_name), 0
			FROM ' . $table . "
			WHERE vlan_id REGEXP '^[0-9]+\$'
			GROUP BY vlan_id, site_id, device_id");

		// Leave the flag unset so the next poller run retries.
		if ($result === false) {
			return;
		}
	}

	set_config_option('mt_vlans_backfilled', 'on');
}

/**
 * Renders a summary status box showing whether MacTrack scanning is
 * currently running (with process count and progress) or idle (with
 * last run duration, process/device counts from the last recorded run,
 * and the next scheduled run time).
 *
 * @return void
 */
function mactrack_display_stats(): void {
	// check if scanning is running
	$processes = db_fetch_cell('SELECT COUNT(*) FROM mac_track_processes');
	$timing    = read_config_option('mt_collection_timing', true);
	$frequency = 0;

	if ($timing != 'disabled') {
		$frequency = $timing * 60;
	}

	$mactrack_stats = read_config_option('stats_mactrack', true);

	$time  = __('Not Recorded', 'mactrack');
	$proc  = __('N/A', 'mactrack');
	$devs  = __('N/A', 'mactrack');

	$stats = mactrack_parse_stats((string) $mactrack_stats);

	if (isset($stats['Time'])) {
		$time = round((float) $stats['Time'], 1);
	}

	if (isset($stats['ConcurrentProcesses'])) {
		$proc = $stats['ConcurrentProcesses'];
	}

	if (isset($stats['Devices'])) {
		$devs = $stats['Devices'];
	}

	if ($processes > 0) {
		$message = __('Status: Running, Processes: %d, Progress: %s, LastRuntime: %2.1f', $processes, read_config_option('mactrack_process_status', true), $time, 'mactrack');
	} else {
		$message = __('Status: Idle, LastRuntime: %2.1f seconds, Processes: %d processes, Devices: %d, Next Run Time: %s',
			$time, $proc , $devs,
			($timing != 'disabled' ? date('Y-m-d H:i:s', strtotime(read_config_option('mt_scan_date', true)) + $frequency) : __('Disabled', 'mactrack')), 'mactrack');
	}

	html_start_box('', '100%', '', '3', 'center', '');

	print '<tr class="tableRow">';
	print '<td>' . __('Scanning Rate: Every %s', mactrack_display_hours(read_config_option('mt_collection_timing')), 'mactrack') . ', ' . $message . '</td>';
	print '</tr>';

	html_end_box();
}

/**
 * Renders the status legend as an evenly sized, wrapping row of rounded,
 * solid-colour chips (one per state). Sizes every chip to the longest label
 * via a --mactrack-chip-min variable so they stay equal width as the legend
 * wraps. Used by the interfaces and dot1x list views.
 *
 * @param array $items Ordered map of row-highlight CSS class => label text.
 *
 * @return void
 */
function mactrack_legend(array $items): void {
	html_start_box('', '100%', '', '3', 'center', '');

	$chip_min = 0;

	foreach ($items as $label) {
		$chip_min = max($chip_min, mb_strlen($label));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="mactrackLegend" style="--mactrack-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($items as $class => $label) {
		print '<div class="mactrackLegendItem ' . $class . '">' . html_escape($label) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * Renders a single devices-list table row (optional action icons for
 * viewing interfaces/rescanning, device name/site/status/hostname/
 * type, IP/port/trunk/MAC counts or 'N/A' depending on scan type, last
 * run duration, and a selection checkbox) directly to output.
 *
 * @param array $device  The device record to render.
 * @param bool  $actions Whether to render the leading actions cell
 *                      (view interfaces / rescan icons) (default
 *                      false).
 *
 * @return void
 *
 * @global array $config                Cacti global configuration
 *                                      array; used to build action
 *                                      icon URLs.
 * @global array $mactrack_device_types Reserved/declared for parity
 *                                      with other functions in this
 *                                      file; not used directly here.
 */
function mactrack_format_device_row($device, $actions = false): void {
	global $config, $mactrack_device_types;

	// viewer level
	if ($actions) {
		$row = "<a class='pic' href='" . htmlspecialchars($config['url_path'] . 'plugins/mactrack/mactrack_interfaces.php?device_id=' . $device['device_id'] . '&issues=0&page=1') . "' title='" . __('View Interfaces', 'mactrack') . "'><i class='mtRanges fas fa-sitemap'></i></a>";

		// admin level
		if (api_user_realm_auth('mactrack_sites.php')) {
			if ($device['disabled'] == '') {
				$row .= "<img id='r_" . $device['device_id'] . "' src='" . $config['url_path'] . "plugins/mactrack/images/rescan_device.gif' alt='' class='mactrackRescanDevice' data-device-id='" . html_escape($device['device_id']) . "' title='" . __('Rescan Device', 'mactrack') . "'>";
			} else {
				$row .= "<img src='" . $config['url_path'] . "plugins/mactrack/images/view_none.gif' alt=''>";
			}
		}

		print "<td style='width:40px;'>" . $row . '</td>';
	}

	form_selectable_cell(filter_value($device['device_name'], get_request_var('filter'), 'mactrack_devices.php?action=edit&device_id=' . $device['device_id']), $device['device_id']);
	form_selectable_ecell($device['site_name'], $device['device_id']);
	form_selectable_cell(get_colored_device_status(($device['disabled'] == 'on' ? true : false), $device['snmp_status']), $device['device_id']);
	form_selectable_cell(filter_value($device['hostname'], get_request_var('filter')), $device['device_id']);
	form_selectable_cell(($device['device_type'] == '' ? __('Not Detected', 'mactrack') : html_escape($device['device_type'])), $device['device_id']);
	form_selectable_cell(($device['scan_type'] == '1' ? __('N/A', 'mactrack') : number_format_i18n($device['ips_total'], -1)), $device['device_id'], '', 'right');
	form_selectable_cell(($device['scan_type'] == '3' ? __('N/A', 'mactrack') : number_format_i18n($device['ports_total'], -1)), $device['device_id'], '', 'right');
	form_selectable_cell(($device['scan_type'] == '3' ? __('N/A', 'mactrack') : number_format_i18n($device['ports_active'], -1)), $device['device_id'], '', 'right');
	form_selectable_cell(($device['scan_type'] == '3' ? __('N/A', 'mactrack') : number_format_i18n($device['ports_trunk'], -1)), $device['device_id'], '', 'right');
	form_selectable_cell(($device['scan_type'] == '3' ? __('N/A', 'mactrack') : number_format_i18n($device['macs_active'], -1)), $device['device_id'], '', 'right');
	form_selectable_cell(number_format($device['last_runduration'], 1), $device['device_id'], '', 'right');
	form_checkbox_cell($device['device_name'], $device['device_id']);
	form_end_row();
}

/**
 * Sends an email notification (e.g. a MAC authorization report) via
 * Cacti's mailer() API, setting standard X-Mailer/User-Agent headers
 * and splitting a semicolon-delimited recipient list into multiple
 * recipients.
 *
 * @param string $to        Recipient email address(es), semicolon-
 *                         delimited for multiple recipients.
 * @param string $fromemail The sender's email address.
 * @param string $fromname  The sender's display name.
 * @param string $subject   The email subject.
 * @param string $message   The email body.
 * @param string $headers   Unused parameter; headers are always built
 *                         internally (default '').
 *
 * @return void
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function mactrack_mail($to, $fromemail, $fromname, $subject, $message, $headers = ''): void {
	global $config;

	if ($to == '' || is_null($to)) {
		cacti_log('Mactrack Report Email Address is not set', false, 'MACTRACK');
		return;
	}

	$v       = plugin_mactrack_version();
	$headers = [
		'X-Mailer'   => 'Cacti-MacTrack-v' . $v['version'],
		'User-Agent' => 'Cacti-MacTrack-v' . $v['version']
	];

	$from[0]['email'] = $fromemail;
	$from[0]['name']  = $fromname;

	if (strpos($to, ';') !== false) {
		$to = explode(';', $to);
	}

	mailer($from, $to, '', '', '', $subject, $message, '', '', $headers);
}

/**
 * Determines and validates the currently selected MacTrack report tab
 * ('report' request variable), falling back to the session's last-used
 * tab, then the user's default tab setting, then 'sites', and persists
 * the resolved value back to the session.
 *
 * @return void
 */
function mactrack_sanitize_load_report(): void {
	if (!isset_request_var('report')) {
		if (isset($_SESSION['sess_mt_tab']) && $_SESSION['sess_mt_tab'] != '') {
			set_request_var('report', $_SESSION['sess_mt_tab']);
		} else {
			set_request_var('report', read_user_setting('default_mactrack_tab'));
		}

		if (get_request_var('report') == '') {
			set_request_var('report', 'sites');
		}
	} else {
		set_request_var('report', sanitize_search_string(get_nfilter_request_var('report')));
	}

	$_SESSION['sess_mt_tab'] = get_request_var('report');
}

/**
 * Renders the top-level MacTrack tab bar (Dashboard, Sites, Devices, IP
 * Ranges, IP Address, MAC Address, Interfaces, Dot1x, Graphs),
 * highlighting the
 * currently selected tab as resolved by mactrack_sanitize_load_report().
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       build each tab's URL.
 */
function mactrack_tabs(): void {
	global $config;

	// present a tabbed interface
	$tabs_mactrack = [
		'dashboard'  => __('Dashboard', 'mactrack'),
		'sites'      => __('Sites', 'mactrack'),
		'devices'    => __('Devices', 'mactrack'),
		'interfaces' => __('Interfaces', 'mactrack'),
		'ips'        => __('IP Ranges', 'mactrack'),
		'arp'        => __('IP Addresses', 'mactrack'),
		'macs'       => __('MAC Addresses', 'mactrack'),
		'dot1x'      => __('Dot1x', 'mactrack'),
		'graphs'     => __('Graphs', 'mactrack')
	];

	mactrack_sanitize_load_report();

	// set the default tab
	$current_tab = get_nfilter_request_var('report');

	// draw the tabs
	print "<div class='tabs'><nav><ul>\n";

	if (cacti_sizeof($tabs_mactrack)) {
		foreach ($tabs_mactrack as $tab_short_name => $tab_name) {
			print '<li><a class="tab pic' . (($tab_short_name == $current_tab) ? ' selected"' : '"') . " href='" . htmlspecialchars($config['url_path'] .
				'plugins/mactrack/mactrack_view_' . $tab_short_name . '.php?' .
				'report=' . $tab_short_name) .
				"'>$tab_name</a></li>\n";
		}
	}

	print "</ul></nav><script type='text/javascript' " . plugin_mactrack_csp_nonce() . ">\n";

	print "$(function() { if (pageName.indexOf('mactrack_view') >= 0) { $('.maintabs a[href*=\"plugins/mactrack/mactrack_view_\"]').attr('href', urlPath+'plugins/mactrack/'+encodeURIComponent(pageName)); } });";
	print '</script></div>';
}

/**
 * Looks up a MAC address's vendor name from the OUI database using its
 * first 3 octets (vendor prefix).
 *
 * @param string $mac The MAC address (or at least its first 3 octets)
 *                    to look up.
 *
 * @return string The vendor name, the locally administered label for a 52
 *                address the OUI database does not name, or 'Unknown'.
 */
function mactrack_get_vendor_name($mac): string {
	// The OUI table keys vendors by the first six hex digits, without separators.
	$mac        = str_replace([':', '-', '.'], '', (string) $mac);
	$vendor_mac = substr($mac, 0, 6);

	$vendor_name = db_fetch_cell_prepared('SELECT vendor_name FROM mac_track_oui_database WHERE vendor_mac = ?', [$vendor_mac]);

	if ($vendor_name != '') {
		return $vendor_name;
	}

	return mactrack_locally_administered_label($mac) ?: __('Unknown', 'mactrack');
}

/**
 * Renders the search/rows filter form controls for the sites list
 * view.
 *
 * @param string $page The form action target page (default
 *                     'mactrack_sites.php').
 *
 * @return void
 *
 * @global array $item_rows Rows-per-page option list used to populate
 *                         the rows dropdown.
 */
function mactrack_site_filter($page = 'mactrack_sites.php'): void {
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
						<?php print __('Sites', 'mactrack'); ?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {?> selected<?php }?>><?php print __('Default', 'mactrack'); ?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print '<option value="' . $key . '"';

									if (get_request_var('rows') == $key) {
										print ' selected';
									} print '>' . $value . "</option>\n";
								}
							}
	?>
						</select>
					</td>
					<td>
						<input type='checkbox' id='detail' <?php if (get_request_var('detail') == 'true') {
							print ' checked="true"';
						}?>>
					</td>
					<td>
						<label for='detail'><?php print __('Show Device Details', 'mactrack'); ?></label>
					</td>
					<td>
						<span>
							<button type='submit' id='go' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __('Go', 'mactrack'); ?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget'><?php print __('Clear', 'mactrack'); ?></button>
							<button type='button' id='export' class='ui-button ui-corner-all ui-widget'><?php print __('Export', 'mactrack'); ?></button>
						</span>
					</td>
				</tr>
			<?php
			if (!(get_request_var('detail') == 'false')) { ?>
			</table>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Site', 'mactrack'); ?>
					</td>
					<td>
						<select id='site_id'>
							<option value='-1'<?php if (get_request_var('site_id') == '-1') {?> selected<?php }?>><?php print __('Any', 'mactrack'); ?></option>
							<?php
							$sites = db_fetch_assoc('SELECT * FROM mac_track_sites ORDER BY site_name');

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
						<?php print __('SubType', 'mactrack'); ?>
					</td>
					<td>
						<select id='device_type_id'>
							<option value='-1'<?php if (get_request_var('device_type_id') == '-1') {?> selected<?php }?>><?php print __('Any', 'mactrack'); ?></option>
							<?php
				$device_types = db_fetch_assoc('SELECT DISTINCT mac_track_device_types.device_type_id,
								mac_track_device_types.description, mac_track_device_types.sysDescr_match
								FROM mac_track_device_types
								INNER JOIN mac_track_devices
								ON mac_track_device_types.device_type_id = mac_track_devices.device_type_id
								ORDER BY mac_track_device_types.description');

				if (cacti_sizeof($device_types)) {
					foreach ($device_types as $device_type) {
						print '<option value="' . $device_type['device_type_id'] . '"';

						if (get_request_var('device_type_id') == $device_type['device_type_id']) {
							print ' selected';
						} print '>' . html_escape($device_type['description'] . ' (' . $device_type['sysDescr_match'] . ')') . '</option>';
					}
				}
				?>
						</select>
					</td>
				</tr>
			<?php }?>
			</table>
			<?php
			if (get_request_var('detail') == 'false') { ?>
			<input type='hidden' id='device_type_id' value='-1'>
			<input type='hidden' id='site_id' value='-1'>
			<?php }?>
			</form>
			<script type='text/javascript' <?php print plugin_mactrack_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = urlPath+'plugins/mactrack/<?php print $page; ?>?header=false';
				strURL += '&report=sites';
				strURL += '&device_type_id=' + $('#device_type_id').val();
				strURL += '&site_id=' + $('#site_id').val();
				strURL += '&detail=' + $('#detail').is(':checked');
				strURL += '&filter=' + $('#filter').val();
				strURL += '&rows=' + $('#rows').val();
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				strURL  = urlPath+'plugins/mactrack/<?php print $page; ?>?header=false&clear=true';
				loadPageNoHeader(strURL);
			}

			function exportRows() {
				strURL  = urlPath+'plugins/mactrack/<?php print $page; ?>?export=true';
				document.location = strURL;
			}

			$(function() {
				$('#mactrack').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});

				$('#rows, #site_id, #device_type_id').on('change', function() {
					applyFilter();
				});

				$('#detail').on('click', function() {
					applyFilter();
				});

				$('#clear').on('click', function() {
					clearFilter();
				});

				$('#export').on('click', function() {
					exportRows();
				});

				$('.siterescan').off('click').on('click', function(event) {
					event.preventDefault();

					var site_id = $(this).attr('id').replace('r_', '');

					site_scan(site_id);
				});
			});
			</script>
		</td>
	</tr>
	<?php
}

if (!function_exists('cacti_sizeof')) {
	/**
 * Polyfill for Cacti's cacti_sizeof() helper, defined only when not
 * already available: a null/false/non-array-safe wrapper around
 * sizeof().
 *
 * @param mixed $array The value to measure.
 *
 * @return int The array's element count, or 0 if not a valid array.
 */
function cacti_sizeof($array): int {
		return ($array === false || !is_array($array)) ? 0 : sizeof($array);
	}
}

if (!function_exists('cacti_count')) {
	/**
 * Polyfill for Cacti's cacti_count() helper, defined only when not
 * already available: a null/false/non-array-safe wrapper around
 * count().
 *
 * @param mixed $array The value to measure.
 *
 * @return int The array's element count, or 0 if not a valid array.
 */
function cacti_count($array): int {
		return ($array === false || !is_array($array)) ? 0 : count($array);
	}
}

/**
 * Safely retrieves a value from an array by key, returning a default
 * value instead of a warning/notice when the key doesn't exist.
 *
 * @param array      $array   The array to read from.
 * @param int|string $key     The key to look up.
 * @param mixed      $default The value to return when the key doesn't
 *                            exist (default '').
 *
 * @return mixed The value at $key, or $default if not present.
 */
function mactrack_arr_key($array, $key, $default = '') {
	if (array_key_exists($key, $array)) {
		return $array[$key];
	} else {
		return $default;
	}
}

/*
 * Older mactrack versions use separator for store
 * and display mac addresses.
 * Now it is possible to display mac addresses in multiple formats,
 * the db format remains the same (using the delimiter).
 * aa:bb:cc:dd:ee:ff
 * aa-bb-cc-dd-ee-ff
 * aabb-ccdd-eeff
 * aabbccddeeff
 * aabb.ccdd.eeff
 */

/**
 * Reformats a MAC address for display according to the configured
 * mt_mac_format setting (colon, hyphen, dotted-quad, or unseparated),
 * leaving the value unchanged when null, too short to be a MAC
 * address, or the configured format is unset/unrecognized.
 *
 * @param string|null $mac The stored (unseparated) MAC address.
 *
 * @return string|null The reformatted MAC address, or the original
 *                     value if it can't be reformatted.
 */
function mactrack_format_mac($mac) {
	if (is_null($mac) || strlen($mac) < 6) {
		return $mac;
	}

	$format = read_config_option('mt_mac_format');

	if ($format == 'aa:bb:cc:dd:ee:ff') {
		$items = str_split($mac, 2);

		return implode(':', $items);
	}

	if ($format == 'aa-bb-cc-dd-ee-ff') {
		$items = str_split($mac, 2);

		return implode('-', $items);
	}

	if ($format == 'aabbccddeeff') {
		return $mac;
	}

	if ($format == 'aabb-ccdd-eeff') {
		$items = str_split($mac, 4);

		return implode('-', $items);
	}

	if ($format == 'aabb.ccdd.eeff') {
		$items = str_split($mac, 4);

		return implode('.', $items);
	}

	// An unset or unrecognised mt_mac_format must not blank the address out.
	return $mac;
}

/**
 * Validates a user-supplied "ignore ports" regular expression pattern
 * by test-compiling it as a PCRE pattern (using a SOH delimiter, which
 * cannot occur in valid input, to avoid altering the pattern's
 * characters), falling back to a safe default when the input is empty
 * or fails to compile.
 *
 * @param mixed $pattern The candidate regex pattern (only strings are
 *                       considered; non-strings are treated as empty).
 *
 * @return string The validated pattern, or the default
 *                '(Vlan|Loopback|Null)' pattern when the input is
 *                empty or invalid.
 */
function mactrack_validate_ignore_ports_pattern($pattern): string {
	$default = '(Vlan|Loopback|Null)';
	$pattern = is_string($pattern) ? $pattern : '';

	if ($pattern === '') {
		return $default;
	}

	// MySQL and PCRE are not identical engines, but compiling the configured
	// expression here catches malformed groups before they can break every
	// Network Interfaces query. SOH cannot occur in this text setting and avoids
	// changing valid pattern characters solely to construct a PCRE delimiter.
	$validation_pattern = "\x01" . $pattern . "\x01";

	$stress_input = str_repeat('a', 255) . '!';

	if (strpos($pattern, "\x01") !== false ||
		@preg_match($validation_pattern, '')            === false ||
		@preg_match($validation_pattern, $stress_input) === false) {
		cacti_log('Invalid MacTrack Ports to Ignore regular expression; using the default pattern', false, 'MACTRACK');

		return $default;
	}

	return $pattern;
}

/**
 * Retrieves the configured "ignore ports" regex pattern (used to
 * exclude interfaces like VLANs/loopbacks from interface-issue
 * filters), validating it via mactrack_validate_ignore_ports_pattern()
 * and persisting the default back to settings if it was previously
 * unset (without ever overwriting a non-empty administrator-supplied
 * value).
 *
 * @return string The validated "ignore ports" regex pattern.
 */
function mactrack_get_ignore_ports_pattern(): string {
	$stored_pattern = read_config_option('mt_ignorePorts', true);
	$pattern        = mactrack_validate_ignore_ports_pattern($stored_pattern);

	// Preserve the historical initialization of an empty setting, but never let
	// a read-only page view overwrite a non-empty administrator-supplied value.
	if ($stored_pattern === '') {
		db_execute_prepared('REPLACE INTO settings SET name="mt_ignorePorts", value = ?', [$pattern]);
	}

	return $pattern;
}

/**
 * Builds a SQL predicate fragment that excludes interfaces matching
 * the configured "ignore ports" pattern (by ifName or ifDescr),
 * appending the pattern twice to the given bound-parameters array for
 * use with a prepared statement.
 *
 * @param array &$params The prepared-statement parameter list to
 *                       append the ignore-pattern value(s) to.
 *
 * @return string The SQL predicate fragment (using `?` placeholders)
 *                to AND into a WHERE clause.
 */
function mactrack_get_ignore_ports_predicate(&$params): string {
	$pattern  = mactrack_get_ignore_ports_pattern();
	$params[] = $pattern;
	$params[] = $pattern;

	return '(ifName NOT RLIKE ? AND ifDescr NOT RLIKE ?)';
}

/**
 * Compiles a port-name regular expression used to leave MACs out of a
 * scan. The expression is unanchored and case-insensitive, like the
 * RLIKE match of the Ports to Ignore setting. It is test-compiled with
 * a SOH delimiter, which cannot occur in a text setting, so valid
 * patterns keep every character they were typed with. The fields are
 * text areas, so each line is its own expression and a port matching
 * any line is ignored.
 *
 * @param mixed $pattern The candidate regular expression; only strings
 *                       are considered.
 *
 * @return string The pattern ready for preg_match(), or an empty string
 *                when the input is empty or does not compile.
 */
function mactrack_compile_port_regex($pattern): string {
	$pattern = is_string($pattern) ? trim($pattern) : '';

	if ($pattern === '' || strpos($pattern, "\x01") !== false) {
		return '';
	}

	$lines = array_values(array_filter(array_map('trim', (array) preg_split('/\R/', $pattern)), fn ($line) => $line !== ''));

	if (count($lines) > 1) {
		$pattern = implode('|', array_map(fn ($line) => '(?:' . $line . ')', $lines));
	}

	$compiled = "\x01" . $pattern . "\x01i";

	// the long input also catches patterns that exhaust the backtrack limit
	if (@preg_match($compiled, '') === false ||
		@preg_match($compiled, str_repeat('a', 255) . '!') === false) {
		return '';
	}

	return $compiled;
}

/**
 * Reports whether a value is acceptable for an Ignore Ports regular
 * expression field: empty (no filtering) or a pattern that compiles.
 *
 * @param mixed $pattern The candidate regular expression.
 *
 * @return bool True when the value is empty or compiles.
 */
function mactrack_port_regex_is_valid($pattern): bool {
	return !is_string($pattern) || trim($pattern) === '' || mactrack_compile_port_regex($pattern) !== '';
}

/**
 * Validates an Ignore Ports regular expression form field before it is
 * saved. An invalid or over-long value is flagged through Cacti's
 * standard field validation, so the save fails with the field marked in
 * red instead of storing a pattern that would be skipped when scanning.
 *
 * @param mixed  $pattern The submitted regular expression.
 * @param string $field   The form field name.
 *
 * @return string The trimmed value.
 */
function mactrack_validate_port_regex_field($pattern, string $field): string {
	$pattern = is_string($pattern) ? trim($pattern) : '';

	if (strlen($pattern) > 255 || !mactrack_port_regex_is_valid($pattern)) {
		// '^$' cannot match a non-empty value, which makes Cacti flag the field
		form_input_validate($pattern, $field, '^$', true, 3);
	}

	return $pattern;
}

/**
 * Collects the compiled Ignore Ports regular expressions that apply to
 * a device: the global setting, its site and the device itself. Empty
 * values are skipped, and an invalid one is logged and skipped so a bad
 * pattern never stops a scan or drops every MAC.
 *
 * @param array $device The device row being scanned. The scanner adds the
 *                      site's expression as site_ignorePortsRegex.
 *
 * @return array<string, string> Compiled patterns keyed by scope (global,
 *                               site or device).
 */
function mactrack_get_port_ignore_patterns(array $device): array {
	$sources = [
		'global' => read_config_option('mt_ignorePortsRegex'),
		'site'   => $device['site_ignorePortsRegex'] ?? '',
		'device' => $device['ignorePortsRegex'] ?? '',
	];

	$patterns = [];

	foreach ($sources as $scope => $pattern) {
		if (!is_string($pattern) || trim($pattern) === '') {
			continue;
		}

		$compiled = mactrack_compile_port_regex($pattern);

		if ($compiled === '') {
			cacti_log('WARNING: MacTrack skipped the invalid ' . $scope . ' Ignore Ports regular expression for device ' . ($device['device_name'] ?? '') . ' (' . ($device['hostname'] ?? '') . ')', false, 'MACTRACK');

			continue;
		}

		$patterns[$scope] = $compiled;
	}

	return $patterns;
}

/**
 * Reports whether a port matches any of the compiled Ignore Ports
 * regular expressions. Any of the given names can match: the stored
 * port number and port name, plus the interface name and alias that
 * scanners which store bridge port numbers attach to each row.
 *
 * @param array<string, string> $patterns Compiled patterns from
 *                                        mactrack_get_port_ignore_patterns().
 * @param array<int, mixed>     $names    The names to test.
 *
 * @return bool True when the port should be left out of the scan.
 */
function mactrack_port_is_ignored(array $patterns, array $names): bool {
	foreach ($patterns as $pattern) {
		foreach ($names as $name) {
			$name = (string) $name;

			if ($name !== '' && preg_match($pattern, $name) === 1) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Returns the name and alias of an interface, for rows whose stored port
 * number is a bridge port number. They are attached to each scanned row
 * so the Ignore Ports expressions can match the interface they belong to.
 *
 * @param array $ifInterfaces The interfaces table keyed by ifIndex.
 * @param mixed $ifIndex      The interface the bridge port maps to.
 *
 * @return array{ifName: string, ifAlias: string}
 */
function mactrack_interface_names(array $ifInterfaces, $ifIndex): array {
	return [
		'ifName'  => (string) ($ifInterfaces[$ifIndex]['ifName'] ?? ''),
		'ifAlias' => (string) ($ifInterfaces[$ifIndex]['ifAlias'] ?? ''),
	];
}

/**
 * Reports whether any Ignore Ports regular expression is set for a
 * device (global, site or device), without compiling it. Scanners use
 * it to decide whether the interface aliases are worth collecting.
 *
 * @param array $device The device row being scanned.
 *
 * @return bool True when at least one expression is not empty.
 */
function mactrack_port_ignore_configured(array $device): bool {
	foreach ([read_config_option('mt_ignorePortsRegex'), $device['site_ignorePortsRegex'] ?? '', $device['ignorePortsRegex'] ?? ''] as $pattern) {
		if (is_string($pattern) && trim($pattern) !== '') {
			return true;
		}
	}

	return false;
}

/**
 * Determines whether the current interfaces-list "issues" filter
 * selection requires applying the "ignore ports" exclusion predicate
 * (true for filters that are ignore-aware, such as non-ignored/ignored/
 * with-issues/up/up-without-alias/errors/discards, and for the
 * bandwidth-usage filters when a threshold is actually set).
 *
 * @param string|int $issues  The current 'issues' filter value.
 * @param string|int $bwusage The current bandwidth-usage threshold
 *                           filter value.
 *
 * @return bool True if the ignore-ports predicate should be applied,
 *              false otherwise.
 */
function mactrack_interface_filter_needs_ignore($issues, $bwusage): bool {
	$issues = (string) $issues;

	return in_array($issues, ['-3', '-4', '-1', '0', '1', '2', '3'], true) ||
		(in_array($issues, ['9', '10', '11'], true) && (int) $bwusage !== -1);
}

/**
 * The Utilities actions that change data, each with the question its
 * confirmation form asks.
 *
 * @return array<string, string> Action name => confirmation message.
 */
function mactrack_utilities_post_actions(): array {
	return [
		'mactrack_utilities_truncate_ports_table'     => __('Are you sure you want to delete all the Port to MAC to IP results from the system?', 'mactrack'),
		'mactrack_utilities_perform_db_maint'         => __('Are you sure you want to delete the expired Port to MAC to IP results now?', 'mactrack'),
		'mactrack_utilities_purge_scanning_funcs'     => __('Are you sure you want to purge the cached Mactrack scanning functions?', 'mactrack'),
		'mactrack_utilities_purge_aggregated_data'    => __('Are you sure you want to delete all the Aggregated Port to MAC to IP results from the system?', 'mactrack'),
		'mactrack_utilities_recreate_aggregated_data' => __('Are you sure you want to delete and recreate all the Aggregated Port to MAC to IP results from the system?', 'mactrack'),
		'mactrack_refresh_oui_database'               => __('Are you sure you want to download and import the IEEE Vendor MAC/OUI database now?', 'mactrack'),
		'mactrack_utilities_rebuild_scan_dates'       => __('Are you sure you want to rebuild the scan date list from the stored Port to MAC to IP results now?', 'mactrack'),
		'mactrack_utilities_optimize_ports'           => __('Rebuild and analyze the partition containing the latest port observation, which is the current week with weekly partitions. An unpartitioned table is optimized in full. Scheduled scans are skipped while this runs. Continue?', 'mactrack'),
		'mactrack_utilities_convert_partitions'            => __('Run this maintenance off hours. The rebuild copies the full history of the port (MAC address), IP address and 802.1x tables one after the other and can take hours. Scheduled scans are skipped, database maintenance waits, and MAC, IP and 802.1x searching shows a maintenance message until it finishes. Allow free disk space for a second copy of each table and its indexes. Continue?', 'mactrack'),
	];
}

/**
 * The heading of each Utilities action's confirmation form.
 *
 * @return array<string, string> Action name => confirmation heading.
 */
function mactrack_utilities_post_titles(): array {
	return [
		'mactrack_utilities_truncate_ports_table'     => __('Remove All Scan Results', 'mactrack'),
		'mactrack_utilities_perform_db_maint'         => __('Perform Database Maintenance', 'mactrack'),
		'mactrack_utilities_purge_scanning_funcs'     => __('Refresh Scanning Functions', 'mactrack'),
		'mactrack_utilities_purge_aggregated_data'    => __('Remove All Aggregated Results', 'mactrack'),
		'mactrack_utilities_recreate_aggregated_data' => __('Perform Aggregate Table Rebuild', 'mactrack'),
		'mactrack_refresh_oui_database'               => __('Rebuild IEEE Vendor MAC/OUI Database', 'mactrack'),
		'mactrack_utilities_rebuild_scan_dates'       => __('Rebuild Scan Dates', 'mactrack'),
		'mactrack_utilities_optimize_ports'           => __('Optimize Port Table', 'mactrack'),
		'mactrack_utilities_convert_partitions'            => __('Configure Port and IP Address Partitioning', 'mactrack'),
	];
}

/**
 * Whether a Utilities action may run for a request with this method.
 *
 * Cacti checks the CSRF token on POST requests only, so an action that
 * changes data runs only on a POST. Any other request, including a link
 * followed by the browser, gets a confirmation form instead.
 *
 * @param string $action Requested action.
 * @param string $method The request's REQUEST_METHOD.
 *
 * @return bool True when the action may run now.
 */
function mactrack_utilities_may_run(string $action, string $method): bool {
	return !array_key_exists($action, mactrack_utilities_post_actions()) || $method === 'POST';
}
