<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Copyright (C) 2009 Susanin (gthe)                                       |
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

// register this functions scanning functions
$mactrack_scanning_functions ??= [];
array_push($mactrack_scanning_functions, 'get_linux_switch_ports');

/**
 * Scans the dot1d OID tree of a Linux host (e.g. a Linux bridge or
 * managed device running SNMP) for all switch port-to-MAC-address
 * associations, storing results in the mac_track_temp_ports table for
 * later processing during the finalization step of the scanning
 * process. Registered in $mactrack_scanning_functions for dispatch by
 * the MacTrack poller against devices of this vendor's device type.
 *
 * @param array $site     The site record the device belongs to.
 * @param array &$device  The device record being scanned; updated in
 *                        place with port scan results.
 * @param int   $lowPort  Optional lowest port number to include in the
 *                        scan (0 means no lower bound).
 * @param int   $highPort Optional highest port number to include in
 *                        the scan (0 means no upper bound).
 *
 * @return array The updated $device record.
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_linux_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	// get the ifTypes for the device
	$ifTypes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.3', $device);
	mactrack_debug('ifTypes data collection complete.');

	// get the ifNames for the device
	$ifNames = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.2', $device);
	mactrack_debug('ifNames data collection complete.');

	foreach ($ifNames as $ifkey => $value) {
		if (substr_count($value, '.') > 0) {
			$ifVlan[$ifkey] = substr($value, strpos($value, '.') + 1);
		} else {
			$ifVlan[$ifkey] = 'N/A';
		}
	}

	// get ports that happen to be link ports
	$link_ports = get_link_port_status($device);
	mactrack_debug('ipAddrTable scanning for link ports data collection complete.');

	/** @var array<int, mixed> $ifVlan */
	$ifVlan = [];

	foreach ($ifIndexes as $ifIndex) {
		$ifInterfaces[$ifIndex]['ifIndex'] = $ifIndex;
		$ifInterfaces[$ifIndex]['ifName']  = mactrack_arr_key($ifNames, $ifIndex);
		$ifInterfaces[$ifIndex]['ifType']  = convert_port_state_data($ifTypes[$ifIndex]);
		$ifInterfaces[$ifIndex]['vlan_id'] = $ifVlan[$ifIndex];
		// $ifInterfaces[$ifIndex]['linkPort'] = mactrack_arr_key($link_ports, $ifIndex);
	}
	mactrack_debug('ifInterfaces assembly complete.');

	get_linux_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', true, $lowPort, $highPort);

	return $device;
}

/**
 * Retrieves port-to-MAC-address association data from the standard
 * dot1d bridge-port SNMP table for a Linux host, optionally storing
 * results to the database. Foundational function reused by vendor
 * data collection functions.
 *
 * @param array $site            The site record the device belongs to.
 * @param array &$device         The device record being scanned.
 * @param array &$ifInterfaces   The device's built interfaces table
 *                               (from build_InterfacesTable()).
 * @param string $snmp_readstring Optional SNMP read community string;
 *                               falls back to
 *                               $device['snmp_readstring'] when empty.
 * @param bool  $store_to_db     Whether to persist the collected port
 *                               results to the database; when false,
 *                               the port results array is returned
 *                               instead.
 * @param int   $lowPort         Optional lowest port number to include
 *                               in the scan (default 1).
 * @param int   $highPort        Optional highest port number to
 *                               include in the scan (default 9999).
 *
 * @return array|void The collected port results array when
 *                     $store_to_db is false; otherwise no explicit
 *                     return value ($device is updated in place).
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_linux_dot1dTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999) {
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

	foreach ($active_ports_array as $port_info) {
		$port_info = convert_port_state_data($port_info);

		if ((($ifInterfaces[$indexes[$i]]['ifType'] ?? '') >= 6) &&
			(($ifInterfaces[$indexes[$i]]['ifType'] ?? '') <= 9)) {
			if ($port_info == 1) {
				$ports_active++;
			}
			$ports_total++;
		}
		$i++;
	}

	if ($store_to_db) {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', TOTAL INTERFACES: ' . $ports_total . ', OPER INTERFACES: ' . $ports_active);

		$device['ports_active'] = $ports_active;
		$device['ports_total']  = $ports_total;
		$device['macs_active']  = 0;
	}

	if ($ports_active > 0) {
		// get bridge port to ifIndex mapping
		$bridgePortIfIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device, $snmp_readstring);

		$port_status = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.4', $device, $snmp_readstring);

		foreach ($port_status as $key_status => $status_value) {
			$port_status[$key_status] = convert_port_state_data($status_value);
		}

		// get device active port numbers
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.1', $device, $snmp_readstring);

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		foreach ($port_numbers as $key => $port_number) {
			if (($highPort == 0) ||
				(($port_number >= $lowPort) &&
				($port_number <= $highPort))) {
				if (!in_array($port_number, $ignore_ports, true)) {
					if (isset($port_status[$key]) && $port_status[$key] == '3') {
						$port_key_array[$i]['key']         = $key;
						$port_key_array[$i]['port_number'] = $port_number;

						$i++;
					}
				}
			}
		}

		/* compare the user ports to the bridge port data, store additional
		   relevant data about the port.
		*/
		$i = 0;

		foreach ($port_key_array as $port_key) {
			// map bridge port to interface port and check type
			if ($port_key['port_number'] > 0) {
				if (cacti_sizeof($bridgePortIfIndexes) != 0) {
					/* some hubs do not always return a port number in the bridge table.
					   test for it by isset and substitute the port number from the ifTable
					   if it isnt in the bridge table
					*/
					if (isset($bridgePortIfIndexes[$port_key['port_number']])) {
						$brPortIfIndex = mactrack_arr_key($bridgePortIfIndexes, $port_key['port_number']);
					} else {
						$brPortIfIndex = mactrack_arr_key($port_key, 'port_number');
					}
					$brPortIfType = isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '';
				} else {
					$brPortIfIndex = $port_key['port_number'];
					$brPortIfType  = isset($ifInterfaces[$port_key['port_number']]['ifType']) ? $ifInterfaces[$port_key['port_number']]['ifType'] : '';
				}

				if (($brPortIfType >= 6) &&
					($brPortIfType <= 9) &&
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
					$new_port_key_array[$i]['vlan_id']     = isset($ifInterfaces[$port_key['port_number']]['vlan_id']) ? $ifInterfaces[$port_key['port_number']]['vlan_id'] : '';
					$i++;
				}
			}
		}
		mactrack_debug('Port number information collected.');

		// map mac address
		// only continue if there were user ports defined
		if (cacti_sizeof($new_port_key_array) > 0) {
			// get the bridges active MAC addresses
			$port_macs = xform_stripped_oid('.1.3.6.1.2.1.4.22.1.2', $device, $snmp_readstring, true);

			foreach ($port_macs as $key => $port_mac) {
				$port_macs[$key] = xform_mac_address($port_mac);
			}

			foreach ($new_port_key_array as $key => $port_key) {
				$new_port_key_array[$key]['mac_address'] = mactrack_arr_key($port_macs, $port_key['key']);
				// mactrack_debug('INDEX: ''. $key . '' MAC ADDRESS: ' . $new_port_key_array[$key]['mac_address']);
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
		} elseif (cacti_sizeof($new_port_key_array) > 0) {
			$device['last_runmessage'] = 'Data collection completed ok';
			$device['macs_active']     = cacti_sizeof($new_port_key_array);
			db_store_device_port_results($device, $new_port_key_array, $scan_date);
		} else {
			$device['last_runmessage'] = 'WARNING: Poller did not find active ports on this device.';
		}
	} else {
		return $new_port_key_array;
	}
}

/**
 * Extracts a normalized interface type from a Linux SNMP agent's raw
 * ifType-like string when it's wrapped in parentheses (e.g.
 * "ethernetCsmacd(6)" becomes "6"); returns the input unchanged
 * otherwise.
 *
 * @param mixed $old_port_type The raw port/interface type value.
 *
 * @return mixed The extracted value between parentheses, or the
 *               original value if no parentheses are present.
 */
function convert_port_state_data($old_port_type) {
	$result = $old_port_type;

	if (is_string($old_port_type) && substr_count($old_port_type, '(') > 0) {
		$pos1   = strpos($old_port_type, '(');
		$pos2   = strpos($old_port_type, ')');
		$result = substr($old_port_type, $pos1 + 1, $pos2 - $pos1 - 1);
	}

	return $result;
}
