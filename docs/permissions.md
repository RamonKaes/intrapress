# Permissions

May this person do this, in this area, on this day, and why? One class answers that, `Permissions\Access`, and
`current_user_can()` hands on its answer. No part of the plugin decides about rights in a way of its own.

## The rules

1. **Nothing is allowed without a permission.** Nobody can do something because nothing forbids it.
2. **Permissions add up.** Who has two roles may do what either of them allows. There are no prohibitions, so taking a
   role away never gives anybody more.
3. **A permission holds in its area and nowhere else.**
4. **A committee is protected.** Only its own roles reach into it. Everybody else gets `do_not_allow`, which in WordPress
   stops a super admin as well.
5. **If the database does not answer, the answer is no,** for everybody.
6. **There is always an intranet administrator,** see [below](#the-last-administrator).

## Parts of a permission

A **right** is one of seven in a **module**:

| Right | For example |
| --- | --- |
| `read` | See who works where |
| `create` | Add a location |
| `edit` | Assign people |
| `publish` | Publish news |
| `approve` | Approve the news of others |
| `delete` | Delete an assignment |
| `manage` | What concerns more than one object: the headquarters, the tree of departments |

The modules are `locations` with the regions, `departments`, `positions`, `assignments`, `audit_log` and `news`. The last one has roles,
but no contents yet.

A **role** is a set of rights. A **grant** gives a person a role in an **area**, from a first day to a last day or an open end.

| Area | Reaches |
| --- | --- |
| `organization` | Everything but the committees |
| `location` | The location and every team at it |
| `department` | The department and its teams at all locations |
| `team` | A department at one location, such as Sales in Hamburg |
| `committee` | That committee |

- An area reaches itself and what is smaller, never what is larger. Who leads Sales in Hamburg has no right that is asked for
  Sales everywhere.
- A department does not reach its sub-departments yet. The inheritance comes with step 9, and `Access::reaches()` is its
  place.
- A kind of area this version does not know gives nobody anything. So a new kind can be added, and going back to older code
  opens nothing.

## Roles

They stand in `Permissions\Roles` and nowhere else. Names and number can still change.

| Role | Key | Area | Rights |
| --- | --- | --- | --- |
| Editor | `editor` | Any | News: create, edit, publish, delete |
| Team Lead | `team_lead` | Department, team | As Editor; assignments: read, edit |
| Head of Department | `head_of_department` | Department, team | As Team Lead; news: approve; departments: read, edit |
| Head of Location | `head_of_location` | Location | As Editor; news: approve; locations: read, edit |
| Human Resources | `human_resources` | Organization | Assignments: read, edit, delete; locations, departments, positions: read |
| Committee Chair | `committee_chair` | Committee | News: create, edit, publish, approve, delete |
| Auditor | `auditor` | Organization | Audit log, locations, departments, positions: read |
| Intranet Administrator | `administrator` | Organization | Every right in every module |

Two permissions come without a grant:

- **Everybody** may read their own assignments (role `employee`, area `person`).
- **A super admin of a network** is Intranet Administrator on each of its sites, because WordPress gives them every capability
  by definition. In a committee they have no rights.

A grant whose role does not exist, or may not have that kind of area, gives nothing.

### Not roles of WordPress

A role of WordPress holds for the whole site and always. It knows no area and no last day, and an account usually has one. So
the roles of the plugin are its own, and WordPress keeps its own. Both are asked through `current_user_can()`.

**Who has no role in WordPress has no rights in the intranet either.** "No role for this site" locks somebody out here as well, whatever was
granted. The check is the capability `read`, which each role of WordPress has.

**An administrator of WordPress is not an intranet administrator by that alone.** When the table of the granted roles is created,
everybody with `manage_options` on that site gets the role, so nobody loses anything with the update. Who becomes administrator of WordPress later needs a
grant. That is what makes a list of administrators, a last one, and an entry in the audit log possible. An administrator of WordPress can
still install code that does anything; no plugin can prevent that.

What belongs to the site and not to the intranet stays with the rights of WordPress: the settings of the plugin need
`manage_options`, and the choice to delete all data needs the right to delete plugins.

## Asking

```php
current_user_can( Capabilities::EDIT_ASSIGNMENTS, $assignment );
current_user_can( 'edit_post', $location_id );
current_user_can( Capabilities::READ_AUDIT_LOG );
```

The second value says what it is about:

| Value | Area |
| --- | --- |
| None | The whole organization. A list or a menu item without an object is for those who may see all of it. |
| ID of a location or department, also through `edit_post`, `edit_term` and the like | That one |
| ID of a person, with a right for assignments | All of that person, so only the organization or the person themselves. An object of WordPress with the same ID is something else. |
| `Assignment` | Its place, or the person: one of both is enough |
| `Scope` | That area |
| A region, a position, or something unknown | The whole organization |

Every right of the plugin is a meta capability in `Capabilities`. Nobody has it stored. `map_meta_cap` turns it into `exist`, which
everybody has, or into `do_not_allow`.

Two questions are always about the whole organization, also for somebody who may edit the object:

- **The status of a location,** and its regions and the headquarters. A draft is no longer offered to anybody. `current_user_can(
  Capabilities::CREATE_LOCATIONS )` decides about the status; whoever has only one location sees it as text. The way to the Trash and back
  needs `Capabilities::DELETE_LOCATIONS`, also for somebody who writes that status into the form.
- **The parent of a department and its inheritance,** with `Capabilities::MANAGE_DEPARTMENTS`.

If the granted roles cannot be read, a refusal of the REST API would look as if a right was missing. The routes of the plugin
answer with 500 instead.

To know **why**, ask the core itself:

```php
$reasons = Access::reasons( $user_id, Module::Assignments, Right::Edit, array( Scope::team( $department_id, $location_id ) ) );
```

The answer is a list of `Permission`, each with its role, its area, its days, where it comes from and who granted it. An empty list is a
no. A `WP_Error` means that the database did not answer; **treat it as a no.** `Access::may()` does that. A fifth value
is the time to ask for.

`Access::permissions( $user_id )` returns all permissions of a person, with their areas: for a query that has to find
what somebody may see.

## Sender and audience

A news item is sent in the name of an area and meant for one or several others. These are two questions, so
`Permissions\Publishing` takes both:

```php
current_user_can( Capabilities::PUBLISH_NEWS, $sender, $audiences );
```

**Open decision.** It is not decided yet whether some senders, such as human resources or a committee, may write to
everybody in their own name. Until then the strict answer holds: whoever publishes or approves needs the right in the area of the sender **and** in
every audience, and there is no exception for anybody. A news item without an audience cannot be published. The rule stands in
`Publishing::parts()` only, so the decision changes one place.

## Assignments

Who assigns people changes who gets rights and contents. So the right is asked for the place:

- **Old and new place.** To change or transfer an assignment, somebody needs the right for the place it had and for the
  one it gets.
- **Under the lock.** `Editor` asks after it has the [lock](assignments.md#one-change-at-a-time) and has read the assignment again, right before it writes.
  A right for a place that was checked before would not be worth much if somebody else has moved the assignment since. The granted roles are
  read again as well: one that was withdrawn while the request waited does not count.
- **Before anything else.** A refusal comes before the check whether a department exists or the person is already there, so it tells
  nothing.
- **The mark of the main task** is about all tasks of a person. To set it or to take it away, somebody needs the right for the whole person.

`Editor` still asks for no rights by itself. The caller hands the question over, and a guard holds that every form and route
does.

## The last administrator

Without an administrator nobody could grant a role any more. An administrator counts if the grant holds now and has an open end.

| Way | What happens to the last one |
| --- | --- |
| End, move or withdraw the grant | Refused with 409 |
| Delete the account: screen, REST API, WP-CLI, code | Refused. Nobody has the right `delete_user` for it, so the screens offer no link, and code that does not ask is stopped with the reason before anything is deleted. |
| Remove the account from the site of a network, or delete it from the network | The same, with `remove_user`. On a network each site has its own last administrator. |
| Delete the whole site of a network | WordPress does it. It removes all members first, and an intranet that is gone needs no administrator. |
| Take the role in WordPress away, or change what that role may do | WordPress does it, and the rights in the intranet stay |
| Remove all capabilities with `WP_User::remove_all_caps()` | On a single site as in the row above. On a network that would end the membership of the site, so the capabilities stay. |
| Erase personal data | The grant stays, and the tool says why |

The row about the role in WordPress is an exception from the rule that somebody without a role in WordPress has no rights. `WP_User::set_role()` cannot
refuse, and there are too many ways to take the capability `read` away to stop each of them. So it needs no
stopping: **as long as no other administrator has a role in WordPress, those without one keep the role of the administrator.** As soon as another one has, the
exception ends. Who is no member of the site any more has no rights in either case.

If the database does not say whether there is another one, the answer is that there is none.

What no plugin can prevent: an account that is deleted while the plugin is off, in the database, or in the network admin while the plugin is active on
single sites only. **Tools > Site Health** says if there is no administrator. On a network a super admin can also mark the account as
spam. It cannot log in then, but its roles stay.

## Locked out

Nobody can sign in as intranet administrator any more, because the account is gone or because the person is. There is no screen for this
yet. Each way needs somebody who runs the site anyway, and each leaves its entries in the audit log.

| Situation | Way back |
| --- | --- |
| The account is gone | Deactivate the plugin and activate it again. If no intranet administrator has an account, everybody with `manage_options` becomes one. |
| The account is there, but nobody can use it | Give it a new password under **Users** and sign in with it. To make somebody else intranet administrator takes WP-CLI until there is a screen for it. |
| The same, and the account shall go | Deactivate the plugin, delete the account, activate the plugin again. |
| Any, with access to the server | Grant the role with WP-CLI, see below. |
| On a network | A super admin has all rights on each site. If the plugin is active for the whole network, activating it again reaches the main site only; grant the role with WP-CLI and `--url`. |

```bash
wp eval '
	$user = get_user_by( "login", "ann" );
	$done = IntraPress\Permissions\Editor::add( $user->ID, "administrator", IntraPress\Permissions\Scope::organization(), wp_date( "Y-m-d" ) );
	echo is_wp_error( $done ) ? $done->get_error_message() : "Done";
'
```

So the difference between an administrator of WordPress and one of the intranet is a matter of order, not of security: whoever may switch plugins on and off can become
intranet administrator. It does not happen by itself, and it does not happen without a trace.

A new site needs none of this. When the plugin is activated there, or the site is added to a network on which the plugin is active, everybody who manages it
becomes intranet administrator. If that stops halfway, the next request appoints the others. The role begins on a day that has begun
everywhere on earth, so a time zone that is chosen later does not take it away.

## Granting

`Permissions\Editor` is the only way to change grants. The screens come with step 9.

| Method | Effect | In the audit log |
| --- | --- | --- |
| `add()` | Gives a role in an area, with the days | Intranet role granted |
| `change()` | Changes the days. Another role or area is another grant. | Days of an intranet role changed |
| `delete()` | Takes it back at once. An end by its date needs no deletion. | Intranet role withdrawn |

Refused are a role that does not exist, an area the role may not have, a place or person that does not exist, a department at a
location at which it does not exist, and the same role in the same area twice on one day. Like the editor of the assignments it holds the lock and asks for no
right of the caller.

The days work as those of [assignments](assignments.md#days-and-time-zones): both count, by the time zone of the location, and that of the site for areas without
one. Nothing has to run for a grant to begin or end.

`granted_by` is the ID of whoever was logged in, or 0. It stays after that account is deleted, as in the audit log, and the export of personal
data does not name other people.

| Event | Effect |
| --- | --- |
| The account is deleted, or leaves the site of a network | Its grants go with it |
| A department or location is deleted | Refused while a grant refers to it, also one that is over |
| Export Personal Data | Adds all grants |
| Erase Personal Data | Deletes those that are over |

## Who may read the audit log

The Auditor and the Intranet Administrator. Other roles do not, also not for their own area: an entry says who did
something at which time, and that is a way to watch people. See [audit-log.md](audit-log.md#who-may-read-it).

## Why it is built this way

- **A table for the grants.** See [data-model.md](data-model.md#granted-roles) for the measurement.
- **`exist` and `do_not_allow`,** not a capability that is stored with a role. The answer depends on the object and the day, and a stored one would be out of
  date the day after.
- **No list for a scoped person yet.** A Head of Location can open and change their location by its address or with the REST API, but does not see the
  list of all locations. Lists that show a part come with step 11, together with the filter for every query.
- **What moves rights needs the whole organization.** The parent of a department and its inheritance decide who gets the
  rights of others. A Head of Department can rename their department, but not move it. This holds in the filter through which
  WordPress stores a parent, so for every way in which somebody who is logged in can change it.

## What is open

- **Export and menus.** Who has `export` gets the locations and regions with **Tools > Export**, and with all contents the departments and positions as
  well; who has `edit_theme_options` finds their names in the search of the menus. WordPress asks for no other right there, so an administrator of WordPress reads
  them without a role in the intranet. Step 11, which looks at every query, has to decide about it.
- **Numbers that are taken.** `/wp/v2/comments?post=<id>` answers 401 for a location and 200 for an ID that does not exist, as it does for every private
  post. Whoever asks learns that something has this ID, but not what.
- **The time zone of a location** says when a day begins there. A Head of Location can change it, and moves the first and last
  moment of every role at that location by up to 26 hours, their own included. The audit log has no entry for it; the revisions of the location
  say who it was. The time zone of the site, which an administrator of WordPress chooses, does the same for areas without a location.
- **A deletion that takes more than a minute** outlives the [lock](assignments.md#one-change-at-a-time). If the other of two last administrators
  is deleted in that time, both can go.

## Counterparts in WordPress

| Part | Counterpart |
| --- | --- |
| Rights | Meta capabilities in `map_meta_cap()` |
| Role | `WP_Role` |
| Table and its keys | `wp_term_relationships` |
| Cache of the grants | `update_meta_cache()`, `last_changed` |
| Super admin | `WP_User::has_cap()`: every capability unless `do_not_allow` |
| Last administrator | The default category, which nobody has the right to delete, and the super admin, whom `wpmu_delete_user()` does not delete |
| Parent of a department | The content filters of `kses_init()`, which ask for the right of whoever is logged in |
