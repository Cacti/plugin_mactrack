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
array_push($mactrack_scanning_functions, 'get_h3c_3com_switch_ports');

$mactrack_scanning_functions_ip ??= [];
array_push($mactrack_scanning_functions_ip, 'get_h3c_3com_arp_table');

/**
 * SNMP-scans an H3C/3Com switch for its port, VLAN, and MAC address
 * table data, populating $device with counts and details. Registered
 * in $mactrack_scanning_functions for dispatch by the MacTrack poller
 * against devices of this vendor's device type.
 *
 * @param array $site     The site record the device belongs to.
 * @param array &$device  The device record being scanned; updated in
 *                        place with port/VLAN/MAC scan results.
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
function get_h3c_3com_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	/*
	get VLAN information
	   VLAN ID
	   .1.3.6.1.4.1.25506.8.35.2.1.1.1.1.<vlanid> = index
	   VLAN name
	   .1.3.6.1.4.1.25506.8.35.2.1.1.1.2.<vlanid> = name 
	   VLAN ID
	   .1.3.6.1.4.1.25506.8.35.2.1.1.1.1.<vlanid> = tag
	*/

	$vlan_ids              = xform_standard_indexed_data('.1.3.6.1.4.1.25506.8.35.2.1.1.1.1', $device);
	$vlan_names            = xform_standard_indexed_data('.1.3.6.1.4.1.25506.8.35.2.1.1.1.2', $device);
	$device['vlans_total'] = cacti_sizeof($vlan_ids);
	mactrack_debug('There are ' . (cacti_sizeof($vlan_ids)) . ' VLANS.');

	/*
	vlan_ids:
	array(8) {
	  [1]=>
	  string(1) "1"
	  [102]=>
	  string(3) "102"
	  [103]=>
	  string(3) "103"
	  [122]=>
	  string(3) "122"

	vlan_names:
	array(8) {
	  [1]=>
	  string(9) "VLAN 0001"
	  [102]=>
	  string(6) "kamery"
	  [103]=>
	  string(8) "technici"
	  [122]=>
	  string(10) "vlan122-pc"
	  [144]=>
	  string(11) "test 802.1x"
	*/

	// ports vlan membership (only access/native, not trunk)
	$port_vlan_data = xform_standard_indexed_data('.1.3.6.1.2.1.17.7.1.4.5.1.1', $device);

	/*
	array(31) {
	  [1]=>
	  string(1) "1"
	  [2]=>
	  string(1) "1"
	  [3]=>
	  string(1) "1"
	  [4]=>
	  string(1) "1"
	  [5]=>
	  string(3) "122"
	  [6]=>
	  string(3) "122"
	  [7]=>
	  string(1) "1"
	*/

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete: ' . cacti_sizeof($ifIndexes));

	// get and store the interfaces table
	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, false);

	foreach ($ifIndexes as $ifIndex) {
		if (($ifInterfaces[$ifIndex]['ifType'] >= 6) && ($ifInterfaces[$ifIndex]['ifType'] <= 9)) {
			$device['ports_total']++;
		}
	}
	mactrack_debug('ifInterfaces assembly complete: ' . cacti_sizeof($ifIndexes));

	// map vlans to bridge ports
	if (cacti_sizeof($vlan_ids) > 0) {
		// get the port status information

		$port_results = get_h3c_3com_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, $device['snmp_readstring'], false, $lowPort, $highPort);

		// get the ifIndexes for the device
		$i          = 0;
		$j          = 0;
		$port_array = [];

		foreach ((array) $port_results as $port_result) {
			$ifIndex = $port_result['port_number'];

			$ifType = $ifInterfaces[$ifIndex]['ifType'] ?? '';

			// only output legitimate end user ports
			if (($ifType >= 6) && ($ifType <= 9)) {
				$port_array[$i]['vlan_id']     = mactrack_arr_key($port_vlan_data, $port_result['port_number']);
				$port_array[$i]['vlan_name']   = mactrack_arr_key($vlan_names, $port_array[$i]['vlan_id']);
				$port_array[$i]['port_number'] = mactrack_arr_key($port_result, 'port_number');
				$port_array[$i]['port_name']   = isset($ifInterfaces[$ifIndex]['ifName']) ? $ifInterfaces[$ifIndex]['ifName'] : '';
				$port_array[$i]['mac_address'] = xform_mac_address($port_result['mac_address']);

				mactrack_debug('VLAN: ' . $port_array[$i]['vlan_id'] . ', ' .
					'NAME: ' . $port_array[$i]['vlan_name'] . ', ' .
					'PORT: ' . $ifInterfaces[$ifIndex]['ifName'] . ', ' .
					'NAME: ' . $port_array[$i]['port_name'] . ', ' .
					'MAC: ' . $port_array[$i]['mac_address']);

				$i++;
			}

			$j++;
		}

		// display completion message
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . trim(substr($device['snmp_sysDescr'],0,40)) . ', TOTAL PORTS: ' . $device['ports_total'] . ', ACTIVE PORTS: ' . $device['ports_active']);

		$device['last_runmessage'] = 'Data collection completed ok';
		$device['macs_active']     = cacti_sizeof($port_array);

		mactrack_debug('macs active on this switch:' . $device['macs_active']);
		db_store_device_port_results($device, $port_array, $scan_date);
	} else {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', No active devices on this network device.');

		$device['snmp_status']     = HOST_UP;
		$device['last_runmessage'] = 'Data collection completed ok. No active devices on this network device.';
	}

	return $device;
}

/**
 * Retrieves port-to-MAC-address association data from the standard
 * dot1d bridge-port SNMP table for an H3C/3Com switch, optionally
 * storing results to the database. Foundational function reused by
 * vendor data collection functions.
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
function get_h3c_3com_dot1dTpFdbEntry_ports($site, &$device, &$ifInterfaces, $snmp_readstring = '', $store_to_db = true, $lowPort = 1, $highPort = 9999) {
	global $debug, $scan_date;
	mactrack_debug('FUNCTION: get_h3c_3com_dot1dTpFdbEntry_ports started');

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
	mactrack_debug('get active ports: ' . cacti_sizeof($active_ports_array));
	$indexes = array_keys($active_ports_array);

	$i = 0;

	foreach ($active_ports_array as $port_info) {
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
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'], 0, 40) . ', TOTAL PORTS: ' . $ports_total . ', OPER PORTS: ' . $ports_active);

		$device['ports_active'] = $ports_active;
		$device['ports_total']  = $ports_total;
		$device['macs_active']  = 0;
	}

	if ($ports_active > 0) {
		/* get bridge port to ifIndex mapping: dot1dBasePortIfIndex from dot1dBasePortTable
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.1: 1
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.2: 4
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.64: 12001
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.65: 12002
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.66: 12003
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.67: 12004
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.68: 12005
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.69: 12006
		GET NEXT: 1.3.6.1.2.1.17.1.4.1.2.70: 12007
		where
		table index = bridge port (dot1dBasePort) and
		table value = ifIndex */
		// --------------------------------------------
		$bridgePortIfIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.17.1.4.1.2', $device, $snmp_readstring);
		mactrack_debug('get bridgePortIfIndexes: ' . cacti_sizeof($bridgePortIfIndexes));

		/* get port status: dot1dTpFdbStatus from dot1dTpFdbTable
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.0.94.0.1.1: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.227.32.11.99: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.227.37.228.26: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.227.37.238.180: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.230.56.96.234: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.230.59.133.114: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.230.107.157.61: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.230.107.189.168: 3
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.3.0.1.230.109.208.105: 3
		where
		table index = MAC Address (dot1dTpFdbAddress e.g. 0.0.94.0.1.1 = 00:00:5E:00:01:01) and
		table value = port status (other(1), invalid(2), learned(3), self(4), mgmt(5)*/
		// --------------------------------------------
		$port_status = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.3', $device, $snmp_readstring);
		mactrack_debug('get port_status: ' . cacti_sizeof($port_status));

		/* get device active port numbers: dot1dTpFdbPort from dot1dTpFdbTable
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.0.94.0.1.1: 72
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.227.32.11.99: 70
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.227.37.228.26: 70
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.227.37.238.180: 70
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.230.56.96.234: 70
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.230.59.133.114: 69
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.230.107.157.61: 70
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.230.107.189.168: 68
		GET NEXT: 1.3.6.1.2.1.17.4.3.1.2.0.1.230.109.208.105: 68
		where
		table index = MAC Address (dot1dTpFdbAddress e.g. 0.0.94.0.1.1 = 00:00:5E:00:01:01) and
		table value = bridge port */
		// --------------------------------------------
		$port_numbers = xform_stripped_oid('.1.3.6.1.2.1.17.4.3.1.2', $device, $snmp_readstring);
		mactrack_debug('get port_numbers: ' . cacti_sizeof($port_numbers));

		// get VLAN information
		// --------------------------------------------

		$vlan_ids   = xform_standard_indexed_data('.1.3.6.1.4.1.25506.8.35.2.1.1.1.1', $device);
		mactrack_debug('get vlan_ids: ' . cacti_sizeof($vlan_ids));

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts']);

		$vlan_names     = xform_standard_indexed_data('.1.3.6.1.4.1.25506.8.35.2.1.1.1.2', $device);
		$port_vlan_data = xform_standard_indexed_data('.1.3.6.1.2.1.17.7.1.4.5.1.1', $device);

		/* determine user ports for this device and transfer user ports to
		   a new array.
		*/
		$i = 0;

		foreach ($port_numbers as $key => $port_number) {
			// key = MAC Address from dot1dTpFdbTable
			// value = bridge port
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
					mactrack_debug('Searching Bridge Port: ' . $port_key['port_number'] . ', Bridge: ' . $bridgePortIfIndexes[$port_key['port_number']]);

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
					$new_port_key_array[$i]['key']         = mactrack_arr_key($port_key, 'key');
					$new_port_key_array[$i]['port_number'] = $brPortIfIndex ?? '';

					$new_port_key_array[$i]['vlan_id']   = mactrack_arr_key($port_vlan_data, $brPortIfIndex);
					$new_port_key_array[$i]['vlan_name'] = mactrack_arr_key($vlan_names, $port_vlan_data[$brPortIfIndex] ?? '');
					$i++;
				}
			}
		}
		mactrack_debug('Port number information collected: ' . cacti_sizeof($new_port_key_array));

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
				mactrack_debug('INDEX: ' . $key . ' MAC ADDRESS: ' . $new_port_key_array[$key]['mac_address']);
			}

			mactrack_debug('Port mac address information collected: ' . cacti_sizeof($port_macs));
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
 * Reads an H3C/3Com device's CTAlias (IP-to-MAC address translation)
 * table for a site and stores the IP address/MAC address combinations
 * in the mac_track_ips table. Registered in
 * $mactrack_scanning_functions_ip for dispatch by the MacTrack poller
 * against devices of this vendor's device type.
 *
 * @param array $site    The site record the device belongs to.
 * @param array &$device The device record being scanned.
 *
 * @return void
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_h3c_3com_arp_table($site, &$device): void {
	global $debug, $scan_date;

	mactrack_debug('FUNCTION: get_h3c_3com_arp_table started');

	$atifIndexes = xform_indexed_data('.1.3.6.1.2.1.3.1.1.1', $device, 4);
	$atEntries   = [];

	if (cacti_sizeof($atifIndexes)) {
		$mac_address = xform_indexed_data('.1.3.6.1.2.1.4.22.1.2', $device, 4);
		mactrack_debug('MAC addresses data collection complete ' . cacti_sizeof($mac_address));

		$ip_address  = xform_indexed_data('.1.3.6.1.2.1.3.1.1.3', $device, 4);
		mactrack_debug('IP addresses data collection complete ' . cacti_sizeof($ip_address));

		$port  = xform_indexed_data('.1.3.6.1.2.1.3.1.1.1', $device, 4);
		mactrack_debug('Ports data collection complete ' . cacti_sizeof($port));

		$ifDescr  = xform_indexed_data('.1.3.6.1.2.1.2.2.1.2', $device);
		mactrack_debug('ifDescr data collection complete');
	}

	$i = 0;

	if (cacti_sizeof($atifIndexes)) {
		foreach ($atifIndexes as $key => $atifIndex) {
			// The two walks are keyed independently, so this index can be absent.
			// An empty MAC is the column default, so it must not be looked up.
			$tmpmac = xform_mac_address($mac_address[$key] ?? '');

			$port = $tmpmac !== '' ? db_fetch_cell_prepared('SELECT port_number FROM mac_track_ports
				WHERE mac_address=? ORDER BY scan_date DESC LIMIT 1', [$tmpmac]) : false;

			if ($port) {
				$atEntries[$i]['atifIndex'] = $port;
			} else {
				// here isn't port index but vlan interface name.
				$atEntries[$i]['atifIndex'] = $atifIndex;
			}

			$atEntries[$i]['atPhysAddress'] = $tmpmac;
			$atEntries[$i]['atNetAddress']  = xform_net_address($ip_address[$key] ?? '');
			$i++;
		}
	}

	mactrack_debug('atEntries assembly complete.');

	// output details to database
	if (cacti_sizeof($atEntries)) {
		$sql    = [];
		$params = [];

		foreach ($atEntries as $atEntry) {
			$sql[] = '(?, ?, ?, ?, ?, ?, ?, ?)';

			array_push($params,
				$device['site_id'],
				$device['device_id'],
				$device['hostname'],
				$device['device_name'],
				$atEntry['atifIndex'],
				$atEntry['atPhysAddress'],
				$atEntry['atNetAddress'],
				$scan_date);
		}

		if (cacti_sizeof($sql)) {
			db_execute_prepared('INSERT INTO mac_track_ips
				(site_id, device_id, hostname, device_name, port_number, mac_address,ip_address,scan_date)
				VALUES ' . implode(', ', $sql) . ' ' . mactrack_ips_on_duplicate(), $params);
		}
	}

	// save ip information for the device
	$device['ips_total'] = cacti_sizeof($atEntries);

	db_execute_prepared('UPDATE mac_track_devices
		SET ips_total = ?
		WHERE device_id = ?',
		[$device['ips_total'], $device['device_id']]);

	mactrack_debug('HOST: ' . $device['hostname'] . ', IP address information collection complete. IP=' . cacti_sizeof($atEntries) . '.');
}
