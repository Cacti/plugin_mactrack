/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * MacTrack Dashboard adapter for the shared card chrome (js/cards.js). The
 * controller (window.CactiCards) owns drag/keyboard reorder and the per-card
 * tools; this adapter maps those to MacTrack's server endpoints
 * (mactrack_view_dashboard.php) and keeps the "Add card" catalogue in sync.
 * The card markup is rendered by mactrack_view_dashboard.php using the shared
 * .cc* contract.
 */

/** Hide the "Add" options for cards already on the grid; show the rest. */
function mactrackDashboardSyncAddOptions(grid) {
	var add = document.getElementById('mactrack_dashboard_add');

	if (!add) {
		return;
	}

	var present = {};

	grid.querySelectorAll('.ccCard').forEach(function(card) {
		if (card.dataset.card) {
			present[card.dataset.card] = true;
		}
	});

	for (var i = 1; i < add.options.length; i++) {
		add.options[i].hidden = !!present[add.options[i].value];
	}
}

/** Open a copy of a card's body in a large modal dialog. */
function mactrackDashboardMaximize(card) {
	var dialog = document.getElementById('mactrack_dashboard_dialog');

	if (!dialog) {
		return;
	}

	var title = card.querySelector('.ccTitle');
	var body  = card.querySelector('.ccCardBody');

	dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

	$(dialog).dialog({
		modal: true,
		appendTo: 'body',
		width: Math.min(900, $(window).width() - 40),
		title: title ? title.textContent : ''
	});
}

/*
 * Persist the layout, serialized so a reorder started after an earlier one can
 * never be overwritten by that earlier request completing last. The dash_layout
 * endpoint replaces the entire saved layout, so write order must be preserved;
 * chaining each POST after the previous one settles keeps the newest layout
 * authoritative (the shared controller only debounces bursts within 250 ms).
 */
function mactrackDashboardSaveLayout(grid, state) {
	var expanded = {};

	state.order.forEach(function(id) {
		if (state.cards[id] && state.cards[id].expanded) {
			expanded[id] = true;
		}
	});

	var data = {
		action: 'dash_layout',
		layout: JSON.stringify({order: state.order, expanded: expanded}),
		__csrf_magic: csrfMagicToken
	};

	var post = function() {
		return $.post('mactrack_view_dashboard.php', data, null, 'json');
	};

	var pending = grid.__mtLayoutSave || $.Deferred().resolve().promise();

	/* Continue the chain whether the previous save resolved or rejected. */
	grid.__mtLayoutSave = pending.then(post, post);
}

/*
 * The Cacti Site filter value for the card endpoints: the selected site ids
 * joined by ',' (0 is No Site), or '-1' for All Sites when All Sites or
 * nothing is selected.
 */
function mactrackDashboardSiteValue() {
	var value = $('#site').val();

	if (!Array.isArray(value) || value.indexOf('-1') > -1) {
		return '-1';
	}

	return value.length ? value.join(',') : '-1';
}

/* Reload the dashboard with the new Site selection once it changes. */
function mactrackDashboardApplySite() {
	var $site = $('#site');
	var value = mactrackDashboardSiteValue();

	if (value === $site.data('applied')) {
		return;
	}

	$site.data('applied', value);

	loadPageNoHeader(urlPath + 'plugins/mactrack/mactrack_view_dashboard.php?header=false&site=' + encodeURIComponent(value));
}

/*
 * Keep All Sites (-1) exclusive on the underlying <option>s: choosing it clears
 * every site, choosing a site clears it, and clearing the last site selects it.
 */
function mactrackDashboardSiteExclusive($site, value, checked) {
	if (checked && value === '-1') {
		$site.find('option').not('[value="-1"]').prop('selected', false);
	} else if (checked) {
		$site.find('option[value="-1"]').prop('selected', false);
	} else if (!$site.find('option:selected').length) {
		$site.find('option[value="-1"]').prop('selected', true);
	}
}

/*
 * Cacti core initializes select.select2-multi-count in applySkin(); enforce the
 * All Sites rules through select2's own event bus (so the open dropdown redraws)
 * and reload once when the dropdown closes with a changed selection.
 */
function mactrackDashboardBindSelect2Site($site) {
	var valueAtOpen = null;

	$site.off('.mactrackSite').on('select2:open.mactrackSite', function() {
		valueAtOpen = mactrackDashboardSiteValue();
	}).on('select2:select.mactrackSite', function(event) {
		var instance = $site.data('select2');

		if (!instance) {
			return;
		}

		if (String(event.params.data.id) === '-1') {
			$site.find('option:selected').not('[value="-1"]').each(function() {
				instance.trigger('unselect', { data: { id: this.value, text: this.text, element: this } });
			});
		} else {
			var $all = $site.find('option[value="-1"]:selected');

			if ($all.length) {
				instance.trigger('unselect', { data: { id: '-1', text: $all.text(), element: $all[0] } });
			}
		}

		if (instance.results && instance.results.setClasses) {
			instance.results.setClasses();
		}
	}).on('select2:unselect.mactrackSite', function() {
		var instance = $site.data('select2');
		var $all     = $site.find('option[value="-1"]');

		if (instance && !$site.find('option:selected').length) {
			instance.trigger('select', { data: { id: '-1', text: $all.text(), element: $all[0] } });
		}

		if (instance && instance.results && instance.results.setClasses) {
			instance.results.setClasses();
		}
	}).on('select2:close.mactrackSite', function() {
		if (mactrackDashboardSiteValue() !== valueAtOpen) {
			/* defer past select2's own close teardown */
			setTimeout(mactrackDashboardApplySite, 0);
		}
	});
}

/* Wire the multi-select Site filter to Cacti's select2 or jquery.multiselect widget. */
function mactrackDashboardInitSiteFilter() {
	var $site = $('#site.mactrackSiteFilter');

	if (!$site.length) {
		return;
	}

	$site.data('applied', mactrackDashboardSiteValue());

	if ($site.hasClass('select2-multi-count')) {
		mactrackDashboardBindSelect2Site($site);
	} else if ($.fn.multiselect) {
		$site.multiselect({
			selectedText: $site.data('selected-text'),
			noneSelectedText: $site.data('select-all-text'),
			selectedList: 2,
			header: false,
			click: function(event, ui) {
				/* jquery.multiselect updates the <option>s after this event */
				setTimeout(function() {
					mactrackDashboardSiteExclusive($site, String(ui.value), ui.checked);
					$site.multiselect('refresh');
				}, 0);
			},
			close: mactrackDashboardApplySite
		});
	} else {
		$site.data('previous', $site.val() || []);

		$site.on('change', function() {
			var previous = $site.data('previous') || [];
			var current  = $site.val() || [];
			var others   = current.filter(function(value) {
				return value !== '-1';
			});

			/* a native multiple select has no per-option event, so infer it */
			if ((current.indexOf('-1') > -1 && previous.indexOf('-1') === -1) || !others.length) {
				mactrackDashboardSiteExclusive($site, '-1', true);
				$site.find('option[value="-1"]').prop('selected', true);
			} else {
				mactrackDashboardSiteExclusive($site, others[0], true);
			}

			$site.data('previous', $site.val() || []);

			mactrackDashboardApplySite();
		});
	}
}

/** Wire the MacTrack dashboard grid to the shared card chrome. */
function initMactrackDashboard() {
	$(function() {
		var grid = document.getElementById('mactrack_dashboard');

		mactrackDashboardInitSiteFilter();

		if (!grid || !window.CactiCards) {
			return;
		}

		CactiCards.init(grid, {
			addControl: 'mactrack_dashboard_add',

			/* Refresh: re-fetch a single card's HTML and swap it in place. */
			fetchCard: function(id, state) {
				return $.post('mactrack_view_dashboard.php', {
					action: 'dash_card',
					card: id,
					site: mactrackDashboardSiteValue(),
					expanded: state && state.expanded ? '1' : '0',
					__csrf_magic: csrfMagicToken
				}, null, 'json').then(function(data) {
					return data && data.html ? data.html : null;
				});
			},

			/* Add a card from the catalogue. */
			onAddCard: function(id) {
				return $.post('mactrack_view_dashboard.php', {
					action: 'dash_card',
					card: id,
					site: mactrackDashboardSiteValue(),
					__csrf_magic: csrfMagicToken
				}, null, 'json').then(function(data) {
					return data && data.html ? data.html : null;
				});
			},

			/* Persist order + expanded state and resync the "Add" catalogue. */
			onLayoutChange: function(state) {
				mactrackDashboardSaveLayout(grid, state);
				mactrackDashboardSyncAddOptions(grid);
			},

			maximize: function(id, mode, card) {
				mactrackDashboardMaximize(card);
			}
		});

		mactrackDashboardSyncAddOptions(grid);
	});
}
