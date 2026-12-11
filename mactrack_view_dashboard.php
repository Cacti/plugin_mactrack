<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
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
require_once('./plugins/mactrack/lib/mactrack_dashboard.php');

$title = __('MacTrack - Dashboard', 'mactrack');

// AJAX card/layout endpoints used by the shared card chrome (js/cards.js).
if (isset_request_var('action') && get_nfilter_request_var('action') == 'dash_card') {
	header('Content-Type: application/json');
	print mactrack_dashboard_card_ajax();

	exit;
} elseif (isset_request_var('action') && get_nfilter_request_var('action') == 'dash_layout') {
	header('Content-Type: application/json');
	print mactrack_dashboard_layout_save();

	exit;
}

general_header();
mactrack_dashboard();
bottom_footer();

/**
 * The current user's saved dashboard layout (present cards in order plus
 * expanded state). With no saved layout every card is present in default order.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function mactrack_dashboard_layout(): array {
	$available = mactrack_dashboard_available_cards();
	$saved     = json_decode((string) read_user_setting('mactrack_dashboard_layout', '', true), true);

	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array($key, $available, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * Persists the posted dashboard layout (card order and expanded state) for the
 * current user in a single settings_user row, validated to available cards.
 *
 * @return string A JSON status document.
 */
function mactrack_dashboard_layout_save(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'mactrack')]);
	}

	$available = mactrack_dashboard_available_cards();
	$posted    = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	$order    = [];
	$expanded = [];

	if (is_array($posted)) {
		if (isset($posted['order']) && is_array($posted['order'])) {
			foreach ($posted['order'] as $key) {
				if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
					$order[] = $key;
				}
			}
		}

		if (isset($posted['expanded']) && is_array($posted['expanded'])) {
			foreach ($posted['expanded'] as $key => $on) {
				if ($on && is_string($key) && in_array($key, $available, true)) {
					$expanded[$key] = true;
				}
			}
		}
	}

	set_user_setting('mactrack_dashboard_layout', json_encode(['order' => $order, 'expanded' => $expanded]));

	return (string) json_encode(['ok' => true]);
}

/**
 * AJAX: render a single dashboard card, used when adding one from the
 * catalogue or refreshing one in place.
 *
 * @return string A JSON document with the card key and rendered HTML.
 */
function mactrack_dashboard_card_ajax(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'mactrack')]);
	}

	$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!in_array($key, mactrack_dashboard_available_cards(), true)) {
		return (string) json_encode(['error' => __('Unknown card.', 'mactrack')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return (string) json_encode(['card' => $key, 'html' => mactrack_dashboard_render_card($key, $expanded, mactrack_dashboard_requested_sites())]);
}

/**
 * Renders the MacTrack Dashboard tab: the Cacti Site filter, the add-card
 * toolbar and the grid of admin status cards.
 *
 * @return void
 */
function mactrack_dashboard(): void {
	mactrack_tabs();

	$layout = mactrack_dashboard_layout();
	$meta   = mactrack_dashboard_card_meta();
	$absent = array_values(array_diff(mactrack_dashboard_available_cards(), $layout['order']));
	$sites  = mactrack_dashboard_requested_sites();

	print '<div id="mactrack_dashboard_panel" class="mtdashPanel">';

	print '<div class="ccToolbar">';
	print mactrack_dashboard_site_filter($sites);
	print '<label class="ccToolbarLabel" for="mactrack_dashboard_add">' . __esc('Add card', 'mactrack') . '</label>';
	print '<select id="mactrack_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a dashboard card…', 'mactrack') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';
	print '</div>';

	print '<div id="mactrack_dashboard" class="ccGrid">';

	foreach ($layout['order'] as $key) {
		print mactrack_dashboard_render_card($key, !empty($layout['expanded'][$key]), $sites);
	}

	print '</div>';

	// Modal container reused by the maximize tool.
	print '<div id="mactrack_dashboard_dialog" class="mtdashDialog" style="display:none"></div>';

	print '</div>';

	print "<script type='text/javascript' " . plugin_mactrack_csp_nonce() . ">initMactrackDashboard();</script>";
}
