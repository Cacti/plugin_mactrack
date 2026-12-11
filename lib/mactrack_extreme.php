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
array_push($mactrack_scanning_functions, 'get_extreme_switch_ports');
array_push($mactrack_scanning_functions, 'get_extreme_extremeware_switch_ports');

$mactrack_scanning_functions_ip ??= [];
array_push($mactrack_scanning_functions_ip, 'get_extreme_arp_table');
array_push($mactrack_scanning_functions_ip, 'get_extreme_extremeware_arp_table');

/**
 * Thin wrapper that scans an ExtremeWare (legacy firmware) switch's
 * ports by delegating to get_extreme_switch_ports() with the
 * ExtremeWare-specific MIB flag forced on. Registered in
 * $mactrack_scanning_functions for dispatch by the MacTrack poller.
 *
 * @param array $site        The site record the device belongs to.
 * @param array &$device     The device record being scanned.
 * @param int   $lowPort     Optional lowest port number to include in
 *                           the scan (0 means no lower bound).
 * @param int   $highPort    Optional highest port number to include in
 *                           the scan (0 means no upper bound).
 * @param bool  $extremeware Unused parameter; ExtremeWare mode is
 *                           always forced on regardless of this value.
 *
 * @return array The updated $device record.
 */
function get_extreme_extremeware_switch_ports($site, &$device, $lowPort = 0, $highPort = 0, $extremeware = false): array {
	return get_extreme_switch_ports($site, $device, $lowPort, $highPort , true);
}

/**
 * Thin wrapper that reads an ExtremeWare (legacy firmware) switch's
 * ARP table by delegating to get_extreme_arp_table() with the
 * ExtremeWare-specific MIB flag forced on. Registered in
 * $mactrack_scanning_functions_ip for dispatch by the MacTrack poller.
 *
 * @param array $site        The site record the device belongs to.
 * @param array &$device     The device record being scanned.
 * @param bool  $extremeware Unused parameter; ExtremeWare mode is
 *                           always forced on regardless of this value.
 *
 * @return void
 */
function get_extreme_extremeware_arp_table($site, &$device, $extremeware = false): void {
	get_extreme_arp_table($site, $device, true);
}

/**
 * SNMP-scans an Extreme Networks switch (EXOS or, when $extremeware
 * is true, legacy ExtremeWare firmware) for its port, VLAN, and MAC
 * address table data, populating $device with counts and details.
 * Registered in $mactrack_scanning_functions for dispatch by the
 * MacTrack poller against devices of this vendor's device type.
 *
 * @param array $site        The site record the device belongs to.
 * @param array &$device     The device record being scanned; updated
 *                           in place with port/VLAN/MAC scan results.
 * @param int   $lowPort     Optional lowest port number to include in
 *                           the scan (0 means no lower bound).
 * @param int   $highPort    Optional highest port number to include in
 *                           the scan (0 means no upper bound).
 * @param bool  $extremeware Whether to use the legacy ExtremeWare
 *                           MIB OIDs instead of the current EXOS MIB
 *                           OIDs.
 *
 * @return array The updated $device record.
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_extreme_switch_ports($site, &$device, $lowPort = 0, $highPort = 0, $extremeware = false): array {
	global $debug, $scan_date;

	// initialize port counters
	$device['ports_total']  = 0;
	$device['ports_active'] = 0;
	$device['ports_trunk']  = 0;
	$device['vlans_total']  = 0;
	$device['macs_active']  = 0;

	/* get VLAN information
	   VLAN index
	   .1.3.6.1.4.1.1916.1.2.1.2.1.1
	   EXTREME-VLAN-MIB::extremeVlanIfIndex.<vlanid> = index
	   VLAN name
	   .1.3.6.1.4.1.1916.1.2.1.2.1.2
	   EXTREME-VLAN-MIB::extremeVlanIfDescr.<vlanid> = description
	   VLAN ID
	   .1.3.6.1.4.1.1916.1.2.1.2.1.10
	   EXTREME-VLAN-MIB::extremeVlanIfVlanId.<vlanid> = tag id
	 */
	$vlan_ids              = xform_standard_indexed_data('.1.3.6.1.4.1.1916.1.2.1.2.1.10', $device);
	$vlan_names            = xform_standard_indexed_data('.1.3.6.1.4.1.1916.1.2.1.2.1.2', $device);
	$device['vlans_total'] = cacti_sizeof($vlan_ids);
	mactrack_debug('There are ' . (cacti_sizeof($vlan_ids)) . ' VLANS.');

	/* get the ifIndexes for the device
	   .1.3.6.1.2.1.2.2.1.1
	   RFC1213-MIB::ifIndex.<index> = index
	   .1.3.6.1.2.1.2.2.1.2
	   RFC1213-MIB::ifDescr.<index> = description
	   .1.3.6.1.2.1.2.2.1.3
	   RFC1213-MIB::ifType.<index> = type (6=ether)
	   .1.3.6.1.2.1.31.1.1.1.1
	   IF-MIB::ifName.<index> = name
	   .1.3.6.1.2.1.31.1.1.1.18
	   IF-MIB::ifAlias.<index> = alias
	 */
	$ifInterfaces = build_InterfacesTable($device, $ifIndexes, true, true);

	mactrack_debug('ifInterfaces assembly complete.');

	// get VLAN details
	$i = 0;
	$active_vlans = [];

	foreach ($vlan_ids as $vlan_index => $vlan_id) {
		$active_vlans[$i] = [
			'vlan_id'   => $vlan_id,
			'vlan_name' => $vlan_names[$vlan_index] ?? '',
		];
		mactrack_debug('VLAN ID = ' . $active_vlans[$i]['vlan_id'] . ' VLAN Name = ' . $active_vlans[$i]['vlan_name']);
		$i++;
	}

	if (cacti_sizeof($active_vlans) > 0) {
		// get the port status information
		// get port_number and MAC addr
		/*extremeXOS
		  addr mac
		  .1.3.6.1.4.1.1916.1.16.4.1.1
		  EXTREME-BASE-MIB::extremeFdb.4.1.1.<MAC>.<vlanid>= hex MAC
		  index du vlan ?
		  .1.3.6.1.4.1.1916.1.16.4.1.2
		  EXTREME-BASE-MIB::extremeFdb.4.1.2.<MAC>.<vlanid>=vlanid
		  index du port
		  .1.3.6.1.4.1.1916.1.16.4.1.3
		  EXTREME-BASE-MIB::extremeFdb.4.1.3.<MAC>.<vlanid>=port id
		  status
		  .1.3.6.1.4.1.1916.1.16.4.1.4
		  EXTREME-BASE-MIB::extremeFdb.4.1.4.<MAC>.<vlanid>= 3 learned

		  extremeware
		  .1.3.6.1.4.1.1916.1.16.1.1.3
		  EXTREME-FDB-MIB::extremeFdbMacFdbMacAddress.<vlanid>.<id> = mac
		  .1.3.6.1.4.1.1916.1.16.1.1.4
		  EXTREME-FDB-MIB::extremeFdbMacFdbPortIfIndex.<vlanid>.<id> = index du port
		  .1.3.6.1.4.1.1916.1.16.1.1.5
		  EXTREME-FDB-MIB::extremeFdbMacFdbStatus.<vlanid>.<id> = 3 learned
		 */
		if ($extremeware) {
			$mac_addr_list   = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.1.1.3', $device);
			$mac_port_list   = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.1.1.4', $device);
			$mac_status_list = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.1.1.5', $device);
		} else {
			$mac_addr_list   = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.4.1.1', $device);
			$mac_vlan_list   = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.4.1.2', $device);
			$mac_port_list   = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.4.1.3', $device);
			$mac_status_list = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.4.1.4', $device);
		}

		$port_array = [];

		// get the ignore ports list from device
		$ignore_ports = port_list_to_array($device['ignorePorts'] ?? '');

		foreach ($mac_addr_list as $mac_key => $mac_addr) {
			$mac_key = (string) $mac_key;

			// check if mac addr is 'learned'  or 'mgnt'
			if (isset($mac_status_list[$mac_key]) && (($mac_status_list[$mac_key] == '3') || ($mac_status_list[$mac_key] == '5'))) {
				// The FDB columns are separate walks, so an entry learned or aged
				// out between them can be missing from the port or VLAN walk.
				if (!isset($mac_port_list[$mac_key], $ifInterfaces[$mac_port_list[$mac_key]])) {
					mactrack_debug('No port found for FDB entry ' . $mac_key . ', skipping');

					continue;
				}

				$ifIndex = $mac_port_list[$mac_key];
				$ifType  = $ifInterfaces[$ifIndex]['ifType'] ?? '';

				// $ifType = $ifTypes[$ifIndex];
				// only output legitimate end user ports that are not ignored
				if (($ifType >= 6) && ($ifType <= 9) &&
					!in_array(trim((string) ($ifInterfaces[$ifIndex]['ifName'] ?? '')), $ignore_ports, true)) {
					if ($extremeware) {
						$vlanid = substr($mac_key,0,(int) strpos($mac_key,'.'));
					} else {
						// The EXOS FDB index ends with the VLAN ifIndex.
						$vlanid = $mac_vlan_list[$mac_key] ?? substr($mac_key, (int) strrpos($mac_key, '.') + 1);
					}

					$new_port_array['vlan_id']   = $vlan_ids[$vlanid] ?? '';
					$new_port_array['vlan_name'] = $vlan_names[$vlanid] ?? '';

					// $new_port_array['port_number']  = $ifIndex;
					// $new_port_array['port_name']    = $ifInterfaces[$ifIndex]['ifName'];
					$new_port_array['port_number']  = $ifInterfaces[$ifIndex]['ifName'] ?? '';
					$new_port_array['port_name']    = $ifInterfaces[$ifIndex]['ifAlias'] ?? '';
					$new_port_array['mac_address']  = xform_mac_address($mac_addr);
					$ifInterfaces[$ifIndex]['Used'] = 1;
					$port_array[]                   = $new_port_array;

					mactrack_debug('VLAN: ' . $new_port_array['vlan_id'] . ', ' .
						'NAME: ' . $new_port_array['vlan_name'] . ', ' .
						'PORT: ' . $ifIndex . ', ' .
						'NAME: ' . $new_port_array['port_name'] . ', ' .
						'MAC: ' . $new_port_array['mac_address']);
				}
			}
		}

		$device['ports_total']  = cacti_sizeof($ifInterfaces);
		$device['ports_active'] = 0;

		foreach ($ifInterfaces as $interface) {
			if (isset($interface['Used'])) {
				$device['ports_active']++;
			}
		}

		// display completion message
		mactrack_debug('INFO: HOST: ' . $device['hostname'] . ', TYPE: ' . substr($device['snmp_sysDescr'],0,40) . ', TOTAL PORTS: ' . $device['ports_total'] . ', ACTIVE PORTS: ' . $device['ports_active']);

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

/**
 * Reads an Extreme Networks device's ARP table for a site and stores
 * the IP address and MAC address combinations in the mac_track_ips
 * table. Uses the standard RFC1213 ARP table plus ifDescr for
 * ExtremeWare devices, or vendor-specific FDB-MIB OIDs otherwise.
 * Registered in $mactrack_scanning_functions_ip for dispatch by the
 * MacTrack poller against devices of this vendor's device type.
 *
 * @param array $site        The site record the device belongs to.
 * @param array &$device     The device record being scanned.
 * @param bool  $extremeware Whether to use the legacy ExtremeWare ARP
 *                           collection method instead of the current
 *                           EXOS FDB-MIB method.
 *
 * @return void
 *
 * @global bool   $debug     Whether debug output is enabled.
 * @global string $scan_date The current scan timestamp.
 */
function get_extreme_arp_table($site, &$device, $extremeware = false): void {
	global $debug, $scan_date;

	/*
	EXTREME-FDB-MIB::extremeFdbIpFdbIPAddress : The IP Address of the IP FDB entry.
	.1.3.6.1.4.1.1916.1.16.2.1.2
	EXTREME-FDB-MIB::extremeFdbIpFdbMacAddress : The MAC address corresponding to the IP Address.
	.1.3.6.1.4.1.1916.1.16.2.1.3
	EXTREME-FDB-MIB::extremeFdbIpFdbVlanIfIndex : The ifIndex of the Vlan on which this ip is learned.
	.1.3.6.1.4.1.1916.1.16.2.1.4
	EXTREME-FDB-MIB::extremeFdbIpFdbPortIfIndex : The IfIndex of the port on which this entry was learned.
	.1.3.6.1.4.1.1916.1.16.2.1.5
	EXTREME-VLAN-MIB::extremeVlanIfIndex.<vlanid> = index
	.1.3.6.1.4.1.1916.1.2.1.2.1.1
	EXTREME-VLAN-MIB::extremeVlanIfDescr.<vlanid> = description
	.1.3.6.1.4.1.1916.1.2.1.2.1.2
	EXTREME-VLAN-MIB::extremeVlanIfVlanId.<vlanid> = tag id
	.1.3.6.1.4.1.1916.1.2.1.2.1.10
	BRIDGE-MIB::dot1dBasePortIfIndex : get Ifindex from extremeFdbIpFdbPortIfIndex
	.1.3.6.1.2.1.17.1.4.1.2
	IF-MIB::ifName : get name of port from IfIndex
	.1.3.6.1.2.1.31.1.1.1.1
	*/
	if ($extremeware) { // for extremeware use standard apr table + ifDescr for interface name
		// get the atifIndexes for the device
		$atifIndexes = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.1', $device);
		$atEntries   = [];

		if (cacti_sizeof($atifIndexes)) {
			mactrack_debug('atifIndexes data collection complete');
			$atPhysAddress = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.2', $device, '', true);
			mactrack_debug('atPhysAddress data collection complete');
			$atNetAddress  = xform_stripped_oid('.1.3.6.1.2.1.3.1.1.3', $device, '', true);
			mactrack_debug('atNetAddress data collection complete');
			$ifDescr  = xform_stripped_oid('.1.3.6.1.2.1.2.2.1.2', $device);
			mactrack_debug('ifDescr data collection complete');
		}
		$i = 0;

		if (cacti_sizeof($atifIndexes)) {
			foreach ($atifIndexes as $key => $atifIndex) {
				// Each column is a separate walk, so a row can be missing from any of them.
				if (!isset($atPhysAddress[$key], $atNetAddress[$key])) {
					mactrack_debug('Incomplete ARP entry ' . $key . ', skipping');

					continue;
				}

				$atEntries[$i]['atifIndex']     = $ifDescr[$atifIndex] ?? $atifIndex;
				$atEntries[$i]['atPhysAddress'] = xform_mac_address($atPhysAddress[$key]);
				$atEntries[$i]['atNetAddress']  = xform_net_address($atNetAddress[$key]);
				$i++;
			}
		}
	} else {
		// get the atifIndexes for the device
		$FdbPortIfIndex = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.2.1.5', $device);
		$atEntries      = [];

		if (cacti_sizeof($FdbPortIfIndex)) {
			mactrack_debug('FdbPortIfIndex data collection complete');
			$FdbMacAddress = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.2.1.3', $device, '', true);
			mactrack_debug('FdbMacAddress data collection complete');
			$FdbIPAddress  = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.2.1.2', $device);
			mactrack_debug('FdbIPAddress data collection complete');
			$FdbVlanIfIndex  = xform_stripped_oid('.1.3.6.1.4.1.1916.1.16.2.1.4', $device);
			mactrack_debug('FdbVlanIfIndex data collection complete');
			$VlanIfVlanId  = xform_stripped_oid('.1.3.6.1.4.1.1916.1.2.1.2.1.10', $device);
			mactrack_debug('VlanIfVlanId data collection complete');
			$BasePortIfIndex  = xform_stripped_oid('.1.3.6.1.2.1.17.1.4.1.2', $device);
			mactrack_debug('BasePortIfIndex data collection complete');
			$ifName  = xform_stripped_oid('.1.3.6.1.2.1.31.1.1.1.1', $device);
			mactrack_debug('ifName data collection complete');
		}

		$i = 0;

		if (cacti_sizeof($FdbPortIfIndex)) {
			foreach ($FdbPortIfIndex as $key => $PortIndex) {
				// Each column is a separate walk, so a row can be missing from any of them.
				if (!isset($FdbMacAddress[$key], $FdbIPAddress[$key])) {
					mactrack_debug('Incomplete IP FDB entry ' . $key . ', skipping');

					continue;
				}

				$portName = $ifName[$BasePortIfIndex[$PortIndex] ?? $PortIndex] ?? $PortIndex;
				$vlanId   = $VlanIfVlanId[$FdbVlanIfIndex[$key] ?? ''] ?? '';

				$atEntries[$i]['atifIndex']     = $portName . ', vlan:' . $vlanId;
				$atEntries[$i]['atPhysAddress'] = xform_mac_address($FdbMacAddress[$key]);
				$atEntries[$i]['atNetAddress']  = xform_net_address($FdbIPAddress[$key]);
				$i++;
			}
		}

		mactrack_debug('atEntries assembly complete.');
	}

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

	mactrack_debug('HOST: ' . $device['hostname'] . ', IP address information collection complete: nb IP=' . cacti_sizeof($atEntries) . '.');
}
