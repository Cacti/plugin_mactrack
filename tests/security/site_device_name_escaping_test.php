<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Site and device names are free text, so they must be escaped wherever they
 * are printed, CSV cells must not start a spreadsheet formula, and the
 * Cabletron port scan must not build a command line.
 */

require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_cabletron.php';

/**
 * Returns every PHP file of the plugin outside tests and vendored code.
 *
 * @return array<int, string> Relative file names.
 */
function mactrack_test_plugin_php_files(): array {
	$root  = dirname(__DIR__, 2);
	$files = array_merge(glob($root . '/*.php'), glob($root . '/lib/*.php'));

	return array_map(static fn ($f) => substr($f, strlen($root) + 1), $files);
}

test('CSV cells neutralise formula prefixes and double quotes', function ($input, $expected) {
	expect(mactrack_csv_cell($input))->toBe($expected);
})->with([
	'equals'          => ['=1+1', "'=1+1"],
	'plus'            => ['+cmd', "'+cmd"],
	'minus text'      => ['-cmd', "'-cmd"],
	'at'              => ['@SUM(A1)', "'@SUM(A1)"],
	'tab'             => ["\tx", "'\tx"],
	'carriage return' => ["\rx", "'\rx"],
	'quote'           => ['a"b', 'a""b'],
	'plain'           => ['core-sw1', 'core-sw1'],
	'negative number' => ['-5', '-5'],
	'integer'         => [42, '42'],
	'null'            => [null, ''],
	'empty'           => ['', ''],
]);

test('export rows quote every field and preserve their order', function () {
	expect(mactrack_csv_row(['core,west', 'a"b', '=1+1', -5, null]))
		->toBe('"core,west","a""b","\'=1+1","-5",""');
});

test('export columns select and order fields independently of the query', function () {
	expect(mactrack_csv_row(['internal' => 42, 'name' => 'a"b', 'site' => 'dc'], ['site', 'name']))
		->toBe('"dc","a""b"');
});

test('each export builds its data records with the shared CSV formatter', function () {
	$rows = 0;

	foreach (mactrack_test_plugin_php_files() as $file) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
		$rows  += substr_count($source, '$xport_array[] = mactrack_csv_row(') + substr_count($source, "\tmactrack_csv_export('");
		expect($source)->not->toMatch('/array_push\(\$xport_array,\s*\'"\'\s*\./');
	}

	expect($rows)->toBe(13);
});

test('site and device names are not printed raw in views, options or emails', function () {
	foreach (mactrack_test_plugin_php_files() as $file) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		expect($source)->not->toMatch('/form_selectable_cell\(\$\w+\[\'(?:site_name|device_name)\'\]/', "$file prints a name unescaped");
		expect($source)->not->toMatch("/'>' \\. \\\$\\w+\\['site_name'\\] \\. '<\\/option>'/", "$file prints a site option unescaped");
	}

	$poller = file_get_contents(dirname(__DIR__, 2) . '/poller_mactrack.php');

	expect($poller)->toContain("html_escape(\$port['site_name'])");
	expect($poller)->toContain("html_escape(\$port['device_name'])");
	expect($poller)->not->toContain("'<td>' . \$port['site_name'] . '</td>'");
});

test('the dot1x row escapes the device name', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/lib/mactrack_functions.php');

	expect($source)->toContain("html_escape(\$port_result['device_name'])");
	expect($source)->not->toContain("'<td><b>' . \$port_result['device_name'] . '</b></td>'");
});

test('import results escape the values taken from the uploaded CSV', function () {
	foreach (['mactrack_devices.php', 'mactrack_device_types.php'] as $file) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		preg_match_all('/array_push\(\$return_array, __\(.*$/m', $source, $lines);

		expect($lines[0])->not->toBeEmpty();

		foreach ($lines[0] as $line) {
			expect($line)->not->toMatch('/, \$\w+(?=,)/', "$file puts an unescaped value in an import result");
		}
	}
});

test('SNMP item changes require POST, are scoped to their set and are sent by the page script', function () {
	$page = file_get_contents(dirname(__DIR__, 2) . '/mactrack_snmp.php');
	$js   = file_get_contents(dirname(__DIR__, 2) . '/js/mactrack_snmp.js');

	foreach (['item_movedown', 'item_moveup', 'item_remove'] as $action) {
		expect($page)->toMatch("/case '$action':\\s+if \\(!mactrack_require_post\\(\\)\\) \\{\\s+break;/");
	}

	expect($page)->toContain('AND snmp_id = ?');
	expect($page)->not->toContain('mactrack_snmp.php?action=item_remove&item_id=');
	expect($page)->not->toContain('mactrack_snmp.php?action=item_moveup&item_id=');
	expect($page)->not->toContain('mactrack_snmp.php?action=item_movedown&item_id=');
	expect($js)->toContain('__csrf_magic: csrfMagicToken');
	expect($js)->toContain('$.post(');
});

test('the Cabletron port scan stops at its range or a wrapped port number', function (int $lastPort, int $expected) {
	$oid = '.1.3.6.1.4.1.52.4.1.1.1.4.1.5.2.1.2';

	$GLOBALS['__test_snmp_walk'] = [
		$oid => [
			['oid' => $oid . '.1.1', 'value' => '1'],
			['oid' => $oid . '.1.2', 'value' => '2'],
			['oid' => $oid . '.1.3', 'value' => '3'],
			['oid' => $oid . '.1.4', 'value' => '1'],
		],
	];
	$GLOBALS['__test_snmp_walk_calls'] = [];
	$GLOBALS['__test_db_calls']        = [];

	$device = [
		'device_id' => 1, 'hostname' => 'sw1.example.test', 'snmp_version' => 2, 'snmp_username' => '',
		'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '',
		'snmp_context' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'snmp_retries' => 1, 'max_oids' => 10,
		'snmp_readstring' => 'public', 'ignorePorts' => '', 'snmp_sysDescr' => 'x', 'ports_active' => 0,
	];

	mactrack_test_queue_return('cacti_snmp_get', '4');
	mactrack_test_queue_return('cacti_snmp_get', '4');

	$result = get_repeater_rev4_ports('HQ', $device, 1, $lastPort);

	expect($GLOBALS['__test_snmp_walk_calls'])->toContain($oid);
	expect($result['macs_active'])->toBe($expected);
})->with(['range ends at port 2' => [2, 2], 'port numbering restarts after port 3' => [3, 3]]);

test('names in confirmation lists, device type lists, scan output and alert emails are escaped', function ($file, $needle) {
	expect(plugin_test_read_source($file))->toContain($needle);
})->with([
	['mactrack_sites.php', '\'<li>\' . html_escape($site_info) . \'</li>\''],
	['mactrack_macwatch.php', '\'<li>\' . html_escape($macw_info) . \'</li>\''],
	['mactrack_snmp.php', '\'<li>\' . html_escape(db_fetch_cell_prepared(\'SELECT name FROM mac_track_snmp'],
	['mactrack_device_types.php', '\'<li>\' . html_escape($device_types_info[\'description\']) . \'</li>\''],
	['mactrack_device_types.php', 'html_escape($device_type[\'description\']) . \'</a>\''],
	['mactrack_device_types.php', 'form_selectable_cell(html_escape($device_type[\'vendor\'])'],
	['mactrack_view_devices.php', 'html_escape($device[\'device_type\'])'],
	['lib/mactrack_functions.php', 'html_escape($device[\'device_type\'])'],
	['lib/mactrack_functions.php', 'print(html_escape($message) . \'<br>\');'],
	['mactrack_macauth.php', 'form_selectable_cell(html_escape(db_fetch_cell_prepared(\'SELECT full_name FROM user_auth'],
	['poller_mactrack.php', 'html_escape($port[\'hostname\'])'],
	['poller_mactrack.php', 'html_escape($port[\'port_name\'])'],
	['poller_mactrack.php', 'str_replace(\'<PORTNAME>\', html_escape((string) $found[\'port_name\'])'],
	['poller_mactrack.php', 'str_replace(\'<DEVICEIP>\', html_escape((string) $found[\'hostname\'])'],
]);

if (!function_exists('html_escape_request_var')) {
	/**
	 * Test stub standing in for Cacti core's html_escape_request_var(). Returns the HTML-escaped value of a request variable.
	 *
	 * @param  string $name Request variable name.
	 * @return string
	 */
	function html_escape_request_var($name) {
		return html_escape(get_request_var($name));
	}
}

test('the sites filter escapes the device type description and sysDescr match', function () {
	global $item_rows;

	$item_rows = [10 => '10'];

	$GLOBALS['__test_next_returns']    = [];
	$GLOBALS['__test_matched_returns'] = [];

	set_request_var('detail', 'true');
	set_request_var('device_type_id', '-1');

	mactrack_test_queue_return_for('db_fetch_assoc', 'FROM mac_track_sites', [['site_id' => 1, 'site_name' => 'HQ']]);
	mactrack_test_queue_return_for('db_fetch_assoc', 'FROM mac_track_device_types', [
		['device_type_id' => 7, 'description' => '<b>Core & Edge</b>', 'sysDescr_match' => '<i>IOS</i>'],
	]);

	try {
		ob_start();
		mactrack_site_filter('mactrack_sites.php');
		$html = (string) ob_get_clean();
	} finally {
		unset($GLOBALS['__test_request_vars']['detail'], $GLOBALS['__test_request_vars']['device_type_id']);
		$GLOBALS['__test_matched_returns'] = [];
		$item_rows                         = null;
	}

	expect($html)->toContain('>&lt;b&gt;Core &amp; Edge&lt;/b&gt; (&lt;i&gt;IOS&lt;/i&gt;)</option>');
	expect($html)->not->toContain('<b>Core');
	expect($html)->not->toContain('<i>IOS');
});

test('the interface row escapes the device type', function () {
	$GLOBALS['__test_next_returns'] = [];

	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

	$html = mactrack_format_interface_row([
		'device_id'             => 10,
		'ifIndex'               => 2,
		'device_name'           => 'switch-a',
		'device_type'           => '<b>Core & Edge</b>',
		'ifName'                => 'Gi1/0/1',
		'ifDescr'               => 'GigabitEthernet1/0/1',
		'ifAlias'               => 'uplink',
		'inBound'               => 5,
		'outBound'              => 7,
		'int_ifHCInOctets'      => 0,
		'int_ifHCOutOctets'     => 0,
		'int_ifInErrors'        => 0,
		'int_ifInDiscards'      => 0,
		'int_ifInUnknownProtos' => 0,
		'int_ifOutErrors'       => 0,
		'int_ifOutDiscards'     => 0,
		'ifInErrors'            => 0,
		'ifInDiscards'          => 0,
		'ifInUnknownProtos'     => 0,
		'ifOutErrors'           => 0,
		'ifOutDiscards'         => 0,
		'ifOperStatus'          => 1,
		'ifLastChange'          => 0,
		'sysUptime'             => 100,
		'last_rundate'          => '2026-01-01 00:00:00',
		'int_errors_present'    => 0,
		'int_discards_present'  => 0,
		'has_graphs'            => 1,
	]);

	expect($html)->toContain('<td>&lt;B&gt;CORE &amp; EDGE&lt;/B&gt;</td>');
	expect($html)->not->toContain('<B>');
});

test('the dot1x row escapes the switch hostname', function () {
	$GLOBALS['__test_next_returns'] = [];

	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);
	set_request_var('scan_date', '1');

	try {
		$html = mactrack_format_dot1x_row([
			'scan_date'     => '2026-01-01 00:00:00',
			'max_scan_date' => '2026-01-01 00:00:00',
			'device_id'     => 10,
			'port_number'   => '1',
			'device_name'   => 'switch-a',
			'hostname'      => '<b>sw1</b>.example.net',
			'username'      => 'jdoe',
			'status'        => 7,
			'ip_address'    => '10.0.0.5',
			'mac_address'   => '001122334455',
			'ifName'        => 'Gi1/0/1',
			'domain'        => 2,
		]);
	} finally {
		unset($GLOBALS['__test_request_vars']['scan_date']);
	}

	expect($html)->toContain('<td>&lt;b&gt;sw1&lt;/b&gt;.example.net</td>');
	expect($html)->not->toContain('<b>sw1</b>');
});

test('the interface row prints the names a device reports as text', function (string $field) {
	$GLOBALS['__test_next_returns'] = [];

	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

	$row = array_fill_keys([
		'inBound', 'outBound', 'int_ifHCInOctets', 'int_ifHCOutOctets', 'int_ifInErrors', 'int_ifInDiscards',
		'int_ifInUnknownProtos', 'int_ifOutErrors', 'int_ifOutDiscards', 'ifInErrors', 'ifInDiscards',
		'ifInUnknownProtos', 'ifOutErrors', 'ifOutDiscards', 'ifLastChange', 'int_errors_present', 'int_discards_present',
	], 0) + [
		'device_id' => 10, 'ifIndex' => 2, 'device_name' => 'switch-a', 'device_type' => 'Edge', 'ifName' => 'Gi1',
		'ifDescr' => 'GigabitEthernet1', 'ifAlias' => 'uplink', 'ifOperStatus' => 1, 'sysUptime' => 100,
		'last_rundate' => '2026-01-01 00:00:00', 'has_graphs' => 1,
	];

	$html = mactrack_format_interface_row([$field => '<b>R&D</b>'] + $row);

	expect($html)->toContain('<td>&lt;b&gt;R&amp;D&lt;/b&gt;</td>');
	expect($html)->not->toContain('<b>R&D');
})->with(['ifName', 'ifDescr', 'ifAlias']);

test('the dot1x row prints the values a switch reports as text', function (string $field, string $cell) {
	$GLOBALS['__test_next_returns']                    = [];
	$GLOBALS['__test_config_options']['mt_reverse_dns'] = 'on';

	mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);
	set_request_var('scan_date', '1');

	try {
		$html = mactrack_format_dot1x_row([$field => '<b>R&D</b>'] + [
			'scan_date'    => '2026-01-01 00:00:00',
			'device_id'    => 10,
			'port_number'  => '1',
			'device_name'  => 'switch-a',
			'hostname'     => 'sw1.example.net',
			'username'     => 'jdoe',
			'status'       => 1,
			'ip_address'   => '10.0.0.5',
			'dns_hostname' => 'pc1.example.net',
			'mac_address'  => '001122334455',
			'ifName'       => 'Gi1/0/1',
			'domain'       => 2,
		]);
	} finally {
		unset($GLOBALS['__test_request_vars']['scan_date'], $GLOBALS['__test_config_options']['mt_reverse_dns']);
	}

	expect($html)->toContain($cell);
	expect($html)->not->toContain('<b>R&D');
})->with([
	'user name'    => ['username', '<td><b>&lt;b&gt;R&amp;D&lt;/b&gt;</b></td>'],
	'IP address'   => ['ip_address', '<td>&lt;b&gt;R&amp;D&lt;/b&gt;</td>'],
	'DNS host'     => ['dns_hostname', '<td>&lt;b&gt;R&amp;D&lt;/b&gt;</td>'],
	'MAC address'  => ['mac_address', '<td>&lt;b&gt;R&amp;D&lt;/b&gt;</td>'],
	'interface'    => ['ifName', '<td>&lt;b&gt;R&amp;D&lt;/b&gt;</td>'],
	'rescan index' => ['port_number', "id='r_10_&lt;b&gt;R&amp;D&lt;/b&gt;'"],
]);

test('text columns are escaped before they reach a table cell or a row id', function () {
	$text = 'ifName|ifDescr|ifAlias|port_number|port_name|vlan_id|vlan_name|username|ip_address|dns_hostname|ip_range|sysObjectID_match|scanning_function|ip_scanning_function|dot1x_scanning_function';

	foreach (mactrack_test_plugin_php_files() as $file) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		expect(preg_match('/form_selectable_cell\((?:!is_null\([^)]*\) \? )?\$\w+\[\'(?:' . $text . ')\'\]/', $source))->toBe(0, "$file prints a text column unescaped");
		expect(preg_match('/<tr id=\'[^\n]*\. \$\w+\[\'(?:' . $text . ')\'\]/', $source))->toBe(0, "$file builds a row id from an unescaped text column");
		expect(preg_match('/\$header_label = __\([^\n]*, \$\w+\[/', $source))->toBe(0, "$file prints a name in a header unescaped");
	}

	expect(preg_match('/[?:.] \$item\[\'(?!id|snmp_id)\w+\'\](?: \.|\))/', plugin_test_read_source('mactrack_snmp.php')))->toBe(0, 'an SNMP option value is printed unescaped');

	$macs = plugin_test_read_source('mactrack_view_macs.php');

	expect($macs)->toContain("\$key = html_escape(\$port_result['mac_address'] . '-' . \$port_result['ip_address'] . '-' .");
	expect(plugin_test_read_source('mactrack_macauth.php'))->toContain("'<li>' . html_escape(\$maca_info) . '</li>'");
	expect(plugin_test_read_source('mactrack_vendormacs.php'))->toContain("print html_escape(mactrack_format_mac(\$vmac['vendor_mac']));");
	expect(plugin_test_read_source('mactrack_device_types.php'))->not->toContain('form_selectable_cell($function,');
});

test('device type fields and switch hostnames are not printed raw in table cells', function () {
	foreach (mactrack_test_plugin_php_files() as $file) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		expect($source)->not->toMatch('/form_selectable_cell\((?:strtoupper\()?\$\w+\[\'(?:hostname|sysDescr_match|vendor|description|device_type)\'\]/', "$file prints a device type field or hostname unescaped");
	}
});

test('device type options and the device type edit header are escaped', function ($file, $needle) {
	expect(plugin_test_read_source($file))->toContain($needle);
})->with([
	['mactrack_device_types.php', 'print \'<option value="\' . html_escape($type[\'vendor\']) . \'"\';'],
	['mactrack_device_types.php', '__(\'Mactrack Device Types [edit: %s]\', html_escape($device_type[\'description\']), \'mactrack\')'],
	['mactrack_devices.php', 'print \'>\' . html_escape($display_text) . \'</option>\';'],
]);
