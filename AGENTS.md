# AI Coding Agent Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`mactrack`, "Device Tracking", version 5.2.1) targeting Cacti 1.2.29+; `tests/Security/PhpCompatibilityTest.php` guards production sources against PHP 8.3+-only syntax as a regression check.
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`)
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Technology Stack

### Core Technologies
- **PHP**: 8.2+ syntax floor (guarded by `tests/Security/PhpCompatibilityTest.php`); CI integration matrix runs PHP 8.2/8.3/8.4 against a pinned Cacti release
- **Platform**: Cacti Plugin Architecture (Cacti 1.2.29+)
- **Database**: MySQL/MariaDB via Cacti's DB abstraction layer
- **SNMP**: Bulk MAC/ARP/interface/VLAN discovery via Cacti's SNMP library

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `cacti_snmp_*`)
- `lib/`, `Net/` supporting libraries; `includes/` shared functions

## Project Structure

```
mactrack/                                               # Repository root (install to plugins/mactrack/ in Cacti)
├── docs/                                               # Documentation (CactiCheatSheet.md)
├── includes/                                           # Shared functions
├── lib/ Net/                                           # Supporting libraries
├── tests/                                              # Pest/PHPUnit-style test suite (Security, Unit)
├── css/                                                # CSS theme overlays
├── mactrack_devices.php / mactrack_device_types.php    # Device / device-type administration
├── mactrack_sites.php                                  # Site administration
├── mactrack_scanner.php / mactrack_resolver.php        # Discovery scanning / hostname resolution
├── mactrack_view_*.php                                 # Various table views (arp, devices, dot1x, graphs, interfaces, ips, macs, sites)
├── mactrack_macauth.php / mactrack_macwatch.php        # MAC authorization / watch-list administration
├── mactrack_snmp.php / mactrack_snmp.js                # SNMP collection routines + client-side helper
├── mactrack_utilities.php                              # Maintenance utilities
├── cli/                                                # Background CLI scripts (upgrade_database.php, upgrade_partitioning.php)
├── mactrack_vendormacs.php / mactrack_import_ouidb.php # Vendor OUI database import/lookup
├── mactrack_ajax_admin.php                             # AJAX endpoint (admin)
├── poller_mactrack.php                                 # Background poller entry point (CLI)
├── mactrack.sql                                        # Baseline schema
├── INFO                                                # Plugin metadata (name, version, compat)
├── README.md
└── setup.php                                           # Plugin install/uninstall/upgrade hooks
```

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_mactrack_` where used for lifecycle hooks; most hook callbacks and helpers in this codebase use the `mactrack_` prefix directly: `mactrack_show_tab()`, `mactrack_config_arrays()`, `mactrack_poller_bottom()`, `sync_cacti_to_mactrack()`.
- Match the existing prefix used by the function you are editing; do not introduce a new naming scheme.

### Database Tables
Plugin tables are prefixed `mactrack_`/`plugin_mactrack_`-style names as already defined in `mactrack.sql`; do not introduce a differently-prefixed parallel schema.

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
ALL PHP files MUST include the standard GPL v2 license header used throughout this repository (see `setup.php`), crediting "The Cacti Group".

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `js/cards.js` and `js/mactrack_dashboard.js` still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`). `js/cards.js` is a copy of Cacti core's shared card library (`include/js/cards.js`); keep it identical to core and make changes there.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### SQL Query Security
Use prepared statements (`db_execute_prepared()`, `db_fetch_row_prepared()`, etc.) for ALL queries with variables:

```php
// CORRECT
db_fetch_row_prepared('SELECT * FROM mactrack_devices WHERE id = ?', array($id));

// WRONG
db_fetch_row("SELECT * FROM mactrack_devices WHERE id = $id");
```

### Input Validation
Use `get_request_var()` / `get_filter_request_var()` for ALL user input, never raw `$_REQUEST`/`$_GET`/`$_POST`.

`get_filter_request_var()` (and its `gfrv()` shorthand, where available) called with only the
`$name` argument (no regex/filter as the 2nd/3rd argument) already validates the value as numeric
and returns it as a **string** -- it does not return an int, and it halts execution if the request
value is not numeric. Because of this, do NOT cast its output to `(int)` when the result is only
used for string output (e.g. `print`/`echo`, string concatenation, embedding in HTML/JS); the cast
is redundant. Only cast when the value is genuinely used in an integer/numeric context (e.g.
arithmetic, strict `===` comparisons).

### Output Escaping
Use `html_escape()` / `htmlspecialchars()` for ALL output of DB/user values in HTML context.

### Shell Arguments
Use `cacti_escapeshellarg()` for ALL shell command arguments.

### PHP Version Floor
No PHP 8.3+ features (typed class constants, dynamic class constant fetch, the `#[Override]` attribute, `json_validate()`) — target PHP 8.2.

### Deserialization Safety
Metadata-only `unserialize()` calls must use `allowed_classes => false`; object payloads must use a minimal explicit class allowlist and validate the resulting type.

## Database Operations

Use Cacti's `db_*`/`db_*_prepared()` functions; keep schema creation/upgrades in `setup.php`'s install/upgrade lifecycle.

## Internationalization

Wrap user-facing strings in `__('text', 'mactrack')` where the surrounding code already does so.

## Plugin Architecture

### Plugin Hooks
Register hooks in `plugin_mactrack_install()` (`setup.php`), including `top_graph_header_tabs`, `config_arrays`, `draw_navigation_text`, `config_form`, `config_settings`, `poller_bottom`, `page_head`, `api_device_save` (routed to `mactrack_actions.php`), `device_action_array/prepare/execute`.

### Poller Integration
`poller_mactrack.php` is the CLI entry point invoked from `poller_bottom`; SNMP discovery/collection logic lives in `mactrack_snmp.php`.

## Testing

Pest tests live under `tests/Security/`, `tests/Unit/`, and `tests/Integration/` in PascalCase
(e.g. `MacFormattingTest.php`) and run via `phpunit.xml`/`tests/Pest.php`, bootstrapped by
`tests/bootstrap-unit.php` against the Cacti core checked out alongside the plugin in CI.
Standalone, dependency-free scripts belong in `tests/e2e/` and are invoked directly with `php`
against a live install. Run `php -l` before committing.

## Best Practices

1. Never introduce PHP 8.3+-only syntax; the 8.2 floor is enforced by a dedicated regression test.
2. Always use the `_prepared` DB helper variants for any query with variable input.
3. Validate/allowlist classes for any `unserialize()` call.
4. Wrap all user-facing strings with `__('text', 'mactrack')`.

## Common Pitfalls to Avoid

```php
// WRONG - PHP 8.3+ only syntax
class Foo {
    const string BAR = 'baz';
}

// CORRECT - PHP 8.2-compatible
class Foo {
    const BAR = 'baz';
}

// WRONG - unsafe unserialize
$data = unserialize($raw);

// CORRECT
$data = unserialize($raw, array('allowed_classes' => false));
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable. `INFO` carries the plugin version (5.2.1) and the Cacti floor (`compat = 1.2.29`); keep the README and these instructions in step with them.

### CHANGELOG.md format

The pending release has one section headed `--- 5.2.1 ---`, followed by a blank line, one `* type: text` line per entry with no blank lines between entries, and a blank line before the next release heading. Only three entry types are allowed for the pending release, in this order:

1. `security`: entries with a number first, ascending (`security#12:`), then entries without a number, alphabetical by their text.
2. `issue`: numbered entries ascending (`issue#443:`), then unnumbered entries (`issue:`), alphabetical by their text.
3. `feature`: numbered entries ascending (`feature#451:`), then unnumbered entries (`feature:`), alphabetical by their text.

There are no other types (no `dev`, `compat`, or similar) in the pending release. The number is the GitHub issue (or, for a feature or fix without one, pull request) number in `Cacti/plugin_mactrack`, never a forum topic id or another tracker's number. Entries of one number keep the order they were added in. When you add an entry, place it where these rules put it instead of appending it.

## CI & Dependency Baselines

- Do not commit a `composer.json` or `composer.lock` in this plugin's own repo root — the shared CI workflow installs Pest/dev dependencies into Cacti's own Composer-managed vendor tree (checked out alongside the plugin). Use Cacti's `composer.json`, not a plugin-local one.
- Do not add a plugin-local `.phpstan.neon`/`phpstan.neon` or `.php-cs-fixer.php`/`.php-cs-fixer.dist.php` — lint/static-analysis steps run against Cacti's own config from the Cacti core checkout, targeting this plugin's directory. Use the Cacti version, not a plugin-local config.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds or changes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect — revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`.

## References

- [Cacti main repo](https://github.com/Cacti/cacti/tree/1.2.x)
- [Cacti Documentation](https://www.github.com/Cacti/documentation)
- `CactiCheatSheet.md` for quick developer reference
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allowed_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()`
  (from Cacti core's `lib/plugins.php`) instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  Both are idempotent (safe no-ops when already applied), so the same call can run unconditionally
  from both the install AND upgrade paths.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## File manifest & upgrade pruning

The plugin ships a root `manifest.json` with three arrays: `tombstones` (files/directories older versions shipped that have since moved or been removed), `expected` (the top-level files and directories that ship today, directories written with a trailing `/`), and `whitelist` (paths holding user data that must never be touched). Keep `expected` current: CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree (it ignores `tests/`, `phpunit.xml`, `.git*`, `.md*`, and whitelisted paths). Custom customer CSS/theme files belong in `expected`, and stylesheets live in `css/` (not `themes/`). On upgrade, `mactrack_prune_files()` deletes the tombstoned paths, the dev-only `tests/` tree, and the `phpunit.xml` test config, leaves `whitelist`, `.git*`, and `.md*` alone, and logs (without removing) any top-level entry the manifest does not account for. As a safety measure it refuses any tombstone that resolves outside the plugin directory (a tampered manifest.json) and logs a warning for any file or directory it cannot remove. When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.
