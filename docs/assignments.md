# Assignments

Who works in which department, at which location and in which position, from when to when. Rights and audiences of later
steps ask them who belongs where. The screen is under **Organization > Assignments**, see [below](#screens), and everybody sees their own in
their profile.

## What an assignment has

| Field | In the REST API | Rule |
| --- | --- | --- |
| Person | `user` | An account of this site. It cannot be changed: an assignment of somebody else is another assignment. |
| Department | `department` | ID, or 0 for a main location, see below |
| Location | `location` | ID, or 0 for all locations |
| Position | `position` | ID, or 0 for none |
| Main task | `main_task` | Whether it has the mark, see below |
| First day | `first_day` | Such as `2027-01-15`, between 1900 and 2199, also in the past or in the future |
| Last day | `last_day` | The last day that counts, or `null` for an open end |

There are two kinds, and none can become the other:

- **A task** has a department. Somebody can have any number of them at the same time, such as Team Lead in Sales in
  Hamburg and Deputy in Sales in Munich.
- **The main location** has no department, no position and no mark. It says where somebody has their place, whatever they work on.

Department and location belong together. Somebody in Sales in Hamburg and in IT in Munich is not in Sales in Munich.
That is why they are one row and not two lists.

A **role** can come with the position, such as Team Lead. The assignment holds at once, the role only after somebody who may grant it has confirmed it. The rules are
in [permissions.md](permissions.md#roles-by-position).

### All locations

A task with location 0 is for the department wherever it exists, also at locations that are added later. So this
person is one of the people of Sales in Hamburg. They are not one of the people of Hamburg, though: a question about a location without a
department means those who work there. `Unit` has this rule for PHP and for the database.

### Main task and main location

**Whoever has a task has exactly one main task.** That holds at every moment, without anybody having to do something:

1. Of the tasks that hold now, it is the one with the mark.
2. If two have the mark, because the new main task has begun and the old one goes on, it is the one that began last.
3. If none has it, it is the one that began first.

If somebody marks a task that holds now, the others that hold now lose the mark. **Main location:** the days of two cannot overlap, so
there is one at most. `Assignments::main_task()` and `Assignments::main_location()` answer both.

### What is refused

| Case | Answer | Why |
| --- | --- | --- |
| The same person, department, location and position on the same day twice | 409 | It would say nothing new. One after the other is fine. |
| Two main locations on the same day | 409 | "Transfer" is the way to move. |
| A department at a location at which it does not exist | 400 | The mistake is in one of both, and only a person can say in which. A warning would be gone after a click. A department whose locations are not stated can be chosen everywhere. |
| A location that is a draft or in the Trash, a department or position that is archived | 400 | Nobody new should get there. |
| A last day before the first | 400 | – |

What an assignment keeps is not checked again. If a department is archived, a location goes to the Trash or a department is
taken off a location, its people stay assigned, and somebody can still end or correct their assignments.

## Days and time zones

People think in days, so the days are what is stored, and both count. An assignment begins at midnight at its location and
ends at midnight after its last day. For all locations, and for a location without a time zone, the time zone of the site holds.
A day has 23 or 25 hours when the clocks change, and where midnight itself is skipped, the day begins with its first moment.

`starts_at` and `ends_at` are these moments in UTC, for the queries. They follow from the days, never the other way
around:

- If the location or the site gets another time zone, the days stay and the moments are worked out again. That is no
  change of an assignment, so the audit log has no entry.
- A daily event does the same, because countries change their rules, and PHP learns of it with an update.

An assignment begins and ends by its date. Nothing has to run for it, so WP-Cron can be late or off.

After a move from Tokyo to Hamburg there are hours that belong to neither, and after one from Hamburg to Tokyo there are hours
in which both hold. Then the new one is the main location.

## Transfer, end, correct, delete

| Action | For | Effect | In the audit log |
| --- | --- | --- | --- |
| Transfer | Somebody changes department, location or position | The old one ends on the day before the new one begins, unless it ended earlier. Both stay readable. | The old one changed, the new one added |
| End | Somebody leaves without a new one | It gets a last day, also in advance. | Changed, with the last day |
| Correct | Something was entered wrongly | The values are replaced, and the list no longer has the old ones. | Changed, with the values before and after |
| Delete | It never existed | It is gone. | Deleted, with all its values |

"Transfer" is one step, so nobody is without a department because the second half was forgotten. If the new assignment is refused,
the old one stays as it is.

A transfer begins without the confirmation of the role that came with the old position. What a correction does to it stands in
[permissions.md](permissions.md#what-ends-a-confirmation).

The entry says what somebody did, not what the date does: that an assignment begins or ends has no entry. The days are in
the entry in which they were entered.

## One change at a time

Two people can change the same person at once, or somebody can delete a department in the moment in which another one assigns people to it.
Checking first and writing then is not enough, because the other request can come between both. A unique
key does not help either: "no two on the same day" cannot be said in one.

So one request at a time changes the organization. `Lock` is a row of the options, as WordPress makes it for its
updates. It is held while

- an assignment is added, changed or deleted, or the role that comes with it is confirmed, declined or withdrawn,
- a role is granted, changed or withdrawn, or the last intranet administrator could go,
- a department gets a parent,
- a content gets another audience,
- a department, position, region or location is deleted for good.

A change takes a few milliseconds. Others wait for up to five seconds and are then refused with 503, and nothing is changed. The lock of a
request that died passes on after a minute. Reading never waits.

**A form that is out of date.** The form knows how the assignment was when it was opened. If somebody else has changed it since, nothing is
written: the form says what it is now, keeps what was typed, and can be sent again. If the person may not see the new place, it only says that it was changed. In the REST API the later change wins, as
everywhere in WordPress.

## Who may do what

| Right | For |
| --- | --- |
| `intrapress_read_assignments` | See assignments |
| `intrapress_edit_assignments` | Add, transfer, end and correct |
| `intrapress_delete_assignments` | Delete |

Who has them, and where, stands in [permissions.md](permissions.md#roles): Human Resources and the Intranet Administrator everywhere, a Team Lead and a
Head of Department in their area. Only the first two delete.

| Ask with | It is about |
| --- | --- |
| Nothing | All assignments, such as the list |
| The ID of a person: `current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id )` | All of that person. **Everybody may read their own.** |
| An `Assignment` | That one: its place or its person |

- **A change needs the right for the old and for the new place,** and `Editor` asks for both while nobody else can change them, see
  [permissions.md](permissions.md#assignments). Nobody can pull people out of another department, or push them into one.
- **The main task** is about all tasks of a person, so it needs the right for the person. If somebody without it begins a marked
  assignment earlier, two can have the mark, and the later one counts. The form has the field only for those with that right.
- A main location belongs to no department, so nobody but the first two sets it.
- Who asks for an assignment without the right for it gets the same answer as for one that does not exist.
- The list shows all or nothing, in the REST API as well. A list of what belongs to an area is not there yet.

### Screens

| Who | Has under **Organization > Assignments** |
| --- | --- |
| Human Resources, Intranet Administrator | The list of all, and every form |
| Team Lead, Head of Department | The forms, without the list. The page says for which areas, and **Add Assignment** offers only what is in them: their department with those below it, at their location or at all of them. |

After a change the page shows a Team Lead what they have just saved, with links to correct, transfer or end it. A list of their people is not there yet. So nothing on the page tells
of anybody else: neither a list that is empty nor a number nor the name behind an ID in the address. The person is entered by username or email address, so the form says whether an account exists.

**Add Main Location** is only for those who may assign at a whole location, which no role but the first two can.

## How long they stay

| Event | Effect | Counterpart in WordPress |
| --- | --- | --- |
| It ends | It stays in the list as long as the person has an account. | – |
| The account is deleted | All assignments go with it, also if somebody inherits the posts: they say something about a person and are no content. The audit log has them until its period is over. | The user meta |
| On a network, the person leaves the site | The assignments of that site go, those of other sites stay. | The role on that site |
| The person gets another role, or none | None | – |
| Location, department or position is deleted | Refused as long as an assignment refers to it, also one that is over, see [locations.md](locations.md#what-happens-to-a-location) and [departments.md](departments.md#what-happens-to-a-department-or-position) | – |

There is no period after which ended assignments are deleted by themselves. Which one is right depends on the country and on what the organization has
agreed on, and what is deleted cannot be brought back. Until then they can be deleted one by one, or with the tool to
erase personal data.

| Tool of WordPress | What the plugin does |
| --- | --- |
| Export Personal Data | Adds all assignments, with the role that comes with the position and whether it is confirmed |
| Erase Personal Data | Deletes those that are over. Current and future ones stay, and it says why: they give access. |
| Privacy policy guide | Suggests a text |

## REST API

| Route | Methods |
| --- | --- |
| `/intrapress/v1/assignments` | `GET`, `POST` |
| `/intrapress/v1/assignments/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |

- `POST` with `replaces` and the ID of another assignment is a transfer. What is not given stays as it was.
- `DELETE` needs `force`, or it answers 501: there is no Trash.
- Besides its fields, an assignment has `status`: `current`, `upcoming` or `ended`. `role` is the key of the role that comes with the position, or empty, and `role_status` is `waiting`, `confirmed` or
  `declined`. Neither can be changed here; that is what [`/confirmations`](permissions.md#screens-and-rest-api-for-roles) is for.
- The list takes `user`, `department`, `location`, `position`, `status`, `search`, `orderby` with `person` or `first_day`, and the parameters every list
  of WordPress has. 0 is a value: `department=0` finds the main locations. `department` does not include the sub-departments; the screen does.
- `search` finds names. Usernames and email addresses count only for those who may list users.
- A page behind the last one is refused with 400, as in a list of posts.
- If the tables cannot be read, the answer is 500 and never an empty list.

## Why it is built this way

- **A table.** See [data-model.md](data-model.md#decision) for the measurement.
- **Days and moments.** `wp_posts` has the time of the site and UTC side by side for the same reason: one is what somebody
  entered, the other is what is compared. Here the first one leads, because a time zone can change.
- **Own forms and no script.** The screen is a `WP_List_Table`, and each action is a page with a form, as "Edit User" is. The person is
  entered by username or email address, as under **Users > Add User** on a network. A list with 5,000 names would be no help.
- **The column under Users** shows what holds now. `Assignments::prime()` loads all people of the page with one query, as
  `update_meta_cache()` does.
- **The cache** has all assignments of a person, whatever the time is, and the time is compared afterwards. So it does not have to know
  when one begins. After a change `last_changed` gets a new value, as for posts and terms.

## For the code of later steps

| Question | Answer |
| --- | --- |
| What has this person now? | `Assignments::current( $user_id )` |
| All of a person, with the past and the future | `Assignments::of( $user_id )` |
| The same for many people | `Assignments::prime( $user_ids )` first |
| Who is in these departments, at this location? | `People::find( array( new Unit( $department_ids, $location_id ) ), $page, $per_page )` |
| How many people would that reach? | `People::count( $units )`; somebody who fits twice counts once |
| Does this assignment belong there? | `( new Unit( $department_ids, $location_id ) )->has( $assignment )` |
| Change something | `Editor::add()`, `change()`, `transfer()`, `delete()`, with `$may` for whoever is logged in |
| Which role comes with it, and does it count? | `Role_By_Position::of( $assignment )`, then `status()` |

- A `WP_Error` means that the database did not answer. **It is never "no assignments":** whoever decides about access has to refuse then.
- `Unit` takes IDs as they are. Whether the sub-departments belong to it is decided by whoever builds it.
- **None of these classes decides about a right.** `Assignments`, `People` and `Query` ask nobody. `Editor` asks what it is given as `$may`, for the
  old and the new place, right before it writes. Without `$may` it is a change by the system. A guard holds that every form and route hands it over.
- Something else that must not change while an assignment is written has to take the `Lock` as well.

The times of these questions with 5,000 people are in [data-model.md](data-model.md#assignments).

## Counterparts in WordPress

| Part | Counterpart |
| --- | --- |
| Table and its keys | `wp_term_relationships`, see [data-model.md](data-model.md#intrapress_assignments) |
| Days and moments | `post_date` and `post_date_gmt` |
| Lock | `WP_Upgrader::create_lock()` |
| Rights | Meta capabilities in `map_meta_cap()` |
| Screen | `WP_Users_List_Table`, screen options, help |
| REST API | `WP_REST_Users_Controller`, also without a Trash |
| Cache | `last_changed` of `wp_cache_get_last_changed()`, `update_meta_cache()` |
| Personal data | Exporters, erasers and `wp_add_privacy_policy_content()` |
