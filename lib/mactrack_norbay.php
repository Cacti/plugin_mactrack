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
array_push($mactrack_scanning_functions, 'get_norbay_switch_ports');
array_push($mactrack_scanning_functions, 'get_norbay_accelar_switch_ports');

/**
 * SNMP-scans a Bay Networks Accelar-series switch (modeled after the
 * Nortel/Bay Network 425-24T) for its port, VLAN, and MAC address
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
function get_norbay_accelar_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get VLAN information
	$vlan_ids = xform_standard_indexed_data('.1.3.6.1.4.1.2272.1.3.2.1.2', $device);

	// get VLAN Trunk status
	$vlan_trunkstatus      = xform_standard_indexed_data('.1.3.6.1.4.1.2272.1.3.3.1.4', $device);
	$device['vlans_total'] = cacti_sizeof($vlan_trunkstatus);
	mactrack_debug('VLAN data collected. There are ' . (cacti_sizeof($vlan_ids)) . ' VLANS.');

	// get the vlan by port info from the RC mib
	$vlan_id_by_int = xform_standard_indexed_data('.1.3.6.1.4.1.2272.1.3.3.1.3', $device);
	mactrack_debug('vlans assigned by interface data collection complete');

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	// get and store the interfaces table
	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, false, false);

	if (cacti_sizeof($ifIndexes)) {
		foreach ($ifIndexes as $ifIndex) {
			$ifInterfaces[$ifIndex]['trunkPortState'] = mactrack_arr_key($vlan_trunkstatus, $ifIndex);
			$ifInterfaces[$ifIndex]['vlannum']        = hexdec($vlan_id_by_int[$ifIndex] ?? '0');

			if ($ifInterfaces[$ifIndex]['ifType'] == 6) {
				$device['ports_total']++;
			}

			if ($ifInterfaces[$ifIndex]['trunkPortState'] == 2) {
				$device['ports_trunk']++;
			}
		}
	}
	mactrack_debug('ifInterfaces assembly complete.');

	$i = 0;
	$active_vlans = [];

	if (cacti_sizeof($vlan_ids)) {
		foreach ($vlan_ids as $vlan_id => $vlan_name) {
			$active_vlans[$i] = [
				'vlan_id'   => $vlan_id,
				'vlan_name' => $vlan_name,
			];
			$i++;
		}
	}

	if (cacti_sizeof($active_vlans)) {
		$i = 0;
		// get the port status information
		$port_results   = get_base_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', '', false);
		$port_vlan_data = xform_dot1q_vlan_associations($device);

		$i          = 0;
		$j          = 0;
		$port_array = [];

		if (cacti_sizeof($port_results)) {
			foreach ($port_results as $port_result) {
				$ifIndex         = $port_result['port_number'];
				$ifType          = $ifInterfaces[$ifIndex]['ifType'] ?? '';
				$ifName          = $ifInterfaces[$ifIndex]['ifName'] ?? '';
				$portName        = '';
				$portTrunkStatus = isset($ifInterfaces[$ifIndex]['trunkPortState']) ? $ifInterfaces[$ifIndex]['trunkPortState'] : '';
				$vlannum         = isset($ifInterfaces[$ifIndex]['vlannum']) ? $ifInterfaces[$ifIndex]['vlannum'] : '';

				// only output legitimate end user ports
				if ((($ifType == 6) && ($portTrunkStatus == 1))) {
					// $port_array[$i]['vlan_id'] = @$port_vlan_data[$port_result['key']];
					$port_array[$i]['vlan_id']     = $vlannum;
					$port_array[$i]['vlan_name']   = mactrack_arr_key($vlan_ids, $vlannum);
					$port_array[$i]['port_number'] = mactrack_arr_key($port_result, 'port_number');
					$port_array[$i]['port_name']   = '';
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
 * SNMP-scans a Bay Networks switch (modeled after the Nortel/Bay
 * Network 425-24T) for its port, VLAN, and MAC address table data,
 * populating $device with counts and details. Registered in
 * $mactrack_scanning_functions for dispatch by the MacTrack poller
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
function get_norbay_switch_ports($site, &$device, $lowPort = 0, $highPort = 0): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;

	// get VLAN information
	$vlan_ids         = xform_standard_indexed_data('.1.3.6.1.4.1.2272.1.3.2.1.2', $device);
	$vlan_trunkstatus = xform_standard_indexed_data('.1.3.6.1.4.1.2272.1.3.3.1.4', $device);

	$device['vlans_total'] = cacti_sizeof($vlan_ids);
	mactrack_debug('There are ' . (cacti_sizeof($vlan_ids)) . ' VLANS.');

	// get the ifIndexes for the device
	$ifIndexes = xform_standard_indexed_data('.1.3.6.1.2.1.2.2.1.1', $device);
	mactrack_debug('ifIndexes data collection complete');

	// get and store the interfaces table
	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, false);

	if (cacti_sizeof($ifIndexes)) {
		foreach ($ifIndexes as $ifIndex) {
			$ifInterfaces[$ifIndex]['trunkPortState'] = mactrack_arr_key($vlan_trunkstatus, $ifIndex);
			$ifInterfaces[$ifIndex]['vlannum']        = mactrack_arr_key($vlan_ids, $ifIndex);
			$ifInterfaces[$ifIndex]['ifOperStatus']   = mactrack_strip_alpha($ifInterfaces[$ifIndex]['ifOperStatus'] ?? '');

			if ($ifInterfaces[$ifIndex]['ifType'] == 6) {
				$device['ports_total']++;
			}

			if ($ifInterfaces[$ifIndex]['ifOperStatus'] == 1) {
				$device['ports_active']++;
			}

			if ($ifInterfaces[$ifIndex]['trunkPortState'] == 2) {
				mactrack_debug('Found Port Trunk: ' . ($ifInterfaces[$ifIndex]['ifDescr'] ?? ''));
				$device['ports_trunk']++;
			}
		}
	}
	mactrack_debug('ifInterfaces assembly complete.');

	$i = 0;
	$active_vlans = [];

	if (cacti_sizeof($vlan_ids)) {
		foreach ($vlan_ids as $vlan_id => $vlan_name) {
			$active_vlans[$i] = [
				'vlan_id'   => $vlan_id,
				'vlan_name' => $vlan_name,
			];

			$i++;
		}
	}

	if (cacti_sizeof($active_vlans)) {
		$i = 0;
		// get the port status information
		$port_results   = get_base_dot1dTpFdbEntry_ports($site, $device, $ifInterfaces, '', '', false);
		$port_vlan_data = xform_dot1q_vlan_associations($device);

		$i          = 0;
		$j          = 0;
		$port_array = [];

		if (cacti_sizeof($port_results)) {
			foreach ($port_results as $port_result) {
				$ifIndex = $port_result['port_number'];
				$ifType  = $ifInterfaces[$ifIndex]['ifType'] ?? '';
				$ifName  = $ifInterfaces[$ifIndex]['ifName'] ?? '';
				$ifDescr = $ifInterfaces[$ifIndex]['ifDescr'] ?? '';

				if (strpos($ifDescr, 'BayStack') === false) {
					$portName = preg_replace('/ifc[0-9]+ /', '', $ifName);
				} else {
					$portName = preg_replace('/BayStack - /', '', $ifDescr);
				}

				$portTrunkStatus = isset($ifInterfaces[$ifIndex]['trunkPortState']) ? $ifInterfaces[$ifIndex]['trunkPortState'] : '';

				// only output legitimate end user ports
				if ((($ifType == 6) && ($portTrunkStatus == 1))) {
					$port_array[$i]['vlan_id']     = mactrack_arr_key($port_vlan_data, $port_result['key']);
					$port_array[$i]['vlan_name']   = mactrack_arr_key($vlan_ids, $port_array[$i]['vlan_id']);
					$port_array[$i]['port_number'] = mactrack_arr_key($port_result, 'port_number');
					$port_array[$i]['port_name']   = $portName;
					$port_array[$i]['mac_address'] = xform_mac_address($port_result['mac_address']);

					foreach ($port_array as $test_array) {
						if (($test_array['port_name'] == $portName) && ($test_array['mac_address'] != $port_result['mac_address'])) {
							$port_array[$i]['port_number'] = mactrack_arr_key($port_result, 'port_number') . ' - *';
						}
					}

					mactrack_debug('VLAN: ' . $port_array[$i]['vlan_id'] . ', ' .
						'NAME: ' . $port_array[$i]['vlan_name'] . ', ' .
						'PORT: ' . $ifInterfaces[$ifIndex]['ifName'] . ', ' .
						'NUMBER: ' . $port_array[$i]['port_number'] . ', ' .
						'NAME: ' . $port_array[$i]['port_name'] . ', ' .
						'MAC: ' . $port_array[$i]['mac_address']);

					$i++;
				}

				$j++;
			}
		}

		// display completion message
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . trim(substr($device['snmp_sysDescr'],0,40)) . ', TOTAL PORTS: ' . $device['ports_total'] . ', ACTIVE PORTS: ' . $device['ports_active']);

		$device['last_runmessage'] = 'Data collection completed ok';
		$device['macs_active']     = cacti_sizeof($port_array);
		db_store_device_port_results($device, $port_array, $scan_date);
	} else {
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', No active devices on this network device.');

		$device['snmp_status']     = HOST_UP;
		$device['last_runmessage'] = 'Data collection completed ok. No active devices on this network device.';
	}

	return $device;
}
