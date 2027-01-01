# News

A news item is a message with a title and a text. It is written in the name of an area, and meant for certain people. Both are described in [audiences.md](audiences.md), who sees it in [visibility.md](visibility.md), and who may
publish it in [permissions.md](permissions.md#sender-and-audience). Here stands what news have of their own. The module can be [switched off](modules.md).

## What an item has

| Field | Rules |
| --- | --- |
| Title | Required to publish. Lists and links show nothing else. |
| Text, excerpt, featured image | As for posts |
| Sender | Required to publish: the area in whose name it is written. Everybody who sees the item sees the sender. |
| Audience | Required to publish. Only those who may edit the item see all of it. Readers get the rules that apply to themselves, see [Blocks](#blocks). |
| Urgent, pinned, end | See below |
| Channels | If the site has them, see [Channels](#channels) |

There are no comments, and no categories or tags of posts. WordPress opens comments for any type if a form or a program asks for it, so an item closes them again whenever it is saved.

## Urgent, pinned, end

| Field | Effect |
| --- | --- |
| Urgent | It stands in front of all others until its end. Without an end it cannot be published as urgent, or it would stand there for years. If other code stores an urgent item without an end, it does not count as urgent. |
| Pinned | It stands behind the urgent ones and in front of the rest, until its end or until somebody takes the pin away. An end is not required. |
| End | A moment, to the minute. From then on the item is in no list any more. Its audience still finds it by search and by its address. |

The end is stored in UTC and entered in the time of the site. An item cannot go live after its end. An end in the past on an item that is out means that it ends now.

## Lists

A list of news has the urgent items first, then the pinned ones, then the rest, each from the newest to the oldest. What has ended is left out. `News\Lists` does this, also for the pages of a list and their number:

| Way | Ended items | Order |
| --- | --- | --- |
| Archive `/news/`, also of a month or an author | Left out | Urgent, pinned, date, ID |
| Block **Query Loop** that shows news only | Left out | The same, unless the block sorts in another way than from the newest |
| Previous and next item | Left out | Date, and since WordPress 6.9 the ID |
| List of the months | Left out | Date |
| Search, address of an item, feed readers and programs with the REST API | Shown | As WordPress has it |
| List in the admin | Shown, with a filter | As WordPress has it |

- **Private items** are not in these lists either, also not for whoever wrote them. They find them in the admin.
- **This is no protection.** Who sees an item is decided by [the audience](visibility.md) alone, and an item that has ended keeps its audience.
- An end counts from the beginning of its minute, without a scheduled task. A page that a cache keeps for longer shows the item until the cache is over.
- A plugin or theme gets the same list with `new WP_Query( array( 'post_type' => 'intrapress_news', 'intrapress_news_list' => true ) )`. The variable cannot be set with an address.
- **News with the same date,** such as two that were scheduled for the same minute, come in the order of their IDs, in the direction of the date: where the newest stands first, the highest ID does as well. The date alone leaves their order open. The database may then put them in another one for each page of a list, and one item stands on two pages and another one on none. That goes for every list above that `News\Lists` puts in order, also with the oldest first. If somebody has chosen another order, such as that of the titles, it stays as it is. The ID follows only if the order WordPress made of it ends with the date and does not name the ID already.
- **The previous and the next item** go by the date, and since WordPress 6.9 by the ID in the same direction. Older versions go to the next other date and leave out the other items with the same one.
- If the database does not say which items stand in front, the list is in the order of the date.

The times with 50,000 contents are in [data-model.md](data-model.md#news).

## Sections

A page can show a part of the news instead of all in one list. `News\Sections` knows five:

| Section | What stands in it | If there is nothing |
| --- | --- | --- |
| `urgent` | What is urgent now and meant for the reader | The whole block is absent, with its heading |
| `organization` | What is meant for everybody | A sentence that says so |
| `own_area` | What is meant for the reader because of their department, location or position, and not for everybody | A sentence that says so |
| `channel` | The items of a channel and of those below it | A sentence that says so |
| `area` | What is written in the name of the area of the page, such as an info page of the location Hamburg | A sentence that says so |

They are not separated from each other: an item for everybody can stand in a channel as well. An item can be missing from all of them, for instance because its reader wrote it for another department or sees it because of a role. It is in the archive.

In the editor each section is offered as a variation of the block **Query Loop** of WordPress: Urgent News, News for Everybody, News for the Area of the Reader, News of a Channel and News of the Area of the Page. Whoever builds the page can change everything in it, as in any Query Loop. The list for the area of the reader says at each item for whom it is, since news for the department and for the location stand in it side by side. Of each item 25 words are shown, less than half of what WordPress shows elsewhere, since several lists stand on a home page. That goes for an excerpt somebody has written as well. If whoever inserts the list has set WordPress to a language without spaces between words, such as Japanese, it is 50 characters. The name of the chosen channel becomes the heading of its list, unless somebody has written another one there. From then on it is text of the page: everybody who may read the page reads it, a visitor of a public page included, and it stays as it is if the channel is renamed.

**The news of the area of a page** are those with exactly the sender the page has. On a page of Sales stands what Sales has written, and not what a team below it or "Sales, Hamburg" has: that is another sender. An item with [two senders](audiences.md#a-content-with-two-senders) is in neither of their lists. The list does not store the area. It takes that of the page it stands on, so the same list can stand on the pages of every area, and it goes along if the page changes its area. It shows no senders, since all of them are the same. Who reads the page makes no difference to the area, but each reader finds only what is meant for them. In a widget or in the template of a page it is the area of the page that is shown. Where there is no area the list is empty: on a page of WordPress, on a page without a sender, in the template of an archive or of the search outside of the single results, and around a content its reader does not see. An area without news says the same.

**Change design** at such a list offers two designs: with excerpts, and titles and senders only. The editor takes everything but the type from the chosen pattern, so a channel has to be chosen again afterwards: a list without one shows the choice in its place. **Change channel** in the toolbar opens it again. The previews of the two designs show the news for everybody, since the channel is not known there. So do those of a list for the area of the page where there is no area. Another plugin or a theme can add more with a pattern whose `blockTypes` has
`core/query/intrapress/news-urgent`, `…/news-organization`, `…/news-own-area`, `…/news-channel` or `…/news-area`. Its `query` has to name the `section`, or the list shows all news. The patterns for posts are not offered: they have no sender.

- **What an urgent block shows is left out by the lists below it,** so that nothing stands on the page twice. So it has to be the first one. Lists above it do not know yet what it will show. An urgent block that is hidden, from everybody or only on some screens, by WordPress or by another plugin, leaves nothing out. What one has shown counts for the same page and the same reader only.
- **The preview in the editor** shows the items the page shows to the same person, also to somebody without a role for news. WordPress asks for them as somebody who wants to change them, and answers with an error to whoever may change none, so its own lists of posts keep loading for such a person. The script of the blocks then asks for the items to read as well, with `context=view`; the REST API gives nobody more than before. An item somebody may only read has an ID below zero there. The editor keeps what it gets as the text to edit, and under its own ID the item would lose its text if it were opened next. So a block that asks for more by that ID, such as the categories a site has given to news, stays empty in the preview. For whom an item is stands there only for those who may change it, since the REST API tells it nobody else. What the urgent block shows is not left out there, and an urgent block without items stays visible, or nobody could edit it. Two previews differ: the template of the archive shows the newest items first, without those in front and with those that have ended, and a Query Loop that somebody has set to the type News, without one of the sections, keeps loading for whoever may change none, as one with posts does.
- **The news of the area of the page** are those of the area that is chosen in the editor at that moment, also before the page is saved. If none is chosen, or if there can be none, a sentence stands there in place of the items, also in the thumbnails of patterns to insert. In a template and in a pattern the news for everybody stands below that sentence as an example, or nobody could change how the items look there. The same sentence stands at a page somebody may only read, within a list of pages, even if that page has an area: the REST API tells the area only to those who may change the page.
- **A list of a section never takes over the items of the page it stands on,** also if its settings say so, and also in a group or in columns.
- **An unknown section is an empty list,** not one with all news, since the heading above it says something else. The same holds for a channel that was deleted, and for all channels while they are off.
- While the module is off, a block with news is absent. WordPress alone would show posts in its place.
- **If the plugin is deactivated,** the lists saved in pages stay there, each with its heading and the sentence that there is nothing. WordPress does not know the type then and would show posts under "Urgent". So a list has the filter `"taxQuery":{"post_format":[0]}`, which finds nothing, and the plugin takes it away. Other filters stay. A list in a pattern of a theme needs exactly this one as well: with that of another taxonomy it stays empty while the plugin is active. In place of a shortcode its name stands on the page.

`/intrapress/v1/news?section=own_area` gives the same. That of a channel names it with the parameter `channels` of the REST API, for the one with the ID 12 and those below it `section=channel&channels[terms][]=12&channels[include_children]=true`. Without `include_children` it has the items of the channel alone, as with every taxonomy in WordPress. A list in a pattern reads `terms` and `include_children` of `channels` in its `query` in the same way, but no `operator`; the choice in the editor and the shortcode name those below as well. That of an area names it with the parameter `area`, as in the field `sender` of an item: `section=area&area=location-3`. Without one the result is empty. A list in a pattern cannot name one, since it always takes that of its page. A filter another plugin adds counts beside the channel and cannot take its place, also if it names another channel. PHP has the variable `intrapress_news_section`, see [hooks.md](hooks.md).

## Blocks

Five small blocks stand beside the title of an item, in a Query Loop or in the template of a single item. Each is a text without styles of its own, so the theme decides how it looks.

| Block | What it shows |
| --- | --- |
| **Sender** `intrapress/sender` | "From: Sales" |
| **Audience** `intrapress/audience` | "For: Sales at Hamburg" or "For: everybody at Hamburg". Readers get the rules that apply to themselves, and not who else gets the item. Whoever may edit it gets all of them. It is empty for somebody who sees an item only because they wrote it. |
| **Urgent Mark** `intrapress/news-urgent` | "Urgent" as a word, not only as a color, while the item is urgent |
| **End of a News Item** `intrapress/news-end` | "Current until …" or "No longer current since …". Whoever finds an old item by search sees that it does not hold any more. |
| **Channels of a News Item** `intrapress/news-channels` | "Channels: IT Notices, Staff Magazine" |

"From", "For" and "Channels" can be left out in the settings of the block. All of them are names, so the page should then say in another way which is which. A block says nothing about an item its reader does not see, also not in the preview of the editor, and an empty one leaves no gap.

## Pages

**Every item says who sends it, whatever the theme.** Themes show the account that wrote an item, but a head or an editor writes in the name of an area.

- **Block themes** get two templates, **News Item** and **News Archive**, with the header and the footer of the theme. They can be changed in the Site Editor. If the theme brings `single-intrapress_news` or `archive-intrapress_news` itself, that one is used. Their content stands in a Columns block with a single column, and should stay there: WordPress breaks a word that is too long for a phone only in a column, not in a heading or a paragraph outside of one. Blocks in the text of an item with the alignment wide or full width become as wide as the theme lets them. Everything stands where the editor shows it, as in a post of WordPress. That includes pictures aligned left or right: they move to the edge of the page, away from the text. A Group block around the picture and its text keeps them together. WordPress 6.7 and 6.7.1 do not take these names from a plugin; there the next point holds for block themes as well.
- **Everywhere else** the sender is added above the text or the excerpt, together with the mark for urgent items, the audience and the end: in every classic theme, in a template of a block theme from which the block for the sender was taken out, and in every list with texts or excerpts, such as the search results of many block themes or a list a theme makes with a query of its own. It has the class `intrapress-news-details` and no styles.
- **Sender, audience and date** stand below each other, close together. In a row WordPress breaks no word, not even in a column, and a department with a name of more than about 30 letters would make the page wider than a phone. The same holds for a list on a page of your own: a very long name breaks there only if the list stands in a Columns block.
- It is added to each text, unless the block for the sender stands above it, or in the template of a single item below it. A block that is hidden does not count, not even if it is hidden on some screens only or if another plugin leaves it out. Nor does one in a list beside the item, since it belongs to another place, or one in the text of the item: whoever writes that could name somebody else beside it. Whatever stands in the text, such as a list, a shortcode or a box, the sender above it stays.
- So it can stand there twice: if a theme shows excerpt and text of the same item, and if it shows the sender only below the text and in a pattern or a template part.
- **Not covered:** a theme that shows only titles in its lists, such as many block themes on the page with search results, shows them there without a sender. The page of the item has it. And a classic theme that gives a date to posts only, such as Twenty Twenty-One, shows news without one. If another plugin hides the sender below the text, the page has none: the text is there before anybody can know. And a theme that prints `get_the_excerpt()` itself, in place of `the_excerpt()`, shows excerpts without a sender. WordPress uses that function for descriptions and feeds too, so nothing is added there.

**Shortcode.** `[intrapress_news]` shows the same lists in the classic editor and in page builders:

| Attribute | Meaning |
| --- | --- |
| `section` | `urgent`, `organization`, `own_area`, `channel` or `area`, as above. The area is that of the page the shortcode stands on. Without it the list has all news. With an unknown one there is no list. |
| `channel` | ID of the channel, for that section |
| `number` | How many items, up to 100. Without it 5, and 3 urgent ones. |
| `heading` | Heading of the list. A channel has its name as the heading if there is none. With `heading=""` there is none, and the titles are headings of the second level in its place. |

## Channels

A site can sort its news into channels, such as "Staff Magazine" and "IT Notices". **They are off at first,** and an intranet that has few news needs none. Whoever may change the settings switches them on under **Settings > IntraPress**.

- **A channel says what an item is about, not who sees it.** That is decided by the audience alone, also in a list of a channel.
- **The names are for everybody with an account,** also if no item of the channel is meant for them. A visitor does not get them, except where somebody has written one into a public page, such as the heading of a list. So whoever adds a channel names it like a sign in the hallway.
- **Only who may manage news for the whole organization adds, renames and deletes channels:** the intranet administrator. Whoever writes news anywhere chooses from them, several if need be, in both editors, in the quick edit and with the REST API.
- They can stand below each other. A list of a channel has the items of those below it as well.
- **Nothing says how many items a channel has,** see [data-model.md](data-model.md). The numbers of WordPress are for everybody at once, and would tell of items somebody does not see.
- A channel that is deleted leaves its items. Those below it move up.
- While channels are off, or the module is, no page, no screen and no answer of the REST API shows anything of them, and nothing is lost: the items keep theirs. XML-RPC, the old interface of WordPress for programs, still gives them to those who may write news and lets them choose. It gives them no right they would not have otherwise. If an item is deleted in the meantime, its rows go with it.

The taxonomy `intrapress_channel` is not public. So no block, menu, sitemap or address of WordPress shows a name, whoever is logged in: a page is often kept by a cache and then shown to somebody else. Our own block shows those of an item to whoever sees the item. Channels are at `/intrapress/v1/channels`, which works as
`/wp/v2/categories` with these differences: a request without a login gets 401, `count` is always 0, and a name that is too long or empty is refused with 400. An item has the field `channels` with their IDs, and `/intrapress/v1/news?channels=12` lists those of a channel.

They have no entry in the audit log, since they change nobody's rights and nothing about who sees what.

## In the admin

- **The list** names sender, audience and end of each item. Beside the title it says Urgent, Pinned or Ended, whichever counts at the moment: an urgent item that has ended is only called Ended. A filter shows those that have ended or those that have not, and another one those of a channel. Whoever sees an item
  without being allowed to edit it reads its sender, and in the column of the audience a dash.
- **The block editor** has the panels **Sender and audience** and **Place in lists**. The audience that is offered follows the sender: in the name of human resources everybody, otherwise the areas somebody may write to. Before publishing, WordPress asks once more, and there stand
  the sender, the audience and how many people that reaches, with a warning if it is [nobody](audiences.md#how-many-people-a-content-reaches). If an item is refused, the message says why.
- **The classic editor** has the same in two boxes. It cannot adapt the audience to the sender, so it offers all that is possible with any of them, and says after saving what did not fit.
- **Pictures** need the right of WordPress to upload files, which the roles Author, Editor and Administrator have. A head of department whose account is a Subscriber writes news without that button. Files with an audience come with a later version.

## Going live

An item is out when its status is `publish`, `private` or `future`, or one of another plugin. Before that it needs a title, a sender, an audience, and whoever publishes it the right for the sender and everybody it is meant for.
`Audience\Publication` asks for it on `wp_insert_post_data`, which everything that saves an item with `wp_insert_post()` or `wp_update_post()` goes through. **It asks for what is stored at that moment.** So whoever saves a whole item stores everything as a draft and
changes the status last. Otherwise other plugins would hear of an item that nobody may see yet, and a request that dies in between would leave it out for the wrong people or without its end.

Two functions of WordPress write into the database without that filter: `wp_publish_post()`, with which Cron lets out what is scheduled, and `set_post_type()`. Code that calls them for somebody asks for `publish_post` first.

| Way | What happens to an item that lacks something |
| --- | --- |
| Block editor, REST API | Nothing is stored. The answer names the field, 400, or 403 without the right. |
| Classic editor | The text is stored as a draft, since a form cannot give it back. The next page says what is missing. |
| Quick edit | Nothing is stored. The reason stands below the fields. |
| Bulk edit | It keeps its status. The next page says how many did, and of how many nothing was stored since their type would have changed. |
| XML-RPC, `wp_insert_post()`, `wp_update_post()` | It keeps its status, a new one is a draft. `Publication::refusal_of()` has the reason. These ways know neither sender nor audience, and publish what has both. |
| Cron, WP-CLI without `--user` | It is not asked: there is nobody whose right counts. |

**What is out is changed as a whole or not at all.**

- If it stays out as it is, the rules that go are taken away before the new text is stored, and the new ones come after it. In between it reaches fewer people and never the wrong ones. Nobody else changes an audience until then:
  the [lock](assignments.md#one-change-at-a-time) of the organization is held from the check on.
- If WordPress cannot store the text after that, the rules come back. If it has stored the text and the new sender or audience fails, the item becomes a draft with those it had: they must not see the new text. If rules were only to be added, nothing was taken away, so it stays out for those it had. A sender goes again if there was none before. Whoever saved it is told. If not even that can be stored,
  the old rules stay away: the item then reaches fewer people and not the wrong ones. The same happens if another plugin stops the request in between.
- If its end or its place in the lists cannot be stored, an item does not go live: one that was not out stays a draft. In the classic editor a private one stays private and a scheduled one scheduled, with the REST API both are a draft then. One that was out stays out. Whoever saved it is told.
- If it gets another status, such as private instead of published, or another date while it is scheduled, it is a draft until everything is stored. A request that dies in between leaves a draft.
- Sender, audience and place in the lists are stored right after the text, before anybody asks whether this person may edit the item: with its old audience gone and the new one not there yet, a colleague of the author could not.
  With the REST API, what other plugins add comes after them. If WordPress refuses one of their fields then, the item has its new text and its new audience, and only that field is missing.
- An autosave of the block editor that is refused, such as one with a title that is too long, says so. WordPress would answer as if it was stored.
- If sender or audience are refused, nothing is stored. If a draft was to be published, the form says that it was not. In the classic editor the text becomes an autosave, which WordPress offers on the next page. Only the custom fields are stored all the same if somebody has switched on their box,
  since WordPress does that before it asks anybody.
- It cannot lose its title or its last rule. To take it back there are the draft and the Trash, for whoever may edit or delete it. Making it a draft and taking its audience away can be one step.
- An item that is scheduled cannot be moved to a moment after its end. WordPress plans by the local date and shows the one in UTC, and code can change one alone, so the later one counts.
- A private item is seen by nobody it is meant for. So it goes live when it is published, and needs an end that is not over.
- An item that comes back from the Trash and may not go out is a draft. A site can have WordPress give it its old status.

**The type stays.** Plugins that turn a post into a page can turn neither an item into something else nor something else into an item. As a post it would have no audience, so everybody could read it. If a form or a program asks for it,
nothing at all is stored: the new text may be meant for few people and would stand in a post for everybody, and what WordPress stores with it, such as categories, would belong to the other type. In the classic editor the text becomes an autosave.
If a plugin changes the type only while WordPress stores a form, WordPress still stores the featured image that was chosen, and nobody can stop it there.

**The author** says who typed it and gives no right. Nobody chooses another one: WordPress offers only accounts that may write posts, which people who write news need not be, and readers see the sender. The list in the admin names the author. Other code can
change them for somebody with the right to edit in the whole organization.

**Other plugins can save the item in between,** or change what is about to be stored. That is not taken for the save of the person: only the form of the classic editor hands `post_ID` to WordPress, and the REST API marks its data. If a plugin lets an item out while it is
held back, it is a draft until everything is stored. Whoever writes such a plugin saves with `wp_update_post()` and names only what changes.

## The address

`/news/` has the list, and an item is at `/news/123/`. **The number is its ID, and the title is not in the address.** WordPress would add `-2` to the second item with the same title, and that tells whoever writes it that there is one they
do not see. It also keeps titles out of the logs of servers and proxies. Nobody can type another address: neither editor offers it, and what other code sends is replaced.

**Whoever is not logged in** sees an empty list there, whether there is news or not, and in a block theme below it the link "Log in to see the news that is meant for you.", which leads back to the page. It stands only in the list of the page itself and in the block **No Results** of it, so a template without that block has none. Neither has a classic theme, which says in its own words that nothing was found.

If the site has a page with the address `/news/`, the list of the news is shown there and the page is not found any more. WordPress does the same with every post type that has an archive. Give that page another address. There are no feeds, since a program that reads one
has no login.

WordPress keeps the list of all addresses in an option and makes it when it is missing. `Rewrite_Rules` takes it away when the plugin is activated, deactivated or gets new addresses with an update, and when the module is switched on or off. If the plugin is
activated or deactivated for a whole network, it does so on all sites that have it. A network with more than 10,000 sites is left out, as WordPress leaves it out of such rounds: there an address changes once somebody saves the permalinks of a site.

## Who may do what

WordPress asks two kinds of questions, and `Capabilities` answers both.

- **Without an item,** such as for the menu or the button **Add News Item**: whether somebody has the right in any area.
- **For one item** (`edit_post`, `publish_post`, `delete_post`): whether they have it for the sender and for everybody it is meant for. `Audience\Content_Rights` says so.

| Item | Edit | Publish | Delete |
| --- | --- | --- | --- |
| Draft with a sender and an audience | Right to edit for all of them | Right to publish for all of them | Right to delete for all of them |
| Published, scheduled or private, also from the Trash | Right to edit and to publish for all of them | The same | Right to delete for all of them |
| Draft with a sender, for nobody yet | Right for the sender | Right for the sender, but an audience is missing | Right for the sender |
| Draft without a sender | Whoever wrote it, as long as they may write in any area, and those with the right for the whole organization | The latter, but a sender is missing | As for editing |
| One with [two senders](audiences.md#a-content-with-two-senders) | As above, for each of the two | As above, for each of the two, but one has to be chosen | As above, for each of the two |
| One with a sender or a rule this version does not know | Nobody | Nobody | Nobody |

- **Having written it gives no right.** Whoever loses their role, or whose item somebody else has extended to another department, reads it still but does not change it: the changed text would reach people they may not write to.
- **To change what is out needs the right to publish,** since the new text is out at once.
- An item somebody does not see they cannot change either. A draft that is for nobody yet is seen by whoever wrote it and by those with a right for the whole organization.
- An item belongs to its area. It stays if the account of whoever wrote it is deleted, on a network with [one exception](visibility.md#what-remains).
