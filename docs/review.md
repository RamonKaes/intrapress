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

## Matrix

| Entry | Audience | Rights | Input | At once | Volume | State | Failure | Display | Multisite | Core |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Source files | – | ✓ | – | – | – | – | – | – | – | ✓ |
| Hooks for others | – | – | – | – | – | – | – | – | – | ✓ |
| Requests to other servers | – | ✓ | – | – | – | – | – | – | – | – |
| Tables, install, upgrade, uninstall | – | – | partly | partly | partly | ✓ | partly | – | partly | ✓ |
| Audit log | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* | *step 3* |
| REST API | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* |
| Post types and taxonomies | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* |
| Admin screens | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* | *step 4* |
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
    `UninstallGuardTest` takes tables and options from the plugin: all gone if chosen, all there
    otherwise.
  - Failure: `InstallerTest` holds that a failed upgrade is not recorded as done and is tried
    again. Missing: nobody is told; the error stands in the log of the server only.
  - Multisite: `NetworkTest` has new sites, deleted sites with and without the plugin loaded, and an
    uninstall in which only some sites chose to delete. Missing: several networks in one
    installation.
  - Core: `DataModelGuardTest` holds that the document names every table, column and option, and
    `SourceGuardTest` that no option is stored outside of the list the uninstall uses.
- **Version numbers:** `PluginTest` compares the header, the constant, `readme.txt` and
  `package.json`.

## Guards that wait for their entry

These run already and are shown a breach in each run, but the plugin has nothing for them to
check yet. They carry a cell only once the entry exists.

- `RestGuardTest`: every route of `intrapress/v1` has a permission check, a schema and described
  parameters, refuses visitors with 401, and answers malformed values without failing.
- `ContentTypeGuardTest`: every post type and taxonomy has its own rights and stays in
  `intrapress/v1`.
