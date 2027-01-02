# Who sees a content

An audience says for whom a content is meant, see [audiences.md](audiences.md). This document says how WordPress is held to it: in lists, on single pages, in the
REST API and wherever else it hands out posts.

**The rule.** Somebody sees a content if at least one of these is true:

| Because | Which contents |
| --- | --- |
| They belong to the audience | Published ones |
| They wrote it | In every status. Not if it is closed, see below |
| They have a right for contents of this kind in every area the audience names | Published ones |
| They have it in the area of the [sender](audiences.md#the-sender) as well | In every status |
| They have it in the area of the sender, and that one [writes to everybody](permissions.md#sender-and-audience), such as human resources | In every status, whoever it is for. Not if it is closed, see below |

- **A visitor sees nothing,** and neither does an account without a role on this site.
- **What is not published belongs to those who write it.** Human resources prepare "Hamburg will be closed" for Hamburg, and the head of Hamburg does not see it before it is out. A draft of the head for their own people is seen by
  everybody with a right for contents in Hamburg.
- **No rule means nobody.** Such a content is seen by its author and by those with a right for the whole organization, who have to be able to finish it. The same holds for a draft without a sender.
- **A committee is closed.** A content that names one, or a rule this version does not know, is closed to those with a right for the whole organization, to whoever wrote it and to a super admin. It is seen by those who belong
  to that committee or have a right in it. If it has other rules as well, their audience sees it too once it is published, since one rule is enough: "Sales or the works council" is for Sales.
- **What a committee has not published is closed as well,** whoever it will be for: only those with a right in that committee see it. Once it is out, its audience does, and so does whoever wrote it. What it has published for
  nobody, or for nobody any more, is as closed as a draft.
- **If the database does not answer, nobody sees anything.**
- **A module that is switched off has no reader,** not even the author or a super admin, see [modules.md](modules.md).
- **A right to see is no right to change.** Who may edit is decided by the capabilities of the content type. The other way around it is stricter than WordPress: whoever does not see a content cannot
  edit, publish or delete it either, whatever role they have in WordPress.

Which rights count: all of them but the one to create. Whoever may edit, publish, approve or delete something has to see it. One right has to reach every area, as for publishing: with a right for Sales alone nobody sees a draft for
Sales and IT. A content type in which nobody writes in the name of an area has no sender. There the audience alone decides, also about drafts.

## One place decides

`Visibility\Reader` stands for a person who looks at contents.

```php
use IntraPress\Visibility\Reader;

$reader = Reader::of( get_current_user_id() );
$reader->may_read( $post );   // One content.
$reader->where( $wpdb->posts, array( 'news' ) ); // SQL condition for a list, here one that finds nothing but news.
```

For comments there is `$reader->where_comment( $wpdb->comments )`.

Both answers are made of the same lists of rules, so the list, the single page and `current_user_can( 'read_post', $post_id )` cannot say different things. A test compares them for random people and contents.

**The answer comes from the database.** The condition is part of the query, so totals, numbers of pages and neighbours are right by themselves. Nothing is taken out of a list afterwards.

What leads to nothing without this: `WP_Query` with `tax_query` leaves the taxonomy out when it asks for one post by its ID or name, and a list from which something is taken out afterwards has a wrong total and a page
with a gap, which tells that there is something.

**The condition stands beside all others.** Other plugins add conditions as well, and an OR without brackets in `WHERE` would let contents past one that stands there too. So it is no part of `WHERE`: `DB::limit()` puts it right behind the table, as a join with a table of one row,
`FROM wp_posts INNER JOIN ( SELECT 1 AS intrapress_1 ) AS intrapress_1 ON ( condition ) … WHERE …`. The database keeps only rows for which both hold, whatever stands in `WHERE`, and counts without the others. That costs no time, see [data-model.md](data-model.md#who-sees-what).
`SourceGuardTest` holds that no condition of the plugin is added in another way. See [below](#queries-other-plugins-change).

**A hidden ID is one that does not exist.** WordPress answers in many places in another way for a post that is private than for an ID nobody has, such as 401 and 404. So an ID in a request is looked at before WordPress does: one of a
content whoever asks does not see is replaced by the highest number there can be, and so is one that leads nowhere. The answer is then the same, letter by letter. `Visibility\Known_Ids` does that for the
REST API, `admin-ajax.php`, the screens and XML-RPC. It gives no right and changes no data: WordPress checks nonces and capabilities afterwards.

**Parts follow their content.** Files that are attached to a content and its revisions are seen by those who see the content.

**A file stays closed when its content is deleted.** WordPress keeps the files then and attaches them to nothing, also when it empties the Trash after 30 days, and everybody would find their titles and addresses. The rules are gone with the
content, so nobody can say any more who belonged to the audience. Such a file is seen by whoever uploaded it and by those with a right for the whole organization, if the content was for a committee or by one only by the former. If the files cannot be
closed, the content is not deleted. If WordPress attaches the file to the content above, or to a post with its address in the text that comes through XML-RPC, it is seen only by those who see that one as well. Whoever sees such a file can attach it to something
else, and then it follows that. `Visibility\Files` does this, with a custom field that counts from the moment the content is gone. A picture that is cropped or turned in the editor becomes a file of its own, and so does the cover of a sound or a
video: they go to the content the first file is attached to.

## Contents below others

A content type can be hierarchical, as pages are. Each content has an audience of its own, so one that somebody sees can stand below one they do not see. **It then moves up to the next one above that they see, or to the top,** as it does for everybody if WordPress deletes the one
above with `wp_delete_post()`. Nothing tells that there is a level in between. A parent that is gone counts as hidden, and a circle ends the way up. WordPress moves up only what has the same type, so a page below a hidden content goes to the top.

`Visibility\Tree` is the one place that knows what somebody sees above a content. Everything else asks it:

- **Queries** (`Tree_Queries`). Whoever asks for what stands below a content, `post_parent`, `post_parent__in` or `post_parent__not_in`, gets what is shown below it. Whoever asks for the parent, with `'fields' => 'id=>parent'` or in the posts of the result, gets the one that is shown. The order does not
  tell either: sorted by parent, contents stand by their ID, since the database only knows the stored parents, and where two contents are equal in every other way the ID decides.
- **What says where a content stands** (`Tree_Views`, `References`): the list in the admin with its levels, the choice of a parent, the classes of a list of pages, the REST API with its links, XML-RPC, the ability that lists posts, the breadcrumbs and an export.
- **The lists for readers of info pages** (`Info_Pages\Branches`): the navigation, the list of an area and the breadcrumbs. They have published pages only, so they also pass over a draft that somebody sees, in the same way. See [info-pages.md](info-pages.md#how-readers-find-their-way).
- **Saving** (`Tree_Changes`). A form or a program sends back what it was shown, and that is no move: the stored parent stays, also if it is hidden. The form of the classic editor and the result of a query say what that was, so an old form moves nothing, nor does somebody who saves a result that was made for somebody else. What WordPress saves by itself while that
  form is open, and what it saves for **Preview**, does not take over what was chosen: that counts when somebody saves. A new parent that is hidden counts as one that does not exist, except in an import. A statement of WordPress names the parent only if the content is moved, so whoever changes a title does not undo the move of a colleague.

**Nothing stands below itself.** Whoever moves a content waits for the lock of the organization, as with [departments](departments.md), and what stands above is read from the database again. So two people cannot put two contents below each other in the same moment. To the top nothing is asked. The REST API refuses it with 400 and
says why, with 503 if somebody else keeps the lock too long, and with 500 if the database does not answer. Every other way has no place for a reason: there the content stays where it is. WordPress itself would put it at the top.

**A type can say more about what stands above.** Its argument [`intrapress_parent`](hooks.md#arguments-of-a-content-type) is asked under the same lock, for info pages whether both belong to the [same area](info-pages.md#the-same-area-as-the-page-above). It is asked again after a content has got another sender, and what no longer fits moves up then. That holds for the REST API of a type with `REST\Contents_Controller`: with the one of WordPress an area and a parent there need two requests. A stored parent that is hidden from
whoever saves is never a reason to refuse something, since the answer would tell of it. `Tree_Places` says where something moves to, for the content and everything below it: whoever saves finds all they see where it would be without what they do not see.

**The REST API, XML-RPC and Quick Edit have no second value.** They cannot tell "leave it there" from "put it there". Whoever sends back the parent of an old answer after a colleague has published a content in between moves it, as in WordPress. Send only what has changed.

## The ways, and how each is closed

| Way | How WordPress asks | What happens here |
| --- | --- | --- |
| Lists, search, archives, sticky posts, single pages, the admin lists, blocks and widgets that query, the ability `core/content-query` | `WP_Query` | The condition in `posts_clauses_request`. `suppress_filters`, which `get_posts()` sets, is switched off for queries that can find contents. If the condition is missing all the same, the query finds nothing. If another plugin answers instead of the database (`posts_pre_query`), its answer is thrown away and the database is asked, with the statement WordPress wrote |
| Previous and next, lists of months | Statements of their own with a hook for the joins | The condition |
| Numbers above lists and in filters, months, MIME types, names of custom fields, last changes | Statements of their own, mostly one answer for everybody | Worked out again with the condition and kept for each condition (`Counts`). For "Mine", which has no hook, the condition is put into the statement |
| One content by its ID | `get_post()`, without a hook | `read_post` and the rights to edit, publish and delete come from the `Reader`. The title, the excerpt, the address, the status, whether comments are open and the image are empty or closed for a content that is hidden |
| Comments: lists, numbers, mails | `WP_Comment_Query`, `wp_count_comments()` | The condition on the post of the comment. Mails about a comment go only to people who see the content |
| REST API, `admin-ajax.php`, screens, XML-RPC | The ID in the request | Hidden IDs are IDs that do not exist |
| Redirects: old addresses, guessed ones, pages of authors | Statements of their own | Worked out again with the condition |
| Trackbacks, embeds | `get_post()` | As if there were no such post. Contents have no embeds at all, not even for those who see them: WordPress keeps the HTML with the post that shows it, for everybody |
| Feeds, sitemaps | `WP_Query` and statements of their own | No contents at all, whoever asks: programs keep them and pass them on. The dates in the head of a feed leave contents out as well |
| Calendar | A statement without a hook | Empty for contents |
| Number of posts of a term | One stored number for everybody | Contents are not counted in it, in every taxonomy they have, as `_update_post_term_count()` counts otherwise |
| Rules of the audience | The hidden taxonomy | In no list of terms, not in `the_taxonomies()`, in the REST API only for whoever edits the content |
| Menus and blocks that keep an ID | `get_post()` | The item is invalid, also in the Customizer, and the block shows what it shows for a post that was deleted, also inside of another block. WordPress reads the values of a block in another one before it asks a hook, and the blocks for menus and for groups of widgets ask none, so the ID is replaced right before the block is rendered. A link in a block Navigation is left out before WordPress makes its HTML. For that it renders once more what stands in the link, which would leave a trace on the page, such as the next number for a field. A link whose ID leads to nothing is left out as well: WordPress does that only if the block says that it leads to a post, and a link of an older block or one written by hand would tell which IDs belong to something. For the same reason such a link to a post somebody may not read is left out, as WordPress does with its own, and every link to what has no page, such as a location or a revision. A link to a term, to an archive or to an address of its own stays, unless its type is that of a post type, and so does one to a file that belongs to a private page. A date or an address that is bound to the ID of a link (WordPress 6.9) is that of a post somebody sees, or none. Labels somebody wrote themselves stay for those who edit the menu |
| Pictures and videos in a text | The ID in the block or in the class of the picture | WordPress adds neither the size nor the other sizes of a hidden file, and has no caption for it |
| Revisions | Posts of their own below the content | They follow the content. If another plugin saves a content while somebody is logged in who does not see it, the revision goes to the content all the same |
| Files WordPress attaches to nothing | A content that is deleted, a cropped picture, the cover of a sound or a video | They stay closed, see above |
| A content above another one, or above a page | Its slug in the address, its ID in queries, in the REST API, in XML-RPC and in the ability that lists posts, its title in the breadcrumbs, its level in the admin list | The next one above that somebody sees takes its place, see [above](#contents-below-others). A page moves to the top, since WordPress moves up only what has the same type. The address is the plain one with the ID, as WordPress has it for drafts, unless the type has [numbered addresses](#connecting-a-content-type) |
| The area of an info page, and which areas have one | The address of the list of an area, its name in a navigation, the REST API | An area in which somebody finds no published page is answered as one that does not exist, see [info-pages.md](info-pages.md#the-areas-and-their-lists) |
| A picture above a post | `get_post_thumbnail_id()`, and the custom field `_thumbnail_id` in the media window, the box of the classic editor, XML-RPC and the export | None if the picture belongs to a hidden content (`Fields`). Whoever does not see it cannot take it away either, since a form sends back that there is none. A widget with such a file is left out, as for a file that was deleted |
| Tools > Export | Statements of its own, without a hook but `query` | The condition is put into them while the export runs. If a hidden content comes along all the same, the export stops before a word of it is written. What stands below a hidden content is in the file below the next one above that is in it, and rules of an audience are never in it |
| Export and erasure of personal data | Comments of a person | All of them, also those on contents whoever runs the tool does not see, but without the title of these |
| Pages in caches | – | `DONOTCACHEPAGE` after a login, next to the headers of WordPress against shared caching |

The names of locations, regions, departments, positions and channels are closed where WordPress asks for no right to read them: on the screen for menus and in the Customizer they are never found, since they have no page, and in
**Tools > Export** is only what whoever exports may read, see [permissions.md](permissions.md). No block and no widget shows them, and a query for terms has to name their taxonomy, see [departments.md](departments.md).

**What a person was told is not told to the next one.** WordPress keeps the results of queries by their statement, and the condition is part of it. Where it keeps an answer by the question alone, as for comments, the condition is
added to the key. The `Reader` itself is kept for a request only, and as long as nothing it depends on changes: site, rights, assignments, regions, departments, super admins, types, and the second, since a day begins in
each time zone at another one.

**In a task in the background there is no person,** so no content is found. A task that sends something has to say for whom, with `wp_set_current_user()` or a `Reader`. Only the revisions of a content that is just being saved
are found without one, so that WordPress can delete the oldest.

## Queries other plugins change

- **What they add to the parts of a query stays,** with every hook from `posts_search` to `posts_clauses_request`, before or after this plugin. An OR, a GROUP BY behind the conditions, more tables or a hint for an index: the condition holds beside all of it. Only a hint that is added behind the other joins has to come before `PHP_INT_MAX`, since it has to stand right behind the table.
- **The finished statement of a query for contents is the one WordPress wrote.** What others make of it in `posts_request` and `posts_request_ids` is taken back. Nobody can say what such a statement finds. The database counts before anybody else asks it something, so `found_posts_query` and `found_posts` can lower the total, as for a list
  with an `offset`, but not raise it. That is one short question more for each list with pages.
- **A query for other posts,** such as blog posts, finds no contents, files or revisions, whatever is added to it, not even those somebody may see: WordPress keeps some of these answers for everybody, such as the CSS of the site and its menus. Whoever wants news in a list of posts names their type in `post_type`. Such a query costs no question more, and
  the finished statement belongs to whoever changes it.
- The same holds for the statements for neighbours, months, comments, terms, comment feeds and the authors of contents, as far as WordPress has hooks for their parts.

`WidenedQueriesTest` widens each of these hooks by itself, before and after the plugin, and `LeakTest` all of them at once.

## Connecting a content type

The type names the taxonomies, see [audiences.md](audiences.md#connecting-a-content-type), and everything above holds for it. In addition:

- `'intrapress_module' => 'news'` in `register_post_type()` says to which module the type belongs, with a value of `Permissions\Module`. Where somebody has the same rights in several modules, their types share one condition. The rights of that module open contents to those who have them. Without it only the
  audience and the author see one. It also says with which switch the type goes, see [modules.md](modules.md#adding-a-module). Do not unregister the type because of that.
- Its capabilities have to come from [permissions.md](permissions.md), as for the locations. What stands here only takes away from them.
- `has_archive`, `exclude_from_search` and the rest are free. `publicly_queryable` with `false` is no protection and not needed for one.
- A statement of your own needs the condition: `Reader::of( get_current_user_id() )->where( $wpdb->posts )`. In a statement others change as well it belongs into the joins, with `DB::limit()`. If it finds nothing but contents, name their types as the second argument: the condition is
  shorter then, and the database can stay in its index. It lets through nothing else in that case, so name only what the statement asks for.
- `'hierarchical' => true` is possible, see [above](#contents-below-others). **A content below another one has an audience of its own:** it is not hidden because the one above it is. A type in which both belong together has to look at that when somebody saves.
- `'intrapress_numbered_addresses' => true` gives each content an address with its ID and nothing else, such as `/news/123/`, wherever it stands. Leave it out only if titles may be read by everybody: `-2` at the end of an address tells
  that somebody else has written something with the same title, and the address of a content below others has the titles of those in it. `Audience\Numbered_Addresses` also stores the ID as slug, whatever is sent, and reads a path such as `?pagename=5/6/7`
  as 7, so that nobody finds out what stands above it.
- The number of a term must not be shown for contents, and `hide_empty` leaves out terms that have only contents: they count 0.
- `LeakTest` asks for the type by itself as soon as it is registered, and is red as long as it does not know a route of the REST API.

## What a theme or another plugin has to do

WordPress functions that query are safe as they are. What takes a shortcut is not:

- **Whoever loads a post by its ID or address and prints its content** has to ask first: `current_user_can( 'read_post', $post->ID )`. `get_post()`, `get_page_by_path()` and `get_children()` with IDs have no hook. The
  title and the address are empty then, `$post->post_title` and `$post->post_content` are not.
- **A route of its own in the REST API** needs the same question in its `permission_callback`.
- **Nothing that was made for one person may be kept for all,** as in a transient with the HTML of a list. `WP_Query` keeps its results in the right way.
- **No search service** can answer for contents: for every query that can find some, also for one that asks for posts and contents together, its answer is thrown away and the database is asked. A site notices that by its search: it finds
  what WordPress finds, in the order of WordPress, while queries that name nothing but other types still get the hits of the service. Its total cannot be corrected here: a service hands over the hits of one page and a number for all of them.
- **A list for readers names the status,** `'post_status' => 'publish'`, as the block Latest Posts does. Otherwise WordPress looks for the private contents of whoever is logged in as well and reads every row for that, see [data-model.md](data-model.md#news).
- **Queries with `suppress_filters`** are asked with all filters if they can find contents or files, since there is no other way to add the condition. Filters of other plugins then change these as well. Queries for
  posts and pages alone stay as they are.
- `the_title`, `get_the_excerpt` and the other hooks above are asked at the very end (`PHP_INT_MAX`). Whoever adds a hook with the same number after them can undo what they do.

## What remains

A plugin cannot prevent the following. It is written down so that nobody relies on it.

- **Code with statements of its own** reads what it wants, and so does whoever changes a statement in the last hook of all, `query`, attaches a second one with UNION, or takes the condition out of the joins of a query for comments, terms or people. That holds for the plugins of a site as for WP-CLI: `wp db query`, `wp export` and `wp post delete` ask no one. `wp post list` finds no contents without `--user`.
- **What another plugin puts into a finished list,** in `posts_results` or `the_posts`, or into a row, such as the title of another post it joined, is up to that plugin.
- **A query for other posts with `suppress_filters`** asks none of the hooks for the condition, as WordPress is told. Three hooks change it all the same: `get_meta_sql`, `get_date_sql` and `posts_request_ids`. An OR without brackets there can find contents.
- **A function that takes itself off a hook while the hook runs.** If another one with a lower priority stands before it, WordPress leaves out the next priority, which can be that of this plugin. Queries for contents are safe from that: without the condition they find nothing, and on the hooks before and after the statement this plugin stands with two priorities. On `posts_request`, `posts_request_ids` and `found_posts_query` it stands first, so a function that runs once can cost the next plugin its turn there, also in a query for other posts. A query for comments or terms has no condition in that case.
- **A plugin that goes around the hooks of others.** Whoever takes all functions off a hook with `remove_all_filters()`, adds one behind all others while WordPress asks for the finished statement or its answer, or writes into the query between two hooks, decides alone what the query finds.
- **A `RIGHT JOIN` of another plugin** adds rows of its table that belong to no post the query finds. They have no title and no ID, but with an OR in `WHERE` they count.
- **The rules of a content somebody edits** are read with `get_the_terms()` and the like. A plugin that adds an OR to such a query, for the terms of a certain post, gives every post of the site wrong categories, and a content wrong rules.
- **Numbers that are missing.** IDs are given in order. Whoever may write something learns from the next number how much was written since, but not what or by whom; so it is with drafts and revisions.
- **An address that is taken.** Whoever writes a content with the address `/layoffs` gets `/layoffs-2` if there is one. WordPress asks the database for that without a hook that would help. The type decides what
  its addresses look like.
- **A content below a hidden one, read without a query.** `get_post( $id )->post_parent`, `wp_get_post_parent_id()` and `get_post_ancestors()` have no hook, so a theme that uses them gets the ID of the hidden one, though neither its title nor its address. The posts of a query and `get_ancestors()` have the right one. Without numbered addresses the address is a
  plain one, so whoever may edit the lower content can tell that something stands above it, but not what. Whoever knows the usual address of the lower one gets there with it, and so could try names for the upper one.
- **Another plugin with a class of its own for the list in the admin,** through `wp_list_table_class_name`. Its list has the contents somebody sees, but the levels, the dashes and the rows above the first one of a page are those of the database.
- **Two contents with the same slug,** if a type has no [numbered addresses](#connecting-a-content-type) and somebody saves a content while a colleague moves it to a place where its slug is taken. WordPress writes the slug it has read before, and the place stays the new one.
- **Hidden contents that stand below each other in a circle,** which only another program can store. What stands below them is shown at the top, but a query for what is at the top does not find it.
- **A page below a hidden content.** No screen of WordPress offers that, but a program can do it. `wp.getPageList` of XML-RPC gives the ID of the one above then, without a word of it.
- **The names of categories, tags and other terms** are for everybody, also of those that only hidden contents have. WordPress gives them out in lists of their own, such as in the REST API. The number next to them does not
  tell that there is a content, but a tag named "Layoffs in May" does. So a type should have only terms whose names everybody may read.
- **A guessed title.** Whoever saves a menu item for a hidden content with a label of its own that is exactly the title loses the label, as WordPress does for each item.
- **Before somebody is deleted** WordPress asks what to do with their contents, whatever kind they are. It says that there are some, without a number or a title.
- **`get_lastcommentmodified()`** counts comments on contents if a theme calls it by itself.
- **WordPress 6.7** has no hook for `count_many_users_posts()`. WordPress shows it for posts only, in the list of users.
- **The network admin** says when a site was last updated.
- **Another plugin that puts a function of its own around the one for links** in the block Navigation: the link is left out all the same, but what stands in it is rendered once more than in a link to nothing, so the next field on the page has another number.
- **Personal data:** whoever may export it gets the comments of that person on every content, since the person has a right to them. The title is left out. Files the person uploaded to a content are in the export only if whoever runs it sees them.
- **Whoever deletes an account and takes over its contents** has written them from then on for WordPress, and sees them in every status. The ones of a committee stay closed, and so do the files that are left of them.
- **A file that is attached to nothing** is for everybody, as in WordPress. That holds for one that was uploaded in the media library, and for one that somebody takes away from a content by hand. Only what is uploaded to a content is protected with it.
- **A picture that is cropped for the logo, the header or the icon of the site** is for everybody, also if the first one belongs to a content. WordPress attaches such a picture to the first one, and a file that is attached to a file is open.
- **Two sounds or videos with the same cover** share one file in WordPress. It follows the first of them, so whoever does not see that one gets the second without a cover.
- **The name of a file that is taken.** Whoever uploads `layoffs.pdf` gets `layoffs-1.pdf` if there is one from the same month.
- **Whether there is a content with this title and this date** the importers of WordPress ask the database without a hook (`post_exists()`), and `get_objects_in_term()` gives a theme the IDs of contents, without a word of them.
- **A class with the ID of the one above.** WordPress writes `parent-pageid-12` into the page of a page that stands below a hidden content.
- **Numbers in the organization.** The settings say how many contents name a region, and a location, department or position that a content names cannot be deleted. The message says so, but not which content it is.
- **While the plugin is switched off** nothing here is in force. The contents have no type then and no page, but their files and comments are for everybody, and whoever writes posts and knows an ID can show a content with the block Navigation. The same holds for a content type that is no longer registered. If a content is deleted in that time, its files stay open also later. That can happen by itself: WordPress empties the Trash
  after 30 days, and if it deletes contents together with an account on a network, only the plugins of the main site are in force.
- **Contents of an account that is deleted on a network.** They stay if the person is taken off the site first. The screen of the network does so for every site with somebody else who could take over the posts, in WordPress 6.7 for every site. Otherwise, and if a program calls `wpmu_delete_user()` alone, WordPress deletes all contents they have written there. What stood below such a content moves up.
- **A plugin that deletes contents with statements of its own** leaves their files behind without the mark, and they are open.
- **Files** are protected as posts are: whoever does not see the content does not find them. Whoever has the address of the file itself gets it from the web server; that is what protected files are for (step 14).

## The leak test

`LeakTest` sets up a site with a content that has a title, a text, comments, files, a revision, a draft and one in the Trash, and asks on more than a thousand ways: pages, functions of WordPress, every route of the REST
API with each parameter that takes an ID, every action of `admin-ajax.php`, every method of XML-RPC, screens, blocks and widgets. **Then the content is removed from the database, what stands below it moves up as WordPress does it, and everything is asked again. Both
answers have to be the same.** So it finds not only words of the content but also a number, an error or an order that is another one. WordPress numbers the fields of a page, so the test also counts how many numbers each way used: what is rendered and thrown away uses some.

- It asks as people who must not see it, from a visitor to an administrator of WordPress, the Intranet Administrator and a super admin for a content of a committee.
- With the module switched off, those ask who see the content otherwise: its author and the Intranet Administrator, on every way.
- The counter-test asks as those who see it and finds the title and the text, so that a way that no longer answers is noticed.
- **Whoever sees everything gets what WordPress alone would say.** The test asks on all ways as the author of the hidden content, takes the hooks of `Visibility` away and asks again. So a number, a list of months or a neighbour that is
  worked out here cannot be another one than that of WordPress. Where it is another one on purpose, `OTHER_ON_PURPOSE` in the test says why: feeds, sitemaps, embeds, the calendar and trackbacks. The rules and the departments are taken out of an export before both are compared.
- Routes and content types are taken from WordPress. One that is new and that the test does not know turns it red.
- **In one round another plugin widens every query,** before and after this one, with a condition that is true for the hidden content, and counts all there is. An administrator of WordPress asks on every way then, and a visitor on pages and in the REST API.
- Others name the content as well: a menu, a page with its address, sticky posts, a picture above a post that everybody sees, and in some rounds contents that everybody sees stand below it: directly, below two hidden ones in a row, below a hidden one at the top, and below each other. Where the ID stands in an answer although nobody asked for it, that is red too.

It takes some minutes. Whoever may do the least asks on every way, an employee and a visitor, the latter without the admin, which needs a login, and so does whoever may do the most: an administrator of WordPress, and for a content of a committee the Intranet Administrator and its author. Those in between, an editor,
the head of another department and somebody without an assignment, ask on pages, in blocks and in the admin only, and `INTRAPRESS_LEAK_TEST=all` has them ask on every way as well, `--exclude-group leak,ms-required` leaves it out while working, on a multisite `--exclude-group leak,ms-excluded`. The second group stands in the configuration of PHPUnit, which does not count any more once one is named here.

What it does not see: how long an answer takes, what another plugin asks the database by itself, headers that only a web server sends, and the two requests that end the process of the test, the export of a theme and the image editor for a
file that is no image.

`VisibilityTest` compares list, single content and the rules above for random people and contents, `HiddenContentTest` has what needs a test of its own.

## Counterparts in WordPress

| Here | WordPress |
| --- | --- |
| Condition in `posts_clauses_request` | `perm => readable` and private posts in `WP_Query` |
| `read_post` | `map_meta_cap()` for private posts |
| Rights for contents of others | `edit_others_posts`, which leaves out nothing in the admin lists |
| An ID that is hidden | 404 for a private page |
| What stands below a hidden content moves up | `wp_delete_post()`, for posts of the same type |
| Nothing stands below itself | `wp_check_post_hierarchy_for_loops()`, which reads the cache and puts the post at the top without a word |
| Numbers above a list | `wp_count_posts( $type, 'readable' )` |
| Nothing in feeds and sitemaps | Private posts |
