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
 * The log names a device whose save failed and the fields to correct. It holds
 * no SNMP or login credentials of the device.
 */

require_once dirname(__DIR__, 2) . '/lib/mactrack_functions.php';
require_once dirname(__DIR__, 2) . '/lib/mactrack_cabletron.php';
require_once dirname(__DIR__, 2) . '/mactrack_actions.php';

/**
 * Saves device 7 with recognisable credentials and returns what was logged.
 *
 * @return string
 */
function mactrack_test_save_log(): string {
	$GLOBALS['__test_cacti_log']      = [];
	$GLOBALS['__test_config_options'] = [];

	$id = api_mactrack_device_save(7, 3, 1, 'sw1.example.net', 'sw1', '2', '0', 'cred-community', '3', 'cred-user',
		'cred-auth', 'SHA', 'cred-priv', 'AES', 'ctx', 'engine', 'x161', '500', '3', '10', '', 'note', 'cred-login',
		'cred-password', '', 'cred-key-path', '', '', '1');

	expect($id)->toBeFalsy();

	return implode("\n", $GLOBALS['__test_cacti_log']);
}

test('a device that fails validation is logged by id, name and invalid field', function () {
	$session = $_SESSION ?? null;

	$_SESSION['sess_error_fields'] = ['snmp_port' => 'snmp_port', 'other_form' => 'other_form'];
	mactrack_test_queue_return('is_error_message', true);

	try {
		$log = mactrack_test_save_log();
	} finally {
		$_SESSION = $session;
	}

	expect($log)->toBe('ERROR: Cacti Device: (7/3): sw1.example.net, error on verify, invalid fields: snmp_port');
});

test('a device that the database does not accept is logged by id and name', function () {
	mactrack_test_queue_return('sql_save', false);

	expect(mactrack_test_save_log())->toBe('ERROR: Cacti Device: (7/3): sw1.example.net, error on save');
});

test('the repeater probe does not log the read string that answered', function (array $answers) {
	$GLOBALS['__test_cacti_log'] = [];

	foreach ($answers as $answer) {
		mactrack_test_queue_return('cacti_snmp_get', $answer);
	}

	$device = array_fill_keys(['snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context'], '')
		+ ['hostname' => 'hub1', 'snmp_readstring' => 'cred-one', 'snmp_readstrings' => 'cred-two:cred-three', 'snmp_version' => '1', 'snmp_port' => 161, 'snmp_timeout' => 500, 'snmp_retries' => 1];

	expect(get_repeater_snmp_readstring($device))->toBe(cacti_sizeof($answers) == 1 ? 'cred-one' : 'cred-two');

	$log = implode("\n", $GLOBALS['__test_cacti_log']);

	expect($log)->toContain('Repeater readstring found for: hub1');
	expect($log)->not->toContain('cred-');
})->with(['the device read string' => [['4']], 'an alternate read string' => [['', '4']]]);
