# Info pages

An info page holds what stays right for a long time: how to book a holiday, what the canteen offers, who to call when the heating fails. Like a news item it is meant for certain people. It belongs to an area, and one page can stand below another one.

**This part is being built.** The module is off and has no switch yet, see [modules.md](modules.md). What stands here is there already: the type, its rights, its addresses, saving with the REST API, the forms of both editors, the list in the admin, the pages an area can begin with, and how readers find their way.

What info pages share with news is described once: sender and audience in [audiences.md](audiences.md), who sees a page in [visibility.md](visibility.md), who may publish it in [permissions.md](permissions.md#sender-and-audience), how it goes live in
[news.md](news.md#going-live), and who may change which one in [news.md](news.md#who-may-do-what).

## What a page has

| Field | Rules |
| --- | --- |
| Title | Required to publish |
| Text, excerpt, featured image | As for pages and posts |
| Area | Required to publish. It is the [sender](audiences.md#the-sender) of the page, with the same rules and rights as for news. The screens call it area, since people look for a place here and not for a name. |
| Audience | Required to publish. Only those who may edit the page see all of it. |
| Page above it | Another info page of [the same area](#the-same-area-as-the-page-above), or none. Each page has an audience of its own, see [visibility.md](visibility.md#contents-below-others). |
| Order | A number, the smallest one stands first. Only those who may edit the page learn it. A gap between two numbers says no more than that something is or was in between: a deleted page leaves one as well. |
| Responsible person | Required to publish, see [below](#responsible-person-and-review-date) |
| Review date | Required to publish: the day from which the page is due for review |

It has nothing that ends or stands in front of others, and no channels. There are no comments, as on news.

## The same area as the page above

Readers go through the pages area by area, so a page and the one above it belong to the same one. `Info_Pages\Place` says so, and is asked whenever a page is moved, on every way: the REST API refuses it with 400 and says why, every other way leaves the page where it is and
stores the rest. The page above is asked for under the lock, see [visibility.md](visibility.md#contents-below-others). Nothing but an info page can stand above one. Whoever gives a page an area, the first one or another one, asks it once more, see [below](#another-area).

**A page without an area is no page of another area.** An import brings the pages and no areas, and the tree has to stay until somebody has given each of them one. For the same reason a page can get its place first and its area later.

### Another area

If a page gets another area, the pages below it stay in the old one. They and the page itself then go where they belong, on every way:

- **The pages below it move up,** as if the page had been deleted: below the next one above it that has their area or none, or to the top if there is none. Those in the Trash as well, or one could come out of it below a page of another area. Their date stays, since nobody has changed them.
- **The page itself goes to the top,** or below a page of the new area if one is chosen in the same step. The REST API refuses a page above that does not fit; the form puts the page at the top then, and says so. The parent that was shown and is sent back is no choice.
- **A page that fits already stays,** and so does one below it. That is so if the page had no area before.
- **What somebody sees counts,** as everywhere in a [tree with hidden contents](visibility.md#contents-below-others). The page stays below the one that is shown above it or leaves it, as the form and the panel say, and each page below it goes below the next one above that is shown and fits. Only pages that are hidden from them go by all pages above.

Nothing is moved before area and audience are both stored. **If one of them is refused, the page keeps its place,** and so do those below it. A page that had no area has none again then. That a page above cannot be seen is no reason to refuse anything, or the answer would tell of it.

**What does not fit is put right by the next one who saves.** If a request dies after the area was stored, or a program writes the tables itself, pages of two areas stand below each other. Whoever saves a page puts right that page and everything below it, however far down. Whoever deletes one does the same for the page that was shown above it. If none was, nothing is looked at until somebody saves there: whatever moved then could tell of a hidden one. Each goes below the next one above it that is shown and fits, or to the top. What fits stays where it is, if everything between it and the next one above that is shown fits as well. What moves goes where it would go if all pages that are hidden from whoever saves had been deleted, so nobody can tell from it that there are any. The answer and the [log](audit-log.md) do not say that something has moved.

**A page in the Trash counts as any other above it.** What fits below it stays there and is back in its place if that page is restored, as in WordPress. Until then it is shown at the top, so the form says that it goes there. The block editor sends that it stands at the top, so with it the page stays there.

**A page without an area keeps what stands above and below it together,** also if it is hidden from whoever saves. Nobody has said yet where it belongs, and a tree from an import would fall apart. So does one with two areas, or with an area that only a later version knows. A page can be shown below one of another area until the one in between has got its area.

If the request dies while the area itself is stored, the page can have both, see [below](#a-page-with-two-areas).

#### A page with two areas

Who may change it and what is possible stands in [audiences.md](audiences.md#a-content-with-two-senders). Its place is the same until somebody has chosen one of the two:

- **Saving it moves nothing,** neither the page nor those below it. It can go to the top, but not below another page, and no other page below it: nobody can say whether they belong to the same area.
- **Once one is chosen, the rules above count.** With the old area everything fits and stays. With the new one the page goes to the top and those below it move up, as if the first request had not died. Both editors say so before, and the block editor sends no page above unless somebody has chosen one.
- It is not among the pages that can be chosen as the one above, nor in the filter of the list. The form of a page below it says where that one stands.
- **A page below it that gets another area stays as well,** whichever that is, unless it is moved in the same step. If it left with some areas only, it would tell which two are stored above it. The block editor moves it to the top with every other area. What does not fit goes up once one is chosen for the page above.
- **Nothing is put below it** that was not shown there before, also if somebody saves a page further up and something has to move.

## What a new page begins with

A page is new as long as it has no area, whatever its status is: the block editor saves by itself after a minute, before anybody has chosen anything. With its first area it gets what the request does not name and the page does not have:

| Field | What it gets |
| --- | --- |
| Area | That of the page above, if the request names one |
| Audience | Below another page the audience of that one, also if that is nobody. A rule that nobody could choose any more, for example for an archived department, is left out. If none is left, the page gets the audience of the area. Who may not edit the page above is not told for whom else it is meant, and gets the audience of the area. |
| Audience of an area | Organization and human resources: the whole organization. A location: everybody there. A department, also at one location: with its sub-departments, or without them if whoever writes may not write to them. |
| Order | The last place among the pages they see beside it |
| Responsible person | Whoever gives the page its area. Nobody if that is an administrator of the network who does not belong to the site. |
| Review date | The day in a year |

It counts as if it had been sent, so the same rights are asked for, and the answer has it. It is read under the lock, so a colleague who gives the page an area in the same moment is not overruled. An empty audience that is sent is meant: nobody. **Once a page has an area, nothing comes by itself any more:** neither another page above nor another area changes its audience. A program that calls
`Audience\Editor` or `wp_insert_post()` gets nothing by itself.

## Responsible person and review date

Readers have to know whom to tell about a mistake, and somebody has to look at a page from time to time. `Info_Pages\Details` has both.

- **A page goes live only with both.** What is out keeps them: the REST API refuses to take them away. A draft can lose them.
- **Being responsible gives no right.** Rights come from roles only. It is no author either, whom WordPress gives rights.
- **You can choose yourself, and people of whom you see an assignment.** Anybody else is refused in the same words as an account that does not exist, or everybody who writes pages could find out who has an account. Who sees the assignments of everybody can choose every account, also one without any. The block editor finds people by their assignments, so there such an account cannot be found; the classic editor and the REST API take it. Whoever is stored already can stay.
- **Everybody who sees the page learns the name.** The ID of the account and the review date are for those who may edit the page.
- **A page does not end.** After the review date it stays as it is.
- The first review is due after 12 months. Another plugin can change that with [`intrapress_review_months`](hooks.md#filters). There is no setting, since the day can be changed at each page.

| What happens | Effect |
| --- | --- |
| The account is deleted, or on a network the person leaves the site | Nobody is responsible. The page stays out, or goes out at the time that was chosen, and can be saved, also if that time is over and WordPress has not published it yet. If it becomes a draft or gets another time, it goes live only with somebody else. |
| An ID without an account is left, for example by a restored backup | The same |
| WordPress exports the contents, or imports them | The responsible person is left out: on another site the ID belongs to somebody else. The review date goes along. |
| Export Personal Data | Adds the pages the person is responsible for. A page that whoever runs the export does not see stands there without its title, after all others. |
| Erase Personal Data | Takes the person from all pages |
| Privacy policy guide | Suggests a text |

## More readers than the page above

A page below another one can be meant for more people than that one. This is allowed: whoever does not see the page above finds this one a level higher, see [visibility.md](visibility.md#contents-below-others). But it is often a mistake, so the editors say it, and never refuse it.

**Rules are compared, not people.** Each rule of the page has to be part of one rule of the page above, by the departments and locations there are now:

| Above | Page | Said |
| --- | --- | --- |
| Sales with sub-departments | A sub-department of Sales, Sales at Hamburg, team leads in Sales | Nothing |
| Everybody at Hamburg | Sales at Hamburg | Nothing |
| Sales without sub-departments | Sales with sub-departments | More readers, as soon as Sales has a sub-department |
| Sales at Hamburg | Sales, or everybody at Hamburg | More readers |
| Sales; Support | A department above both of them, with sub-departments | More readers, also if it has no other ones |

People change every day, and a hint that comes and goes with them would help nobody. So it is no protection either: somebody in Sales who works at all locations sees a page for Sales at Hamburg, and none for everybody at Hamburg.

- The page is compared with the one that whoever edits it sees above it, and only if they may edit that one. Otherwise they do not know its whole audience, and the editor says that it cannot be compared. Nothing is ever said about a page they do not see. One in the Trash counts as none, since nobody reads it.
- If a page gets fewer readers, the pages directly below it can have more than the page. They are named with a link, those they may edit.
- `Info_Pages\More_Readers` does the comparison, for both editors.

## In the block editor

The panel **Area and audience** is that of news with other words. The panel **Place and responsibility** has the rest. It asks the server as soon as an area is chosen, see [below](#what-an-editor-asks-before-saving).

- **Parent** offers the pages of the area with the titles of those above each, also drafts, each with its state. With another area the page leaves the one above. What was chosen for an area comes back with it, until an area is saved. With its first area a page keeps the one above it, if that has the same area or none. **A page without an area** that stands below another one, as after an import, says which one that is, its area, and that the page goes to the top with another one. The panel
  names the pages below it that stay in the old area and move up.
- **The audience of a new page follows** its area and the page above, until somebody chooses another one. That one stays wherever the page goes, also if a place would give the same. A page nobody has touched stays as it is, as in WordPress, and the panel says what it will get. With another area or page above, what it got for the old one is gone at once, so nobody saves it with the new one. An audience that was emptied is sent as empty, also one of their own: otherwise the server would take it for nothing said and fill it in again. It is so too if WordPress saves the page together with something else, such as a pattern that is open instead. The same goes for an order
  of 0 and a review date that was taken away.
- **A page that has an area** gets no other audience by itself. If it has another one than the page above, or than its area gives if there is none above, there is a button to take that over. It is an ordinary change and stored with the page.
- **More readers** than the page above, or pages below with more than this one, are said in two messages as soon as it is so, before anything is saved. In the first one **Take over the audience of the page above** changes the audience in the editor, and **Leave it** closes the message. The second one links to five of the
  pages below at most. The panel and the check before publishing go on saying it, with all of them. What was stored like that already when the editor was opened stands only there.
- **The responsible person** is found by name among those whose assignments somebody sees, those that begin later included. Department and location stand behind the name for those who may read them.
- What the panel says about the responsible person and the review date is the same as in the classic editor, and stands with the field.
- **If the server does not answer,** the panel says so and changes nothing: the page keeps the one above it, and a message that may be wrong by now is closed. A new page gets its audience when it is saved.
- **A pattern or a template** that is edited in the same editor has none of the fields. All panels of the plugin are gone meanwhile, with their messages, and come back with the page as it was. The same goes for another info page that is opened there, such as from a link in a navigation.

## In the classic editor

The boxes have the same names and fields.

- **Parent** offers the pages of the area in the order of the tree, without the page itself and what stands below it. It has only pages somebody sees, and also drafts, each with its state: a set of pages is put in order before it goes out. WordPress offers published pages only. A title that somebody does not see is
  named nowhere. A page above that has no area yet stands in the list of the pages below it only.
- **There is no script, so that choice cannot follow the area.** It has the pages of the area the page has, or of the only one somebody has. Whoever chooses another area can choose a page above after saving. The form says before that the page goes to the top there, and names the pages below it that stay and move up. A page without an area has no choice yet, or only that of the one area. So the form names the page above and its area, as whoever is logged in sees them. A page they do not see is passed over without a word.
- **A new page** shows what it gets: whoever writes is responsible, the first review is in a year, and the mark **The audience its area gives** stands for the audience. What is added beside the mark comes on top. Without the mark the page is only for what is added there, and for nobody if that is nothing. An empty order is the last place. The mark is gone as soon as the page has an area.
- **The responsible person** is whoever is there now, or oneself. Everybody else is found by username or email address, as in the other forms of the plugin. The refusal is the same whether there is no account, one that somebody may not choose, or the one that is responsible already and may not be chosen: nobody learns from it whose address that is. Then the page does not go live either, and the form
  says so: a draft stays a draft, a private page private, and a scheduled one scheduled. If a scheduled page gets another time that is still to come, it takes that: there is time to choose somebody else. A page that is there already for those it is meant for stays with the person and the day it had. The same goes for a day that is none.
- **If the responsible person does not belong to the audience,** the form says so to those who see all assignments of this person. To others it says nothing, as it would tell of assignments.
- **More readers** than the page above, and pages below with more than this one, are said after each saving. In the box for the audience the one of the page above can be taken over with a checkbox, also if the page has none yet. It puts it in the place of the old one; a rule that is added in the same form comes on top. It is the audience of the page that
  stands above after saving: a page that was chosen there and is refused gives none.
- **An old form does not take back** what a colleague has changed in the meantime of the area, the audience, the page above, the responsible person and the review date, unless somebody has changed the same field. Title, text and order are those of the form that was saved last, as in WordPress. A page above that was not taken is told on
  the next page. Nor does it move a page away from one above that is hidden from whoever saves it.
- **A preview stores none of these five.** WordPress saves the form of one's own draft for it, and the form stays open. They count when somebody saves.
- If the theme has templates for info pages, WordPress shows a choice of the parent beside them. It is left out: it would name pages of every area.

## The list in the admin

It is the list WordPress has for pages, with each page at the level where somebody sees it. It begins in the order of the pages, and its table says so to screen readers. Area and audience stand there as for news. It adds:

| What | Who sees it |
| --- | --- |
| **Responsible person** | Everybody who sees the page |
| **Review date** | Those who may edit the page. For others there is a dash that says so. |
| **Due for review**, behind the title | Those who may edit the page, from the review date on |
| **More readers than above**, behind the title | Those who may edit the page and the one above it, see [above](#more-readers-than-the-page-above) |
| A filter by area | It has the areas of the pages somebody sees, as soon as there are two. An area that has hidden pages only is not named, and whoever types its key gets an empty list, as for an area that does not exist. The filter says the same for all of them: an area without info pages for you. In the Trash it has the areas of the pages there. |

**A page in the Trash takes nothing along.** As in WordPress the pages below it stay and move up. The link says before how many there are: "Trash (3 pages below stay)". It counts those directly below that somebody sees, so it tells of no hidden page. The bulk action has no number.

The rows are loaded at once: a longer list needs no more queries. `Admin\Info_Page_List` has the columns.

## Pages to begin with

For each kind of area there are suggestions. Each consists of headings, and of questions that only the editor shows: whoever publishes a page without an answer publishes no text of ours.

| Area | Suggested pages |
| --- | --- |
| Organization, human resources | About Us, Rules, Work Equipment, First Steps |
| A location | Overview, Getting Here and Parking, Canteen, Opening Hours |
| A department, also at one location | Overview, Tasks, Instructions |

The two overviews have the [news of the area](news.md#sections) of the page, as long as the news are on.

They are block patterns, one category for each kind of area. So WordPress offers them whenever somebody adds an info page in the block editor. As with every pattern, their texts are in the language of whoever creates the page. `Info_Pages\Suggestions` has them.

### Suggested Info Pages

**Info Pages > Suggested Info Pages** makes several of them at once: choose the area, select pages, create. A department and a location have a link to it in their lists. The choice has the areas in whose name somebody may write, and who has none does not see the screen.

- **Each page is a draft at the top level of the area,** with what [a new page](#what-a-new-page-begins-with) gets there. The screen says who sees them until then, for whom they are meant and when they are due for review. No page is put below another one, or publishing one would depend on the other.
- **Pages that are there already are named,** with a link for whoever may edit or read them: those that were made from the same suggestion, whatever they are called now, and those with its title. It names only pages that whoever looks sees, and none in the Trash. Such a suggestion can be selected all the same, but only by itself: the box that selects all of them is absent as soon as there is one.
- **Two clicks make no second page.** The form sends which pages it named. If there is another one by the time the request has the lock, the page is not made, and the screen names the one that is there.
- **If one cannot be stored,** nothing of it is left. Those before it stay, the screen names them, and what is still to be made keeps its mark. If the request ends in that moment, because the server stops or another plugin ends it with an error of its own, a draft without an area can be left. Whoever began it finds it in the list of info pages.

There is no route of its own for it in the REST API. A program makes a page with `/intrapress/v1/info-pages` and finds the texts at `/wp/v2/block-patterns/patterns`, those of the site at `/wp/v2/blocks`. A page made there has no mark and is found by its title.

### Own suggestions

- **On the site:** a pattern under **Appearance > Patterns** in one of the three categories. Its name becomes the title of the page. Only those of accounts that may edit the posts of others count, or each author could suggest pages to the whole organization. Pages get a copy of the text: a change of the pattern later changes none of them, also if it is a synced one. A synced pattern within it stays synced in the page. An intranet administrator needs an account that may edit patterns.
- **In a theme or a plugin:** a pattern with one of the categories `intrapress-info-organization`, `intrapress-info-location` and `intrapress-info-department`, and the block type `core/post-content`. If it names post types, `intrapress_page` has to be one of them. One that is hidden from the inserter is not suggested. If it is made of other patterns, the page gets a copy of these.
- **To take one of ours away,** unregister it on `init` with a priority after 10, for example `unregister_block_pattern( 'intrapress/page-canteen' )`.

## The address

`/info/` has the list, and a page is at `/info/123/`, wherever it stands. **The number is its ID.** WordPress would put the titles of all pages above it into the address, also of those somebody does not see, and the address would change when the page moves. No
path leads to a page: WordPress takes a second number for a part of the text of the first page, as with every type, and three numbers for nothing. The rest is as for [news](news.md#the-address): nobody can type another address, and there are no feeds.

## How a theme shows it

WordPress shows a page of any type but its own as an entry of a blog: with the date, the author, and links to the entries before and after it. For an info page that is wrong, so `Info_Pages\Page_View` changes two things:

- **The template for pages comes before the one for entries,** in classic themes (`page.php` before `single.php`) and in block themes (`page` before `single`). A template of the theme that is made for info pages, `single-intrapress_page`, or one that was chosen for this page, stays before both.
- **There is no page before or after it.** WordPress takes the one that was written before, of any area. That leads nowhere, so `get_previous_post()` and `get_next_post()` find nothing.

## How readers find their way

Readers go through the pages area by area. Only published pages are part of it, also for those who see drafts: the navigation shows an editor what the others get. Whoever does not see a page finds no trace of it. **Everything below asks one place,** `Info_Pages\Branches`, so the
navigation, the breadcrumbs and the list of an area say the same.

- **A page stands below the next one above it that is published and that somebody sees,** or at the top. The levels in between are not mentioned, neither one that is hidden nor a draft. See [contents below others](visibility.md#contents-below-others).
- **The order is that of the pages:** by their number, then by title, then by ID.
- **If the database does not answer,** the lists are empty and an area answers with 404. The REST API says so.
- **Pages in a circle are all there.** An import can bring such a circle. The one the order comes to first stands at the top then, and the breadcrumbs of each have all the others before it. Whoever saves one of them opens the circle.
- **A page with two areas is in none of them,** as in every [list of an area](audiences.md#the-sender).

### The navigation of an area

The block **Info Pages** and the shortcode `[intrapress_info_pages]` show the pages of an area as a nested list, with a link for each.

| Setting | In the shortcode | What it shows |
| --- | --- | --- |
| Of this place | nothing | The pages of the area to which the page belongs. On a news item it is the area in whose name it is written, on the list of an area that one, and on `/info/` the list of all areas. Nothing where no area is known. |
| The areas of the reader | `area="own"` | The departments and locations of whoever reads, each with its pages: those of all assignments that hold now, with the departments above and the local team. The organization and human resources are not among them, as they are the same for everybody. |
| One area | `area="location-3"` | That area, by its key as in the [REST API](#with-the-rest-api) |
| All levels | `levels="all"` | Every page with everything below it |

**Without all levels, the branch of the page is open.** The list has the first level, and below the page itself and each page above it what stands directly below that one. So on every page the ones beside it can be reached, and the ones below. Without those beside it, whoever reads the rules for one kind of leave would have to go up first to get to the next one. Whether something stands below a page that is not open is said by the class
`page_item_has_children`.

**An area without a page for somebody, one that does not exist and one this version does not know give the same: nothing,** no heading and no empty list. In the editor a note stands there, the same in all three cases.

The list has no styles and no script. It is made by `walk_page_tree()`, so it has the classes of `wp_list_pages()` and `aria-current="page"`, and a theme that styles one styles the other. Its hooks for the items work as well. What another plugin leaves out of `wp_list_pages()` with `wp_list_pages_excludes` is not left out here: the audience of a page says who finds it. It stands in a `nav` with the name of the area, so that a screen reader can tell several of them apart.

### Breadcrumbs

They lead from **Info Pages** to the area, the pages above, and the page itself. The area is missing as long as there is no list for it, as with the first draft of an area, and so it is for a page with two areas or without one.

WordPress has a block for breadcrumbs since 7.0. There it is used, and gets the area and the pages above from the plugin. For older versions the plugin has the block **Breadcrumbs of an Info Page**, which is not offered where WordPress has its own, but still works in a page that has it. It is a line of links in a `nav`. A list would stand there with numbers, each item on a line
of its own, in a theme that knows nothing of it, and the plugin brings no styles.

### The areas and their lists

- **`/info/`** is the archive of the type. Its description has the list of the areas with a page for whoever reads, and below it a theme shows all pages with the newest first, as WordPress does it. A theme with blocks has no place for that description: WordPress has a block for that of a term only. There the block **Info Pages** shows the areas, and the template that has it is not part of the module yet. The organization and human resources stand first, then departments and locations by name.
- **`/info/location-3/`** is the list of one area, `/info/location-3/page/2/` its second page, and without pretty addresses `/?post_type=intrapress_page&intrapress_area=location-3`. The part after `/info/` is the key of the area and nothing else, so a page of WordPress with the address `info` can still have pages below it, except for one whose address is such a key: a page `/info/organization/` cannot be reached, just as WordPress keeps `/info/feed/` for itself. The pages come in the order of
  the navigation, each followed by those below it. The title is the name of the area. It has no description, as that of the type is about all of them. A search in an area, with `?s=`, is a search for WordPress: it has that title and that template, and finds only pages of the area. A menu item for `/info/` is marked as the current one on the list of an area too. WordPress does so for every part of an archive, such as its second page.
- **An area without a published page for somebody answers with 404,** whether it has hidden pages, only drafts, or does not exist. There is one question for all of them, which is whether somebody finds a page there, so the answer cannot differ. `/info/` itself is there also without any page, as every archive is.

`Info_Pages\Page_Areas` knows which areas have a page for somebody, `Info_Pages\Area_Page` has the addresses, the title and the 404.

## With the REST API

`/intrapress/v1/info-pages` works as `/intrapress/v1/news`, without what only news have. `parent` is the ID of the page above. It names the one somebody sees, and one they do not see is refused like one that does not exist.

`menu_order` is the place in the order, in the context `edit` only. Everybody can ask for the list in that order with `orderby=menu_order`, but not for the pages with one number.

`responsible` is the ID of an account, 0 for nobody, and `review_date` a day such as `2027-12-31`, both in the context `edit` only. `responsible_name` is for everybody and cannot be written.

`area` limits the list to one area by its key, as in the field `sender`: `/intrapress/v1/info-pages?area=location-3`. The list is empty for an area without a page for somebody and for one that does not exist.

`GET /intrapress/v1/info-page-areas` returns the areas with a published page for whoever asks: `key`, `name` and `link`, in the order of `/info/` and all at once. Whoever may read the list of the pages may read it.

### What an editor asks before saving

Both routes change nothing and decide nothing. They are for whoever may write in the name of the area, and for a page that is in it already for whoever may edit that one. Everybody else gets 403, also for an area that does not exist.

`GET /intrapress/v1/info-page-places` with `area` (the key of the area) and `page` (the ID of the page, if it is stored) returns the pages it can stand below, in the order of the tree: `id`, `title` with the state of a page that is not published, `path` with the titles of those above it in front, and `level`. The page itself and
those below it are left out. The one above it is there also if it has no area yet.

`POST /intrapress/v1/info-page-audience` takes `area`, `page`, `parent`, `audience` and `responsible` as they are in the form, and returns:

| Property | Content |
| --- | --- |
| `of_area` | The audience the area gives, `null` if whoever asks may not write to it |
| `of_above` | That of the page above. `null` if there is none, and for whoever may not edit it or not write to its audience. |
| `is_above_known` | Whether they may know the audience of the page above. A page that is hidden, or cannot stand there, counts as none. |
| `more_readers` | A sentence if the page has [more readers](#more-readers-than-the-page-above) than the one above it. It names the rules. Empty also for whoever may not edit that one. |
| `below` | The pages directly below that have more readers than this one would have, with `id`, `title` and `link` to the editor. Only those they may edit, and none if `area` is another one than the page has: they stay behind then. |
| `outsider` | A sentence if the responsible person does not belong to the audience. Empty also for whoever may not know it. |

**The last three say nothing about an `audience` somebody may not write to** in the name of `area`, just as for a department that does not exist: their answer would tell which ones there are. What the page has already is excepted for whoever may edit it.

A new page gets `of_above`, or `of_area` if that is `null`.

## Counterparts in WordPress

The model is the type `page`. `InfoPagesTest` compares the arguments of both and is red for each difference that was not decided.

| Here | WordPress |
| --- | --- |
| Type `intrapress_page`, hierarchical, at the same place in the menu | `page` |
| Capabilities of its own, for the sender and the audience of each page | `edit_pages` and the others, for the whole site |
| A box of its own for the page above and the order, with the names WordPress has for the fields | **Parent** and **Order** (`page-attributes`). The choice there names published pages of every area. |
| A responsible person, who gets no right by it | The author, who may edit the page |
| No author to choose. A page stays if the account of whoever wrote it is deleted, on a network with the [exception for all contents](visibility.md#what-remains). | Pages can be deleted with the account |
| Not offered to other programs by the abilities of WordPress 7.2 | Offered |
| Its address can be written as `/?intrapress_page=123` as well | `/?page_id=123` |
| An excerpt, for lists and the search | None |
| An archive, `/info/` | None |
| The navigation, by area and with the levels of whoever reads | Block **Page List** and `wp_list_pages()`. The block knows only the type `page`. The function takes any type, but it shows all areas at once and puts a page whose parent is missing at the end, without what stands below it |
| `/info/location-3/`, with rules of its own for the address, as `register_post_type()` makes them for an archive | The archive of a term. The area is a term, but of a hidden taxonomy, which also has the areas of hidden pages |
| 404 for an area without a page for somebody | The archive of a term without posts is there and says that nothing was found |
| Breadcrumbs: the block of WordPress since 7.0, before that one of its own | The block **Breadcrumbs** |
| The ID in the address | The titles of all pages above |
| No comments | Closed at first, can be opened |
| Suggestions for a kind of area, and a screen that makes several pages at once | Starter patterns, one for each new page |
