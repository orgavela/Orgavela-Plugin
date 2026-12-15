=== UOP Core ===
Contributors: janjrre
Tags: events, registration, participants, organizations
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.2.0-alpha.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Foundation for organization-owned participant operations.

== Description ==
Development foundation. Product workflows are not available in this alpha.
Requires MySQL 8.0+ or MariaDB 10.11+, InnoDB and utf8mb4.
Deactivation and deletion preserve data. To remove everything the plugin stored, an administrator prepares the full removal on the Plugins page and then deactivates and deletes the plugin within 30 minutes; user accounts are never deleted.
The texts are English; a German translation is included. No external service or telemetry is enabled.

== Installation ==
Install the complete release package (uop-core.zip) and activate it as an administrator.
The database tables are created on activation, never while a visitor loads a page.
After the plugin files were replaced by a newer version, the next administrator page view, WP-CLI call or WP-Cron run brings the database up to date. Until then the plugin does nothing and shows a notice to administrators.
Tools > Site Health shows the installed and the required database version and, after a failure, the step, the reason and the time of the next automatic attempt.

== License ==
The code of UOP Core is licensed under the GNU General Public License, version 2 or (at your option) any later version; see LICENSE.
The package bundles Action Scheduler, which is licensed under version 3 or later. The package as a whole can therefore only be passed on under version 3 or later. Details are in THIRD-PARTY-NOTICES.md.

== Changelog ==
See https://github.com/orgavela/Orgavela-Plugin/blob/main/CHANGELOG.md

== Development ==
Source, specifications and build instructions: https://github.com/orgavela/Orgavela-Plugin
