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

// register this functions scanning functions
$mactrack_scanning_functions ??= [];
array_push($mactrack_scanning_functions, 'get_3Com_dot1dTpFdbEntry_ports');

/* complete_3com_ifName
	for buggy 3com SSII 1100 : they dont have ifName use ifDescr but it contains ':'
	making it unusable for 'ignore port'
	so transform it in PortN/M where N is stackId and M portnumber
*/

/**
 * Works around buggy 3Com SSII 1100 switches that don't populate
 * ifName (using ifDescr instead, which contains ':' making it unusable
 * for the 'ignore port' feature) by reformatting each interface's
 * ifDescr into a "PortN/M" (stack/port number) form and persisting the
 * corrected ifName back to the mac_track_interfaces and
 * mac_track_interface_graphs tables. No-ops if any interface already
 * has an ifName.
 *
 * @param array &$device    The device record being processed.
 * @param array &$ifIndexes The device's interfaces table (from
 *                         build_InterfacesTable()); updated in place
 *                         with the corrected ifName values.
 *
 * @return void
 */
function complete_3com_ifName(&$device, &$ifIndexes): void {
	mactrack_debug('Start complete_3com_ifName');

	// device without ifName detection
	foreach ($ifIndexes as $ifidx) {
		if ($ifidx['ifName'] != '') {
			return;
		} else {
			break;
		}
	}
	$pattern      = '/RMON:V(\d+) Port (\d+) on Unit (\d+)/i';
	$pattern2     = '/RMON Port (\d+) on Unit (\d+)/i';
	$pattern3     = '/RMON:10\/100 Port (\d+) on Unit (\d+)/i';
	$replacement  = 'Port${3}/${2}';
	$replacement2 = 'Port${2}/${1}';
	$replacement3 = 'Port${2}/${1}';

	$local_graph_id = db_fetch_assoc_prepared('SELECT local_graph_id
		FROM mac_track_interface_graphs
		WHERE device_id= ?',
		[$device['device_id']]);

	sort($local_graph_id);

	// Get ifDescr and Format it
	$i                  = 0;
	$device_descr_array = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.2',$device);

	if (cacti_sizeof($device_descr_array)) {
		foreach ($device_descr_array as $key => $ifd) {
			if ($ifIndexes[$key]['ifName'] == '') {
				$ifdesc                    = (string) $device_descr_array[$key];
				$ifdesc                    = (string) preg_replace($pattern, $replacement, $ifdesc);
				$ifdesc                    = (string) preg_replace($pattern2, $replacement2, $ifdesc);
				$ifdesc                    = (string) preg_replace($pattern3, $replacement3, $ifdesc);
				$ifIndexes[$key]['ifName'] = $ifdesc;

				db_execute_prepared('UPDATE mac_track_interfaces
					SET ifName = ?
					WHERE device_id = ?
					AND ifIndex = ?',
					[$ifdesc, $device['device_id'], $key]);

				if ($i < cacti_sizeof($local_graph_id)) {
					db_execute_prepared('UPDATE mac_track_interface_graphs
						SET ifIndex = ?, ifName = ?
						WHERE device_id = ?
						AND local_graph_id = ?',
						[$key, $ifdesc, $device['device_id'], $local_graph_id[$i]['local_graph_id']]);
				}

				$i++;
			}
		}
	}
}

/**
 * Same as get_dot1dTpFdbEntry_ports(), with small modifications for
 * 3Com devices: also repairs missing ifName values via
 * complete_3com_ifName() before delegating to
 * get_3Com_base_dot1dTpFdbEntry_ports() for the actual port-to-MAC
 * association scan.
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
function get_3Com_dot1dTpFdbEntry_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, false);

	complete_3com_ifName($device, $ifInterfaces);

	get_3Com_base_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', true, $lowPort, $highPort);

	return $device;
}

/**
 * Same as get_base_dot1dTpFdbEntry_ports(), but also recognizes
 * ifType 117 (gigabit Ethernet) as a valid port type when collecting
 * dot1d bridge-port-to-MAC-address association data.
 *
 * @param array $site            The site record the device belongs to.
 * @param array &$device         The device record being scanned.
 * @param array &$ifInterfaces   The device's built interfaces table
 *                               (from build_InterfacesTable()).
 * @param string $snmp_readstring Optional SNMP read community string;
 *                               falls back to
 *                               $device['snmp_readstring'] when empty.
 * @param bool  $store_to_db     Whether to persist the collected port
 *                               results to the database.
 * @param int   $lowPort         Optional lowest port number to include
 *                               in the scan (default 1).
 * @param int   $highPort        Optional highest port number to
 *                               include in the scan (default 9999).
 *
 * @return array|void The collected $new_port_key_array when
 *                    $store_to_db is false; otherwise no explicit
 *                    return (results are persisted to the database).
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_3Com_base_dot1dTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999) {
	global $debug, $scan_date;
	mactrack_debug('Start get_3Com_base_dot1dTpFdbEntry_ports');
	// initialize variables
	$port_keys          = [];
	$return_array       = [];
	$new_port_key_array = [];
	$port_key_array     = [];
	$port_descr         = [];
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
	// get the console port
	$link_ports = get_link_port_status($device);

	$i = 0;

	foreach ($active_ports_array as $port_info) {
		if ((($ifInterfaces[$indexes[$i]]['ifType'] ?? '') == 6) && (($ifInterfaces[$indexes[$i]]['linkPort'] ?? '') != 1)) {
			if ($port_info == 1) {
				$ports_active++;
			}
			$ports_total++;
		}
		$i++;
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
		$port_status         = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.3', $device, $snmp_readstring);
		// get device active port numbers
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.2', $device, $snmp_readstring);
		// get the ignore ports list from device
		// $device['ignorePorts'] = $device['ignorePorts'].':Port1/50';
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		foreach ($port_numbers as $key => $port_number) {
			if (($highPort == 0) ||
				(($port_number >= $lowPort) &&
				($port_number <= $highPort))) {
				$ifname = $ifInterfaces[$bridgePortIfIndexes[$port_number] ?? $port_number]['ifName'] ?? '';

				if (!in_array($ifname, $ignore_ports, true)) {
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
						$brPortIfIndex = $port_key['port_number'];
					}
					$brPortIfType = isset($ifInterfaces[$brPortIfIndex]['ifType']) ? $ifInterfaces[$brPortIfIndex]['ifType'] : '';
				} else {
					$brPortIfIndex = $port_key['port_number'];
					$brPortIfType  = isset($ifInterfaces[$port_key['port_number']]['ifType']) ? $ifInterfaces[$port_key['port_number']]['ifType'] : '';
				}

				if (((($brPortIfType >= 6) &&
					($brPortIfType <= 9)) || $brPortIfType == 117) &&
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
					$new_port_key_array[$i]['port_name']   = $ifInterfaces[$brPortIfIndex]['ifName'] ?? '';

					$i++;
				}
			}
		}
		mactrack_debug('Port number information collected.');

		// map mac address
		// only continue if there were user ports defined
		if (cacti_sizeof($new_port_key_array) > 0) {
			// get the bridges active MAC addresses
			$port_macs = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.1', $device, $snmp_readstring, true);

			foreach ($port_macs as $key => $port_mac) {
				$port_macs[$key] = xform_mac_address($port_mac);
			}

			foreach ($new_port_key_array as $key => $port_key) {
				$new_port_key_array[$key]['mac_address'] = mactrack_arr_key($port_macs, $port_key['key']);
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
