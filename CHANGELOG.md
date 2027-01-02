## ChangeLog

[All published release notes](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/RELEASE_HISTORY.md)

[Version 5.0 release notes and upgrade guidance](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/RELEASE_NOTES_5.0.md) · [Contributors and change history](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/COMMITS_5.0.md)

--- 5.3 ---

* security#532: Print the interface, 802.1x, ARP, MAC and IP range values that devices report, the SNMP option values and the MAC Watch and SNMP option names in edit headers as text, also in row ids
* security#532: Write only the device id, host name and the names of the invalid fields to the log when a device save fails, and leave the read string out of the repeater probe messages
* issue#519: Correct the SNMP Timeout help on the device form to explain that PHP-SNMP honors the setting and retries can increase the total wait
* issue#526: Keep the interface and 802.1x status pills solid and rounded in every theme, including Linklight, Paper Plane and Dark, which restyled them as jQuery UI buttons
* issue#528: Isolate the Intropage fallback, dashboard counts and DNS resolver tests across Pest workers
* issue#534: Export long lists of MAC addresses, IP addresses, IP ranges and 802.1x sessions in parts, so that the memory limit of PHP does not stop the export, and fill in the scan date in the 802.1x export. A file that is not complete says so in its last line
* feature#505: Add a multi-select Access Switch filter to the IP Addresses tab, which lists the addresses whose MAC was found on a port of the chosen switches in the same scan (the Device filter, now labelled ARP Device, matches only the ARP device); the Access Switch column then names the chosen switch. Both filters sit on their own row below Search. Uses the select2 multi-select on Cacti 1.2.32 and newer and jquery.multiselect on older versions

--- 5.2.2 ---

* feature#505: Label the ARP columns on the IP Addresses tab as ARP Device, ARP Device Hostname, ARP Interface and ARP Interface Name, with tooltips, and add Access Switch and Access Port columns (also in the CSV export) that show the switch and port the endpoint is connected to, taken from the port that learned the fewest MAC addresses in the same scan

--- 5.2.1 ---

* issue#496: Escape the device type description and sysDescr match in the Device Type filter options, the device type in the interface list, the sysDescr match, vendor filter values and edit header of the device types page, and the switch hostname in the ARP, MAC address and 802.1x lists
* issue#497: Match device type scanning functions to the registered names without regard to letter case, as PHP does, and report a defined function that is not registered as not registered instead of missing
* issue#499: Return to the first page when any filter changes on the MAC Addresses, IP Addresses, IP Ranges and 802.1x views, so a page selected for an earlier, larger result set no longer leaves the list empty
* issue#505: Show DNS host names on the IP Addresses view: copy the names resolved for the switch ports onto the router's ARP rows of the same scan, and have the resolver look up the ARP addresses no switch port carried, such as routed hosts and the router's own interfaces, within the poller's time limit; a device rescan keeps the names instead of clearing them
* issue#508: Show the MacTrack Intropage panels only to users who hold the Mactrack Viewer realm: register them as per-user panels, check the realm on every render, and remove the shared result the earlier system panels left behind
* feature#504: Share the MacTrack Dashboard cards with Intropage: register them as Intropage panels when Intropage is installed (per user, checked against the Mactrack Viewer realm, #508), and add a multi-select Cacti Site filter to the MacTrack Dashboard that the panels also honour on Intropage versions with Site filters
* feature#507: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 5.2 ---

* security: Encode the current page name when the view tabs rewrite their link, so it can only ever be a file name under the `urlPath`-anchored plugin directory
* security: Escape device type descriptions and vendors, SNMP option, site and MAC Watch names in the confirmation lists, the device type in the device lists, the added-by name of MAC authorizations, the scanner output shown after a rescan, and the values substituted into MAC Watch and unauthorized MAC alert emails
* security: Let only MacTrack device administrators import Cacti devices into MacTrack from the Devices actions
* security: Require POST for the save and bulk actions of the device, device type, site, SNMP option, MAC Watch and MAC authorization pages, the MAC Addresses view actions, and the device type rescan
* security: Require the MAC authorization realm to authorize or revoke MAC addresses or delete aggregated rows from the MAC Addresses view, not only to show its Continue button
* security: Restrict device type scanning functions to the functions MacTrack's vendor libraries register, when a device type is saved or imported and before the scanner calls one
* security: Use a prepared statement in the one-time conversion of legacy SNMP read strings during upgrade
* issue#490: Keep the named locks on Cacti 1.2.x, whose poller maintenance removes registry entries another host still holds, and retire at once the registry entry of a lock holder on the same host whose process ended without releasing it instead of waiting for its timeout
* issue: Bundle css/card-widgets.css, a byte-identical copy of the Cacti core Card API chart-widget stylesheet (Cacti/cacti#9322, Cacti/cacti#9323), and load it only on cores that do not ship include/css/card-widgets.css, so card bodies can use the shared .cc* chart widgets, including the CSS-only progress ring, on older cores
* issue: On Cacti 1.3.0 and later, once its upgrade has converted the processes table, the scan lock, the partition lock, the aggregated port table rebuild and key repair, and the Default site setup coordinate through Cacti's process registry instead of GET_LOCK(), so each stays exclusive on a database cluster where named locks are granted per node, and each holder renews and releases only the registry row its own insert created, stopping a long copy if that row expired; other Cacti versions keep the named locks (Cacti/plugin_syslog#502)
* issue: Show the InBound % and OutBound % column headers with one percent sign instead of %%: use %% instead of %%% in the translatable text, mark it as plain text for xgettext

--- 5.1 ---

* security: Escape site and device names in the views, option lists, edit headers and MAC authorization emails
* security: Escape values taken from uploaded device and device type CSV files in the import results
* security: Neutralise spreadsheet formula prefixes and double embedded quotes in CSV exports
* security: Read the Cabletron port table through the Cacti SNMP API instead of building a command line
* security: Require POST for SNMP option item reorder and removal, and scope removal to its option set
* issue#241: Link the README to the MacTrack page in the Cacti documentation instead of the retired repository wiki
* issue#276: Update a MAC authorization in place when its address is edited instead of adding a second entry with the same id, move the authorized flag on the port, staging and aggregated tables, reject an address another entry already authorizes, and give entries that already share an id their own id on upgrade
* issue#306: Remove the empty mactrack_ajax.php endpoint and its realm entry, correct the 'aggregated' spelling in Utilities, and make locales/build_gettext.sh read the version from INFO and run with BSD tools
* issue#351: Remove the top_header_tabs hook that no Cacti release fires, the track_errors handling that PHP 8 removed, and graph template hash globals that Cacti never defines
* issue#399: Match ArpWatch entries to scanned MACs when a MAC address delimiter is configured
* issue#465: Use a single ASCII percent sign in the Chinese (Simplified and Traditional) and Japanese translations of the interface InBound/OutBound % labels and the MAC authorization wildcard help, restore the translations of the two Utilities aggregated-table messages that the spelling correction had marked fuzzy (correcting the German, Hebrew, Hindi, Polish, Portuguese, Simplified Chinese and Turkish wording), and rebuild the compiled catalogs
* issue#474: Stop undefined array key warnings when SNMP table walks disagree (Extreme FDB/ARP and other vendor scanners), and restore the Foundry and Enterasys interface tables that were reset before use
* issue#477: Keep a VLAN in the MAC Addresses VLAN filter while stored port history still references it, restore VLANs that earlier scans removed with a one-time backfill in the poller, and escape VLAN names in the filter
* issue#478: Keep filter text made only of zeros, such as 00, instead of letting Cacti's request validation reduce it to 0
* issue#479: Show the last runtime statistics; the poller stored them with a trailing space that the statistics display could not parse
* issue: Partition 802.1x history on new installations and include it in partition maintenance and upgrades
* issue: Refresh README release/source compatibility, installation guidance and source-checked behavior
* issue: Sync js/cards.js with the Cacti core Card API controller (Cacti/cacti#8928): defer a card refresh until an in-flight grow or shrink settles so it no longer reverts the resize, target drops by row start so a taller card no longer captures a drop in a later row and a dragged card alone in its row no longer jumps up a row, and bind the add-card control once so a re-initialised grid receives added cards

--- 5.0 ---

* security: Add a version-safe CSP nonce (`plugin_mactrack_csp_nonce()`) to every inline `<script>` tag
* security: Escape Cabletron SNMP command arguments and normalize numeric options
* security: Escape rescan executable and script paths before command execution
* security: Normalize administrative device list SQL filters before query construction
* security: Normalize device report SQL filters before query construction
* security: Parameterize stale-process site filtering and validate process IDs before termination
* security: Remove all inline JavaScript handlers like onClick, onChange
* security: Replace MAC action request deserialization with escaped JSON payloads
* security: Require POST for the device rescan, site scan, enable and disable actions
* security: Restrict Net_DNS2 cache deserialization to DNS response classes
* security: Safely quote ignored-interface regexes and normalize interface report filters
* security: Validate and escape MAC bulk-action form values before rendering
* security: Validate canonical local-file paths for OUI database imports
* issue#246: Fix Cisco device collection
* issue#248: Cacti process control, terminate dns resolvet when is nothing to do
* issue#250: Disable automatic MIBs load
* issue#285: Reject DNS server settings that are not empty or an IP address
* issue#288: Bind the device and site id in device and site removal
* issue#290: Report when none of the selected MAC addresses is valid
* issue#292: Compare the interfaces report site filter with '-1'
* issue#293: Look up a MAC revoke selection in one query
* issue#295: Remove stale scanner process entries in one delete keyed on the device
* issue#317: Leave the SNMP community string, auth password and privacy passphrase out of the device export; an import keeps the stored values, and a new install needs them entered
* issue#349: Keep punctuation in the port name filter
* issue#350: Leave an empty hardware address empty
* issue#353: Stop re-querying addresses that have no PTR record
* issue#355: Keep compressed IPv6 text intact instead of reading it as hexadecimal IPv4
* issue#356: Convert binary IP addresses before trimming, so a final whitespace byte is kept
* issue#357: Prevent repeated database setup from duplicating the Default site
* issue#359: Restore the unique mac_track_aggregated_ports `port_number` key on upgraded installs, merging the duplicate rows the 4.9 upgrade let accumulate, so the table refresh no longer fails with "Duplicate entry ... for key 'port_number'" and the MAC separator migration runs only once; widen its `row_id` to bigint unsigned and run a version upgrade in only one page load at a time
* issue#399: Use the registered Aruba AOS-CX callback names in the built-in 6200/6300 device types and repair existing defaults during upgrade
* issue#399: Preserve unpadded SNMP MAC octets and the final OUI vendor record, apply the DNS timeout in milliseconds, keep a positive resolver lease, and tolerate CLI builds without pcntl
* issue#399: Claim scanner process rows without replacing a running scan, remove only the owning scanner's row, refresh enable/disable rows, and retain hostnames in disable logs
* issue#399: MacAuth report mail now honors its configured frequency; binary SNMP MACs are decoded as hexadecimal, so old incorrectly formatted sightings no longer match new scans
* issue#426: Keep completed scans in production when an interrupted partition exchange is retried, and preserve staging after failed recovery reads or cleanup
* issue#430: Preserve aggregate sighting timestamps and unscanned devices, retain Layer 2 sightings without current ARP data, and identify older observations in the MAC report
* issue#432: Correct device collection, poller scheduling and process cleanup, MAC and ARP views, OUI prefixes and MacWatch notification handling
* issue#443: Honor a device's Ignore Ports list when scanning Extreme Networks EXOS and ExtremeWare switches, including stacked port names such as 1:5 that contain the default colon delimiter
* issue#443: With the Ignore Ports delimiter on Auto Detect, accept pipe, comma and space separated lists for every vendor so port names that contain a colon, such as 1:5, are matched, and drop empty entries from the list
* issue#446: Keep MacTrack enabled when an ARP/IP, site, device, IP range, 802.1x, MAC or interface view query fails or times out; the record functions returned false from a typed array return and the resulting TypeError made Cacti disable the plugin
* issue#446: Join interfaces on site_id and device_id in the ARP/IP view so the query uses the primary key instead of scanning the interface table for every row
* issue#448: Retain failed scan loads, stop incomplete scan-date reconciliation, and restart aggregate rebuilds without replaying counts; preserve ambiguous legacy rebuild tables for recovery
* issue#453: Open the IP Addresses report from IP Ranges with the Most Recent scan selected; the link passed scan_date=3, which only the MAC Addresses report knows (Aggregated), so the report showed no rows
* issue: Add a tooltip to the interfaces 'Show Totals' control explaining what the totals columns show
* issue: Align the documented PHP floor with the PHP 8.2 CI/test contract
* issue: Call mactrack_format_mac() from the ARP export instead of a function that does not exist
* issue: Confirm the Utilities actions that change data through one shared step, and hold the scan lock while the port table is rebuilt or optimized
* issue: Convert plugin bootstrap include/include_once calls to fail-fast require/require_once across the web, CLI, and hook entry points
* issue: Decode MAC/IP OIDs as hex in the Extreme scanner by correcting a misplaced xform_stripped_oid() argument
* issue: Detect device types that specify only a sysDescr match or only a sysObjectID match, and require both only when both are provided
* issue: Drop the mactrack_ajax.php graph-settings action, whose handler was removed in 2016
* issue: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* issue: Fix a misplaced parenthesis in the running-process stats parser
* issue: Fix a variable-variable typo that broke 3Com interface-graph mac updates
* issue: Fix an undefined $ifindex reference (should be $ifIndex) in the Nortel Bay scanner
* issue: Fix PHP 8 parameter ordering and partition conversion arguments
* issue: Fix the Graphs tab fatal error "Call to undefined function graph_view_has_untemplated_graphs()" on Cacti 1.2.x
* issue: Fixing some internationalization (i18n) issues
* issue: Format the interface Errors, Discards and Unknown Protocol columns with number_format_i18n() for readability
* issue: Harden device-type vendor filtering against SQL injection
* issue: Keep MacTrack enabled while a database upgrade is pending; the settings hook launched the background upgrade before Cacti had loaded exec_background(), and the resulting error made Cacti disable the plugin
* issue: Mac Addresses are not displaying correctly
* issue: Mactrack does not shutdown properly due to incorrect use of unregister_process
* issue: Make the MacTrack tab script repoint only the MacTrack main tab rather than whichever main tab is selected
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* issue: Reach PHPStan level 8 with zero errors across all first-party PHP and add native function return type declarations, using no baselines or inline suppressions
* issue: Relocate the per-theme override stylesheets from themes/<theme>/ to css/<theme>/ alongside the base css/mactrack.css
* issue: Remove a trailing comma before WHERE in the device edit page's SNMP settings UPDATE, which caused an SQL syntax error whenever the SNMP settings were auto-corrected
* issue: Reorder the MacTrack tabs to Dashboard, Sites, Devices, Interfaces, IP Ranges, IP Addresses, MAC Addresses, Dot1x, Graphs
* issue: Report a background database upgrade that cannot start (PHP binary unset or missing, upgrade script missing, or exec() disabled) in the Cacti log and in the notice, with the manual command, instead of saying the upgrade is running
* issue: Restore the device-level Rescan action to the Device report view and show a completion/timing toast when a device, interface or site scan finishes
* issue: Resume background database upgrades after a worker exits and finish migration-table cleanup when an earlier upgrade recorded completion before a failed drop
* issue: Return the rendered device-row HTML from the enable/disable AJAX handlers, which previously captured an always-null value
* issue: Return the unformatted MAC when mt_mac_format is unset rather than a null address
* issue: Scope ARP fallback lookups to the device site so reused MAC addresses do not supply translations from another site
* issue: Show scan results in a single scrollable dialog (with the completion time appended) instead of stacking a separate toast on top of the results dialog
* issue: Stop stripping regular expression characters from the Ports to Ignore setting
* issue: Stop the interface/device rescan icon from spinning forever by bounding the request and always clearing the spinner
* issue: Store interface packet, error and discard rates in their own columns instead of shifted ones
* issue: Store the graph template and data query of each interface graph in their own columns instead of swapped
* issue: Uncaught type error in mactrack_view_arp.php for ifName
* issue: Use prepared statements for all vendor collection
* issue: Use prepared statements for device-reported values in the interface, ARP, DHCP snooping and 802.1x scanners
* issue: Validate aggregated MAC bulk-action IDs and use prepared deletion SQL
* feature#68: Proxy Option for downloading MAC/OUI Database
* feature#228: Add more MAC address formats
* feature#426: Partition mac_track_ports by scan date, weekly by default, with daily and legacy per-scan or hourly sizes, so retention drops expired partitions instead of deleting rows; new installs are partitioned and existing tables can be converted between daily, weekly and unpartitioned layouts from Utilities or cli/upgrade_partitioning.php; Utilities rebuilds and analyzes only the latest populated partition (also on the legacy daily layout), maintenance keeps two days of partitions created ahead (daily slots that per-scan partitions are carved from) so scans move no rows in normal operation, and named retention settings keep their day count across DST
* feature#435: Leave MACs on ports matching a regular expression out of a scan, so uplink and trunk ports stay out of the database: a new Ports to Ignore While Scanning setting for all devices plus a regular expression on each site and device, matched without regard to case against the port name and alias. The filter runs where every scanner stores its results, an invalid expression is logged and skipped, and the device run message reports how many MACs were skipped; the regular expression fields are text areas like the device Ports to Ignore, and each line is its own expression
* feature#451: Partition the IP address table (mac_track_ips) by scan date like the port table, and replace mactrack_convert.php with cli/upgrade_partitioning.php. It checks both tables against the Port Partition Size setting (or --partition=daily|weekly|disabled, which it saves as the setting; Disabled is now a setting value), reports when there is no drift, and rebuilds each drifted table in turn: rename it to <table>_rebuild, create it again with the retention and partitioning scheme, copy each scan date, then drop the original. The run is registered in the process registry, pauses scanning and database maintenance (a maintenance window that passes meanwhile is run by the poller as soon as the rebuild ends), shows a maintenance message on the MAC and IP address views, refuses changes to the history and defers the background database upgrade until it has finished, prints progress, and resumes after an interruption; new installs partition the IP table (following the saved Port Partition Size) and its retention drops whole partitions; --keep-old is removed; the README describes setting up and maintaining partitioning
* feature#455: Add the vendor Virtual/KVM Host for the unregistered MAC prefix 52:54:00 (QEMU/KVM virtual network cards) to the OUI database when the plugin is upgraded and after every IEEE OUI import, which removes the vendors the IEEE list does not hold; a prefix the database already holds is kept
* feature: Show the vendor Locally Admined MAC for any MAC address that begins with 52 and that the OUI database does not name (52:54:00 stays Virtual/KVM Host) in the MAC Addresses and IP Addresses views, and match it in their search; it is worked out when the view runs, so existing scan data is covered without a rescan or an upgrade
* feature: Add a Dashboard tab (the first MacTrack tab) presenting admin status cards in a draggable, add/remove
* feature: Add a root manifest.json and upgrade-time file pruning (mactrack_prune_files()) that removes tombstoned and dev-only paths
* feature: Add a status pill column to the 802.1x view after the username; clicking the pill drills down by setting the Status filter to that session status
* feature: Lay the interfaces and dot1x status legends out as a centered footer in normal document flow via a shared `.mactrackLegendFooter` class
* feature: On Cacti 1.2.32+, zebra-stripe the interfaces list and add an "Issues" column of clickable status pills
* feature: On the MAC Addresses tab, show the authorization state as a themed status pill consistent with the interface and 802.1x pills
* feature: Restyle the interfaces and dot1x status legends as rounded, evenly-spaced solid-colour chips with theme-appropriate colours 
* feature: Ship a dedicated per-theme stylesheet for every Cacti theme
* feature: Show on the Process Status page what MacTrack is doing now (scan phase, maintenance step, upgrade rebuild or conversion), why the poller last skipped a run, how long each step of the last maintenance took, and the size of each MacTrack table
* issue: Show the Cancel and Continue buttons of the Utilities confirmation side by side, head each confirmation with the name of its action (such as Rebuild IEEE Vendor MAC/OUI Database) instead of Are You Sure?, and rename Configure Port Partitioning and the Port Partition Size setting to cover the IP address table too.

--- 4.8 ---

* issue#232: Not working adding devices to Cacti
* issue#236: Fix TPlink active vlan gathering
* issue#243: Fix incorrect variable in Aruba OS-CX functions
* issue#244: Nonresponding devices in debug mode can cause PHP errors
* feature#242: Rename "Device Tracking" to "Mactrack"

--- 4.7 ---

* issue#206: Improve PHP8.x - undefined variables, array keys, ... 
* issue#198: Better control for DNS resolving process

--- 4.6 ---

* issue#148: Bad value of mactrack/Devices/UserPortsUP
* issue#156: mactrack/lib/mactrack_functions.php :error Undefined offset:
* issue#162: Port no and Port name not showing in Mac Address Tab
* issue#178: MACTRACK 4.5 on CACTI 1.2.23 doesn't send mail (SMTP send mail verified, ok) 
* issue#181: Interface ifLastChange unable to handle results returned in timetics
* issue#183: Undefined array key in lib/mactrack_functions.php
* issue#184: add H3C/3Com modern switches/routers
* issue#189: Add IP addresses retention
* issue#190: Add HPE/Aruba OSCX switches 
* issue#192: Improve working with SNMP sets 
* issue#195: Fix incorrectly recognizing device types 
* issue#199: Fix authorize/revoke macs 
* issue#200: Add process control to dns resolver 
* feature: Prepared device types
* feature#197: Add more default device types

--- 4.5 ---

* security: Fix potential security exposure with unserialize() function
* issue#165: The file mactrack_actions.php will throw and error if an the $save array is discarded by another plugin
* issue#169: Add back support for the MacTrack ARP Table
* issue#175: Uncaught TypeError: sizeof(): Argument #1 ($value) must be of type Countable|array
* feature#170: Add support for Cisco VRF ARP Table


--- 4.3 / 4.4 ---

* bug: unable to delete Mac Watch and Sites records
* bug: Mac Watch can not send mail
* bug: Number of devices scanned incorrect for main scanner
* bug: MacAuthorizations Interface not accessible through MacTrack tab
* bug: Mac Watch can not send mail
* issue#70: Fix issue with Prompt confirmation button
* issue#75: Command Line does not show output
* issue#77: dlink switch vlan name is null
* issue#75: Command Line does not show output
* issue#81: Add support for FontAwesome 5.0 under Cacti 1.2
* issue#82: Device Type shows twice / % does not work with Vendor SNMP Object ID Match
* issue#87: Cant save settings on Cacti devices when MacTrack plugin is enabled
* issue#94: Fix issue with Mac Watch emails disabling plugin
* issue#98: Fix DB maintenance not running automatically
* issue#105: Error when starting Mactrack scan
* issue#107: MACTRACK ERROR: Can not start MAC Tracking process. There is already one in progress
* issue#109: Column 'vlan_name' cannot be null
* issue#110: Undefined offset for all vlans retrieved.
* issue#111: String size overflow in file: mactrack_functions.php
* issue#112: Mactrack user settings typo says max addresses instead of mac addresses.
* issue#114: Uncaught Error: Class 'Net_DNS2_Resolver' not found in mactrack_resolver.php
* issue#115: ERROR: 802.1x Address Scanning Function Does Not Exist.
* issue#116: cacti 1.1.38 mactrack 4.2 ED IP ADDRESS - ED DNS Hostname
* issue#117: Juniper EX4200 issues with getJEX_switch_ports
* issue#118: Undefined property: Net_DNS2_RR_CNAME::$ptrdname in file
* issue#117: Juniper EX4200 issues with getJEX_switch_ports
* issue#119: No values for Dot1x and browser hangs
* issue#120: mactrack_import_ouidb.php has incorrect path to function definitions
* issue#128: Maria upgrade 'Error: Index column size too large. The maximum column size is 767 bytes.'
* issue#132: Changing device type sometimes create a duplicate entry
* issue#137: CMDPHP ERROR: A DB Exec Failed!, Error: Duplicate entry '7' for key 'PRIMARY'
* issue#143: mactrack_resolver.php variable vlan_id line 176
* feature: PHP 7.2 compatibility
* feature: Switch port_number to integer type of performance reasons
* feature: Update Net_DNS2 to version 1.5
* feature: Use local DNS to resolve when either the resolver fails or there are no DNS servers listed
* feature: Update Net_DNS2 to version 1.5

--- 4.2 ---

* feature: Basic documentation under github wiki + screenshots
* issue#50: False positive errors in Cacti log relative to 802.1x functions
* issue#52: Issues with paths to icons and pages
* issue#53: Issues with unset $scan_date variable
* issue#54: Resolving SQL errors in mactrack_resolver.php
* issue#57: Correct percentage sign issues in setup.php
* issue#61: Correct issue with function detection in mactrack_scanner.php
* feature: new 802.1x scanning function (for cisco devices).
* feature: new IP Scanning function 'DHCP Snooping' (for cisco devices).
* feature: add port name column to IP Address view
* feature: cacti.pot updated
* feature: Added new TAB View Dot1x Sessions
* feature: Added mactrack.css for every theme.
* issue: Fix OUI Database import was removing existing records when failed.

--- 4.1 ---

* feature: Updates to facilitate i18n by contributors
* issue#25: Unable to remove Site
* issue#34: Ambiguous messages when running the MacTrack poller

--- 4.0 ---

* feature: Cacti 1.0 compatibility
* feature: i18n MacTrack
* feature: interface backgrounds in CSS
* feature: use jQuery exclusively for dom manipulation
* issue#22: Mactrack devices, 'Save' option missing.
* issue#17: MacTrack Show Site SQL Syntax
* issue#16: MacTrack Undefined indexes and offsets
* issue: MacTrack view Interfaces showed wrong color for interfaces UP.
* issue: MacTrack view MACs 'portname' filter option missing.
* feature: Removed deprecated ifInNUcastPkts and IfOutNUcastPkts and replaced by Ifin/OutMulticastPkt and Ifin/OutBroadcastPkt.
* feature: Updated spanish translations

--- 3.0 ---

* bug#0001838: support partitioned tables mac_track_ports
* bug#0001858: No device filter on Graphs tab
* bug#0001873: hook 'mactrack', 'page_head'
* bug#0001865: rescan doesn't work
* bug: don't use htmlspecialchars recursively in forms
* bug: make the device removal a global function
* bug: don't generate replace errors if device has an apostrophe
* bug: reorganize API functions to assist third party integrations
* bug: use qstr instead of addslashes as it's not reliable
* feature: Attempt to kill processes if they have run over their allotted time
* feature: Support new Theme engine

--- 2.9 ---

* bug#0001799: Select all checkbox on Mac Addresses tab not working
* bug#0001723: Can't import devices
* bug#0001751: Multiple ignore ports for Extreme Network switch
* bug#0001777: MacTrack MacAuth Filters not working
* bug#0001779: Site IP Range Report View
* bug#0001841: Mactrack ARP table unreadable
* bug: Saving an edited site redirects to blank page

--- 2.8 ---

* compat: Allow proper navigation text generation
* bug: Guest user could not access site

--- 2.7 ---

* bug#0001742: PHP error () in lib/mactrack_extreme.php
* bug#0001743: DEBUG: Authorized MAC ID: empty
* bug: Correcting SNMPv3 and Cisco support
* bug: Importing OUIDB broken with redefine function error
* bug: Exporting Devices from the Console did not work
* bug: Lastchange was not displaying correctly

--- 2.6 ---

* feature:#0001718: New get_arp_table function for Extreme Networks devices
* bug#0001665: New line missing when printing Cisco device stats
* bug#0001668: Mactrack sometimes shows "No results found" when results are shown
* bug#0001670: spikekill and mactrack JS functions clash stateChanged and getfromserver
* bug#0001677: index initialization errors (courtesy toe_cutter)
* bug#0001677: unintended overwrite of non-synced devices (courtesy toe_cutter)
* bug#0001717: Ip addresses range report a false value
* bug: Undefined index when paging through interfaces
* bug: Graph View still being called for one class of graphs incorrectly
* bug: With Scan Date set to 'All' rows counter was not correct for matches
* bug: When viewing IP's, device filter not operable

--- 2.5 ---

* bug#0001677: Undefined indexes
* bug: Undefined index reports in mactrak_view_graphs.php
* bug: Small visual issue with Site Details
* bug: Interfaces table not being created during upgrade
* feature: Portname search filter courtesy KAA and gthe

--- 2.4 ---

* bug: 0001546: mactrack_view_devices does not display the proper page numbers
* bug: 0001545: mactrack_scanner does not complete successfully for some hosts
* bug: 0001547: mactrack_view_sites does not show page numbers
* bug: 0001548: mactrack_view_macs various issues
* bug: IEEE Database import runs out of memory
* bug: Correct uninitialized error in mactrack_hp.php
* bug: Resolved issue where Vendor Mac was lost during resolver process
* bug: fix syntax of cacti_snmp_* calls
* feature: 0001638: Allow Interface Data to Be "Scanned" on Demand from the WebUI Similar to Scanner
* feature: 0001637: Enable Site Level Scanning Through the UI and Using Ajax
* feature: Adding support for ArpWatch
* feature: Adding Juniper Support
* feature: Support Foundry Dual Mode Ports
* feature: Implement MacWatch in code.  E-Mailing now.
* feature: Adding significant content to the mac_track_interfaces table
* feature: Implement MacAuth functionality and periodic reports
* feature: Implement Interfaces tab to MacTrack
* feature: Aggregated ports patch from Gthe!
* feature: Linux and DLink Scanners from Gthe!
* feature: add all device SNMP options to mac_track_devices
* feature: add full SNMP V3 support
* feature: deprecate readstrings; maintain "SNMP Option Sets" in favour of them
* feature: some Enterasys scanning functions (N7, C2, C3)
* feature: import cacti devices into mac_track_devices (new action hook for host.php)
* feature: optionally sync SNMP settings of mac_track_devices and cacti device
* feature: allow for "connecting" existing mactrack devices to cacti devices
* feature: copy snmp settings from cacti devices to mactrack devices
* feature: Allow mapping of Cacti graphs to MacTrack
* feature: Add columns for AutoNegotiation - Implementation TBD

--- 1.1 ---

* First Official Release

--- 0.1 ---

* Initial Release!  Oh, so long ago

## Changes made in Mactrack plugin by woranhun

###       Fixing bug: mac addresses were not visible under MAC Addresses tab

https://github.com/Cacti/plugin_mactrack/commit/cc681b143cfdd43ec79a800009699308d5832407

The bug occurred when using Juniper EX2200 Switches.

```php
$Xvlanid = substr($num, 0, strpos($num, '.'));
```

was changed to

```php
$Xvlanid = substr($num, strpos($num, '.')+1, strpos($num, '.',1)-1);
```

and

```php
$ifIndex  = @$port_results[$mac_result];
```

was changed to

```php
$ifIndex  = @$port_results[".".strval($mac_result)];
```

in the `lib\mactrack_juniper.php` file.

An extra dot was added to the keys of the port dictionary when it was made from
the OID.

### More bug fixing with Juniper switches

https://github.com/Cacti/plugin_mactrack/commit/f2deee43c1229e5bd3110e19e685153b57bfc76c

Changes are available on the link above.

#### Fixing bug: The MAC addresses had 7 groups instead of 6. They were too
#### long.

Basically the start position of the substring was wrong.

#### Fixing Juniper trunk port counter

When using Juniper switches the trunk counter was not implemented.

```php
	/* get VLAN Trunk status */
	$vlan_trunkstatus = xform_standard_indexed_data('.1.3.6.1.4.1.2636.3.40.1.5.1.7.1.5', $device);
	foreach ($vlan_trunkstatus as $vts) {
		if ($vts == 2) {
			$device['ports_trunk']++;
		}
	}
```

was added to the code.

#### Fixing: port names issue

Changed Juniper port names, port numbers and port descriptions according to
Cisco's equivalent of the same fields in the DB. Port number became Interface
name (e.g. ge-0/0/0.0). Port name became Interface description. Port description
was added to $ifInterfaces. Tested with EX-2200 switches.

#### Interface description are now visible under the interfaces tab and
#### port_name cannot be null.

https://github.com/Cacti/plugin_mactrack/commit/bc5ba709134006488a80b4cf3beae782fd9fbd84

### Juniper port ignore

https://github.com/Cacti/plugin_mactrack/commits/develop (it was not accepted by
the official Cacti repository when the documentation was made.)

Port ignore option was not implemented for Juniper switches.

## Mactrack cheat sheet

### mactrack scanner

Main debugging tool:

-d stands for debug mode.

-id=deviceid selects the device on which the scan will run

The result of the scan will be saved to the **mac_track_temp_ports** table in
mysql. It won't be merged into the **mac_track_ports** table which is used by
Cacti to build the view macs webpage.

```bash
php mactrack_scanner.php -d -id=10
```

### mactrack poller

It runs the SNMP poller on all devices

```bash
php poller_mactrack.php -d -f
```

-d stands for debug mode

-f means force (~ run now, don't wait for the next scheduled scan.)

### Terminated mactrack process

If the poller or the scanner was terminated you should clear the
**mac_track_processes** table by hand.

### Clear mac addresses

To clear the mac addresses from Cacti you should **TRUNCATE** the
**mac_track_ports** table.

### Duplicate device bug

When editing a device from Cacti you should check **mac_track_devices** table.
Sometimes it makes a duplicate entry. Simply delete the old one.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
