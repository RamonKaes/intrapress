# Locations and regions

The places at which people of an organization work. News, documents and rights of later steps refer to
them. The screens are under **Organization > Locations** and **Organization > Regions**.

## What a location has

Only the name is required.

| Field | In the REST API | Rule |
| --- | --- | --- |
| Name | `title` | An active location always has one. Without a name the old one stays, and a new location stays a draft. |
| Status | `status` | `publish`, shown as "Active", or `draft`, a location in preparation |
| Address | `meta.address` | Text with line breaks, at most 500 characters. No separate fields for street and town: their order and number differ from country to country. |
| Country | `meta.country` | Code of ISO 3166-1, such as `DE`; also `XK` for Kosovo |
| Time zone | `meta.time_zone` | Name such as `Europe/Berlin`. Without one, that of the site holds. Offsets such as UTC+2 are refused: they know no daylight saving time. Only intranet administrators change it, see [below](#who-may-do-what). |
| Languages | `meta.languages` | Language tags such as `de` or `zh-Hans`, at most 20, the main one first |
| Regions | `regions` | Any number |
| Headquarters | `headquarters` | `true` for one location at most, see [below](#the-headquarters) |

`Field::normalize()` has the rule for every field, and the form, the REST API and the database use it. The
form keeps the old value and says why, the REST API answers with 400 and names the parameter, and
`update_post_meta()` stores nothing instead of a wrong value.

**Where the values come from.** The plugin has no lists of its own that somebody would have to keep up to
date:

- Countries: the time zones of PHP name the country they hold in. Two uninhabited islands, Bouvet
  Island and Heard Island and McDonald Islands, have no time zone and are missing.
- Time zones: `wp_timezone_choice()`, as under Settings > General.
- Languages, and the names of languages and countries in the language of the user: the PHP extension intl. Without it
  codes are shown instead of names, and only the languages WordPress is installed in are offered.

## The headquarters

One location can be the headquarters of the organization: a box in its form, `headquarters` in the REST API, or
`wp option update intrapress_headquarters <id>`. It is an option with the ID of the location, as `page_on_front` is for the
front page. So there are never two, and a location that gets the mark takes it from the one that had it.

- It gives nobody rights and changes no audience. Who sees what is said by assignments.
- The list names it, and it comes first where a location is chosen.
- It cannot go to the Trash or be deleted, on any way, until another location is chosen or the mark is removed.
  If code stores the status `trash` all the same, there is no headquarters as long as the location is in the Trash.
- A form that was open while somebody else chose another location does not take the mark back.
- It has nothing to do with the main location of a person, see [assignments.md](assignments.md).
- The export of WordPress does not contain it, as it contains no options.

## Regions

Regions group locations, for example by country or sales area, and can contain other regions. A location can
be in several. A region gives nobody rights, and deleting one keeps its locations.

A content can be meant for a region if the site allows it, see [audiences.md](audiences.md#regions). Then it matters which locations a region has, so the audit log records it, and a region
for which a content is meant cannot be deleted.

## What happens to a location

| Event | Effect | Counterpart in WordPress |
| --- | --- | --- |
| Renamed | None for its people: everything refers to the ID. | A renamed term |
| Trash | Not for the headquarters. It is no longer offered where a location is chosen. Assignments stay as they are. | Posts |
| Another time zone | The first and the last days of its assignments and roles stay, and hold by the new time zone, see [assignments.md](assignments.md#days-and-time-zones). The audit log says who changed it. | – |
| Restored | It has the status it had before. | `wp_untrash_post_set_previous_status()`, as for attachments |
| Deleted for good | Not for the headquarters, and only if nobody is or was assigned to it or has or had a role for it, no department exists there, and no content is meant for it or written in its name. Otherwise nobody could say any more who worked where, who was allowed to do what, and who a content was for. A department can be taken off the location first, and a content can get another audience. | – |
| The account of whoever added it is deleted | None: a location has no author. On a network WordPress would delete it together with the account otherwise. The audit log knows who added it. | `delete_with_user` |

The refusal holds for the screens, the REST API, WP-CLI and the daily `wp_scheduled_delete`, since it is in
the filter `pre_delete_post`. "Empty Trash" deletes the others and says how many it kept. If the database
cannot say whether a location is in use, it is not deleted either. While a location is deleted, nobody can be assigned to it, see
[assignments.md](assignments.md#one-change-at-a-time).

There is no location that stands for "all locations". That is the 0 in the column `location_id`, see
[data-model.md](data-model.md#intrapress_assignments).

## Who may do what

| Right | For |
| --- | --- |
| `intrapress_read_locations` | See locations and regions in the admin and the REST API |
| `intrapress_create_locations` | Add a location, make one active or a draft, and change its time zone |
| `intrapress_edit_locations` | Edit locations. For the whole organization also put them into regions |
| `intrapress_delete_locations` | Trash, restore and delete |
| `intrapress_choose_headquarters` | Say which location is the headquarters. A right of its own, since it takes the mark from another location. |
| `intrapress_manage_regions` | Add, rename and delete regions |

Who has them, and where, stands in [permissions.md](permissions.md#roles). For a single location ask with `edit_post`, `read_post` or `delete_post` and its
ID, as for any post.

**A Head of Location** can change the name and the fields of their location, except the time zone. Its status, regions, time zone and the headquarters concern more than that one: the time zone says when a day begins there, and with
it when each role and each assignment begins and ends. So the
form shows status and time zone as text, the REST API answers 403, and `wp_update_post()` and `update_post_meta()` keep the old value for whoever is logged in without the
right, the way to the Trash and back and an earlier revision included: whoever restores one gets its name and fields, but not its time zone. The REST API takes regions and time zone from them only if that changes nothing. Code without a
login, such as WP-CLI, decides itself. They do not see the list yet, see [permissions.md](permissions.md#why-it-is-built-this-way).

Nobody else learns of a location or region, with one exception: whoever may edit a department sees the names of the active locations in its form, to say
where it exists. Blocks that name the taxonomy of the regions stay empty, see
[departments.md](departments.md#who-may-do-what). The post type is not public: it has no address in the front end and is in no search, feed,
sitemap or embed. WordPress takes what is published for public, though: its REST controllers would show
locations to visitors, and answer 404 or 401 depending on whether an ID exists. Ours ask for the right to read first.

The block Navigation takes any published post for the text of a menu and would show the name of a location, and the Customizer lists whatever type a request names. `References` closes both, see [visibility.md](visibility.md).

While the plugin is deactivated, WordPress does not know the post type and has no page and no list for it. Some ways
stay open, and no code of the plugin runs that could close them. They take the ID of a location: an editor can read its name with XML-RPC,
because WordPress takes the rights of posts for a type it does not know, whoever writes posts can show it with the block Navigation, and whoever edits menus sees it at an item that leads there.

## History

The revisions of a location have its name and fields, and the screen that compares them shows both. The audit log
records when a location is added, changes its status, becomes the headquarters or is deleted, see [audit-log.md](audit-log.md).

## REST API

| Route | Methods |
| --- | --- |
| `/intrapress/v1/locations` | `GET`, `POST` |
| `/intrapress/v1/locations/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |
| `/intrapress/v1/locations/<id>/revisions` | `GET` |
| `/intrapress/v1/locations/<id>/revisions/<id>` | `GET`; WordPress lets nobody delete a single revision |
| `/intrapress/v1/regions` | `GET`, `POST` |
| `/intrapress/v1/regions/<id>` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` |

They work as `/wp/v2/posts` and `/wp/v2/categories`, with these differences:

- `DELETE` answers 409 for the headquarters.
- `DELETE` with `force` answers 409 for a location that is in use, and 500 if that cannot be found out.
- `DELETE` answers 403 for a region for which a content is meant, and nobody has the right to delete it then, as for the default category.
- A location has neither `password` nor `template`.
- A parameter that is `null` counts as not given. WordPress leaves it unchecked and can fail over it.
  Within `meta`, `null` deletes the value, as everywhere in WordPress.

## Why it is built this way

- **Post type and taxonomy.** Fifty locations with a few fields need no table, and lists, trash,
  revisions, REST API, import and export are there already. The names are `Post_Type::NAME` and
  `Post_Type::REGION`.
- **Form with meta boxes instead of the block editor.** A location is a set of fields without a text. The
  post type does not support `editor`, and WordPress then shows this form. It needs no script.
- **Languages as several lists.** A list for multiple choices needs the Ctrl key and shows no order.
- **No own menu for every type.** The menu "Organization" is that of the post type. [Departments and
  positions](departments.md) join it.
- **No entries for the privacy tools.** An address of a location is that of a workplace, not of a person.

## For the code of later steps

- `Time_Zones::of( $post_id )` returns the time zone of a location or that of the site. Store UTC and show
  it with `wp_date( $format, $timestamp, $zone )`.
- `Field::Country->of( $post_id )` returns the value, `->text( $post_id )` the text for people.
- `Headquarters::id()` returns the headquarters or 0, `Headquarters::first( $locations )` puts it at the start of a list.
- Offer only active locations for a new choice, but show the name of a chosen one in any status.
- `Deletion::is_used()` looks into `intrapress_assignments`, `intrapress_grants`, the locations of departments and the audiences of contents. A step that refers to locations from another place
  has to add it there.
- `REST\Posts_Controller`, `REST\Revisions_Controller` and `REST\Terms_Controller` are for every post type and
  taxonomy of the plugin, not only for these.
