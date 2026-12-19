<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Stubs for Intropage's panel registration API, recording their calls in
 * $GLOBALS['__test_intropage']. Loaded on demand by MactrackIntropageTest so
 * the "Intropage absent" case can run before they exist.
 */

/**
 * Test stub standing in for Intropage's get_panel_lines_count().
 *
 * @param string $height  The panel height.
 * @param int    $user_id The user id.
 *
 * @return int The base lines from $GLOBALS['__test_intropage']['lines'] (default 5) scaled by height.
 */
function get_panel_lines_count(string $height, int $user_id): int {
	$GLOBALS['__test_intropage']['lines_user'] = $user_id;

	$lines = $GLOBALS['__test_intropage']['lines'] ?? 5;

	return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
}

/**
 * Test stub standing in for Intropage's intropage_registration_request_var_types().
 *
 * @return array The request-variable types, from $GLOBALS['__test_intropage']['types'].
 */
function intropage_registration_request_var_types(): array {
	return $GLOBALS['__test_intropage']['types'] ?? ['integer' => '', 'string' => ''];
}

/**
 * Test stub standing in for Intropage's intropage_register_panel().
 *
 * @param array $panel The registration.
 *
 * @return bool|array True, or the queued validation errors.
 */
function intropage_register_panel(array $panel) {
	$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];
	$GLOBALS['__test_intropage']['panels'][]     = $panel;

	return $GLOBALS['__test_intropage']['errors'][$panel['panel_id']] ?? true;
}

/**
 * Test stub standing in for Intropage's intropage_get_panel_registrations().
 *
 * @param string $plugin The owning plugin.
 *
 * @return array The stored registrations.
 */
function intropage_get_panel_registrations(string $plugin = ''): array {
	return $GLOBALS['__test_intropage']['existing'] ?? [];
}

/**
 * Test stub standing in for Intropage's intropage_unregister_panel().
 *
 * @param string $panel_id The panel id.
 *
 * @return bool
 */
function intropage_unregister_panel(string $panel_id): bool {
	$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

	return true;
}

/**
 * Test stub standing in for Intropage's intropage_unregister_plugin_panels().
 *
 * @param string $plugin The owning plugin.
 *
 * @return int
 */
function intropage_unregister_plugin_panels(string $plugin): int {
	$GLOBALS['__test_intropage']['unregistered_plugin'][] = $plugin;

	return 0;
}
