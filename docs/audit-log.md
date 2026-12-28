# Audit log

Who changed which right or setting, and when. A company needs it to prove who could see or do
what, and why. The screen is under **Tools > Audit Log**.

## What is recorded

| Change | Recorded as |
| --- | --- |
| A user gets or loses a role of WordPress, also as a new user or with WP-CLI | One entry per role, in the log of the site the role is for |
| A user gets or loses single capabilities of WordPress, or is denied some, for example with `wp user add-cap` | One entry for what came and one for what went, with the names |
| A role of WordPress may do more or less, is added or deleted | The same, with the role |
| A user is deleted or removed from a site of a network | One entry per role they had there, and one for their single capabilities |
| A person gets a role in the intranet, its days change, or it is withdrawn | One entry about the person, with role, area and days |
| An administrator of WordPress takes the role of the intranet administrator | One entry of its own, "Role of the intranet administrator taken", with the same values |
| The role that comes with a position is confirmed, declined or withdrawn, also because the person gets another place or the assignment is deleted | One entry about the person, with role, area and days |
| Super admin granted or revoked | One entry, in the log of the main site |
| The period after which entries are deleted, whether deleting the plugin deletes its data, whether regions are used as audience, which modules are on, and the time zone of the site | One entry if the effect changes |
| A location is added, becomes active or a draft, goes to the Trash or comes back, or is deleted | One entry with its status |
| A location gets another time zone, or that of the site | One entry with both. The one about a deleted location does not name it. |
| Another location becomes the headquarters, or none | One entry for each location that got or lost the mark |
| A location is put into a region or taken out of one | One entry for each region, with the location as object |
| A region is added, moved or deleted | One entry with the region it belongs to. The regions below a deleted one move up to that, without an entry of their own. |
| A department is added, moved or deleted, or its inheritance is switched | One entry with its parent and its inheritance |
| A position is added | One entry without values |
| A position gets another role, or none, or is deleted | One entry with the role. None for each person in it, whose role ends or waits by that. |
| An assignment is added, changed or deleted | One entry about the person, with department, location, position, main task and days. A transfer has two. |
| Another audience is chosen for a content | One entry with the ID of the content and all rules before and after |
| A content gets another sender | One entry with the ID of the content and the area before and after |

Later steps add their own changes.

**Why audiences and senders are recorded.** Who may see what is the question the log answers, and an audience decides that as much as a right does. Nothing else keeps it: a
content has no revisions of its rules. The sender decides who has a right for the content. An entry has the ID of the content and the IDs in the rules, never the title or the text. The screen shows the title only to
those who may edit the content, and what the rules name only to those who may see departments, positions and locations: being Auditor makes nobody the audience. Regions are
recorded for the same reason, also while the site does not use them as audience, so that it can be said later who belonged to one.

An entry has at most 25 capabilities, so that it fits into its column whatever their names are. More of them are several entries.

An entry has the time, the person who made the change, how it was made (on the site, with WP-CLI or
as a scheduled task), the action, the object, the person it is about, and the values before and
after.

**Not recorded:**

- **Reading.** An entry needs a difference between before and after, so there is no way to record
  that somebody opened something. IP addresses and browsers have no column.
- **What happens in protected areas,** such as those of committees. The log says that something
  changed, for whom and who did it, but not what. This is decided once for each kind of object, in
  `Object_Type::is_protected()`, and `Log::record()` drops the values whatever it is given. Of the granted roles only those
  in a committee are protected, so whoever records one says so. The same holds for a content that is meant for a committee or written by one, and for one with a rule or a sender this version does not know, since that could be about one.
- Name, address and the other fields of a location, and the names of regions. They change nobody's rights, and name and address are free
  text. Who changed them is in the revisions of the location. The log shows its name of today. The time zone is recorded, because the days of
  roles and assignments begin and end by it, and their own entries do not show that. It says nothing about each of the people there.
- Names, descriptions and locations of departments, and the names of positions, for the same reason. Terms have
  no revisions.
- What code gives somebody for a single request, with the filters `user_has_cap` or `map_meta_cap`. Nothing is stored then.
- Roles that another plugin adds in memory only, without storing them.
- That an assignment or a granted role begins or ends by its date: nobody does anything then. The entry has the days that were entered.
- That a department or position is archived. It changes nobody's rights.
- Channels of news: whether the site uses them, which there are, and which an item has. They say what an item is about, and not who sees it.
- That a content is deleted, and with it its audience: nobody can see it any more. The entries before that stay.
- Changes before the plugin had its table: the first administrator of a new site is not in its log.

## Who may read it

The Auditor and the Intranet Administrator, see [permissions.md](permissions.md#roles). On a network super admins as well. The
capability is `intrapress_read_audit_log`. It is a meta capability, as `edit_post` is: nobody has it stored, and
`current_user_can()` hands on the answer of the permissions.

An administrator of WordPress without one of these roles does not read it. Nor does a head of a location or department, also not for
their own area: an entry says who did something at which time, and that is a way to watch people. The Auditor changes nothing, so
somebody can check the rights without having them.

Nobody can write, change or delete an entry, neither on the screen nor with the REST API. Somebody
with access to the database or to the code can; no plugin can prevent that.

On a network, the administrator of a site sees the names in the log of that site, also those of
people who are not its members, such as a super admin. They find these people by that name only, not
by username or email address, and an address with the ID of anybody else shows no name.

## Recording a change

`Log::record()` is the only way in:

```php
Log::record(
	Action::User_Role_Added,
	$user_id,                              // ID of the object.
	array(),                               // Values before.
	array( Field::Role->value => $role )   // Values after.
);
```

If the change concerns a person who is not the object, their ID is the next argument. The last one says that this object is in a
protected area although others of its kind are not. The time, the acting person and the origin are not arguments, so that no caller can get them wrong.

Call it after the change went through, with the state before and after it. Values that did not change
are left out, and if nothing is left, nothing is recorded.

For a new kind of change:

1. Add a case to `Action`, with its object, its fields and its label.
2. Add missing cases to `Object_Type` and `Field`. PHPStan refuses an object that does not say
   whether it is protected, and a field without a type and a label.
3. A person is never a value, but the object or the argument for the person. The privacy tools could not find
   them otherwise.
4. Free text is never a value. It could hold what the log must not know.

Keys are stored and never change; labels are translated when the entry is shown. A case stays as long
as entries with it can exist. An entry whose key is unknown, from a newer version for example, shows
the key.

## If an entry cannot be written

The change stays, and the log says that it is incomplete: the screen and Site Health show when an
entry was last lost. Undoing the change instead would mean that a full disk keeps an administrator
from taking a right away. The error itself is in the log of the server, as for every query in
WordPress.

A site without the table, on which the plugin is not active, records nothing and reports nothing. If
the table is missing because an upgrade failed, a change that is lost meanwhile is noted as well.

A log that cannot be read does not look empty: the screen says so, the REST API answers with 500, and
a request for an export or an erasure stops with an error.

## How long entries stay

One year, unless the site chooses 30 to 3,650 days under **Settings > IntraPress**. A year, so that a
yearly review sees all of it. At least 30 days, so that whoever shortens the period to hide
something leaves an entry about that which others have a month to see.

A daily event deletes what is over, 1,000 entries per statement. Entries that are over are not shown
either, so the period holds even if WP-Cron does not run. On a network each site has its own
period and event.

## Personal data

| Tool of WordPress | What the plugin does |
| --- | --- |
| Export Personal Data | Adds the entries by and about the person. Other people in them are not named. |
| Erase Personal Data | Keeps the entries and says why: they prove who had which rights, and end after the period. |
| Privacy policy guide | Suggests a text, with the period of the site |

The log stores the ID of a person and no name. The name comes from the account, so it is gone from
all entries as soon as the account is deleted. An account that is younger than an entry is somebody
else's and not shown for it.

In some countries a company has to agree on such a log with the representatives of its employees.

## REST API

| Route | Method |
| --- | --- |
| `/intrapress/v1/audit-log` | `GET` |
| `/intrapress/v1/audit-log/<id>` | `GET` |

Visitors get 401, users without the right 403.

| Parameter | Limits the entries to |
| --- | --- |
| `actor`, `user` | Those made by a user, those about a user; 0 for none |
| `search` | Those made by or about people whose name contains the text, or whose ID it is. The username and email address count for users the reader may list. More than 100 people in the log are refused with 400. |
| `action` | An action |
| `object_type`, `object_id` | An object |
| `after`, `before` | A period |
| `order`, `page`, `per_page`, `context`, `_fields` | As in the routes of WordPress, with `X-WP-Total` and `X-WP-TotalPages` |

An entry has IDs and keys, and links to the account of whoever made the change. The period is the
setting `intrapress_audit_log_retention_days` of `/wp/v2/settings`.

## Counterparts in WordPress

| Part | Counterpart |
| --- | --- |
| Table and its keys | `wp_posts` with `type_status_date`; see [data-model.md](data-model.md#intrapress_audit_log) |
| Right | Meta capabilities in `map_meta_cap()` |
| Screen | `WP_Posts_List_Table`: filters above the table, screen options, help |
| REST API | `WP_REST_Posts_Controller` |
| Deletion | `wp_scheduled_delete` |
| Personal data | Exporters, erasers and `wp_add_privacy_policy_content()` |
