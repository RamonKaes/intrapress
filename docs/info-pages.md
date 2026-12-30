# Info pages

An info page holds what stays right for a long time: how to book a holiday, what the canteen offers, who to call when the heating fails. Like a news item it is written in the name of an area and meant for certain people, and one page can
stand below another one.

**This part is being built.** The module is off and has no switch yet, see [modules.md](modules.md). What stands here is there already: the type, its rights and its addresses.

What info pages share with news is described once: sender and audience in [audiences.md](audiences.md), who sees a page in [visibility.md](visibility.md), who may publish it in [permissions.md](permissions.md#sender-and-audience), how it goes live in
[news.md](news.md#going-live), and who may change which one in [news.md](news.md#who-may-do-what).

## What a page has

| Field | Rules |
| --- | --- |
| Title | Required to publish |
| Text, excerpt, featured image | As for pages and posts |
| Sender | Required to publish: the area in whose name it is written |
| Audience | Required to publish. Only those who may edit the page see all of it. |
| Page above it | Another info page, or none. Each page has an audience of its own, see [visibility.md](visibility.md#contents-below-others). |

It has nothing that ends or stands in front of others, and no channels. There are no comments, as on news.

## The address

`/info/` has the list, and a page is at `/info/123/`, wherever it stands. **The number is its ID.** WordPress would put the titles of all pages above it into the address, also of those somebody does not see, and the address would change when the page moves. No
path leads to a page: WordPress takes a second number for a part of the text of the first page, as with every type, and three numbers for nothing. The rest is as for [news](news.md#the-address): nobody can type another address, and there are no feeds.

## How a theme shows it

WordPress shows a page of any type but its own as an entry of a blog: with the date, the author, and links to the entries before and after it. For an info page that is wrong, so `Info_Pages\Page_View` changes two things:

- **The template for pages comes before the one for entries,** in classic themes (`page.php` before `single.php`) and in block themes (`page` before `single`). A template of the theme that is made for info pages, `single-intrapress_page`, or one that was chosen for this page, stays before both.
- **There is no page before or after it.** WordPress takes the one that was written before, of any area. That leads nowhere, so `get_previous_post()` and `get_next_post()` find nothing.

## With the REST API

`/intrapress/v1/info-pages` works as `/intrapress/v1/news`, without what only news have. `parent` is the ID of the page above. It names the one somebody sees, and one they do not see is refused like one that does not exist.

## Counterparts in WordPress

The model is the type `page`. `InfoPagesTest` compares the arguments of both and is red for each difference that was not decided.

| Here | WordPress |
| --- | --- |
| Type `intrapress_page`, hierarchical, at the same place in the menu | `page` |
| Capabilities of its own, for the sender and the audience of each page | `edit_pages` and the others, for the whole site |
| Neither **Parent** nor **Order** in the form (`page-attributes`). If the theme has templates to choose from for info pages, the classic editor shows both in the box for that; only pages somebody sees stand there. | Both. The choice there names pages of every area. |
| No author to choose. A page stays if the account of whoever wrote it is deleted, on a network with the [exception for all contents](visibility.md#what-remains). | Pages can be deleted with the account |
| Not offered to other programs by the abilities of WordPress 7.2 | Offered |
| Its address can be written as `/?intrapress_page=123` as well | `/?page_id=123` |
| An excerpt, for lists and the search | None |
| An archive, `/info/` | None |
| The ID in the address | The titles of all pages above |
| No comments | Closed at first, can be opened |
