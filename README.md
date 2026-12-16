# mactrack

The MacTrack plugin is designed to scan network switches, routers and
intelligent hubs for connected devices, and record their location either based
upon the portname or alias of the switch or hub.  It also attempts to discover
the ip address of the mac address from the routers included in the MacTrack
database.  MacTrack can also use arpwatch to gather IP to MAC address
associations.

MacTrack has the ability to also notify admins or security personnel when the
MAC address of a missing or stolen computer re-appears on the network.  This can
be helpful in recovering lost equipment.  Through MacTrack's interface
monitoring feature, a Network Administrator can get a very good idea of where
utilization is, where there are errors, etc within their network.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_mactrack/blob/develop/INFO) | 5.3 | 1.2.29 |
| [Published v5.3](https://github.com/Cacti/plugin_mactrack/releases/tag/v5.3) | 5.3 | 1.2.29 |
| [Published v5.2.2](https://github.com/Cacti/plugin_mactrack/releases/tag/v5.2.2) | 5.2.2 | 1.2.29 |
| [Published v5.2.1](https://github.com/Cacti/plugin_mactrack/releases/tag/v5.2.1) | 5.2.1 | 1.2.29 |
| [Published v5.2](https://github.com/Cacti/plugin_mactrack/releases/tag/v5.2) | 5.2 | 1.2.29 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/mactrack`**, using the directory
name `mactrack` rather than `plugin_mactrack`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_mactrack/blob/develop/CHANGELOG.md) for the version history.

[All published release notes](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/RELEASE_HISTORY.md)

[Version 5.0 release notes and upgrade guidance](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/RELEASE_NOTES_5.0.md) · [Contributors and change history](https://github.com/Cacti/plugin_mactrack/blob/develop/docs/COMMITS_5.0.md)

## Features

* Scans Devices

* Finds Macs

* Associates Macs with their IP's

* Keeps a Nice Inventory of Port Counts

* Finds Stolen/Lost PC's

* Tells you when someone is connected who shouldn't be

## Prerequisites

Mactrack requires Cacti 1.2.29 or later and PHP 8.2 for its supported runtime and toolchain.

## Installation

Just like any Cacti plugin, untar the package to the Cacti plugins directory
and rename the directory to `mactrack`. Then use Cacti's Plugin Management
interface to install and enable Mactrack.

Net_DNS2 ships with the plugin under `Net/`, so there is nothing else to
install.

### Locks and high availability

MacTrack keeps the work that must not run twice at once (a scan or port table
conversion, partition changes, the aggregated port table rebuild and key repair,
and the Default site setup) in Cacti's process registry where that is safe, and
in `GET_LOCK()` named locks otherwise.  A named lock lives on one database
server, so it is neither shared by the nodes of a Galera cluster or a proxy
that spreads connections over them, nor kept across a failover; it is freed as
soon as its holder's connection closes.  The registry is a table in the Cacti
database, so it is shared by every node once it is InnoDB with a unique key on
the task, but it is only safe across hosts when Cacti records the host of each
row, so that poller maintenance on one host never removes a task another host
still holds (Cacti/cacti#9360).

| Cacti version | Lock used by MacTrack | Safe with |
| --- | --- | --- |
| 1.3.0 and later | The process registry, once the 1.3.0 upgrade has converted the `processes` table | A database cluster and several Cacti hosts |
| 1.2.x, including 1.2.32 | Named locks, until a 1.2.x release records the host of each registry row | One database server |
| 1.2.29 to 1.2.31 | Named locks; converting the `processes` table by hand does not change this | One database server |

With the registry, a lock holder on the same host whose process has ended,
for example after an out-of-memory kill, is retired as soon as the next process
asks for the lock.  A lock held from another host is retired only when it
outlives its timeout, because its process can only be checked on that host.

## Documentation

MacTrack documentation, including setup steps and troubleshooting tips, is
maintained with the rest of the Cacti documentation at
[docs.cacti.net](https://docs.cacti.net/Plugin-Mactrack.md) (source:
[Cacti/documentation](https://github.com/Cacti/documentation/blob/develop/Plugin-Mactrack.md)).

## Workflow

Configure mactrack - Console -> Settings -> Mactrack tab
Add Mactrack Site - Console -> Mactrack -> Sites
Add/import devices - Console -> Mactrack -> Devices -> Add device or Management -> Choose host -> Import into Mactrack Database
Create new or enable prepared Device Types - Console -> Mactrack -> Device Types

## Intropage integration

When the Intropage plugin is installed, MacTrack publishes each MacTrack
Dashboard card as an Intropage panel through Intropage's panel registration
API.  The panels are registered when MacTrack is installed, re-synced on every
poller run (a no-op unless the definitions or the plugin version changed, or a
registration is missing), and withdrawn when MacTrack is uninstalled.  MacTrack
keeps working unchanged when Intropage is absent or disabled.

| Panel id | Title | Width | Site-aware |
| --- | --- | --- | --- |
| `mactrack_fleet_inventory` | Inventory | quarter | yes |
| `mactrack_fleet_device_status` | Device status | quarter | yes |
| `mactrack_fleet_address_totals` | Address and port totals | quarter | yes |
| `mactrack_fleet_settings` | Collection settings | quarter | no |
| `mactrack_fleet_scan_runtimes` | Scan runtimes | quarter | no |
| `mactrack_fleet_table_sizes` | Table sizes | quarter | no |
| `mactrack_fleet_macwatch` | MacWatch activity | quarter | no |
| `mactrack_fleet_vendors` | Vendors | quarter | yes |

Every panel is a per-user panel (`PANEL_USER`) and refreshes every 5 minutes.
Intropage's panel permissions decide who can add it, and each render also
checks the Mactrack Viewer realm (the realm of the MacTrack Dashboard) for the
panel's user, directly or through a user group: a user without it sees a
short grey notice instead of the data.  MacTrack has no per-user device
permissions, so a permitted user sees fleet-wide data, as on the MacTrack
Dashboard.  Earlier versions registered the panels as shared system panels;
on upgrade every user who placed one gets a result row of their own, their
dashboard placements move to it keeping their order and height, and the
shared result (and its cached renders) is removed, so the next poller run
fills each user's panel through the realm check.  If the move cannot finish
(for example a write fails, or Intropage has no placement table), MacTrack
does not record the sync as done and retries the move on the next poller
run.  A panel an
administrator disabled in Intropage stays disabled when MacTrack re-syncs.
Device status raises a red alarm when an enabled device is down or in
error, yellow when one is unknown and green when all are up; the other panels
are informational (grey).

Every panel registers one column wide (`quarter-panel`) at the normal height.
Like Intropage's own panels, a panel shows as many rows as the user's
Intropage "Number of lines" setting allows (5 by default), doubled or tripled
when the user makes the panel taller.  Each table, key/value and bar row
counts as one line.  When the card has more rows, the secondary table is
shortened or left out first, and a final "+N more" line links to the MacTrack
Dashboard.  The MacTrack Dashboard itself always shows every row.

Intropage only loads the shared Card API stylesheet, so each panel's HTML
starts with one `<link>` to `css/intropage.css` (with a `?v=<version>`
cache-buster). That file holds only the `.mtdash*` card-body rules, so it
cannot restyle the rest of the Intropage page.

The MacTrack Dashboard has a multi-select Site filter for Cacti sites (not
MacTrack sites).  A MacTrack device belongs to the Cacti site of the Cacti
device it is linked to (`mac_track_devices.host_id`); devices that are not
linked to a Cacti device, or whose Cacti device has no site, fall under
No Site.  The filter lists All Sites first, then No Site and every Cacti
site.  All Sites cannot be combined with other options: choosing it clears the
sites, choosing a site clears it, and clearing every site selects All Sites
again.  On Cacti versions that ship select2, the filter is Cacti's own
"N Selected" multi-select; on older versions it uses jquery.multiselect.  The
filter is remembered per user.  Collection settings, Scan
runtimes, Table sizes and MacWatch activity are global and ignore it.

Site-aware panels declare a `site` request variable (`type` `numeric_list`
when the installed Intropage supports it, otherwise `string`; default `-1`).
Upgrading Intropage changes the definitions, so the next poller run
re-registers the panels with the new type.  Intropage may pass it to the update function as
`$panel['vars']['site']`, either an array of integers or a comma list:
`-1` or empty means All Sites, `0` means No Site, and a positive number is a
Cacti site id; values can be combined, for example `3,7,0`.

## Command-line scripts

| Script | Purpose |
| --- | --- |
| `cli/upgrade_database.php` | Runs the pending MacTrack database upgrade in the background.  Console pages normally launch it when they detect an upgrade, but it can be run by hand.  Options: `-d`, `--debug` for verbose progress; `-f`, `--force` to run even if another upgrade appears to be registered; `-v`, `--version` and `-h`, `--help` |
| `mactrack_import_ouidb.php` | Imports the IEEE OUI database into the vendor MAC table.  Use `-f=ouifile` to import a manually downloaded file when the system cannot reach the IEEE over http; `-v`, `--version` and `-h`, `--help` are also accepted |
| `cli/upgrade_partitioning.php` | Checks and changes the history partitioning scheme; see below |

## Port, IP and 802.1x history partitioning

MacTrack keeps the MAC address history in `mac_track_ports` and the IP address
history in `mac_track_ips`, and 802.1x events in `mac_track_dot1x`. These tables
are partitioned by scan date (MySQL 8.0+
or MariaDB with the partition plugin), so retention drops whole expired
partitions instead of deleting millions of rows, and a search for one scan reads
one partition. A server without partitioning support keeps unpartitioned tables,
which MacTrack fully supports.

### Setting it up

**New installs** create all three tables weekly partitioned, starting Monday at
00:00 UTC, and the poller's daily maintenance keeps the next two days of
partitions created ahead of collection. Nothing needs to be done.

**Existing installs** keep their tables as they are until you rebuild them. Pick
the size, then run the rebuild once:

1. Open **Console > Settings > Mactrack** and set **Port and IP Address Partition Size**:
   *Weekly* (the default, fewest partitions), *Daily*, *Hourly* or *One per
   Scan* (maintained by the poller; the rebuild script cannot build these two),
   or *Disabled* for unpartitioned tables. It sets the size of the partitions
   created from now on and never rewrites the ones that exist.
2. Set the retention (**Data Retention** for MAC addresses and 802.1x events,
   and **Data Retention IPs** for IP addresses). Partitions older than the retention are dropped by the daily
   maintenance, so with weekly partitions up to one extra week of history can
   stay.
3. Rebuild the existing history to match, either with **MacTrack Utilities >
   Configure Port and IP Address Partitioning** or from the Cacti installation directory:

```sh
php plugins/mactrack/cli/upgrade_partitioning.php
php plugins/mactrack/cli/upgrade_partitioning.php --partition=weekly
php plugins/mactrack/cli/upgrade_partitioning.php --partition=daily --debug
php plugins/mactrack/cli/upgrade_partitioning.php --partition=disabled
```

Run it as the user that runs the Cacti poller, off hours (see below).

### Checking and changing the scheme

`cli/upgrade_partitioning.php` checks all three tables against the scheme and rebuilds
only the ones that have drifted:

- Without `--partition` the scheme is the **Port and IP Address Partition Size** setting. This
  is the command to run after changing the setting, after an upgrade, or from
  time to time to make sure the tables are as they should be.
- With `--partition=daily|weekly|disabled` that scheme is used and saved as the
  **Port and IP Address Partition Size** setting.
- `--debug` prints every scan date copied. `--version` and `--help` print the
  version and the usage (`-v` and `-h` still work).

A table is reported as drifted, and rebuilt, when it is not partitioned, uses the
earlier daily layout, has partitions MacTrack does not recognize, mixes sizes,
keeps rows outside every partition, or is not the selected size. A table that
already follows the scheme is left alone, and the script says so. **View
Partition Status** in the Utilities shows the layout of all three tables, the last
rebuild and the last maintenance.

### What a rebuild does

The tables are rebuilt one after the other, the MAC address table first, with the
same steps for each:

1. The table is renamed to `<table>_rebuild`.
2. The table is created again with the partitions for the retention period and
   the two days kept ahead of collection. History older than the retention
   period is copied into the first partition, which retention drops once it has
   expired, so nothing is lost by the rebuild.
3. Each distinct scan date is copied from the renamed table, oldest first.
4. When every scan date is copied and the row counts match, the renamed table is
   dropped.

### While it runs

Run it off hours: a rebuild needs disk space for a second copy of each table and
its indexes, and a large history can take hours (the run is registered in Cacti's
process registry for 24 hours, so two runs cannot overlap).

- Scheduled scans and the daily database maintenance are paused. If the
  maintenance window passes meanwhile, the poller runs the maintenance as soon as
  the rebuild is over.
- MAC address, IP address and 802.1x searching shows a maintenance-mode message, and its
  results are incomplete until the rebuild has finished.
- Changes to the history are refused with a message until the rebuild has
  finished, including after an interruption: removing devices and sites,
  authorizing and revoking MAC addresses, MacAuth changes, and the Utilities that
  remove scan results, recreate the aggregated data or rebuild the scan dates.
  The background database upgrade waits as well, so nothing is applied to a
  partly copied table.
- The script prints progress at least every 30 seconds. **Process Status** shows
  that MacTrack is repartitioning.

If the run is stopped (Ctrl-C, a reboot, a crash), the renamed table and the partly
filled new table stay as they are, scanning stays paused, and the maintenance
message stays up. Run the same command again to resume from the last scan date
copied. A pending partition exchange or a running database upgrade must finish
first; the script says so and changes nothing.

### Ongoing maintenance

Nothing needs to be scheduled besides the poller. Its daily database maintenance
drops partitions that have expired (their upper bound is older than the
retention), creates the partitions for the next two days (a slot per day, or per
week), and moves any rows that landed outside every partition into a recovery
partition. Retention drops only whole expired partitions, and `Disabled` uses the
unpartitioned retention, which deletes rows. The Utilities page can rebuild and
analyze the newest port partition to reclaim space.

### Troubleshooting

- *"A scan is running"*: run the script again when the poller has finished.
- *Maintenance message does not go away*: a `*_rebuild` table is left; run the
  script again to resume.
- *"The history needs more partitions than the limit"*: choose weekly, or lower
  the retention and run the maintenance first.
- A partitioning failure is recorded in the Cacti log (`MACTRACK`) and under
  **View Partition Status**.

## Ignoring ports while scanning

Ports that carry many MAC addresses, such as uplinks and trunks, can be kept out
of the collected data instead of hidden in the views, which keeps the database
smaller. There are three ways to do it, and a port is ignored when any of them
matches:

- **Ports to Ignore** on a device: an exact list of port names, separated by
  colons, pipes, commas or spaces. With the delimiter setting on Auto Detect,
  names that contain a colon, such as `1:5` on a stacked Extreme switch, work
  when the list is separated by pipes, commas or spaces.
- **Ports to Ignore (Regular Expression)** on a device or a site (Console >
  MacTrack > Devices or Sites).
- **Ports to Ignore While Scanning (Regular Expression)** in Console > Settings
  > MacTrack, for every device.

A regular expression is matched without regard to case against both the port
name and the port alias, for example `(uplink|trunk)` or `^Po[0-9]+$`. The
expression fields are text areas like the device's **Ports to Ignore**: put each
expression on its own line to give several, and a port matching any line is
ignored. Leave it
empty to collect every port. An invalid expression is logged and skipped, so a
typo never stops a scan. The run message of a device shows how many MACs were
skipped, and the new settings apply to new scans only; existing history is not
removed. The global **Ports to Ignore** setting is unrelated: it only filters the
interface list.

## Bugs and Feature Enhancements

Bug and feature enhancements for the Mactrack plugin are handled in GitHub. You
may want try first searching the Cacti forums for a solution before creating an
issue in GitHub.

## Special Thanks

* *Jimmy Conner (cigamit)*

  For bringing the plugin architecture to the world of Cacti and providing
  continual support of my development efforts.

* *Larry Adams (TheWitness)*

  For supporting this monster on his free time even though he no longer works in
  the network space.

* *Reinhard Scheck (gandalf)*

  The European Cacti strongman and Cacti/RRDtool guru.  Thanks for keeping me
  honest.

* *Cacti Users Everywhere*

  For just using Cacti.  Thanks for giving me a hobby to live for.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
