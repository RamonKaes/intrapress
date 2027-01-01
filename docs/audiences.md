# Audiences

For whom a content is meant. One place answers that for every module: news, info pages, documents, events and emergencies. None of
them decides on its own.

**Being the audience of a content is not a right.** Who may read, edit or publish a content because of a role is said by
[permissions.md](permissions.md). Whether a content is meant for somebody is said here, and only by where they work.

In whose name a content is written is another question, and it stands [below](#the-sender).

There is no content type yet; the first one comes with step 12. How one is connected stands [below](#connecting-a-content-type).

## Rules

A content has rules. Somebody belongs to its audience if **one** of them fits.

| Rule | Who it reaches | Stored as |
| --- | --- | --- |
| The whole organization | Everybody who has an assignment now | `organization` |
| A department | Who is assigned to it, or to a department below it | `departments-12` |
| A department without its sub-departments | Who is assigned to it | `department-12` |
| A location | Who has their main location or a task there | `location-3` |
| A region | Who has their main location or a task at one of its locations | `region-5` |
| A position | Who has it in a task | `position-7` |
| Several of these | Who has all of them **in the same assignment** | `departments-12-location-3-position-7` |
| A committee | Nobody before step 13, and it cannot be chosen until then | `committee-9` |

- **No rule means nobody.** The whole organization is a rule of its own, which somebody chooses on purpose. A rule for a place that names no
  place is refused, and it is never read as "everybody".
- **Several rules are alternatives.** Sales or Hamburg are two rules, Sales in Hamburg is one. There is no "everybody except".
- **The same assignment.** Whoever works for Sales in Munich and for IT in Hamburg is not in Sales in Hamburg.
- **An assignment for all locations** counts for a rule with a department at every location, and so in every region that has one. It does not count for a rule without a
  department: it is no place where somebody could be met.
- **Days count.** An assignment that is over or has not begun reaches nobody. It begins and ends by the time zone of its location, see
  [assignments.md](assignments.md#days-and-time-zones).
- **Who cannot log in belongs to nothing:** visitors, and accounts without a role in WordPress on this site.
- **Sub-departments** are a choice of each rule, on by default. It holds for those that are added later as well. The switch **Inheritance** of a department is about rights
  only and changes no audience.
- **If the database does not answer, the answer is no.**

`Assignments\Unit` says which assignments fit, in PHP for one person and in SQL for many. Membership, the condition for queries and the reach all come from
there, and tests hold that the three say the same.

### Regions

Regions as audience are an option of the site, under **Settings > IntraPress**, and off by default.

- A rule keeps the region, not its locations. A location that joins the region later counts at once, and one that leaves it no longer.
- Regions below a region belong to it. The status of a location does not matter: one in the Trash keeps its people.
- **Switched off, a rule with a region reaches nobody.** It stays stored, so that the same people see the content again after the option is
  switched on. A content is never open to more people because of the switch: the rest of such a rule, such as its department, does not count by itself. The
  settings say how many contents are concerned.
- Whoever chooses a region needs the right for all locations, see [below](#who-may-choose-an-audience).
- Only whoever may edit locations in the whole organization puts one into a region. That was so before, and now it decides who sees a content.

### What happens when the organization changes

A content never reaches more people because something is gone.

| Event | Effect on the contents |
| --- | --- |
| A department, position, location or region is renamed | None: a rule has the ID. |
| A department or region is moved | It stays the audience, with what is below it. Rules for what is above it reach it at its new place and no longer at the old one, because that is what they say. It needs a right for the whole organization and is in the audit log. |
| A location is a draft or in the Trash, a department or position is archived | None for contents that have it. It is not offered for new rules. |
| One of them is deleted | Refused while a rule of any content names it, contents in the Trash included. WordPress merges terms by deleting one of them, so that is refused as well. |
| A region is deleted that no rule names | The regions below it move up, as in WordPress. Its own locations leave the regions above it with that, so these reach fewer people. |
| The option for regions is switched off | See above. |
| The database is changed by hand, and a rule names something that is gone | It reaches nobody, or whoever is still assigned to what is gone. |
| A rule comes from a later version, such as one for a project group | It reaches nobody, and the content is closed to those with a right for the whole organization. It stays, whatever somebody chooses beside it, since nobody can say whom it protects. |
| A content is imported from another site | It has no audience: the IDs in the rules are those of the other site. |

## Storage

The hidden taxonomy `intrapress_audience`. A term is a whole rule, and its slug is the text in the table above, which never changes its form. That is what was measured, see
[data-model.md](data-model.md#decision). Project groups need no change of what is stored: they are one more kind of key.

- Nothing in WordPress may assign its terms: every capability of the taxonomy is `do_not_allow`. So neither `tax_input`, nor XML-RPC, nor the REST API of
  WordPress gets past the check of the rights.
- `Audience\Editor` writes, and nothing else does: `set()` replaces all rules of a content, `change()` adds some and removes others, `send_as()` changes the sender, and `address()` changes sender and rules in one step.
  `SourceGuardTest` holds that whoever calls it hands over the question for the right. It takes the [lock](assignments.md#one-change-at-a-time) of the organization, then reads everything again, checks, and records the
  change. So a role that ended while the request waited does not count.
- The field of the REST API replaces all rules, so of two changes the later one wins, as for the categories of a post. The box of the classic editor sends what was changed in it, and
  what somebody else has chosen or removed meanwhile stays that way, the sender as well as the rules: the form says which ones it showed, also a sender that was only suggested for a new content.
  For **Preview** WordPress stores the form of one's own draft, and the form stays open. Sender and rules that are chosen there wait until somebody saves.
- A content has 50 rules at most.
- One after the other, sender and rules would be asked with what the other was before: a message of human resources to everybody could not become one of Sales to Sales. `address()` takes the rules away that go, then changes the sender, then adds
  the new rules, so that nobody gets more at any moment. `refusal()` says beforehand what it would refuse, and `withhold()` takes rules away before the new text of a published content is stored.
  `Audience\Exchange` holds both together while a content is saved, and gives the rules back if it fails, see [news.md](news.md#going-live).
- The rules have no revisions, as the categories of a post have none. The audit log has their history.

## The sender

A content is written in the name of an area, and everybody who reads it can see which. It is not the person who typed it: they may leave, while the area stays responsible.

| Sender | Stored as |
| --- | --- |
| The whole organization | `organization` |
| Human resources | `human_resources` |
| A location | `location-3` |
| A department | `department-12` |
| A department at one location | `department-12-location-3` |
| A committee, from step 13 on | `committee-9` |

- A content has one. It can have two by mistake, see [below](#a-content-with-two-senders). One this version does not know is nobody's.
- It is a term of the hidden taxonomy `intrapress_sender`, since the condition for a list needs it, and lists load the terms of all contents at once. `Audience\Editor::send_as()` writes it, under the lock, and
  asks for the right for the old and the new sender, each with everybody the content is meant for already. Otherwise whoever may write to everybody in the name of human resources could give the content another name afterwards.
  `Capabilities::may_send_as()` is that question. Whether somebody may edit the content is asked by the caller, also for the first sender of a content.
- An archived department and a location that is not active cannot be chosen any more. Contents that have them keep them.
- A department or location is not deleted while a content is written in its name, also one in the Trash.
- What is not published is seen only by whoever wrote it and by those with a right for the sender. Unless that one writes to everybody, they need it for the whole audience too, and for a committee always, see [visibility.md](visibility.md).
- A key that is not one of these is closed, as that of a committee, so that an older version opens nothing it does not understand. The patterns for the known ones stand in `Senders::OPEN_KEYS` and `Rule::OPEN_KEYS`, and the
  database asks them as well: whoever adds a kind of key adds it there, unless it is protected. A key with capital letters or a line break at its end is open for the database and closed for PHP. The plugin writes no such key, and it cannot be
  about a committee either.
- **Whatever hides one of the two taxonomies hides both.** `Audience\Term_Store::names()` is the list. Menus, lists of terms, counts, export, import and uninstall ask it.

Who may write in whose name, and to whom, stands in [permissions.md](permissions.md#sender-and-audience).

### A content with two senders

WordPress adds the new sender before it takes the old one away. If the request dies in between, both are stored. Other code can do the same. Nothing says which one is right, so somebody has to choose.

- **Whoever has the right for each of them may edit, publish or delete it,** for each with everybody it is meant for, and to edit what is out takes both rights for each. So nobody gets more than with one of them alone, and the right for one of the two is not enough. `Audience\Content_Rights` asks `Senders::all()`. If one of them is not known to this version, it is nobody's.
- **Another sender** can be chosen as well, with the right for it. One that is archived cannot be chosen, also if it is one of the two.

| Before one is chosen | |
| --- | --- |
| Change title, text and the other fields | Yes. In the block editor and with the REST API only as long as it is not out: what is out is stored there only as a whole, so one has to be chosen in the same step |
| Take rules away from the audience | Yes |
| Withdraw it, move it to the Trash and out of it | Yes |
| Add rules to the audience | No, unless one is chosen in the same step |
| Publish or schedule it | No, unless one is chosen in the same step. What was scheduled before it got the second one goes out on its day: for these people it was approved already |
| Put an info page below another one, or another one below it | No, see [info-pages.md](info-pages.md#a-page-with-two-areas) |

- Both editors name the two and ask for a choice. None is suggested, and a form in which nobody has chosen one leaves both. The REST API answers 409 with `intrapress_sender_several` to what is not possible. Quick Edit says the same, bulk edit counts it among those that kept their status, and with XML-RPC it stays a draft.
- **Nobody else is told who they are.** Readers find the words for an unknown area, and the list in the admin says that it could not be read. It stands in no list of an area, neither in that of the news nor in the filter of the info pages, since that would name one of them (`Audience\One_Area`). WordPress can list contents by a term in the admin, also for a hidden taxonomy. For the two of the plugin it does not (`Term_Store::leave_out_of_address()`).

## Counterparts in WordPress

| Here | In WordPress | Difference |
| --- | --- | --- |
| Rules of a content | Terms of a post, `wp_set_object_terms()` | Checked by the plugin, since the right depends on the term |
| Field in the block editor | Panel of a taxonomy, saved with the post by the REST API | `PluginDocumentSettingPanel`, since that panel can only choose existing terms |
| Box in the classic editor | Box of the categories | With `__back_compat_meta_box`, so that the block editor does not show both |
| Saving it | `save_post` | `Admin\Content_Form` holds the status back until every box has stored what is its own |
| Refusal of a rule | `rest_pre_insert_{$post_type}`, before anything is saved | – |
| Cache | `last_changed` of the terms | A second stamp for the assignments, and the moment until which the answer holds |
| Condition for a query | `posts_clauses_request` | `tax_query` would be a leak, see [visibility.md](visibility.md#one-place-decides) |
| Sender | The author of a post | An area and not a person |
| Deletion refused | The default category | – |

## Who may choose an audience

Whoever may publish there in the name of the sender, see [permissions.md](permissions.md#sender-and-audience): `Publishing` is asked for every area a rule reaches. As long as a content has no sender, each area
is asked for in its own name.

| Rule | Right needed for |
| --- | --- |
| The whole organization, or a position alone | The whole organization |
| A department, also with a position | The department, and each sub-department the rule reaches but the right does not, because the inheritance is switched off in between |
| A department at a location | The team there, and the same for its sub-departments |
| A location | The location |
| A region | The whole organization, since any location can join it later |
| A department in a region | The department at all locations, for the same reason |

- **Only new rules are checked.** Whoever edits a content may keep a rule somebody else has chosen, and may remove it, but cannot add it back.
- **A committee is taken away only by whoever could add it,** and a rule this version does not know by nobody. Such a rule closes the content, and without it the content would be open to those with a right for the whole organization. Such a content gets no other sender either, since nobody can have the right for its whole audience.
- What is refused says which rule and why. Whether something exists is told only to those who have the right for it.
- A content type that publishes has to ask for **all** rules at that moment, see [below](#connecting-a-content-type).

## How many people a content reaches

`Reach` counts the people for whom at least one rule fits now, each of them once. Accounts without a role in WordPress count as well: they have an assignment and are
reached as soon as they can log in.

A number tells something about people: who asks for "Sales in Hamburg in the position Works Council" learns whether there is one, and two numbers tell their difference. So:

| Who | What they learn |
| --- | --- |
| May see the assignments in every area of the rules | The exact number |
| May write to all of them, but not see the assignments | The number rounded down to tens, or "fewer than 10", which can be nobody |
| Everybody else | Nothing (403) |

Whoever may see the assignments could count them. For an author the order of magnitude is what matters before publishing.

**If it is nobody,** and whoever writes may know the exact number, a warning says so: in the block editor in what WordPress shows before publishing, in the classic editor in the box, and above the form once it is out.
Nothing is refused, since a content can be meant for those who begin next week. Whoever may not know the exact number reads "fewer than 10 people, or nobody" as before, because the warning would tell them that it is nobody.

**What this does not prevent.** Rounding hides a number from whoever asks once, and not from whoever asks often. They add a small group to other rules that have nothing to do with it, and see
whether the number jumps to the next ten. In a test with 14 departments the first jump, which says that there is somebody in the group, came after 4 to 10 requests, and 120 requests gave the
size of groups of one, two and four people, one person more or less. Repeated on another day, that shows when somebody comes or goes. And the exact number for a team counts those who are assigned to its
department for all locations, whose assignments a Team Lead does not see one by one. Only people who may write to these areas can ask at all.

## REST API

A connected content type has the field `audience`, in the context `edit` only: who else gets a content is no business of its readers. If it has a sender, there are two more:

| Field | Content |
| --- | --- |
| `sender` | [Key](#the-sender) of the area, empty as long as none is chosen. In the context `edit` only, since it has IDs readers cannot look up. It can be changed but not taken away. |
| `sender_name` | Its name, for everybody who gets the content. Read only. |
| `sender_names` | The names if [several are stored](#a-content-with-two-senders), otherwise empty. In the context `edit` and for whoever may edit the content. `sender` is `null` then. Read only. |

`audience` and `sender` in one request are checked and stored together. Each rule in the answer has two more fields, which are read only: `label` names it as the admin screens do ("Sales without sub-departments, Hamburg"), and `text` as its readers see it ("Sales at Hamburg").

```json
"audience": [
	{ "type": "organization" },
	{ "type": "place", "department": 12, "sub_departments": true, "location": 3, "region": 0, "position": 0 }
]
```

- What is missing counts as 0, and `sub_departments` as `true`. `label` is the rule as text and is not read back.
- A rule that is refused answers with 400, or with 403 without the right, and names the parameter. The content is not saved then.
- 503 if somebody else is changing the organization for too long, 500 if the database does not answer.

`POST /intrapress/v1/audience-reach` with `audience` in the same form returns how many people it reaches:

| Property | Content |
| --- | --- |
| `people` | Number, exact or rounded down to tens |
| `is_exact` | Whether it is exact |
| `text` | The same as a sentence |

With `sender`, the [key](#the-sender) of an area, the right is asked for as for a content in its name. Without it the right for each area is needed.

It changes nothing. It is `POST` because 50 rules are too long for an address, as for the block renderer of WordPress.

## Audit log

Every change of an audience is recorded, with the rules before and after, and every change of a sender, see [audit-log.md](audit-log.md). Who could see what, and since when, is what the log is
for, and neither the content nor its revisions say it. The entry has the ID of the content and never its title: whoever reads the log does not
belong to the audience by that.

Regions are recorded for the same reason: when a location gets or loses one, and when a region is added, moved or deleted.

## For the code of later steps

### Connecting a content type

1. Name the taxonomies when the type is registered: `'taxonomies' => array( Audiences::TAXONOMY, Senders::TAXONOMY )`, or the first alone if nobody writes in the name of an area. They are there from priority 5 of `init` on.
2. The fields of the REST API, the panel of the block editor and the box of the classic one come by themselves. The type needs `show_in_rest` and, for the panel, `editor`.
3. Name with `intrapress_publication` a function that says what else a content needs to go live, see [hooks.md](hooks.md#arguments-of-a-content-type). From then on nothing of the type goes live without a title, a sender, an audience and the right for all
   of them, see [news.md](news.md#going-live), and `REST\Contents_Controller` as `rest_controller_class` stores everything before that.
4. Name the module whose rights open the contents, see [visibility.md](visibility.md#connecting-a-content-type).
5. Do not send anything on `publish_{$type}` or `transition_post_status`: the REST API of WordPress stores the audience after them. `wp_after_insert_post` is late enough.
6. A content of a type without that argument can be published and get its audience later. It reaches nobody until then.

`tests/support/class-notices.php` connects a type that exists in tests only.

### Questions

- `Audiences::of( $post_id )` returns the rules of a content, `Senders::of( $post_id )` the area in whose name it is written.
- `Membership::has( $user_id, $rules )` tells whether somebody belongs to them, `Membership::reasons()` through which rule and which assignment (step 16).
- `Visibility\Reader::of( $user_id )` says who sees which contents and returns the condition for a query, see [visibility.md](visibility.md). `Contents::terms( $user_id )` returns the rules somebody belongs to.
- `Reach::count( $rules )` returns the number and asks for no right, `Reach::for_user()` does.
- An error is a `WP_Error`. Whoever gets one has to refuse. `Membership::has()` and the `Reader` do that themselves.
