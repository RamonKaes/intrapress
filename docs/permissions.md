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
7. **Nobody gives more than they may, and nothing to themselves,** see [Granting](#granting).
8. **Nobody has a right in a module that is switched off,** whatever their roles say, see [modules.md](modules.md).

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
| `manage` | What concerns more than one object: the headquarters, the tree of departments, the channels of the news |

The modules are `locations` with the regions, `departments`, `positions`, `assignments`, `grants` with the roles of people, `audit_log`,
`news` with its [channels](news.md#channels) and `info_pages`, which [are not offered yet](modules.md).

A **role** is a set of rights. A **grant** gives a person a role in an **area**, from a first day to a last day or an open end.

| Area | Reaches |
| --- | --- |
| `organization` | Everything but the committees |
| `location` | The location and every team at it |
| `department` | The department and its teams at all locations |
| `team` | A department at one location, such as Sales in Hamburg |
| `committee` | That committee |
| `human_resources` | What is written in the name of human resources. It has no people and is never granted, see [Sender and audience](#sender-and-audience) |

- An area reaches itself and what is smaller, never what is larger. Who leads Sales in Hamburg has no right that is asked for
  Sales everywhere.
- A department and a team also reach what is below them, see [Inheritance](#inheritance).
- A kind of area this version does not know gives nobody anything. So a new kind can be added, and going back to older code
  opens nothing.

## Inheritance

A right for a department also holds for its sub-departments, and a right for a team also for the teams of the sub-departments at the same
location. Who leads Sales leads Field Sales too, and who leads Sales in Hamburg leads Field Sales in Hamburg, but not in Munich.

This is on for each department until somebody switches it off. **A department that is switched off hands nothing down,** neither the rights that
were given for it nor those that come from above:

| Department | Inheritance | A right for Company reaches | A right for Sales reaches |
| --- | --- | --- | --- |
| Company | On | Company | – |
| └ Sales | **Off** | Sales | Sales |
| &nbsp;&nbsp;└ Field Sales | On | – | – |
| &nbsp;&nbsp;&nbsp;&nbsp;└ Field Sales North | On | – | – |

So the switch belongs to the step between a department and those below it. Sales itself is still reached from Company, and a right for Field Sales
still reaches Field Sales North. It is one sentence for any number of levels, and what is switched off gives less and never more.

| Event | Effect |
| --- | --- |
| A department is moved | It hands on what comes from its new place at once, and no longer what came from the old one. What was given for it, or for what is below it, stays. |
| The inheritance is switched | The same, at once |
| A department is deleted | Refused while it has sub-departments, or a role or an assignment refers to it. So no right goes up or down with a deletion. |
| The tree cannot be read | Rights from above do not hold. What was given for the department itself does. |

The tree is asked with every question, and nothing is copied into the table of the grants. Both moving and switching need
`Capabilities::MANAGE_DEPARTMENTS` for the whole organization, and both are in the audit log. `Organization\Inheritance` reads the tree with one query, and only if a right
is not there without it.

A permission that came down says which way: `Permission::$path` has the departments from the one it was given for to the one it was asked for.

## Roles

They stand in `Permissions\Roles` and nowhere else. Names and number can still change. What stands here for news holds for info pages in the same way: both come from one list.

| Role | Key | Area | Rights | Grants |
| --- | --- | --- | --- | --- |
| Editor | `editor` | Any | News: create, edit, publish, delete | – |
| Team Lead | `team_lead` | Department, team | As Editor; assignments: read, edit | – |
| Head of Department | `head_of_department` | Department, team | As Team Lead; news: approve; departments: read, edit; grants: read, edit, delete | Editor, Team Lead |
| Head of Location | `head_of_location` | Location | As Editor; news: approve; locations: read, edit; grants: read, edit, delete | Editor |
| Human Resources | `human_resources` | Organization | Assignments: read, edit, delete; locations, departments, positions: read; news [in their own name](#sender-and-audience): create, edit, publish, approve, delete | – |
| Committee Chair | `committee_chair` | Committee | News: create, edit, publish, approve, delete | – |
| Auditor | `auditor` | Organization | Audit log, locations, departments, positions: read | – |
| Intranet Administrator | `administrator` | Organization | Every right in every module | All but Committee Chair |

The last column needs the right to edit grants as well. It says which roles, the area says where.

Two permissions come without a grant:

- **Everybody** may read their own assignments and their own roles (role `employee`, area `person`).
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
grant, or [takes the role](#taking-the-role-of-the-administrator). That is what makes a list of administrators, a last one, and an entry in the audit log possible.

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
| None | The whole organization. A list or a menu item without an object is for those who may see all of it. To publish or approve news it is nobody's right, see [Sender and audience](#sender-and-audience). |
| ID of a location or department, also through `edit_post`, `edit_term` and the like | That one |
| ID of a person, with a right for assignments or grants | All of that person, so only the organization or the person themselves. An object of WordPress with the same ID is something else. |
| `Assignment` | Its place, or the person: one of both is enough |
| `Grant` | To read: its area, or one's own. The right for the person is not enough, or it would tell of a role in a committee. To give, change or withdraw: exactly this role, for this person, in this area, on these days, see [Granting](#granting). |
| `Scope` | That area |
| A region, a position, or something unknown | The whole organization |

Every right of the plugin is a meta capability in `Capabilities`. Nobody has it stored. `map_meta_cap` turns it into `exist`, which
everybody has, or into `do_not_allow`.

**One exception from "None".** WordPress saves the form of a term in the file of the list, and asks there for the right to manage the taxonomy without saying which term it is about.
While somebody saves the form of a department, that question is about this department, once, see [departments.md](departments.md#who-may-do-what). Regions and positions
do not need it, since nobody has a right for a single one. If a role ever gets one, `TermFormTest` is red until the form can be saved as well.

**A right somewhere.** `Capabilities::READ_SOME_GRANTS`, `Capabilities::READ_SOME_ASSIGNMENTS` and `Capabilities::PUBLISH_SOME_NEWS` ask whether somebody has the right in at least one
area. They open a screen and say nothing about any object on it. What belongs to the person themselves does not count.

These questions are always about the whole organization, also for somebody who may edit the object:

- **The status of a location,** its regions and the headquarters. A draft is no longer offered to anybody. `current_user_can(
  Capabilities::CREATE_LOCATIONS )` decides about the status; whoever has only one location sees it as text. The way to the Trash and back
  needs `Capabilities::DELETE_LOCATIONS`, also for somebody who writes that status into the form.
- **The time zone of a location,** with the same right as the status. It says when a day begins there, and with it the first and last moment of each role and
  assignment at that location. Whoever has only one location sees it as text, and every way to store it keeps the old one.
- **The parent of a department and its inheritance,** with `Capabilities::MANAGE_DEPARTMENTS`.

If the granted roles cannot be read, a refusal of the REST API would look as if a right was missing. The routes of the plugin
answer with 500 instead.

To know **why**, ask the core itself:

```php
$reasons = Access::reasons( $user_id, Module::Assignments, Right::Edit, array( Scope::team( $department_id, $location_id ) ) );
```

The answer is a list of `Permission`, each with its role, its area, its days, where it comes from, who granted or confirmed it, and the departments through
which it came down. An empty list is a no. A `WP_Error` means that the database did not answer; **treat it as a no.** `Access::may()` does that. A fifth value
is the time to ask for.

`Access::permissions( $user_id )` returns all permissions of a person, with their areas. `Access::areas( $user_id, $module, $right )` returns only the areas in
which somebody has a right, for a query that has to find what they may see.

## Sender and audience

A news item is written in the name of an area, see [audiences.md](audiences.md#the-sender), and meant for one or several others. These are two questions, so
`Permissions\Publishing` takes both:

```php
current_user_can( Capabilities::PUBLISH_NEWS, $sender, $audiences );
```

| Sender | Right needed for |
| --- | --- |
| Whole organization, location, department, department at one location | The sender **and** every audience |
| Human resources, committee | The sender. An audience that is another committee needs a right there as well, so nobody gets into a protected area that way |

- **Whoever writes in the name of an area reaches the people of that area.** The location Hamburg writes to Hamburg, and to Sales only if the author has the right there too.
- **Human resources and committees write to everybody, in their own name only.** That is what they are for, and everybody sees in whose name it is. It gives them no right for what others write.
- Without an audience nothing can be published, and without a sender neither.
- The rule stands in `Publishing::parts()` only. Which kinds of areas write to everybody says `Scope_Type::writes_to_everybody()`.

**Human resources is an area of its own**, `human_resources`. It has no people and cannot be granted: the area comes with the role, which is granted for the whole organization, and the rights for news
hold in it alone. With a right for news in the whole organization they could change every news item there is. The right for the whole organization reaches it, as it reaches each department, so the Intranet Administrator and an
Editor for the whole organization may write in its name.

`Capabilities::may_address( $module, $sender )` is the question of whoever chooses an audience. As long as there is no sender it asks `Publishing` for each area with that area itself as sender, so it says whether somebody may write there at
all. Which areas a rule needs stands in [audiences.md](audiences.md#who-may-choose-an-audience). Being the audience of a content is no right, and no role makes anybody the audience.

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
  The form does not ask the others for it, and the mark stays as it is.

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

## Taking the role of the administrator

Administrators of WordPress and of the intranet are two things. Who has `manage_options` and is not intranet administrator can take the role under
**Settings > IntraPress**. Until then the dashboard says so, with a link that ends the reminder, as WordPress reminds of a generated password.

- **It is an action of its own** with an entry of its own in the audit log, "Role of the intranet administrator taken". It never happens by the way.
- **It is the one exception from the rule that nobody gives themselves a role.** The core has no exception: `Access::may_give()` says no. The
  question here is another one, `Capabilities::BECOME_ADMINISTRATOR`, which WordPress answers with `manage_options`.
- **It is order, not security.** On a single site an administrator of WordPress can install code that does anything, or switch the plugin off and
  on; no plugin can prevent that. What the plugin can do is to keep the two apart until somebody decides, and to write down who did.
- **On a network** a super admin has every right on every site anyway and is not asked. An administrator of a single site can take the role for that site, as
  on a single installation. There it is more than order, since they cannot install code. A network that does not want it can map the capability to another one:

```php
add_filter(
	'map_meta_cap',
	static fn ( array $caps, string $cap ): array => 'intrapress_become_administrator' === $cap ? array( 'manage_network_options' ) : $caps,
	20,
	2
);
```

The role begins at once and has no last day. If the person had it for a time only that lies ahead, that grant goes, since nobody has the same role twice on one day.

## Locked out

Nobody can sign in as intranet administrator any more, because the account is gone or because the person is. Each way back needs somebody who runs the
site anyway, and each leaves its entries in the audit log.

| Situation | Way back |
| --- | --- |
| Somebody can sign in who manages the site | They take the role, see [above](#taking-the-role-of-the-administrator). |
| Nobody can sign in who manages the site | WordPress itself is locked. Make an administrator of WordPress with WP-CLI or in the database; they take the role then. |
| With access to the server | Grant the role with WP-CLI, see below. |
| On a network | A super admin has all rights on each site and can grant the role to somebody. Taking it themselves is only offered on sites of which they are a member. |

```bash
wp eval '
	$user = get_user_by( "login", "ann" );
	$done = IntraPress\Permissions\Editor::add( $user->ID, "administrator", IntraPress\Permissions\Scope::organization(), wp_date( "Y-m-d" ) );
	echo is_wp_error( $done ) ? $done->get_error_message() : "Done";
'
```

If no intranet administrator has an account, activating the plugin again also appoints everybody with `manage_options`. For a plugin that is active on the whole network
that reaches the main site only.

A new site needs none of this. When the plugin is activated there, or the site is added to a network on which the plugin is active, everybody who manages it
becomes intranet administrator. If that stops halfway, the next request appoints the others. The role begins on a day that has begun
everywhere on earth, so a time zone that is chosen later does not take it away.

## Granting

### Who may give what

Giving a role is a right of its own, and nobody gives more than theirs covers. `Access::may_give()` asks four things, and one permission has to answer all of them:

| Question | Rule |
| --- | --- |
| Which role? | One from the last column of [the table](#roles) |
| Where? | In an area the permission reaches, by inheritance as well |
| How long? | Not longer than the permission itself. Only somebody whose own role has an open end can give one with an open end. |
| To whom? | Not to themselves |

- **Days are compared as days.** "Until 30 June" is not longer than "until 30 June", although that day ends later in New York than in Hamburg.
- **A first day in the past is no question.** It gives no rights for the past. Somebody who became head this year can confirm that a colleague has led the team since 2019.
- **What was given stays** when the role of the one who gave it ends, as an account stays when the administrator who added it leaves.

Taking away follows the same rules without the last two: who may give a role in an area may withdraw it there, whoever gave it, for whatever time, and from themselves as well.
Otherwise a role that was given for too long could not be ended by the one who is responsible.

**Changing the days** is both. The right to withdraw is needed for the grant as it is, and the right to give for the grant as it will be. If the new days lie within the old ones,
nothing is given, so the first right is enough.

All of it is asked under the [lock](assignments.md#one-change-at-a-time), after everything rights depend on was read again: grants, assignments, the roles of the positions and the tree.
A role that was withdrawn while a request waited does not count.

### Changing grants

`Permissions\Editor` is the only way to change grants.

| Method | Effect | In the audit log |
| --- | --- | --- |
| `add()` | Gives a role in an area, with the days | Intranet role granted |
| `change()` | Changes the days. Another role or area is another grant. | Days of an intranet role changed |
| `delete()` | Takes it back at once. An end by its date needs no deletion. | Intranet role withdrawn |

Refused are a role that does not exist, an area the role may not have, a place or person that does not exist, a department at a
location at which it does not exist, and the same role in the same area twice on one day.

Like the editor of the assignments it asks for no right by itself. The caller hands over the question as `$may`, which gets a `Grant` and `Right::Edit` for what is given or `Right::Delete` for
what is taken away. Without it, it is a change by the system. A guard holds that every form and route hands it over.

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

## Roles by position

A position can come with a role: whoever is assigned as Team Lead gets the role Team Lead there. It is a field of the [position](departments.md#positions).

**The place of the assignment is the area.** Team Lead in Sales in Hamburg is the role for that team, and in Sales at all locations for the department. Head of Location holds for the
location of the assignment; if that is for all locations, there is none, and the position gives nothing there. Only Editor, Team Lead, Head of Department and Head of Location can come with a position.
The others hold for the whole organization or for a committee, and no place says that.

**It counts only once somebody has confirmed it who may give that role there.** Human Resources can assign, but not grant. So their assignment holds at once, and the role waits. The rules are those of
[granting](#who-may-give-what), with the days of the assignment.

| Status | Key | Meaning |
| --- | --- | --- |
| Waiting | `waiting` | Somebody has to decide. The role holds on none of the days, or not on all of them, see below. |
| Confirmed | `confirmed` | It holds on every day of the assignment. |
| Declined | `declined` | Somebody decided that it does not hold, or not on more days. The assignment stays. |

- **Whoever assigns and may give the role** has confirmed it with that. The form says so before saving.
- **Nobody confirms their own,** also not by assigning themselves.
- **Role and rights follow the days of the assignment.** They begin and end with it, and an assignment that ends earlier needs no new confirmation.

### What ends a confirmation

A confirmation is about one assignment: this person, in this position, at this place, with this role, on these days.

| Change | Effect |
| --- | --- |
| Another department, location or position | It is gone, and the role waits again. That also holds for a transfer, which is a new assignment. |
| More days than were confirmed | The role holds on the confirmed days. The others wait. |
| Fewer days | What is left stays confirmed. If days are added again, they wait. Otherwise somebody whose role was ended early could bring it back with the last day. |
| The position gets another role, or none | It does not count, since it was for another role. The new role waits for everybody in that position. If the position gets the old role back, what was confirmed for it counts again. |
| Department moved, inheritance switched | None. The area is the same; what it reaches has changed. |
| The role of whoever confirmed it ends | None |
| The assignment is deleted | It goes with it. |

In the first two rows whoever makes the change and may give the role confirms it with that. More days are only confirmed that way if all of the days before were: a role that
waits or was declined needs a decision of its own. If a position gets another role, that is no decision about each person in it, so it waits whoever changes the position. The list lets
somebody confirm several at once.

**More days** must not come with an assignment alone. A Team Lead may change the assignments of their team, their own included, and would make their own role longer. But a role
that somebody has must not stop either because Human Resources extends a contract. So the confirmed days are stored next to the assignment.

### Deciding

`Assignments\Editor` changes it, because it is a part of the assignment and is written with it in one statement.

| Method | Effect | Right | In the audit log |
| --- | --- | --- | --- |
| `confirm()` | The role holds on all days of the assignment | To give it | Role by position confirmed |
| `decline()` | What waits does not hold. What was confirmed before stays. | To withdraw it | Role by position declined |
| `withdraw()` | The role holds on no day | To withdraw it | Role by position withdrawn |

Of an assignment that is over nobody decides any more. Its role ended with it, and what was confirmed stays readable.

Losing it by another place or position, or with the assignment, is also an entry "Role by position withdrawn", next to that of the assignment. Fewer days alone have none of their own. If a position gets another role, there is one entry about the position and none for each
person in it.

## Screens and REST API for roles

| Screen | Shows |
| --- | --- |
| **Organization > Granted Roles** | Who was given which role, with **Grant Role**, **Change Days** and **Withdraw** |
| **Organization > Roles by Position** | The roles that come with an assignment. The number in the menu is that of the roles the person can decide about. **Confirm**, **Decline** and **Withdraw** are in the row, the first two also for several at once. Whoever cannot confirm a role reads why: it is their own, it lasts longer than their own role, or they may not grant it. |
| **Organization > Positions** | The role that comes with a position |
| **Users > Profile** | The own roles, granted and by position. In the profile of somebody else only for those who may read all roles, and without those in committees. |
| **Users > All Users** | A link to the roles of a person, for the same people |

**Grant Role** opens an empty form also while the list shows one person. For one more role of theirs there is a link with their name below: **Grant role to Ann**.

The first two are open to everybody who may read roles in at least one area, also to somebody who is only a subscriber in WordPress.

| Who | Sees |
| --- | --- |
| Intranet Administrator | All, except those of committees |
| Head of Department, Head of Location | All roles in their areas, as far as they reach |
| Everybody else | No screen. Their own roles are in their profile. |

**A part of a list.** A head cannot do anything with their right without seeing what there is, so these two lists and [that of the assignments](assignments.md#the-list-of-an-area) show a part. They take the
areas from `Access::areas()` and show each of them completely, so they hide nothing inside an area and show nothing outside, and they say which areas they have. A test holds that the condition for the database and the answer of the
core are the same for every kind of area. Numbers above the list count only what is in it. The right to read opens the page. Whoever may also change something finds the way to it there, so a role that may edit assignments needs the right to read them as well.

**What forms and filters tell.** Who may grant, assign or read assignments in an area gets the names they need to choose from: the departments they reach, the locations at which these exist, and all positions. They can also find out whether a username or email address exists, since
the person is entered that way; the name behind a number in the address is not told, neither in the form nor above a list that has nothing of that person. Nobody else learns any of it.

| Route | Methods |
| --- | --- |
| `/intrapress/v1/grants` | `GET`, `POST` |
| `/intrapress/v1/grants/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |
| `/intrapress/v1/confirmations` | `GET` |
| `/intrapress/v1/confirmations/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |

- **A list is about one area or all of them.** `department` and `location`, or both for a team, name the area, and the right to read is asked for it. Without them it is asked for the whole organization, and
  with `user` for that person. So there is an answer or a refusal, and never a list that is silently shorter. The list of the [assignments](assignments.md#rest-api) is the other way round: it has what somebody
  may read, since a Team Lead wants the people of all their teams and not to ask for one after the other. One thing is left out for everybody: roles in committees and those this version does not know. They
  are only in the list of whoever has them, with their own ID as `user`.
- `department` does not include sub-departments, as for the assignments; the screen does.
- **To grant a role, name the area twice:** `scope` with its kind, and `department` and `location` that fit it. A `location` that was forgotten would otherwise turn a team into a whole department.
- Of a grant only `first_day` and `last_day` can be changed. `DELETE` needs `force`, or it answers 501: there is no Trash.
- The `id` of a confirmation is that of the assignment. `status` can be set to `confirmed` or `declined`; `DELETE` withdraws the role. `first_day` and `last_day` are those on which it holds.
- An assignment has `role` and `role_status`, for whoever may read it.
- Whoever may not read a role gets the same answer as for one that does not exist: 403, or 401 for a visitor. Whoever may read all gets 404 for one in a committee.
- **Both lists need the same number of queries however many entries they have,** about ten. Each entry says in the `targetHints` of its `self` link which methods whoever asks may use. The list works that out from the role it
  has already, by the same rights its route asks for, so it is what the route says in the header `Allow`. Without that, WordPress asks the route of each entry, which reads the role again for each method: 100 entries took about 510 queries.

## Who may read the audit log

The Auditor and the Intranet Administrator. Other roles do not, also not for their own area: an entry says who did
something at which time, and that is a way to watch people. See [audit-log.md](audit-log.md#who-may-read-it).

## Export and menus

WordPress asks for `export` alone at **Tools > Export**, and for `edit_theme_options` alone in the search of the menus and in the Customizer. An administrator of WordPress would read the names of locations, regions, departments,
positions and channels there without a role in the intranet. So the export has only what whoever exports may read, and neither the search of the menus nor the Customizer finds one of them for anybody: they have no page a menu could lead to.

## Why it is built this way

- **A table for the grants.** See [data-model.md](data-model.md#granted-roles) for the measurement.
- **`exist` and `do_not_allow`,** not a capability that is stored with a role. The answer depends on the object and the day, and a stored one would be out of
  date the day after.
- **No list for a scoped person yet,** except those of the roles and the assignments. A Head of Location can open and change their location by its address or with the REST API, but does not see the
  list of all locations. Such a list is not there yet. Contents have one: there everybody gets what they see, see [visibility.md](visibility.md).
- **The confirmation is a part of the assignment,** not a grant that is made from it. A copy would have to be changed with every change of the assignment and of the position, and one that was forgotten would
  leave somebody a right. Here the assignment is asked itself, and place and confirmation are written in one statement.
- **An assignment is refused to nobody because of the role.** Human Resources could not do their work if each Team Lead needed an administrator first.
- **What moves rights needs the whole organization.** The parent of a department and its inheritance decide who gets the
  rights of others. A Head of Department can rename their department, but not move it. This holds in the filter through which
  WordPress stores a parent, so for every way in which somebody who is logged in can change it. The inheritance and the role of a position are fields of a term, and each way asks for the right to that field.
  XML-RPC asks for none in particular and takes the number of a field of any term, so it neither shows nor changes the fields the plugin has for terms (`Visibility\Fields`). The REST API and the forms do.

## What is open

- **Numbers that are taken.** `/wp/v2/comments?post=<id>` answers 401 for a location and 200 for an ID that does not exist, as it does for every private
  post. Whoever asks learns that something has this ID, but not what.
- **The time zone of the site,** which an administrator of WordPress chooses, moves the first and last moment of every role for an area without a location by up to 26 hours. The time zone of
  a location does the same for that location and needs a right for the whole organization. The audit log has an entry for either.
- **Own roles.** Copying and changing roles is not there yet. A role is an object with its rights and the roles it may grant, so it could come from the database as well.
- **A deletion that takes more than a minute** outlives the [lock](assignments.md#one-change-at-a-time). If the other of two last administrators
  is deleted in that time, both can go.

## Counterparts in WordPress

| Part | Counterpart |
| --- | --- |
| Rights | Meta capabilities in `map_meta_cap()` |
| Role | `WP_Role` |
| Which roles somebody may give | `editable_roles` and `promote_users`; WordPress knows neither an area nor days |
| Not to oneself | **Users > Profile** offers no role |
| List and form of the granted roles | `WP_Users_List_Table`, **Users > Add User**, the page that asks before a user is deleted |
| Roles by position that wait | Comments: a number in the menu, views by status, links to approve in the row and for several at once |
| Reminder on the dashboard | `default_password_nag()` |
| Take the role | `grant_super_admin()`, an action of its own and not a field |
| Table and its keys | `wp_term_relationships` |
| Cache of the grants | `update_meta_cache()`, `last_changed` |
| Super admin | `WP_User::has_cap()`: every capability unless `do_not_allow` |
| Last administrator | The default category, which nobody has the right to delete, and the super admin, whom `wpmu_delete_user()` does not delete |
| Parent of a department | The content filters of `kses_init()`, which ask for the right of whoever is logged in |
