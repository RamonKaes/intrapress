🇩🇪 [Deutsche Version](LIESMICH.md)

# IntraPress

[![CI](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/RamonKaes/intrapress/actions/workflows/ci.yml)
[![Status: early development](https://img.shields.io/badge/status-early%20development-orange)](#intrapress)
[![WordPress 6.7+](https://img.shields.io/badge/WordPress-6.7%2B-21759b?logo=wordpress&logoColor=white)](#requirements)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4?logo=php&logoColor=white)](#requirements)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-2a5ea7)](phpstan.neon.dist)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

IntraPress turns WordPress into an intranet in which everyone sees exactly the content of their locations, departments and committees.

> **Status:** early development. Version 0.1.0 is the foundation, with locations, regions, departments, positions, assignments of people, roles with rights in an area, rules for audiences, and an audit log of rights. Contents that use these rules are not there yet. IntraPress is a working title.

## Requirements

- WordPress 6.7 or newer
- PHP 8.3 or newer

That is all you need to use IntraPress. Only if you want to work on its code, you also need:

- Composer for the coding standards, PHPStan and the unit tests
- Node.js 22.13 or newer and Docker for the integration tests and Plugin Check, which run in [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/), the official test environment of WordPress

## Installation

Put this folder into `wp-content/plugins/` under the name `intrapress` and activate the plugin:

```bash
wp plugin activate intrapress
```

## Updating, deactivating and deleting

After an update IntraPress brings its tables up to date with the next page view. Deactivating it deletes nothing.

Deleting the plugin keeps the data as well, although WordPress announces that it deletes "files and data": install it again and everything is back. The data goes only if you tick **Delete all data when the plugin is deleted** under **Settings > IntraPress** before. That cannot be undone. Only users who may delete plugins can choose it; on a multisite these are the network administrators, for each site.

What is stored where is described in [docs/data-model.md](docs/data-model.md).

## Locations and regions

Under **Organization > Locations**, intranet administrators enter the places at which people work, with address, country, time zone and languages. One of them can be the headquarters. **Regions** group them, for example by country or sales area. Only they change the time zone, because it says when roles and assignments at the location begin and end. A location to which people were ever assigned, for which somebody ever had a role, at which a department exists or for which a content is meant, can be moved to the Trash but not deleted permanently, so that it can still be said who worked where. More in [docs/locations.md](docs/locations.md).

The names of countries and languages come from the PHP extension `intl`, which WordPress recommends as well. Without it you see codes such as `DE`.

## Departments and positions

Under **Organization > Departments**, intranet administrators enter the divisions of the organization, with sub-departments. Each department exists at one location, at several or at all. A local team such as Sales in Hamburg is no department of its own, but the department Sales together with the location Hamburg. **Positions** are what people are in a department, such as team lead. A role can come with a position. One to which people were ever assigned or for which a content is meant cannot be deleted, but archived. More in [docs/departments.md](docs/departments.md).

## Assignments

Under **Organization > Assignments**, intranet administrators and human resources say who works in which department, at which location and in which position, from when to when. Somebody can have several assignments at the same time, such as Team Lead in Sales in Hamburg and Deputy in Sales in Munich, and one of them is the main task. You can enter a transfer in advance: the old assignment ends on the day before the new one begins, and stays readable. The days hold by the time zone of the location. Team leads and heads of departments see and assign the people in their own area, and learn nothing about assignments elsewhere. Everybody sees their own assignments in their profile; those of others need a role. They are deleted together with the account. More in [docs/assignments.md](docs/assignments.md).

## Roles and rights

What somebody may do in the intranet is said by roles such as Editor, Head of Department or Auditor. A role holds in an area, from a first day to a last day or an open end: Anna can be Team Lead of Sales in Hamburg until the end of the year and have no rights in Munich. Roles add up, and nothing is allowed without one. They are separate from the roles of WordPress, which know neither areas nor days. A role for a department also holds for its sub-departments, unless you switch that off for the department.

There are two ways to get a role:

- **Granted by somebody.** Under **Organization > Granted Roles**, intranet administrators grant every role. The head of a department grants Editor and Team Lead in the department, the head of a location Editor at the location. Nobody can give more than they have the right to give, for longer than their own role lasts, or to themselves.
- **By a position.** Choose under **Organization > Positions** which role comes with a position. Whoever is assigned in it gets the role as soon as somebody who may grant it has confirmed it under **Organization > Roles by Position**. So human resources can assign people without handing out rights. The role ends with the assignment.

When you activate the plugin or update from a version without roles, everybody who manages the site becomes intranet administrator. The last one cannot be deleted. Who becomes administrator of WordPress later is not intranet administrator by that, but can take the role under **Settings > IntraPress**, with an entry in the audit log. If nobody can sign in as intranet administrator any more, [this is the way back](docs/permissions.md#locked-out). More in [docs/permissions.md](docs/permissions.md).

## Audiences

An audience says for whom a content is meant: the whole organization, a department with or without its sub-departments, a location, a position, or several of these together, such as Sales in Hamburg. A content can have several such rules, and one of them is enough. Without a rule it is for nobody. Who changes department or location gets the contents of the new place on that day, and no longer those of the old one. Authors choose from the areas for which they may write, and see how many people that reaches.

Regions can be an audience as well. Switch that on under **Settings > IntraPress**. More in [docs/audiences.md](docs/audiences.md).

A content is seen by its audience, by whoever wrote it, and by those with a right for all areas it names, such as the head of the department. For everybody else it does not exist: it is in no list, search, number, feed, menu or answer of the REST API, and its address says "not found". That holds for administrators of WordPress as well, and what is meant for a committee is closed to intranet administrators too. The files of a content stay closed when it is deleted. A test asks on every way WordPress has, with and without the content, and expects the same answer. What a plugin cannot prevent, and what a theme has to do, stands in [docs/visibility.md](docs/visibility.md).

## News

Under **News**, people write messages for their area: a head of department for the department, human resources for everybody. Each item names a sender, such as "Sales, Hamburg", which everybody reads who gets it, and an audience. Nothing goes live without both, on no way WordPress has, and whoever publishes needs the right for both. An item can be urgent until its end, or pinned; these stand first in the lists. After its end it is in no list any more, but its audience still finds it by search and by its address. Its address has a number and not the title, since addresses end up in logs. A site can sort its news into channels, such as a staff magazine; that is off at first. For pages there are four lists, based on the block Query Loop: urgent, for everybody, for the own area and of a channel, and the shortcode `[intrapress_news]` for the classic editor. Every item shows its sender, whatever the theme. More in [docs/news.md](docs/news.md).

News can be switched off under **Settings > IntraPress**. Nothing is deleted by that, see [docs/modules.md](docs/modules.md).

## Audit log

Under **Tools > Audit Log**, intranet administrators and auditors see who gave or took which role or capability, added or deleted a location, department or position, moved a department, changed an assignment, an audience, a region, a time zone or a setting, confirmed a role by position or took the role of the intranet administrator, and when. Reading is never recorded, nor are IP addresses or browsers. Entries are deleted after a year; you can choose another period under **Settings > IntraPress**. More in [docs/audit-log.md](docs/audit-log.md).

## Languages

The source is in English, and a German translation (informal "du") comes with the plugin. The admin speaks the language in the profile of each user, or that of the site if none is chosen there. Formal, Austrian and Swiss German get the same translation. A language has to be installed in WordPress before it can be chosen: an administrator does that under **Settings > General > Site Language**, or with `wp language core install de_DE`.

## Structure

| Path | Content |
| --- | --- |
| `intrapress.php` | Plugin header, constants and start |
| `uninstall.php` | Runs when the plugin is deleted |
| `includes/` | Classes in the namespace `IntraPress` |
| `blocks/` | Definitions of the blocks, one `block.json` each |
| `assets/` | Scripts for the browser, without a build step |
| `languages/` | Translations, written by `npm run i18n` |
| `docs/` | [Data model](docs/data-model.md), [locations](docs/locations.md), [departments](docs/departments.md), [assignments](docs/assignments.md), [permissions](docs/permissions.md), [audiences](docs/audiences.md), [modules](docs/modules.md), [news](docs/news.md), [info pages](docs/info-pages.md), [who sees a content](docs/visibility.md), [audit log](docs/audit-log.md), [hooks](docs/hooks.md) and the [review matrix](docs/review.md) |
| `tests/support/` | Shared code of the guards |
| `tests/unit/` | Tests without WordPress |
| `tests/integration/` | Tests with the WordPress test suite |
| `tests/measure/` | Measurement of the tables against the structures of WordPress |
| `.github/workflows/` | Continuous integration |

The autoloader follows the WordPress file names: `IntraPress\Audience\Rule_Type` is in `includes/audience/enum-rule-type.php`.

## Hooks

The hooks for other plugins are described in [docs/hooks.md](docs/hooks.md).

## Development

```bash
composer install
npm install
```

| Command | Purpose |
| --- | --- |
| `composer lint` | WordPress Coding Standards and PHP compatibility |
| `composer lint:fix` | Fix what can be fixed automatically |
| `composer analyse` | PHPStan at the strictest level |
| `composer test:unit` | Unit tests |
| `npm run test:js` | Tests for the scripts of the editor, with Node alone |
| `npm run env:start` | Start the development site (http://localhost:8890) and the test site (http://localhost:8891) |
| `npm run test:php` | Integration tests; they reset the database of the test site. The leak test takes some minutes of it, `-- --exclude-group leak,ms-required` leaves it out while you work. With `INTRAPRESS_LEAK_TEST=all` in the environment of PHPUnit everybody asks on every way, which takes about half as long again |
| `npm run test:php:multisite` | Integration tests on a multisite, without the leak test with `-- --exclude-group leak,ms-excluded` |
| `npm run plugin-check` | Plugin Check on the release archive of the last commit |
| `npm run i18n` | Update the translation files in `languages` after texts have changed. Then translate what is new in the PO file and run it again. |
| `npm run measure` | Compare tables with the structures of WordPress on the development site, about two minutes; see [docs/data-model.md](docs/data-model.md#measurement) |
| `npm run measure:audit-log` | The same for the audit log, about three minutes with `-- 100000 1000000` |
| `npm run measure:assignments` | Ask who works where with 5,000 people, less than a minute |
| `npm run measure:grants` | Compare ways to store the granted roles, about two minutes with `-- 2000 20000` |
| `npm run measure:audiences` | Ask who sees what with 50,000 contents, about eight minutes |
| `npm run env:stop` | Stop both sites |

## Help and contributing

| Topic | Place |
| --- | --- |
| Discuss features, ask questions | [easyq.info](https://easyq.info/ask) |
| Report a bug | [GitHub issues](https://github.com/RamonKaes/intrapress/issues/new/choose) |
| Report a vulnerability | Privately, see [SECURITY.md](SECURITY.md) |
| Contribute code | [CONTRIBUTING.md](CONTRIBUTING.md) |

Everyone who takes part follows the [code of conduct](CODE_OF_CONDUCT.md).

## License

[GPL-2.0-or-later](LICENSE)
