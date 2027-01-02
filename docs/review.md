# Review matrix

This document says what is checked, by which test, and what is still open. It does not say
that IntraPress is free of errors; no review can.

## How to read it

Rows are the **entries**: every place where something from outside reaches the plugin, or
where the plugin shows something. Columns are the **questions** each entry has to answer.

| Cell | Meaning |
| --- | --- |
| ✓ | A test holds the whole entry, the allowed and the refused case. It is named below. |
| partly | A test holds a part. What is missing is named below. |
| open | The entry exists and nobody has checked this. |
| – | Does not apply, with the reason below. |
| *step n* | The entry does not exist yet; it comes with this step of the build order. |

Rules:

1. A ✓ needs a guard that takes its set from the plugin: routes from the server, types from
   WordPress, files from the source. A test with a list of examples is `partly`.
2. Every guard has been seen red: the checked line removed, the guard red, the file restored.
3. Every guard names what it does not see.
4. A finding first answers why no guard saw it. The guard is improved before the code.
5. A new guard needs a real defect it would have caught.

## Questions

| Question | Meaning |
| --- | --- |
| Audience | Can people outside the audience learn that the content exists, also from counts, page numbers, errors and response times? |
| Rights | Each role, each scope, expired and future grants: allowed **and** refused? |
| Input | Array instead of text, missing, too long, not UTF-8, huge numbers? |
| At once | Two tabs, a double click, two people on the same row? |
| Volume | Does the number of queries stay the same with more entries? |
| State | Deleted, expired, already done, a stale tab? |
| Failure | The right status, a clear message, and does the typed text stay? |
| Display | Block and classic themes, 320 pixels, keyboard, screen reader, right to left? |
| Multisite | Each site on its own, new and deleted sites, super admins? |
| Core | Is it done as WordPress does it, and is the counterpart named? |

## Where the tests run

The continuous integration runs the integration tests, on a single site and on a network, with the
latest WordPress on PHP 8.3 to 8.5 and the latest MariaDB with long support, on MySQL 8.4, and with
WordPress 6.7, PHP 8.3 and MariaDB 5.5, the oldest combination. The unit tests run on PHP 8.3 to 8.6.

The leak test takes most of the time, and as long again for each content type. In the continuous integration it asks for info
pages and for news in two processes with a database each, beside all other tests: `tests/in-parts.sh`.

The integration tests run in random order. After each one `Clean_State` brings back what a request keeps in its memory and the
database cannot roll back, such as the lock, the roles of WordPress, and the types and blocks that are registered. So a test that
switches a module off needs no `tear_down()` for it. `CleanStateTest` holds types and blocks: if one stayed as a test has left it,
another test would be red, and only in some orders. Until the cross-check after step 8 one of about ten runs on a network was red
without a reason in the code. To repeat an order, take the seed from its output: `--random-order-seed`.

## Matrix

| Entry | Audience | Rights | Input | At once | Volume | State | Failure | Display | Multisite | Core |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Source files | – | ✓ | – | – | – | – | – | – | – | ✓ |
| Hooks for others | – | – | – | – | – | – | – | – | – | ✓ |
| Requests to other servers | – | ✓ | – | – | – | – | – | – | – | – |
| Translations | – | – | – | – | – | – | – | partly | – | ✓ |
| Tables, install, upgrade, uninstall | – | ✓ | partly | partly | partly | ✓ | partly | – | partly | ✓ |
| Audit log | – | – | partly | partly | partly | partly | partly | – | ✓ | ✓ |
| REST API | ✓ | ✓ | ✓ | partly | partly | partly | partly | – | partly | ✓ |
| Post types and taxonomies | partly | ✓ | ✓ | partly | partly | ✓ | partly | partly | partly | ✓ |
| Assignments | partly | ✓ | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Permissions | partly | ✓ | partly | partly | partly | partly | partly | – | ✓ | ✓ |
| Audiences | partly | ✓ | partly | partly | partly | partly | partly | partly | partly | ✓ |
| News | ✓ | partly | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Info pages | ✓ | partly | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Switches for modules | ✓ | ✓ | ✓ | ✓ | – | ✓ | – | partly | partly | ✓ |
| Admin screens | partly | ✓ | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Actions of `admin-post.php` | – | ✓ | – | partly | – | ✓ | ✓ | – | ✓ | ✓ |
| Ways to a content | ✓ | partly | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Contents below others | ✓ | partly | partly | ✓ | partly | partly | partly | partly | partly | ✓ |
| Files | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* |
| Emails | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* |

An entry that fits no row is a new row.

## What holds the cells

- **Source files:** `SourceGuardTest` finds files that run when requested directly (Rights) and
  declarations without `@since` (Core), and `PrivateNamesTest` functions and classes that WordPress marks with `@access private`, by the source of the version the tests run with. Not seen: a private method of a class that is not marked itself, and a name that is put together. The rest of the coding standards is held by
  `composer lint` and `composer analyse`. The other questions do not apply to a file as such.
- **Hooks for others:** `SourceGuardTest` finds callbacks nobody can remove, and hooks that are
  not documented where they fire or in [hooks.md](hooks.md). The only hook hands on no value, so
  there is nothing yet that could be wrong in it.
- **Requests to other servers:** `SourceGuardTest`. There are none, so no other question applies.
- **Translations:** files that come with the plugin, so only two questions apply.
  - Display: `TranslationGuardTest` takes the texts from the source and holds that each is translated, with the same
    placeholders and all plural forms, and that none is left over. `TranslationsTest` has the language in the profile of
    the user, the forms of German, and languages without a translation. Missing: whether a translation is right and
    fits into its place, and a language from right to left.
    The texts of a script are in a file of their own for each language: the same guard holds that each script has one, with all its texts.
  - Core: WordPress loads the files just in time by `Domain Path`, and through the filter `lang_dir_for_domain` before
    version 6.8. Language packs of translate.wordpress.org come first.
- **Tables, install, upgrade, uninstall:** What is stored where, and the counterpart in WordPress
  for each event, stands in [data-model.md](data-model.md).
  - Audience, Display: it shows nothing.
  - Rights: WordPress checks who may activate and delete plugins and sites. `LastAdministratorTest` holds that an upgrade and an
    activation make those who manage the site intranet administrators, and nobody if there is one. Whether the data goes with the plugin is
    chosen by who may delete plugins: `SettingsScreenTest` has administrators with and without that right, those of
    a site in a network, and the REST API, which does not know the setting.
  - Input: `UninstallGuardTest` stores values that are no choice, and nothing is deleted; `SettingsScreenTest` that
    only a clear yes is stored as one. Missing:
    malformed values of the other options.
  - At once: `InstallerTest` holds the lock and the second look at the version. Twenty requests at
    the same time to a site without tables were tried by hand, three times, without an error.
    Missing: two requests that take over the same dead lock both upgrade, a weakness of
    `WP_Upgrader::create_lock()`. dbDelta() can be repeated; later changes of rows have to be as
    well.
  - Volume: `InstallerTest` holds that a current site costs nothing, `NetworkTest` that an
    activation does not walk through the network. The audience query was measured with 50,000 and
    100,000 contents. Missing: the uninstall visits all sites with tables in one request; if that
    takes too long, deleting the plugin again goes on. Not tried with thousands of sites.
  - State: `SchemaGuardTest` takes each older version from `tests/fixtures/schema.php`, compares
    the result with a new installation and holds that every row is still there, `DataModelGuardTest` refuses a changed table without a new
    version. `InstallerTest` has the failed upgrade, the dead lock and the way back to older code.
    `UninstallGuardTest` takes tables, options, user meta and events from the plugin, and types, taxonomies and their
    fields from WordPress: all gone if chosen, also what is in use, all there otherwise.
  - Failure: `InstallerTest` holds that a failed upgrade is not recorded as done and is tried
    again. Missing: nobody is told; the error stands in the log of the server only.
  - Multisite: `NetworkTest` has new sites, deleted sites with and without the plugin loaded, a live
    site that the database or the object cache does not find for a moment, and an uninstall in which
    only some sites chose to delete or have the plugin. Missing: several networks in one
    installation.
  - Core: `DataModelGuardTest` holds that the document names every table, column and option,
    `ContentTypeGuardTest` that the options and user metas WordPress makes from the name of a type are in the lists of the
    uninstall, and `SourceGuardTest` that no option is stored outside of the list the uninstall uses.
- **Audit log:** What is recorded, by whom it is read and why it is built this way, stands in
  [audit-log.md](audit-log.md). This row is the writing, the deletion and the privacy tools.
  - Audience, Rights, Display: it has no way in and shows nothing of its own; see the REST API and
    the admin screens. WordPress checks who may use the privacy tools.
  - Input: `AuditLogTest` hands `Log::record()` undeclared fields, wrong types, and roles that are
    too long or not UTF-8. `RetentionTest` and `AuditPrivacyTest` have broken values of the options
    and of the lists of other plugins. Examples, therefore `partly`.
  - At once: an entry is one statement, and deleting twice deletes nothing more. The processes of `ParallelTest` write entries
    at the same time, but no test reads them.
  - Volume: measured with 100,000 and 1,000,000 entries, see
    [data-model.md](data-model.md#the-audit-log). `RetentionTest` holds the batches and that a run
    ends in time. Missing: a real run over many entries that are over at once.
  - State: `AuditLogTest` has a site without the table and a change without a difference,
    `WordPressChangesTest` deleted users, single capabilities given and denied, and changed, new and deleted roles of WordPress,
    `AuditQueryTest` entries that are over and an ID that was
    given again. `AssignmentsTest` has the entries of each way to change an assignment, `GrantsTest` those of a granted role,
    `RolesByPositionTest` those of each decision about a role by position, `AdministratorOfferTest` that of somebody who takes the role of the
    administrator.
    That fifty capabilities with long names in another script did not fit into the column, so that the entry was lost, was a finding of step 8.
    `AuditLogScreenTest` holds that the entries about a content for a committee or by one say nothing of its rules and its sender, whichever of the two is changed.
    `TimeZoneLogTest` has each change of the time zone of a location and of the site, by which roles begin and end; that it had no entry was
    one of the cross-check of step 9.
    Missing: a guard that finds a change of rights without an entry. The only two ways to change them are the editors of the
    assignments and of the granted roles; that nothing else writes into these tables is held by reading the code only.
  - Failure: `AuditLogTest` holds that the change stays and that the loss is noted, also while the
    table is missing after a failed upgrade. `AuditPrivacyTest` holds that an export or an erasure
    stops if the log cannot be read. Missing: a failed
    deletion is in the log of the server only, and is tried again a day later.
  - Multisite: `WordPressChangesTest`, `RetentionTest` and `UninstallGuardTest` have a log, a period
    and an uninstall for each site, roles that are given on another site than that of the request, and
    super admins in the log of the main site.
  - Core: roles are recorded on the hooks of WordPress, the values in the table are held by
    `DataModelGuardTest`, and `AuditLogTest` that each key fits its column and has a label.
- **REST API:** `RestGuardTest` takes the routes of all versions, their parameters and their schemas
  from the server: those of the audit log, of locations with their revisions, of regions, departments, positions, assignments, granted roles
  and roles by position, with an object behind each. What a request changes is taken back before the next. It does not see `admin-ajax.php`,
  which the plugin does not use, and `admin-post.php`, which has a row of its own.
  - Audience: no route answers a visitor, not even with a count, and no refusal tells whether an
    object exists, or that it is in use. The audit log has no audience but its readers. `AuditQueryTest` holds that a search tells nothing about the addresses of people
    the reader may not list, nor how many of them there are on other sites. `RolesControllerTest` holds that a role in a committee, or one the
    plugin does not know, does not exist for anybody but the person who has it. Contents have a row of
    their own, see the ways to a content. `AssignmentListsTest` asks the list of assignments with each value of each of its parameters as somebody who may see some areas only, first with nobody outside of
    them and then with many: status, headers and data are the same. A new parameter is red until it is asked about there.
  - Rights: each role of the intranet, in an area that has the object and in another one, is let through or refused as the guard has
    it written down, and nobody is let through without a role; a new route without such a line is red. The guard showed that the head of a
    location was refused the revisions of it. That a right is missing and that the rights cannot be read have different answers. That the route
    to grant a role was not there at all was found by this guard in step 9. `RolesControllerTest` has each way to give more than one may.
  - Input: wrong types, missing, too long, not UTF-8 and huge values, in parameters and in the path,
    neither fail nor cause an error of the database.
  - At once: `ParallelTest` holds that a department is not added, moved or deleted while somebody else has the lock, and that the
    answer is 503. That a move answered 200 and kept the old parent was a finding of step 6. Missing: as in WordPress,
    the later of two changes wins without a word. Not for a role: `RolesControllerTest` holds that days which somebody else has changed in
    the meantime are not overwritten.
  - Volume: `AuditLogControllerTest` and `LocationsControllerTest` count queries with more entries,
    `DepartmentsControllerTest` with 200 departments on three levels and 5,000 people.
    WordPress asks for the revisions of each location in a list one by one, as for posts. Missing: a guard
    for all routes.
  - State: `AuditLogControllerTest` has entries that are over and deleted accounts,
    `LocationsControllerTest` a location that is in use, in the Trash or gone, `DepartmentsControllerTest` departments and
    positions that are in use or gone, and a parent below the department itself.
  - Failure: refused values have a status and a reason, and a route that hides that the tables of the
    plugin cannot be read is red, whether the rights are known already or cannot be read either. Missing: a search for people whose own query fails finds nobody.
  - Display: it shows nothing.
  - Multisite: the suite runs on a network as well; `AuditQueryTest` and `WordPressChangesTest` hold
    that a site reads its own log. Missing: a guard that asks each route on two sites.
  - Core: routes without a schema, a description, a permission check or a true answer to their own
    schema, in each context they offer, are red. The routes of all types are the controllers of
    WordPress.
- **Post types and taxonomies:** locations and regions, departments and positions; the rules stand in
  [locations.md](locations.md) and [departments.md](departments.md).
  `ContentTypeGuardTest` takes the types and their fields from WordPress and puts words into them that
  stand nowhere else.
  - Audience: a visitor, a subscriber, an editor and an administrator of WordPress without a role in the intranet find none of the words, neither in the front end by ID,
    name, type, author, archive, preview, search or feed, nor in any REST route of any plugin, a sitemap, an embed, the links
    of the editor, XML-RPC, a block that takes the name of a type or an ID, on its own and in each block that renders those in it in a way of its own, a widget, the Customizer, nor a query for terms that names no taxonomy. The blocks were a finding of step 5: Tag Cloud,
    Terms List and Terms Query showed the regions of step 4 to visitors, and the audit did not look at blocks. Step 12 found the rest of this list: the audit had put only the names of types into blocks, had them stand on their own, and never asked as an administrator, so it did not see
    Terms Query without a taxonomy, blocks in a menu or a group of widgets, the block Navigation with the ID of a content or a location, the widget Tag Cloud and the search for menus in the Customizer. While the plugin is off, WordPress decides alone; `ContentTypeGuardTest` names what it shows then to whom, see [locations.md](locations.md). Visitors can see the names of the
    types in `/wp/v2/types`, as those of WordPress. Not seen: `admin-ajax.php` except for menus, response times, themes and other plugins that name a taxonomy or a type and
    query without asking for rights.
  - Rights: types with the rights of posts or outside of `intrapress/v1` are red. `PermissionsTest` asks every right of WordPress and
    of the plugin for a location, a department, a region and a position. `LocationsControllerTest`, `LocationsScreenTest`, `DepartmentsControllerTest`
    and `DepartmentsScreenTest` have a head who changes their own and no other one, not its status, regions, parent or inheritance either, also not with
    `wp_update_post()` and `wp_update_term()`. `TimeZoneRightTest` has the time zone, which is not theirs to change since step 9, on each way WordPress has:
    form, REST API, XML-RPC, post meta, and an earlier revision, whose metas WordPress restores without asking for a right.
    `RolesByPositionTest` and `RolesScreenTest` hold that only those who manage positions choose the role of one. That a field was allowed for whoever is logged in and not for the person who was asked about was a finding of step 8.
    That a head could write the Trash into the form as a status, bring a location back from it, and take its regions away was one of the
    cross-check after it: the tests had only tried to publish, to withdraw and to add.
    That a Head of Department got the form of their department and was refused when saving it was a finding of the handbook, on 2026-12-27: `DepartmentsScreenTest` had fired the hooks of `edit-tags.php`
    by itself and never ran the checks of that file. `TermFormTest` runs `term.php` and `edit-tags.php` themselves. It takes the taxonomies and roles from the plugin and holds that whoever gets a form can
    save it, and nobody else; and it has 16 other requests of a head to that file, such as the list, another department, a new one, a deletion and a filter in the address, which stay closed.
    That a head who got the address of the form from the list was led back to that list after saving, and refused, was another finding of the handbook. The same guard asks for the link for each role.
    Not seen: the beginning of `admin.php` with the login and the menu. `ContentTypeGuardTest` takes each registered field that refuses somebody and asks as an administrator of a network, whom WordPress otherwise lets do everything: such a one could read and delete the fields of news and info pages with XML-RPC until 2027-01-01. It also sends each field of a department, a region and a position by XML-RPC, as a head, an editor and an administrator, on their own term and by the number of another one. There WordPress does not say which field it means, so until then a Head of Department could change the inheritance and the role of a position; the reading after the change found that, as the first guard always named the field. Not seen: fields of accounts, and other plugins that write fields by their number.
  - Input: one rule for each field, `Field::normalize()` and `Department_Field::normalize()`. `LocationsTest` and
    `DepartmentsTest` hold it for wrong types, unknown, too
    long and not UTF-8, and that everything offered is accepted; `RestGuardTest` tries every parameter.
  - At once: `ParallelTest` starts real processes: an assignment that is added in the moment in which its location, department or
    position is deleted, a department that is put below another one in the moment in which that is deleted, and moves at once
    that would make a loop. Without the lock each of them went wrong. WordPress warns if somebody else has the form of a location open. It does not for
    terms: the later of two changes wins. Missing: a location that goes to the Trash, a department that is archived or taken off a
    location in the moment in which somebody is assigned; the assignment then stays, as one from before would.
    The headquarters is a single option: there are never two, and the later choice wins. Missing: a location that goes to the Trash
    in the moment in which it is chosen; there is no headquarters then.
  - Volume: list and REST API are counted with 54 locations, and with 200 departments on three levels and 5,000 people.
    Missing: more locations than that, and the Trash, which asks for
    each of its locations whether it is in use.
  - State: `GrantsTest` holds that a location or department with a role stays, also if the role is over. `TermFormTest` has the form of a department that is still open when the role of the head has ended.
    `LocationsTest` has drafts, the Trash and back, a location in use, also if that is over, the
    daily deletion, and the deleted account of whoever added it. The log is held against each of these changes.
    `HeadquartersTest` has the headquarters, which cannot go, and an option that names no location.
    `DepartmentsTest` has departments with sub-departments, positions and departments in use, also if that is over, a list that is
    out of date, and broken stored values.
  - Failure: if the database does not answer, nothing is deleted. Missing: WordPress does not notice a post meta or term meta that could
    not be stored.
  - Display: see the admin screens. `ContentTypeGuardTest` holds that each type with custom fields has the messages of WordPress for one that was changed or deleted in the classic editor.
  - Multisite: the suite runs on a network, `UninstallGuardTest` for a site of its own. Each site has its own
    locations. Missing: a test that looks for those of another site.
  - Core: post type, taxonomy, registered post meta, revisions and meta capabilities of WordPress.
    `ContentTypeGuardTest` holds that each type and field is documented.
- **Assignments:** the rules, the questions about them, their upkeep and the privacy tools; what they do stands in
  [assignments.md](assignments.md). Their routes are held by the guard of the REST API as well, their screens by that of the
  menu.
  - Audience: `AssignmentsControllerTest` and `AssignmentsScreenTest` hold that everybody reads their own, and learns nothing of those
    of others, not even whether one exists. `AssignmentListsTest` holds what heads and team leads get: for each role in each area, with and without a filter, the list and its numbers have exactly the
    assignments the core of the permissions lets them read; and no answer of the screen or the REST API differs because of somebody outside of the areas, whatever the address asks for. The main task is told only to
    those who may see all assignments of the person, a name behind an ID only if the person is in the list. `Query` has no answer without areas. `People` asks for no rights; who calls it has to. Missing:
    a guard that finds a caller that does not. What the number of people behind an audience tells stands in the row of the audiences.
  - Rights: `RestGuardTest` asks each route for each role, and `AssignmentsScreenTest` each form, without the right and without the nonce, and what a
    Team Lead gets to see who assigns in their team only.
    `AssignmentsControllerTest` has every way out of an area and into it, with the right for one side and for both, and an assignment that
    somebody moves between the check and the change. That the new place was not asked for was a gap of step 6; `SourceGuardTest` finds
    every change of an assignment, a role or a confirmation that does not hand the question over, in all files, and has the list of those by
    the system. It does not see whether the question is the right one.
  - Input: `Rules::values()` is the one way in. `AssignmentsTest` has wrong types, days that do not exist, and values that are too
    large, `RestGuardTest` every parameter, `AssignmentsScreenTest` the fields of the form. That a last day that is not
    UTF-8 became an open end was a finding of step 6. Examples, therefore `partly`.
  - At once: `ParallelTest` starts up to eight processes at the same moment: two main locations, two marks, a double click on
    "Transfer", an account that is deleted, a lock whose request died, and one that somebody keeps. Each was red without the lock.
    A role that is confirmed while the person is moved to another department holds for neither: without the lock the person was back in the old one.
    That many requests which add and delete the same row are a deadlock for InnoDB was a finding of the same test. `AssignmentsScreenTest`
    has the form that is open in two tabs. Missing: a cluster of databases, and a request that lives longer than the minute after
    which its lock passes on.
  - Volume: measured with 5,000 people, 200 departments and 50 locations, see
    [data-model.md](data-model.md#assignments). Tests count the queries of each question, of the list, the profile, the list of users and the
    REST API, of both lists also for a Team Lead and a Head of Department. That the REST API read each assignment five times more for them, to say which methods are allowed, was a finding of
    that test in step 11a, and that both lists of roles did the same was another one, see **Permissions**. Missing: a person with thousands of assignments, and the deletion of many accounts at once.
  - State: `AssignmentsTest` has assignments that begin and end without a write, days on which the clocks change, in nine cases, and places that are
    archived, drafts, in the Trash or gone. `AssignmentUpkeepTest` has deleted accounts, those deleted while the plugin was off,
    and time zones that change, also so that one day takes the moment of the next. `AssignmentListsTest` holds that a department that is moved, an inheritance that is switched, a transfer and the end of a
    role change the list of a head at once.
  - Failure: if the database does not answer, there is an error and never an empty list, in all classes, on the screen, in the REST
    API and in the privacy tools, also if only the tree of the departments cannot be read. A refusal names the field, and what was typed stays. Missing: a form names one mistake
    at a time; and if the database fails between the end of the old assignment and the removal of the new one, both are there.
  - Display: see the admin screens. `AssignmentsScreenTest` holds that the button for the next assignment does not stay with the person the list shows, which it did.
  - Multisite: the suite runs on a network, and `AssignmentUpkeepTest` holds that somebody who leaves a site keeps the assignments of the
    others. Missing: a guard that asks the classes on two sites.
  - Core: the counterparts stand in the document. `DataModelGuardTest` holds that each column, option and user meta is documented.
- **Permissions:** the core, inheritance, the granted roles, the roles by position and the last administrator; the rules stand in
  [permissions.md](permissions.md). Its routes are held by the guard of the REST API as well, its screens by that of the menu.
  - Audience: the core tells who has which rights to whoever asks for it in PHP; no answer of it reaches a visitor. `RoleQueriesTest` compares the
    lists with the core, for each role and each area: nobody finds or counts a role the core would not let them read. `AssignmentListsTest` does so for the assignments, with a role for a location that only
    the test has. `RolesScreenTest` and
    `RolesControllerTest` hold that a role in a committee is shown to the person alone, and that a number in the address
    gives no name. The cross-check found that it did above the two lists of roles: the test had asked the form only.
    That the capability for all roles was enough to read one in a committee was found while step 9 was built.
    `HiddenContentTest` holds that **Tools > Export**, the search of the menus and the Customizer do not show locations, departments, positions and channels to an administrator of WordPress without a role in the
    intranet; the first two did until step 11, the Customizer until step 12. XML-RPC and the other lists of `admin-ajax.php` were tried by hand on 2026-12-25 and told nothing. `GrantsTest` holds that the log and
    the privacy tools tell nothing about a role in a committee and name no other people. The list of users says who is the last administrator, to those
    who may delete users only.
  - Rights: `PermissionsTest` asks each right of each role in each area, against a table that is written down in the test and in the document,
    and each kind of area against each target. Grants that are over, have not begun or come from another version give nothing, nor does anything if
    WordPress knows no role of the person. Committees refuse administrators and super admins. A new capability is red until the test
    knows about it. A term or post with the ID of a person is not that person. `InheritanceTest` has each combination of three levels with
    inheritance on and off, `GrantingTest` each role against each other one in the own area, below and beside it, for longer and for oneself,
    `RolesByPositionTest` everything that ends a confirmation.
  - Input: `PermissionsTest` hands what is no area to every right, and broken values of other plugins to the filters. `GrantsTest` has roles, areas,
    people and days that do not exist, `RolesByPositionTest` rows that somebody changed in the database. Examples, therefore `partly`.
  - At once: `ParallelTest` starts processes: two administrators who are deleted, withdrawn or ended at the same moment, of whom one stays; a role that is
    granted three times at once; and one for a department that is deleted in that moment. `AssignmentsControllerTest`, `GrantingTest` and `RolesScreenTest` have a role that is
    withdrawn while a request waits for the lock. Missing: the deletion of an administrator that takes longer than the lock lives, one minute; an account that is deleted in the moment in which it gets a role on
    a cluster of databases; the daily event removes what is left. A department whose inheritance is switched off in the moment in which somebody grants
    a role below it: the role stays, as one that was granted before.
  - Volume: measured with 20,000 grants, and with 14,000 roles by position that wait, see [data-model.md](data-model.md#granted-roles). `PermissionsTest` holds that a person is read once in a
    request, whatever is asked, `RolesScreenTest` that the lists need the same number of queries with more entries, and `RolesControllerTest` that both lists of the REST API do, for an Intranet Administrator, a Head of Department and
    a Head of Location. It also holds that an entry of these lists says the same methods as the header `Allow` of its route, for each role that may read one and for a person with their own. Missing: a list of people asks for the rights of each of them one by one; nothing does so yet.
  - State: `GrantsTest` has deleted accounts, those deleted while the plugin was off, people who leave a site, and time zones that change.
    `LastAdministratorTest` has each way WordPress offers to delete, remove or weaken the last one, a site that is deleted with
    its last one, a time zone that is chosen after the installation, and the ways back if there is none. `InheritanceTest` has a department that
    is moved or deleted, and a circle in the database. Missing: an account that is marked as spam on a network.
  - Failure: if the database does not answer, the answer is no for everybody, nobody is deleted and nothing is granted. A connection that is lost
    is an error as well and not an empty list, and no list is empty because the table could not be read. An upgrade that stops after the first administrator appoints the others the next time. Site Health names a missing table and a
    missing administrator. Missing: on a screen of WordPress somebody then reads that they are not allowed, and not that the rights cannot be read.
  - Display: see the admin screens. `RolesScreenTest` holds the same for the next role.
  - Multisite: both suites run it. Each site has its own grants and its own last administrator, and nobody can be deleted from the network
    who is the last one of any site. A site can be deleted all the same: that it could not was a finding of the cross-check. The tests
    had deleted sites without an administrator only.
  - Core: the counterparts stand in the document. The names of roles, rights, modules and areas in it are held by `PermissionsTest`.
- **Audiences:** the rules of a content, who belongs to them, the condition for queries, the number of people, the field in both editors; what they do stands in
  [audiences.md](audiences.md). The route for the number is held by the guard of the REST API as well. The tests ask about news, and about a type of their own in
  `tests/support/class-notices.php`, which needs nothing to go live.
  - Audience: `AudienceFieldTest` holds that readers of a content do not learn who else gets it, and `AudienceMembershipTest` who learns how many people there are: the
    exact number only for those who may see the assignments, tens for authors, nothing for others. `ContentTypeGuardTest` looks for the rules everywhere it looks for other terms.
    `VisibilityTest` holds that no reader gets the keys of the rules, such as `department-12`: `the_taxonomies()` printed them, and lists of terms had all of them. That a content does not reach others is the next entry. Missing: whoever may write to an area learns with many requests how
    many people a small group has, although the number is rounded; [audiences.md](audiences.md#how-many-people-a-content-reaches) says how many it takes.
  - Rights: `AudienceRulesTest` has each kind of rule for each role that may write, in the own area and in another one, sub-departments behind a switched off inheritance included, and that
    neither `tax_input`, XML-RPC, bulk edit nor the form of the classic editor writes an audience, and that the Trash and a restored revision keep it. WordPress gives nobody a right for the taxonomy. `AudienceStructureTest` holds who may change a region that contents use. `SourceGuardTest` finds a caller of the
    editor that does not hand over the question. `PermissionsTest` has each role with each kind of sender and of audience, compared with a table of its own, and that the question depends on the sender the content has when it is asked.
    `AudienceRulesTest` and `AudienceFieldTest` hold that nobody takes a committee away without a right there. `SendersTest` holds that another sender needs the right for everybody the content is meant for: whoever may write in the name of human resources
    could reach everybody and then change the name, a finding of the reading before the first pull request of step 12.
  - Input: `AudienceFieldTest` has wrong types, unknown kinds, parts that do not belong to the kind, and negative and huge numbers, `AudienceRulesTest` keys that are nearly right. Examples, therefore
    `partly`.
  - At once: `ParallelTest` starts processes: a department, position, location or region that is deleted in the moment in which a content gets it as audience, and six audiences that are
    chosen for one content at the same moment. Without the lock both went wrong. `AudienceRulesTest` has a role that is withdrawn and a department that is moved while the request waits for the lock: both still
    counted, a finding of the cross-check. `AudienceFieldTest` holds that the box of the classic editor leaves alone what somebody else adds or removes in the meantime. While it waited for the lock, it had brought back
    a rule that somebody else had just removed, a finding as well. Missing: in the block editor the later of two changes wins, as for the categories; WordPress warns that somebody else has the content open.
  - The sender: `SendersTest` holds its keys, what is refused, the question for the old and the new one, the log, and that nothing is deleted that is one; `ParallelTest` a department and a location that are deleted in the moment in which a content
    gets them as sender, and a sender and an audience that do not go together, chosen by two requests at once. Which senders lie within an area, `SendersTest` asks for each kind of area and each team of a department, and it compares 600 random keys to see that the database closes the same ones as the plugin, with every
    database the CI has. That WordPress neither shows nor writes one is held for each taxonomy of `Term_Store::names()` by `VisibilityTest`, `AudienceRulesTest` and `HiddenContentTest`, and `LeakTest` has a sender on the hidden content.
    `SourceGuardTest` finds code that changes one without the question for the right.
  - Two senders: `SeveralSendersTest` compares the rights for news and info pages with those somebody has for each sender alone, for seven people, each pair of seven kinds of senders, four audiences, drafts and what is out: never more, and with one of an unknown kind nothing. It tries both
    editors, the REST API, Quick Edit, bulk edit and XML-RPC, and holds that a form without a choice leaves both, that somebody with the right for one of the two learns neither from a sentence, a field, a column nor the list of an area, and where a page and those below it go, that both are back if the audience cannot be stored, and that revisions take the same right. Before, nobody could
    edit such a content, not even an administrator. The tests in `tests/js` hold that the panels ask for a choice, offer nobody more until then, and send no page above by themselves. The fresh reading found that an address in the admin with `taxonomy` and `term` listed the contents with a sender or a rule, also for whoever may only read them. Not covered: the diagnostic report does not look for such contents yet, that belongs to step E.
  - Volume: measured with 50,000 contents and 80,000 rules, see [data-model.md](data-model.md#audiences). `AudienceMembershipTest` holds that the number of queries stays the same with more rules and contents,
    `AuditLogScreenTest` the same for entries with audiences. Missing: a list for many people at once, such as for notifications.
  - State: `AudienceMembershipTest` has assignments that begin and end, by the time zone of the location, moved departments, a region that gets and loses locations, and the option switched off;
    `AudienceStructureTest` that nothing a content is meant for can be deleted, contents in the Trash included, and WordPress merging terms. `AudienceRulesTest` has rules of a later version, which stay whatever is chosen beside them, and an import from another
    site.
  - Failure: if the database does not answer, nobody belongs to an audience, no content is found, nothing is deleted and the field shows no empty audience. What is not known is an error and never an empty
    list, and it is not kept for the next request. That WordPress keeps an empty list of terms after an error does not show the editor an empty audience, which it did. If the rights cannot be read, choosing an audience or a sender is refused as without a right. A change whose result cannot be read counts as a missing entry of the log. A refused rule keeps the REST API from saving the content at all. Missing: the box of the classic editor saves the content all the same, since WordPress knows no refusal there; the old audience stays, and the page says so.
  - Display: tried by hand on 2026-12-26 in Chromium, in English and German, with 1,280 and 320 pixels: the panel, the box and the settings with WordPress 7.2 and 6.7. With 7.2 also the
    panel with the keyboard, and as a head of a department and of a location. The cross-check went through the panel and the box again with the keyboard alone at 320 pixels: the order, the focus after a rule is added or removed, and what is spoken. Names with `&` come from the REST API as WordPress stores them, and the panel decodes them, which no
    test holds. The plugin has no styles of its own for them. Missing: a test in a browser, and a screen reader. `AudienceFieldTest` and `tests/js/audience-panel.test.js` hold the warning if nobody is reached, and that it is not shown to somebody who may not know the exact number.
  - Multisite: the suite runs on a network. Each site has its own rules, and `NetworkTest` asks for the same person and the same IDs on two sites.
  - Core: the counterparts stand in the document. `DataModelGuardTest` and `ContentTypeGuardTest` hold that the taxonomy and the option are documented and go with the uninstall.
- **Ways to a content:** lists, search, archives, feeds, sitemaps, single pages, numbers, comments, the REST API, `admin-ajax.php`, screens, XML-RPC, menus, blocks, redirects, embeds, exports. What is done on each of them stands in
  [visibility.md](visibility.md). The tests ask about news, about info pages and about types of their own.
  - Audience: `LeakTest` asks on every way with the content and on the same site without it, and both answers have to be the same letter by letter. It takes the routes and their parameters, the actions of `admin-ajax.php`, the methods of
    XML-RPC, the blocks, the widgets and the content types from WordPress; a route or a type it does not know is red. The counter-test asks as those who see the content, so that a way that no longer answers is noticed. A second one asks as somebody who sees everything, with the plugin and with WordPress alone, and what differs on purpose is listed in the test. It found that the filter for months left out months. While it was built it found, among others: 401 instead of 404 for an ID
    in seven places, the date of the last comment in the feeds, the number of a term, months and custom fields in filters, a second address for the same method of XML-RPC, the title of a picture in XML-RPC, the slug of a content in the address of the one below it, the ID in **Insert into post**, and the ID of a hidden picture in the media window, the box of the classic editor and an export. That last one came up when it asked as a super admin on every way and looked for IDs on the screens as well. `HiddenContentTest` has what needs a request of its own: mails about comments, trackbacks, embeds, **Empty Trash**, exports, page caches.
    `LeakTest` removed the files together with the content and so did not see that WordPress keeps them open when a content is deleted. The cross-check found that, and `HiddenFilesTest` holds it, together with cropped pictures, the covers of sounds and files that XML-RPC attaches; the leak test has such a file on every way now, the Customizer, and a picture and a video in a text.
    Its blocks stood on their own only, so it did not see that WordPress reads the ID in a block Navigation inside of another block before the plugin can replace it, and shows the text of a hidden content as a menu. A reading in step 12 found that. `LeakTest` and `ContentTypeGuardTest` have blocks in others now, and `HiddenContentTest` holds that nothing of the content is rendered and thrown away. The same reading found that a link
    in a block Navigation told whether its ID is that of a hidden content if the block does not say what it leads to, since the test knew only links as the editor makes them today. It has links of other kinds now, and `HiddenContentTest` compares 88 of them, as a link and as a submenu, with an ID that leads nowhere.
    The reading after that found three more ways in the same place. What stands in a link was rendered before the link was left out, and the next field on the page had another number. The leak test had taken such numbers out of every answer; it counts them now. A date bound to the ID of a link was empty for an ID that leads nowhere. And the correction for links without a kind told drafts, private pages and locations from none. `HiddenContentTest` holds all three, and that links stay which are no matter of the plugin.
    The reading after that found that a link to an archive from a classic menu was gone, also that to the news, since the editor of WordPress 6.7 gives it a number that looks like an ID, and that a link to a post of a plugin that is gone had a notice. Both are held as well. The leak test counted only one of the two kinds of numbers WordPress has; it counts both now.
    It also holds that a revision goes to its content if another plugin saves that while somebody is logged in who does not see it.
    Other plugins add conditions to the same queries. The tests knew only those that narrow a query, and the condition of the plugin stood beside the last of the others and not beside all of them. A reading at the end of step 12 found that. `WidenedQueriesTest` widens each hook WordPress has for the parts of a statement, for the finished one and for the total by itself, before and after the plugin, with a condition that is true for a hidden content, and holds that nobody
    finds or counts more and that everything else is found as before. All of its cases were red without the correction. It also holds what search services do, and that a harmless plugin finds the same as with WordPress alone. `LeakTest` asks on every way while all of these hooks are widened at once. `SourceGuardTest` finds every condition that is added to a `WHERE` again.
    The first corrections read the statements of others to tell what they find. Two readings found ways around that each time, so the condition is a join now, which holds without reading them.
    Not seen: response times, headers that only a web server sends, the image editor for a file that is no image and the export of a theme, which end the process, and code with statements of its own. What a plugin cannot prevent is listed in [visibility.md](visibility.md#what-remains).
  - Rights: `VisibilityTest` compares the list, the single content and an answer that is worked out in another way for 26 random people with random roles, areas and assignments and 240 random contents, committees, unknown rules and senders, several senders, drafts and the Trash included, for a type with senders and two without, and holds the table of the
    document, and compares it all once more with a module switched off. It found that a role in a committee opened own contents of another module as well. Whoever does not see a content cannot edit, publish or delete it. `NewsTest` holds that the rights of news come from the core of the permissions. The random test has the types of its own only, so `partly`.
  - Input: `HiddenContentTest` hands an ID over as a number, as text, with spaces, in lists, as an array and nested, and in each parameter of the screens. Which parameters the actions of `admin-ajax.php` read, and which arguments of the methods of XML-RPC are IDs, it takes from the code of WordPress, so a new one is red. It also holds that -1 stays "no picture", that the name of a template is no ID, and that the ID of its revision is one. The forms of an ID are examples, therefore `partly`.
  - At once: two requests share nothing but the object cache, and what is kept there has the condition or the person in its key. `VisibilityTest` holds that a change of the assignment, the rights, the rules, the author, the status and the content types counts at once in a request that is running, each by itself, and that an assignment ends during it. `NetworkContentsTest` holds that one site does not use what is kept for another. The cross-check on 2026-12-27 ran the tests of the visibility and the leak test for visitors, employees and administrators with a persistent object cache as well, one that keeps everything in files, without a finding. `VisibilityTest` holds that the condition is the same word for word in every request, since what is kept would not be found again otherwise. Missing: two processes, and such a cache in the CI.
  - Volume: measured with 50,000 contents, 5,000 people and 50 locations, see [data-model.md](data-model.md#who-sees-what). `VisibilityTest` holds that the number of queries stays the same with more contents, and that the condition keeps the form with which the database stays in its index. The random test compares comments and files too. The newest ten of the head of a very large division miss the target by 8 ms. MySQL 8.4 is measured by hand; the CI runs the tests on it, without the times.
  - State: published, draft, private, planned, in the Trash; people who change the department, leave or lose their role; a right on its last day; revisions and files with their content; a content and a page below a hidden one; a parent that is not there; a department that is gone; the first content somebody writes; files of a content that is deleted for good, drafts and committees included, files attached to something else afterwards, by hand or by XML-RPC, and an account whose files somebody takes over.
  - Failure: if the database does not answer, nobody sees anything, authors and administrators included. That WordPress keeps an empty list of terms after an error does not open a committee, which it did until the cross-check. A content whose files cannot be closed is not deleted. If the condition is missing in a query, it finds nothing, and an export that would contain something hidden stops. Missing: somebody sees "not found" then, and not that the database did not answer.
  - Display: a content that is hidden looks like one that does not exist, which WordPress shows. Seen by hand on 2026-12-26 in Chromium with WordPress 7.2, in English and German: archive, search, single page, neighbours and an ID that is missing as an employee; the admin list with its numbers and the comments as an
    administrator of WordPress and as the Intranet Administrator, the dashboard, the link to edit and the export as the former, the editor as the latter; the pages without a login. Missing: a test in a browser; WordPress 6.7, 320 pixels, the menus and the media library by hand.
  - Multisite: the suite and the leak test run on a network as well, the latter also as a super admin for a content of a committee. `NetworkContentsTest` has contents with the same IDs on two sites, and asks from one of them who wrote something on the other. Missing: the search of the network admin.
  - Core: the counterparts stand in the document.
- **Contents below others:** what somebody sees above and below a content if one in between is hidden, and what is stored then; the rules stand in [visibility.md](visibility.md#contents-below-others). Info pages are such a type, and `LeakTest` asks for one that stands among others; the other tests have a type of their own.
  - Audience: `LeakTest` lets visible contents stand directly below the hidden one, below two hidden ones in a row, below a hidden one at the top and below each other, takes the hidden ones out as `wp_delete_post()` does, and compares every answer.
    It asks for the parent and for what is below each of them, by the arguments of queries, functions, the REST API, abilities and XML-RPC, sorts by parent, opens the list in the admin with each number of rows, and moves each content below each other one. Not seen: `get_post()` without a query, see [visibility.md](visibility.md#what-remains).
  - Rights: whoever does not see a content cannot put something below it, and learns no more from the refusal than for an ID nobody has, which `TreeChangesTest` holds for the REST API, a form, XML-RPC and `wp_update_post()`. Who may move something is decided by the type, therefore `partly`.
  - Input: `TreeTest` has parents as a number, as text, in lists, negative, missing, and together with other arguments, `TreeChangesTest` and `TreeViewsTest` the hooks with fewer values, and `InfoPagesTest` an answer of the REST API that another plugin has made an array or another object. Examples, therefore `partly`.
  - At once: `ParallelTest` moves two contents below each other in the same moment, with the REST API and without, and was red without the lock and with what WordPress keeps in its cache. `TreeChangesTest` lets somebody else come first, in both directions, or delete a content on the way up, and holds that the lock is kept until the statement and free again before others hear of the change.
  - Volume: `TreeTest` and `TreeViewsTest` count the statements: one for each level that is hidden, however many contents a list has or somebody asks for, and a single one for what is at the top. For the class of a row WordPress goes up in the database by itself, one hidden content after the other. Measured with 10,000 contents, see [data-model.md](data-model.md#contents-below-others). Missing: more than 10,000 contents of one hierarchical type, for which WordPress itself reads all of them.
  - State: a parent that is gone, a draft, planned, private, in the Trash, of another type; a circle that is there already, with visible and hidden contents; a result that one person reads and another one saves; a query object that is used twice, for two people or for another type; an audience that changes in between; an old form, also after WordPress has saved the draft by itself or for a preview; what the cache has of others; a move there and back, a move within another one.
  - Failure: if the database does not answer, or only the first of two questions, a content stands at the top in a list, and nothing is moved. A request that is refused later gives the lock back. The REST API says why a move is refused; everywhere else the content stays where it is without a word, since WordPress has no place for one. Therefore `partly`.
  - Display: `TreeViewsTest` holds the levels and dashes of the list in the admin, also on a page that begins within a branch, in a search, and with a title that begins with dashes. Seen by hand on 2026-12-30 in Chromium with WordPress 7.2 and the type of the tests: the list, also in a search, with one content a page and at 320 pixels, Quick Edit, which kept a hidden parent, the block editor, which says why a parent was refused, and the classic form, in which saving by itself and **Preview** moved nothing. Missing: a test in a browser, WordPress 6.7 by hand, right to left.
  - Multisite: the suite and the leak test run on a network. `NetworkContentsTest` moves contents with the same IDs on two sites within one request.
  - Core: the counterparts stand in the document.
- **News:** what an item has, how it goes live, and its place in the lists; the rules stand in [news.md](news.md). Its routes, its screens and its fields are held by the guards of the REST API, of the menu and of the content types as well.
  - Audience: `LeakTest` asks for a hidden item on every way WordPress has, one that would stand in front of all others since it is urgent and pinned. Where the ID is the slug, WordPress repeats the question, and the test
    leaves out just that. `NewsListsTest` holds that the list in the admin names the audience only to those who may edit the item.
  - Rights: `NewsTest` and `NewsControllerTest` have a head, an editor, human resources and somebody without a role, for items of their own area, of another one and for everybody, as a draft, live and in the Trash. `NewsFormTest` has quick edit, bulk edit and XML-RPC. A list of the REST API for editing had the text as it was written, and who else has an item, for everybody who could read it and change any other one, with WordPress 6.7; `NewsControllerTest` holds that it has only what somebody may change, and that what a plugin asks for in between is answered as if it had been asked for alone. So does a list of another type into which a plugin puts news or locations, which the first correction had left to WordPress. Missing: a plugin that adds contents after every other one has had its turn.
    That having written an item gives no right is held for each of them. Examples, therefore `partly`.
  - Input: `RestGuardTest` tries every parameter, `NewsFormTest` the fields of the form. Examples, therefore `partly`.
  - At once: `NewsControllerTest` has a right that is lost while an item is saved, `NewsFormTest` a plugin that saves once more in between, on three hooks. A new text that was out before its new audience, if the status changed with it, was the
    main finding of the cross-check on 2026-12-28, together with three others of that kind; both tests hold the order now. A second one the same day tried 352 changes of the status and found no such moment, but
    four ways in which something else came in between: a colleague who changed the whole audience lost the date and the status, a second attempt of WordPress to store a form let the item out too early, another plugin that saved once more
    made the reason disappear, and so did a request inside another one. A third one looked for other plugins that save, change the type or the status, or stop the request at the worst moment, and found 15 of them; three needed no other plugin: a template that is gone,
    a link to a file, and an item that becomes a draft and loses its audience in one step. `NewsSavingTest` holds each of them, with both editors and every change of the status. Missing: two people who publish and change the same item at the same moment. Each of them needs the right for
    what is stored when their request asks; what the other one stores after that question has been asked with the right of the other one. `NewsFormTest` has an old form that is saved after a colleague has changed sender and audience: it took back the sender. The first correction took a sender for unchanged that was chosen again after a preview, and one that was only suggested for chosen; the test has both now. A rule that was marked for a preview and taken back afterwards stayed; a preview stores neither sender nor audience now.
  - Volume: `NewsListsTest` counts the queries of a list with pictures and of the list in the admin with more items. That each picture took two queries more, and that a list without a status read all items, were findings of step 12, see [data-model.md](data-model.md#news).
    Missing: the time on MySQL. `NewsListsTest` and `InfoPagesListTest` have drafts without a sender and an audience among the rows since 2027-01-01: the list asked the database twice for each of them.
  - Order: `NewsListsTest` walks through the pages of the archive, of the blocks, of the REST API with a section and of a list another plugin asks for, with news of the same date, and holds that each stands on one page, in a fixed order. In the test the database puts equal rows in another order on every other page. Real ones do so now and then: with ten
    news of each date, 75 of 1,566 stood twice in the archive with MariaDB, and with MySQL one of 75 in the news of the area of a page. The test also holds that an order somebody has chosen stays as it is, that the lists of WordPress keep theirs, and that the previous and the next item go the same way, before WordPress 6.9 past those with the same date. Missing: two news with the same title in a list sorted by title.
  - Channels: `ChannelsTest` holds who reads a name, who adds a channel and who chooses one, that no block, menu or address of WordPress shows a name, nor to an account without a role, that nothing gives a number, and that items keep their channels while they are off. `LeakTest` gives the hidden
    item a channel and asks for its items on every way. That the block Terms Query showed the names of all terms if it named no taxonomy, those of departments and regions included, was a finding of step 12; a query without a taxonomy finds nothing of the plugin now, which `DepartmentsTest` and `ContentTypeGuardTest` hold. Missing: channels in the quick edit in a browser, and an import.
  - Sections and blocks: `NewsSectionsTest` holds what stands in each section and for whom, that the pages of a list have the right number, that an item does not stand on a page twice, that an urgent block nobody sees leaves nothing out, that what one has shown counts for no other page, reader or site, and that an unknown section is empty. `ContentBlocksTest` holds what each block says to whom, that it says nothing
    about an item somebody does not see, and builds a page of the lists as the editor offers them. It also holds that each list has designs of its own: with those for posts it became a list with all news, without a sender. A reading of step 12 found that a section with the setting to take over the page did so in a group, that a request to the REST API inside of a page made it forget what it had shown, and that a value the plugin put into each block took the colors away from groups that have their own.
    A saved list showed posts under "Urgent" once the plugin was deactivated. Nobody had asked for a page without it; `NewsSectionsTest` takes type and hooks away and asks for each list now. The first correction took filters of others away as well, the list of a channel had always done so, and the preview of a site whose news have categories was empty; the test has the filters of a site and of another plugin in both lists now. A reading found that a filter could still take the place of the channel, that IDs written as text were not left out, and that a page and the REST API read the same channels differently. While that was corrected, it was seen that a list of a channel kept its old items until a post was saved, if only the channel of an item had changed. Missing: a site that has made the formats for posts not public.
    Whoever builds pages without a role for news saw a preview that never ended, since everybody who tried it had one. The script asks for the items to read now. Its first version took any failed request for a missing right, and an item that was open in the same editor lost its text; the second one still emptied an item that went live between two requests, or that somebody was given the right for, and that was opened in the same page. The tests in `tests/js` have failed requests, others that must stay as they are, and hold that an item without a text to edit never has the ID of a real one. All three ways to lose a text were repeated in a browser. It was tried in a browser with WordPress 7.2 and 6.7, as an editor and an administrator of WordPress without a role and as a head of a department.
    `NewsSectionsTest` has lists in other blocks and blocks that a plugin hides on each hook now, and `ContentBlocksTest` a group with colors. `LeakTest` asks for the hidden item in each section, as a block, with the shortcode and with the REST API, and in each block with its ID.
  - News of the area of a page: `NewsSectionsTest` holds that they are those of the page whoever reads it, that they go along when page or item change their sender, that a page without an area, one its reader does not see and an unknown area have none and say the same, and that a list cannot name an area itself. `LeakTest` asks for the hidden item in this section as well, on a page of its area, with the shortcode and with the REST API, and around the hidden content itself, where the list would tell its area. The tests in `tests/js` hold that the preview asks for the area that is chosen in the editor and never writes it into the list. They also hold where it shows news for everybody as examples: in the designs to choose from, and in a template or a pattern. On a page without an area it did so as well as long as the editor was in preview mode, and after a first correction in a list of pages; it goes by what WordPress hands to its designs now.
    `NewsSectionsTest` holds from how many contents on the database does not begin with the area. Tried in a browser with WordPress 7.2 and 6.7, with another area chosen, without one, and in both designs. Missing: the number WordPress keeps for a term is wrong, for instance after an import straight into the tables. The list is right then, and only slower.
  - Pages: `NewsPagesTest` holds that an item says once who sends it, in a classic theme, with our templates and with templates that lack the block, hide it or have it in another place, in lists with texts and with excerpts and beside another item, and that no other content gets a sender. That excerpts in block themes had none, and that a hidden block in the text of
    an item could keep the true one from the page, were findings of somebody who read the code of step 12. Three more came from later readings: a sender another plugin hides counted as shown, lists of classic themes with a query of their own had none, and a list or a shortcode in the text of an item could take its sender away. A very long word made both pages wider than a phone; the test holds that all of their content stands in a column, where WordPress breaks it, that it still does, that the column keeps the content away from the edge of the window, and that sender, audience and date stand in no row, where a long name did not break. A list that was inserted as a block showed the day on which that happened in place of the date of each item, since the editor writes the date of today into a date that does not say which one it is. The test holds that each date in our lists, designs and pages says so, and in versions before 6.9 does not, since somebody can choose the date of the last change there. Another one holds that nothing around the text of an item keeps its wide blocks narrow. How wide the pages are was measured in a browser, with the four newest themes of WordPress. Missing: very long words in a list on a page of somebody's own, a sender below the text that another plugin hides, see [news.md](news.md#pages), other themes than Twenty Twenty-Five and the bare one of the tests.
  - Volume of the pages: each list was measured with 50,000 contents, see [data-model.md](data-model.md#news). `NewsSectionsTest` holds that the database does not begin with a section.
  - State: drafts, items that are scheduled, private, out, over and in the Trash, and from each to each other in `NewsSavingTest`; an end that passes while the object cache is full; an item with a sender or a rule of a later version.
  - Failure: `NewsControllerTest` and `NewsFormTest` hold that a refusal leaves what is out as it was, names the reason and keeps the text. `NewsSavingTest` lets the database refuse the text, the sender, the audience and the place in the lists: the first left an item that was out for nobody, the second one in nobody's name. If the database does not say what stands in front, the list is in the order of the date. Missing: XML-RPC and
    bulk edit do not name the reason, since WordPress has no place for it there. An autosave that is refused, such as one with a title that is too long, stores nothing and says so, which `NewsControllerTest` holds; WordPress would answer that it is stored.
  - Display: seen by hand on 2026-12-28 in Chromium with WordPress 7.2: the list with its filter, both editors and the check before publishing, in English and German, the list and the panels at 320 pixels as well, as an administrator, a head and somebody in human resources. The panel
    with the place in the lists with the keyboard; each field has its label and its help. That WordPress 7.2 hides the reason of a refusal behind **Show details** was seen there. The list and the panels were seen with WordPress 6.7 as well. Missing for the admin: a test in a browser, a screen reader, right to left.
    The choice of a channel for a list was tried with mouse and keyboard in both versions by somebody else than its author, who found that the arrow keys chose at once, that "Undo" took two steps and that the focus was lost. The tests in `tests/js` hold what the script does with the requests of the editor. Missing: an automatic test for everything else it does, the choice of a channel included.
    The pages of the site were seen the same day with WordPress 7.2 and Twenty Twenty-Five and with 6.7 and Twenty Twenty-One, by somebody who does not know the code: lists, shortcode, archive, items and search, at 320 pixels, right to left, with the keyboard, and as the accessibility tree says them to a
    screen reader. Missing: a real screen reader. `NewsPagesTest` holds that a visitor finds a link to log in at `/news/`, and that the page is the same to the letter with and without news.
  - Multisite: the suite and the leak test run on a network. `NetworkTest` holds that every site makes its addresses again. Missing: news on two sites.
  - Core: the counterparts stand in the document: `wp_insert_post_data`, `save_post`, post states, the date panel of the block editor.
- **Info pages:** the type, its rights and its addresses; the rules stand in [info-pages.md](info-pages.md). The module is not finished, off and not offered. Its routes, its screens and its fields are held by the guards of the REST API, of the menu and of the content types.
  - Audience: `LeakTest` asks for a hidden page on every way WordPress has, one with visible pages above and below it, also with the module off and with a plugin that widens the queries. It opens the classic form of each page next to it as well, since the choice of the page above is one of the plugin there, and the counter-test finds the title in that choice. `InfoPagesListTest`, `InfoPagesFormTest`, `InfoPagesEditorTest` and `InfoPagesReadersTest` hold that the filter by area, the number of pages below, the choice of the page above and the hint about more readers say nothing about a hidden page. `InfoPagesEditorTest` holds that the question before saving names no department and no location somebody may not write to, and on a network no account of another site: at first it named any whose number was sent.
    For readers it asks for the navigation in each of its forms, next to every page, hidden ones included, for the breadcrumbs, for the list of an area in every address and as the REST API has it, and for the areas with a page. There are four areas: one with most of the pages, one with a single hidden page, one with a hidden draft and one that does not exist. `InfoPagesAreaTest` compares status, headers, title and text of the last three with each other, with a missing page and with a hidden one. Without a login a test cannot see the headers, since WordPress sends none once something is printed: on 2027-01-01 the whole answers of a server were the same for them, with 7.2 and 6.7. That the breadcrumbs of WordPress had a gap at a hidden page, once the number of a page of a list was sent along, was found by somebody who read the code, and is one of the ways now.
    **Suggested Info Pages** says nothing about a hidden page that was made from a suggestion or has its title: `LeakTest` opens the screen and sends the form with such pages in the area, and `InfoPagesCreateTest` holds whom it names which pages.
  - Rights: `InfoPagesTest` compares who may read, edit, publish and delete a page with a news item of the same sender, audience and status, for nine people, holds that a right for news is none for info pages, and that a list with both types has what each of seven people may read, with each of the two modules on and off. `InfoPagesDetailsTest` holds that an account somebody does not see and one that does not exist are refused in the same words, and that readers get the name only. `InfoPagesCreateTest` holds who has the screen **Suggested Info Pages** and its links, and that nothing is made for an area without the right, without the nonce of this area or for one that is archived. `InfoPagesSuggestionsTest` holds that patterns of authors are suggested to nobody. Examples, therefore `partly`.
  - Rights of readers: `RestGuardTest` holds who may ask for the areas with a page, and `InfoPagesNavigationTest` that an editor finds the same pages in the navigation as everybody else. An account without a role got an empty list of the areas at first and not the refusal it gets for the list of the pages.
  - Input: `InfoPagesAreaTest` holds that an address names a key in the form in which we write it and nothing else, `InfoPagesNavigationTest` has areas that are none in the block and in the shortcode. `RestGuardTest` tries every parameter, `InfoPagesDetailsTest` days that are none and periods of another plugin, and `InfoPagesCreateTest` wrong values in the address and in the form of **Suggested Info Pages**, which it also sends as the page prints it: with a nonce made by the test, a form that nobody could send would have passed. Examples, therefore `partly`.
  - At once: a page goes through the same classes as a news item, `Publication`, `Exchange` and `Contents_Controller`, and `NewsSavingTest` holds the order there. `InfoPagesSavingTest` has a colleague who gives the page or the one above it an area right before the request has the lock, refuses area and audience before and after
    the first of them is stored, and saves a page again after a request died in between. `InfoPagesTreesTest` saves pages, gives them another area and moves them in trees with hidden pages and in the same trees without them, and compares what is shown, the answer and the log: all chains of three, trees in which several hidden ones stand in a row or at the top, with pages in the Trash and with areas this version does not know, sixty random ones, and the same for somebody who sees everything, who may change one area only, and for a program. It also deletes pages in them. It found that a page right above or below a hidden one went somewhere else than without it, which an earlier test for two single cases had not seen. In each tree no page is lost or ends in a circle, nobody changes the area or the audience of another page, what fits stays, and saving twice moves nothing the second time. `ParallelTest` puts pages below others that get another area in the same moment, and has several people create the same suggested pages at once, each of which is there once afterwards. Missing: every change of the status for a page.
  - Volume: `InfoPagesNavigationTest` holds that the navigation asks no more often for more pages, which it did for the area of each page at first, and that it and both breadcrumbs need one read for each level above a page and nothing else. That was written here before it was true: the breadcrumbs of WordPress asked five times for each level, which a second reader counted. `InfoPagesAreaTest` that the names of the areas are read at once, and `InfoPagesTreesTest` that a page with more pages below it needs no more queries to be saved. The lists were measured with 3,000 pages in one area and with a chain of 85, see [data-model.md](data-model.md#the-pages-of-an-area). A list was measured with 50,000 contents of two modules, see [data-model.md](data-model.md#who-sees-what). `InfoPagesDetailsTest` holds that a list of the REST API asks for all responsible people at once, `InfoPagesListTest` that the list in the admin needs no more queries for more rows, and `InfoPagesCreateTest` that the links to **Suggested Info Pages** cost none. Missing: the time of the list in the admin with thousands of pages.
  - State: an archived department, a location that is not active, and a department somebody has deleted from the tables are areas as any other, with and without a hidden page, in `InfoPagesAreaTest`. Drafts, private pages and pages in the Trash between two published ones, which are left out also for those who see them, with the same HTML, a page with two areas, pages in a circle, and the first draft of an area, in `InfoPagesNavigationTest`. Published, drafts and in the Trash; an author whose account is deleted, on a network after they were taken off the site; a responsible person whose account is deleted, also before a scheduled page goes out, who leaves the site, or whose ID was left behind. Missing: planned and private pages by themselves.
  - Failure: `InfoPagesTreesTest` lets each query fail that is made while pages are put right. Nothing moves then, or a page would stay at the top for good. There is one exception: if it is not known what somebody may see, they count as somebody who sees nothing. It also lets the request die, or the database refuse, before each of the two statements that move something, and after the page is saved again everything below it stands where the first one would have put it. Missing: if the database does not answer for a page that was chosen above another one, that one goes to the top and nobody is told. The areas with a page are refused with an error if the database does not say what somebody sees, which `RestGuardTest` found missing; the navigation is empty then, and the list of an area answers with 404, which `InfoPagesAreaTest` holds. The REST API names what is missing before a page goes live, and any other way leaves it a draft. `InfoPagesFormTest` holds that the classic form names each value that was not taken, on the next page, and that a page that is out stays out then, `InfoPagesCreateTest` that nothing of a suggested page is left if it cannot be stored, that after an exception of another plugin only a draft is left and nobody waits for the lock, and that what is still to be made stays chosen, and nothing else: a page that was there by then kept its mark at first, and the next click made a second one, and `NewsControllerTest` that an autosave that is refused says so instead of dropping the text.
  - Display for readers: `InfoPagesNavigationTest` compares the HTML of the navigation with that of `wp_list_pages()` and holds what it is called for a screen reader. `info-page-blocks.test.js` holds what the settings of the blocks and their previews say, also if the areas cannot be loaded: the settings called the chosen one an area without pages then. `/info/`, the list of an area, both blocks and their settings were seen with 7.2 and Twenty Twenty-Five and with 6.7 and Twenty Twenty-One, as an employee, as somebody for whom a page in between is hidden, and as a head, in English and German, the pages at 320 pixels as well. A word that is longer than the line goes over the edge there, unless the theme breaks it. Missing: the templates, the keyboard, right to left and a screen reader, all of which come with the templates.
  - Display: `InfoPagesTest` holds that a theme shows it with its template for pages, for classic and block themes, and that there is no page before or after it. `InfoPagesListTest` holds what the list says and to whom, and `info-page-panel.test.js` what the panel of the block editor does, also after an undo, without an answer of the server, and while a pattern is edited in the same editor: at first it put its messages there. The list and both editors were seen with 7.2 and 6.7 in a browser, in English and German, the list and the classic form also at 320 pixels; the choice of the page above and taking over an audience were done with the keyboard. **Suggested Info Pages** was seen in the same versions and languages and at 320 pixels, where the pages that are there already stand at the suggestion and not in a column that is closed at first. Missing: a real screen reader, and the pages of the site seen by hand, since nothing leads to a page yet.
  - Multisite: the suite and the leak test run on a network. `NetworkContentsTest` holds that the lists for readers show the pages of the site they are asked on, with the same IDs on both sites. Missing: the form and the list in the admin on two sites.
  - Core: `InfoPagesTest` compares the arguments and the features of the type with those of `page` and is red for each difference that was not decided. The counterparts stand in the document.
  - Suggested pages: `InfoPagesSuggestionsTest` takes them from the plugin and holds that no one names a block, a design or a section that does not exist, that readers see none of our texts but the headings, and that WordPress offers them for a new info page and for nothing else. The block editor of WordPress 7.2 and 6.7 found no fault in the blocks of any of them, and does not count a page made from one as changed. Missing: an automatic test in a browser.
- **Switches for modules:** what is closed while a module is off, and what stays, stands in [modules.md](modules.md). `ModulesTest` takes the modules with a switch from the plugin and registers a type of each.
  - Audience: contents, drafts, files, revisions, comments and the files of a deleted content are gone for a member, the author, a head, the intranet administrator, an administrator of WordPress and a super admin, and their
    number is 0. `LeakTest` asks on every way with the module off, as the author and as the intranet administrator, and `VisibilityTest` compares list and single content for random people.
  - Rights: nobody has any right in the module, also not "somewhere"; the other modules keep theirs. Whoever may change the settings of the site may switch, an intranet administrator without that may not.
  - Input: a value that is no choice counts as off, `null` in the REST API as the default, and nothing stored as on.
  - At once: the switch counts at once in a request that is running, since it is in the key of what is known about a person.
  - Volume: one option, asked for once in a request. It adds no condition while the module is on.
  - State: on again brings back all as it was. A module whose content type does not exist has no switch, and saving the settings then does not switch it off.
  - Failure: there is nothing to refuse. If the options cannot be read, WordPress does not start. Missing: an option that another plugin has taken out of those WordPress loads at once, see the document.
  - Display: a box of the Settings API, seen by hand with news on 2026-12-28 in Chromium. Missing: a test in a browser.
  - Multisite: the suite runs on a network, with a super admin. Each site has its own option. Missing: a test on two sites.
  - Core: a box of the Settings API, as under **Settings > Discussion**.
- **Actions of `admin-post.php`:** two: a WordPress administrator takes the role of the intranet administrator, and ends the reminder of it.
  `AdministratorOfferTest` takes them from WordPress, so that a third one is red.
  - Audience, Display: they show nothing and lead to a screen.
  - Rights: somebody without `manage_options`, a request without the nonce, a right that is gone when the lock is free, and a network that asks for another capability.
  - Input, Volume: they take no value but the nonce, and add one role.
  - At once: whoever has the role already is refused, and it is granted under the same lock as every role. Missing: two processes.
  - State: somebody who has the role for a time or from later on, and somebody who has it.
  - Failure: if the database does not answer, nothing is offered and nothing given. The reason is shown on the settings.
  - Multisite: a super admin is not reminded on each of their sites, and takes the role for one site. Who is no member of it is offered
    nothing: the button was there and always failed, a finding of the cross-check.
  - Core: `admin-post.php`, `check_admin_referer()`, `wp_admin_notice()`, and a button that sends a form, not a link.
- **Admin screens:** the audit log under Tools and the settings in `AuditLogScreenTest`; the choice to delete the data in
  `SettingsScreenTest`; locations and regions in `LocationsScreenTest`, departments and positions in `DepartmentsScreenTest`,
  assignments with the profile and the list of users in `AssignmentsScreenTest`, the list for heads and team leads in `AssignmentListsTest`, granted roles and roles by position in `RolesScreenTest`.
  - Audience: as the REST API. The names of people from other sites are not told for an ID in the
    address either; an example, therefore `partly`.
  - Rights: takes the screens from the menu, for each role of the intranet; WordPress refuses the address
    of a screen that is not in the menu of a user, and checks who may save settings. The forms of a head are named above, and `TermFormTest` holds that only intranet administrators get the lists of regions, departments and positions. Not seen: a
    screen without a place in the menu. The forms for roles offer only what somebody may grant, and `RolesScreenTest` sends what they do not offer. `AssignmentListsTest` holds that the buttons and the filters of the
    assignments are those of the own areas.
  - Input: each value of the address as an array, too long, not UTF-8 and huge; wrong values in each field
    of the forms for a location, a department, an assignment and a role.
  - At once: the audit log only reads, and settings are single values as in WordPress. The form for a location has the
    lock of WordPress; no test opens it twice. Those for terms have none. `HeadquartersTest` has a
    form that is out of date and would take the mark of the headquarters back. A form for an assignment or a role that is out of date changes
    nothing and says what has changed, as far as the person may see it. A link to confirm a role that waits is for the days and the role that were on the screen.
  - Volume: the number of queries is the same with more entries. The list of 200 departments with 5,000
    people took 71 ms by hand. The whole page of 14,000 assignments takes 53 ms, that of the head of a division 28 ms, see [data-model.md](data-model.md#assignments).
    Missing: the time of the other screens with many entries.
  - State: deleted accounts and unknown keys are shown. Missing: a page that no longer exists because
    entries were deleted. A location in use has no link to delete it, and "Empty Trash" goes on with the others.
    A department or position in use has neither link nor box, and the row says why. If several are deleted at once from a list
    that is out of date, WordPress stops at the first one in use, with the reason.
  - Failure: a wrong period is refused with a reason and the old one stays. As in all settings of
    WordPress the typed value is gone, and the same holds for a refused field of a location or department; the reason is shown.
    The forms for an assignment and a role keep it.
    Missing: without a reload of the page, as WordPress adds a term, a refused field is not named; the new row shows what is stored. Missing entries, a log that cannot be read and a search with too many
    matches are said.
  - Display: tried by hand on 2026-12-22 with WordPress 7.2 in Chromium: 1,280 and 320 pixels without
    scrolling sideways, all of it with the keyboard, and right to left. Locations, regions,
    departments, positions, assignments, the profile and the settings were tried in the same way. On narrow screens a row does not say why a
    department cannot be deleted; its form does. On 2026-12-26 the granted roles, the roles by position, the role of a position, the reminder and
    the button for administrators of WordPress, the time zone as text and the assignments without the list followed, each as the people who get to see
    it, in English and German. The two lists of roles and the form to grant one were also seen with WordPress 6.7, at 320 pixels as well.
    Since then the list of roles by position says why somebody cannot confirm one.
    On 2026-12-28 the list of assignments of a team, of two teams and of a department was seen as the people who get to see it, and all of it as Human Resources: in English and German, at 1,280 and 320 pixels, with
    the keyboard, and with WordPress 6.7.
    Missing: a test in a browser, a screen reader, the other screens with WordPress 6.7.
  - Multisite: the suite runs on a network as well. On 2026-12-26 the settings, the departments and the roles by position were seen as a super admin who is
    not a member of the site, and the role of the administrator was taken there with the keyboard. Missing: the other screens as such a super admin.
  - Core: `WP_List_Table`, the Settings API, screen options and help tabs. The only scripts of our own are the two panels in the block editor, for the audience and for the place of news, and there is
    one rule of style: since WordPress 7.2 an opened row on a narrow screen expects a column of boxes, which our lists do not have.
- **Version numbers:** `PluginTest` compares the header, the constant, `readme.txt` and
  `package.json`.
