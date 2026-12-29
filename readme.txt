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

IntraPress is in early development. This version is the foundation. Intranet administrators can enter locations, with address, country, time zone and languages, mark one as the headquarters and group them into regions, and departments with sub-departments and positions. They assign people to them, from a first to a last day. Heads of departments and team leads see and assign those in their own area, and everybody sees their own assignments in their profile. Roles give people rights in an area, such as a department at one location, from a first to a last day. Intranet administrators grant them, and heads of departments and locations some of them in their own area. A role can also come with a position; it holds once somebody who may grant it has confirmed it. News are written in the name of an area and reach only those they are meant for, such as Sales in Hamburg. An audit log shows who gave or took which role, and when. It does not record what anyone reads.

The goal is an intranet for organizations with one or many locations that keep their data on their own site: news, people, documents and emergency information, each shown to the audience it is meant for.

IntraPress makes no requests to external services and does not track anyone.

== Frequently Asked Questions ==

= Does deleting the plugin delete my data? =

No. Everything stays, so that you can install IntraPress again, unless you choose under Settings > IntraPress that the data is deleted with the plugin. Only users who may delete plugins can choose it. On a multisite it is chosen for each site.

== Changelog ==

= 0.1.0 =
* Foundation of the plugin.
* Locations and regions.
* Departments and positions.
* Assignments of people.
* Roles with rights in an area, granted by hand or by position.
* Rules for the audience of contents, and a field to choose it.
* Contents exist only for their audience, their author and those with a right for them, on every way WordPress has.
* News with a sender, an audience, urgent, pinned and an end.
* Lists of news for pages, as blocks and as a shortcode: urgent, for everybody, for the own area, and of a channel.
* Audit log of roles, audiences and settings.
* German translation.
