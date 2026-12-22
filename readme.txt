=== IntraPress ===
Contributors: ramon-kaes
Tags: intranet, employees, departments, locations, permissions
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An intranet in which everyone sees exactly the content of their locations, departments and committees.

== Description ==

IntraPress is in early development. This version is the foundation. Administrators can enter locations, with address, country, time zone and languages, and group them into regions. An audit log shows who gave or took which role, and when. It does not record what anyone reads.

The goal is an intranet for organizations with one or many locations that keep their data on their own site: news, people, documents and emergency information, each shown to the audience it is meant for.

IntraPress makes no requests to external services and does not track anyone.

== Frequently Asked Questions ==

= Does deleting the plugin delete my data? =

No. Everything stays, so that you can install IntraPress again, unless you set the option `intrapress_delete_data_on_uninstall` to `1` before. On a multisite each site decides for itself.

== Changelog ==

= 0.1.0 =
* Foundation of the plugin.
* Locations and regions.
* Audit log of roles and settings.
