# Departments and positions

What an organization is divided into, and what people are in it. Assignments, rights and audiences of later
steps refer to them. The screens are under **Organization > Departments** and **Organization > Positions**.

## What a department has

Only the name is required.

| Field | In the REST API | Rule |
| --- | --- | --- |
| Name | `name` | At most 200 characters. The same name can stand under different parents, such as Support in Sales and in IT. |
| Parent | `parent` | Another department, not the department itself and none below it |
| Description | `description` | A note for those who manage departments |
| Locations | `meta.locations` | List of IDs, see below |
| Inheritance | `meta.inheritance` | Whether rights also hold for its sub-departments; on by default. Switched off, those of the departments above end here as well. What a chain of several levels does stands in [permissions.md](permissions.md#inheritance). It has no effect on who gets a content: the author chooses that for each rule, see [audiences.md](audiences.md#rules). Who changes it needs the right to move departments. |

### Positions

A position has a name, a description and a role.

| Field | In the REST API | Rule |
| --- | --- | --- |
| Role | `meta.role` | Key of the role that comes with the position, or empty. Only `editor`, `team_lead`, `head_of_department` and `head_of_location`: the others hold for the whole organization or a committee, and an assignment has a place. |

Whoever is assigned in the position gets the role there once somebody who may grant it has confirmed it, see [permissions.md](permissions.md#roles-by-position). If the position gets another
role, that waits for everybody in it, and the old one ends at once. The form says so.

**Local teams are no departments.** Sales in Hamburg and Sales in Munich are one department, Sales, at two
locations. Somebody belongs to the team in Hamburg by an assignment to Sales and to Hamburg. The form says so
below the name. Sub-departments are for real divisions of the work, such as Field Sales in Sales.

### Where a department exists

| Stored | Meaning |
| --- | --- |
| `[]` or nothing | Not stated yet |
| `[0]` | All locations, also future ones, as the 0 in the column `location_id` |
| `[12]` | One location, such as a warehouse |
| `[12, 15]` | Several |

`Department_Field::normalize()` has the rule, and the form, the REST API and the database use it. 0 together with
others becomes `[0]`. Nothing that is no number becomes 0, so that a mistake never means "everywhere". The
IDs have to be locations that exist, also drafts and those in the Trash. The form keeps the old value and says why, the
REST API answers with 400 and names the parameter, and `update_term_meta()` stores the default, "not
stated" and "on", instead of a wrong value.

The form offers active locations, and those that are chosen already in any status.

## What happens to a department or position

| Event | Effect | Counterpart in WordPress |
| --- | --- | --- |
| Renamed | None for its people: everything refers to the ID. | A renamed category |
| Moved | What is below goes with it. The rights that come from above are those of the new place at once, see [permissions.md](permissions.md#inheritance), and so are the contents that are meant for a department with its sub-departments, see [audiences.md](audiences.md#what-happens-when-the-organization-changes). So it is in the audit log. | A category with another parent |
| Moved under itself, into its own sub-departments or under something that is no department | Refused, and the old parent stays. | `wp_check_term_hierarchy_for_loops()` ends a loop as well, but puts the category at the top without a word. |
| Deleted with sub-departments | Refused. WordPress would move them up a level, and rights would go with them. | – |
| Deleted while people are or were assigned, or somebody has or had a role for it | Refused. Otherwise nobody could say any more who worked where and as what, and who was allowed to do what. | The default category cannot be deleted |
| Deleted while a content is meant for it, also one in the Trash | Refused, since the rule of the content would name nothing any more. Choose another audience for the content first. | – |
| Deleted while a content is written in its name, also one in the Trash | Refused, since nobody would have a right for the content any more. Choose another sender for it first. | – |
| The database does not answer | Refused | – |
| Archived | It is no longer offered for new assignments, for new audiences and as sender. Contents that are meant for it or written in its name stay so. Whoever is assigned stays assigned, and its sub-departments are not archived with it. | A location in the Trash |
| One of its locations goes to the Trash | None. The list shows "(Trash)" behind the name. | – |
| One of its locations is deleted for good | Refused as long as the department exists there, see [locations.md](locations.md#what-happens-to-a-location). A department at all locations keeps none of them. | – |

The refusal is in the right `delete_term`, as that for the default category is in `map_meta_cap()`. So the list has no link and no box for it
and says why, and so does the form. On narrow screens only the form says it. For code and WP-CLI, which ask for no right, the action `pre_delete_term` ends the
request with the reason, since WordPress has no filter there. If several are deleted at once and one was put to use in the meantime,
those before it are gone and those after it are not.

Two sub-departments of one parent cannot be added with the same name. As with categories, renaming one can still make
two of them equal.

**One that no longer exists** but once had people cannot be deleted. Archive it: the box **Do not offer for new
assignments** is in its form, and `meta.archived` in the REST API. Terms have no Trash and no status, so this is a term meta. It
changes nobody's rights and is not in the audit log.

**At the same moment.** A department that gets a parent and one that is deleted wait for each other and for changes of assignments, see
[assignments.md](assignments.md#one-change-at-a-time). So two moves cannot make a loop, and nobody is assigned to a department that is gone.
If somebody else takes too long, the REST API answers with 503. `wp_update_term()` cannot refuse a parent: it keeps the old one, and
the form says why.

## Who may do what

| Right | For |
| --- | --- |
| `intrapress_read_departments` | See departments in the REST API, and their names in the audit log |
| `intrapress_edit_departments` | Edit departments. For the whole organization also add them and see the list |
| `intrapress_manage_departments` | Move departments and switch their inheritance |
| `intrapress_delete_departments` | Delete departments |
| `intrapress_read_positions` | See positions in the REST API, and their names in the audit log |
| `intrapress_manage_positions` | Add, rename and delete positions, choose their role, and see the list |

Who has them, and where, stands in [permissions.md](permissions.md#roles). For a single one ask with `edit_term` or `delete_term` and its ID.

**A Head of Department** can rename and archive their department, describe it and say where it exists, but not move it or switch its
inheritance: both decide who gets the rights of others. The form offers no other parent, the REST API answers 403, and
`wp_update_term()` keeps the parent for whoever is logged in without the right. Code without a login, such as WP-CLI, decides itself. They do not see the
list yet, see [permissions.md](permissions.md#why-it-is-built-this-way), so the form has no entry in the menu: they open it by its address,
`wp-admin/term.php?taxonomy=intrapress_department&tag_ID=<id>&post_type=intrapress_location`.

**Saving the form** needs a word of the plugin. WordPress shows it in `term.php` to whoever may edit the department, but saves it in `edit-tags.php`, the file of the list, which
asks first for the right to manage all departments. `Departments_Screen::let_form_through()` gives that one question the answer to "may this person edit this department?", in the request
that saves the form and in no other one. List, adding, moving and deleting stay closed, and WordPress still checks its nonce and the right for the department itself.
The address of the form in the list names the list, and WordPress links to it after saving. For a head who got that address from somebody else the link is left out, since it would lead to a refusal.

Nobody else learns of a department or position. The taxonomies are not public: they have no address in the front end and are in no
search, feed or sitemap. Three blocks of WordPress ask nobody, though: Tag Cloud, Terms List and Terms Query
show any taxonomy that is named in a post. Whoever may write posts could show all departments to every visitor that
way. `Hidden_Terms` keeps blocks and widgets empty that name a taxonomy of the plugin, regions and channels included, also inside of other blocks.

**Whoever wants departments, positions, regions or channels has to name the taxonomy.** Without a name WordPress takes the terms of all of them: Terms Query can be written like that, and the Customizer asks so when somebody
searches for something to put into a menu. So a query without a taxonomy finds nothing of the plugin, whoever asks:

```php
get_terms( array( 'search' => 'Sales' ) );                                             // Categories, tags and the like.
get_terms( array( 'taxonomy' => 'intrapress_department', 'search' => 'Sales' ) );      // Departments.
```

A program that names the taxonomy gets the names. It has to ask itself whether the person may read them, see [permissions.md](permissions.md). `term_exists()` still finds an ID, since WordPress uses it to look for a slug that is free, and `get_term_by()` finds a term by its `term_taxonomy_id`, since the hooks for the terms of a post hand on nothing else.
While the plugin is deactivated, WordPress does not know the taxonomies and no block shows anything of them.

## Audit log

| Change | Values |
| --- | --- |
| A department is added, moved, deleted, or its inheritance switched | Parent and inheritance |
| A position is added | None |
| The role of a position is changed, or a position with a role is deleted | The role |

A position that is added with a role has two entries. Names and descriptions are free text and change nobody's rights, and neither do the locations of a department:
they say where it exists, not who belongs to it. None of them is recorded, see [audit-log.md](audit-log.md).

## REST API

| Route | Methods |
| --- | --- |
| `/intrapress/v1/departments` | `GET`, `POST` |
| `/intrapress/v1/departments/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |
| `/intrapress/v1/positions` | `GET`, `POST` |
| `/intrapress/v1/positions/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |

They work as `/wp/v2/categories` and `/wp/v2/tags`, with these differences:

- `DELETE` answers 409 for one that is in use, and 500 if that cannot be found out. The list answers with 500 then as well,
  since WordPress says for each entry whether it can be deleted.
- `POST`, `PUT`, `PATCH` and `DELETE` answer 503 if somebody else is changing the organization for too long; for positions only `DELETE`.
- A wrong parent is refused with 400, and another parent without the right to move departments with 403. The parent it has can be sent again.

## Why it is built this way

- **Taxonomies, not post types.** A post type has a Trash and a status, and its deletion can be refused more easily. But a
  department is a name in a tree, and the screens, the tree in the list and the unique name below a parent are there
  already. And while the plugin is off, nobody can read a term, but an editor can read a post with XML-RPC.
- **Without an object type.** They belong to no post type: people are assigned to them in a table, see
  [data-model.md](data-model.md#decision). WordPress knows that case from the categories of its links. So there is no
  box in any form, no column in any list and no wrong count. The menu entries are added by hand.
- **Locations as one term meta.** A department has few of them, and the question "which departments exist at
  location 12?" is rare. `Deletion::is_used()` asks it when a location is deleted for good.
- **No script.** The form to add a department sends all its fields by the script of WordPress. After adding one, WordPress
  empties the text fields only, so that parent, locations and inheritance stay chosen for the next one.

An export of WordPress has the departments with their fields, but the IDs of the locations in them are those of the old
site. An import does not translate them.

## For the code of later steps

- `Department_Field::Locations->of( $term_id )` and `Department_Field::Inheritance->of( $term_id )` return the values.
- `Position_Role::all()` returns the roles of all positions, and `Inheritance` whose rights reach a department. Nothing but the permission core needs them.
- `Archive::has( $term_id )` says whether one is archived. Show its name where it is chosen already, but do not offer it.
- `Term_Deletion::obstacle( $term_id, $taxonomy )` says why a term has to stay. It looks into the tables of assignments and granted roles, and into the audiences of contents. A step
  that refers to departments or positions from another place has to add it there.
- `Term_Deletion::prime( $taxonomy )` answers it for a whole list with the same number of queries.
- `Terms_Controller::refuse_values()` is the place for further checks of a taxonomy.
