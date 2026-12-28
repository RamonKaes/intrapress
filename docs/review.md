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

## Matrix

| Entry | Audience | Rights | Input | At once | Volume | State | Failure | Display | Multisite | Core |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Source files | – | ✓ | – | – | – | – | – | – | – | ✓ |
| Hooks for others | – | – | – | – | – | – | – | – | – | ✓ |
| Requests to other servers | – | ✓ | – | – | – | – | – | – | – | – |
| Tables, install, upgrade, uninstall | – | – | partly | partly | partly | ✓ | partly | – | partly | ✓ |
| Audit log | – | – | partly | partly | partly | partly | partly | – | ✓ | ✓ |
| REST API | ✓ | ✓ | ✓ | partly | partly | partly | partly | – | partly | ✓ |
| Post types and taxonomies | partly | ✓ | ✓ | partly | partly | ✓ | partly | partly | partly | ✓ |
| Admin screens | partly | ✓ | partly | partly | partly | partly | partly | partly | partly | ✓ |
| Search, feeds, sitemaps | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* | *step 11* |
| Files | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* | *step 14* |
| Emails | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* | *step 18* |

An entry that fits no row is a new row.

## What holds the cells

- **Source files:** `SourceGuardTest` finds files that run when requested directly (Rights) and
  declarations without `@since` (Core). The rest of the coding standards is held by
  `composer lint` and `composer analyse`. The other questions do not apply to a file as such.
- **Hooks for others:** `SourceGuardTest` finds callbacks nobody can remove, and hooks that are
  not documented where they fire or in [hooks.md](hooks.md). The only hook hands on no value, so
  there is nothing yet that could be wrong in it.
- **Requests to other servers:** `SourceGuardTest`. There are none, so no other question applies.
- **Tables, install, upgrade, uninstall:** What is stored where, and the counterpart in WordPress
  for each event, stands in [data-model.md](data-model.md).
  - Audience, Display: it shows nothing.
  - Rights: it has no way in of its own. WordPress checks who may activate and delete plugins and
    sites.
  - Input: `UninstallGuardTest` stores values that are no choice, and nothing is deleted. Missing:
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
  - State: `SchemaGuardTest` takes each older version from `tests/fixtures/schema.php` and compares
    the result with a new installation, `DataModelGuardTest` refuses a changed table without a new
    version. `InstallerTest` has the failed upgrade, the dead lock and the way back to older code.
    `UninstallGuardTest` takes tables, options, user meta and events from the plugin: all gone if chosen, all there
    otherwise.
  - Failure: `InstallerTest` holds that a failed upgrade is not recorded as done and is tried
    again. Missing: nobody is told; the error stands in the log of the server only.
  - Multisite: `NetworkTest` has new sites, deleted sites with and without the plugin loaded, a live
    site that the database or the object cache does not find for a moment, and an uninstall in which
    only some sites chose to delete or have the plugin. Missing: several networks in one
    installation.
  - Core: `DataModelGuardTest` holds that the document names every table, column and option, and
    `SourceGuardTest` that no option is stored outside of the list the uninstall uses.
- **Audit log:** What is recorded, by whom it is read and why it is built this way, stands in
  [audit-log.md](audit-log.md). This row is the writing, the deletion and the privacy tools.
  - Audience, Rights, Display: it has no way in and shows nothing of its own; see the REST API and
    the admin screens. WordPress checks who may use the privacy tools.
  - Input: `AuditLogTest` hands `Log::record()` undeclared fields, wrong types, and roles that are
    too long or not UTF-8. `RetentionTest` and `AuditPrivacyTest` have broken values of the options
    and of the lists of other plugins. Examples, therefore `partly`.
  - At once: an entry is one statement, and deleting twice deletes nothing more. No test starts two
    requests at the same time.
  - Volume: measured with 100,000 and 1,000,000 entries, see
    [data-model.md](data-model.md#the-audit-log). `RetentionTest` holds the batches and that a run
    ends in time. Missing: a real run over many entries that are over at once.
  - State: `AuditLogTest` has a site without the table and a change without a difference,
    `WordPressChangesTest` deleted users, `AuditQueryTest` entries that are over and an ID that was
    given again. Missing: a guard that finds a change of rights without an entry; it needs the
    changes of the later steps. A single capability given to a user and a change of a role have no
    entry; step 8 has to decide about them.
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
  from the server: those of the audit log, of locations with their revisions, and of regions, with an
  object behind each. What a request changes is taken back before the next. It does not see `admin-ajax.php` and
  `admin-post.php`: the plugin uses neither, and an action there would be a new row.
  - Audience: no route answers a visitor, not even with a count, and no refusal tells whether an
    object exists. The audit log has no audience but its readers. `AuditQueryTest` holds that a search tells nothing about the addresses of people
    the reader may not list, nor how many of them there are on other sites. Audiences of contents
    come with step 11.
  - Rights: each role of WordPress is let through or refused as the guard has it written down; a new
    route without such a line is red.
  - Input: wrong types, missing, too long, not UTF-8 and huge values, in parameters and in the path,
    neither fail nor cause an error of the database.
  - At once: see the post types. Missing: as in WordPress, the later of two changes wins without a word.
  - Volume: `AuditLogControllerTest` and `LocationsControllerTest` count queries with more entries.
    WordPress asks for the revisions of each location in a list one by one, as for posts. Missing: a guard
    for all routes.
  - State: `AuditLogControllerTest` has entries that are over and deleted accounts,
    `LocationsControllerTest` a location that is in use, in the Trash or gone.
  - Failure: refused values have a status and a reason, and a route that hides that the tables of the
    plugin cannot be read is red. Missing: a search for people whose own query fails finds nobody.
  - Display: it shows nothing.
  - Multisite: the suite runs on a network as well; `AuditQueryTest` and `WordPressChangesTest` hold
    that a site reads its own log. Missing: a guard that asks each route on two sites.
  - Core: routes without a schema, a description, a permission check or a true answer to their own
    schema, in each context they offer, are red. The routes of locations and regions are the controllers of
    WordPress.
- **Post types and taxonomies:** locations and regions; the rules stand in [locations.md](locations.md).
  `ContentTypeGuardTest` takes the types and their fields from WordPress and puts words into them that
  stand nowhere else.
  - Audience: a visitor, a subscriber and an editor find none of the words, neither in the front end by ID,
    name, type, author, archive, preview, search or feed, nor in any REST route of any plugin, a sitemap, an embed, the links
    of the editor or XML-RPC. The same holds while the plugin is off, except that an editor who knows an ID can
    read a name with XML-RPC; WordPress decides that alone. Visitors can see the names of the
    types in `/wp/v2/types`, as those of WordPress. Not seen: `admin-ajax.php`, response times, themes and other plugins that
    query without asking for rights.
  - Rights: types with the rights of posts or outside of `intrapress/v1` are red. `LocationsTest` asks
    every right of the plugin for each role. Scopes and grants come with step 8.
  - Input: one rule for each field, `Field::normalize()`. `LocationsTest` holds it for wrong types, unknown, too
    long and not UTF-8, and that everything offered is accepted; `RestGuardTest` tries every parameter.
  - At once: WordPress warns if somebody else has the form open. Missing: an assignment that is added in the moment
    in which its location is deleted; step 6 has to look at the location when it stores one.
  - Volume: list and REST API are counted with 54 locations. Missing: more than that, and the Trash, which asks for
    each of its locations whether it is in use.
  - State: `LocationsTest` has drafts, the Trash and back, a location in use, also if that is over, the
    daily deletion, and the deleted account of whoever added it. The log is held against each of these changes.
  - Failure: if the database does not answer, nothing is deleted. Missing: WordPress does not notice a post meta that could
    not be stored.
  - Display: see the admin screens.
  - Multisite: the suite runs on a network, `UninstallGuardTest` for a site of its own. Each site has its own
    locations. Missing: a test that looks for those of another site.
  - Core: post type, taxonomy, registered post meta, revisions and meta capabilities of WordPress.
    `DataModelGuardTest` holds that each type and field is documented.
- **Admin screens:** the audit log under Tools and the settings in `AuditLogScreenTest`; locations and regions in
  `LocationsScreenTest`.
  - Audience: as the REST API. The names of people from other sites are not told for an ID in the
    address either; an example, therefore `partly`.
  - Rights: takes the screens from the menu, for each role of WordPress; WordPress refuses the address
    of a screen that is not in the menu of a user, and checks who may save settings. Not seen: a
    screen without a place in the menu.
  - Input: each value of the address as an array, too long, not UTF-8 and huge; wrong values in each field
    of the form for a location.
  - At once: the audit log only reads, and settings are single values as in WordPress. The form for a location has the
    lock of WordPress; no test opens it twice.
  - Volume: the number of queries is the same with more entries. Missing: the time with many of them
    is measured for the query, not for the screen.
  - State: deleted accounts and unknown keys are shown. Missing: a page that no longer exists because
    entries were deleted. A location in use has no link to delete it, and "Empty Trash" goes on with the others.
  - Failure: a wrong period is refused with a reason and the old one stays. As in all settings of
    WordPress the typed value is gone, and the same holds for a refused field of a location; the reason is shown. Missing entries, a log that cannot be read and a search with too many
    matches are said.
  - Display: tried by hand on 2026-12-22 with WordPress 7.2 in Chromium: 1,280 and 320 pixels without
    scrolling sideways, all of it with the keyboard, and right to left. Locations and regions
    were tried in the same way, also with 320 pixels and right to left. Missing: a test in a browser,
    a screen reader, WordPress 6.7.
  - Multisite: the suite runs on a network as well. Missing: the screens as a super admin who is not
    a member of the site.
  - Core: `WP_List_Table`, the Settings API, screen options and help tabs. There is no stylesheet and
    no script of our own.
- **Version numbers:** `PluginTest` compares the header, the constant, `readme.txt` and
  `package.json`.
