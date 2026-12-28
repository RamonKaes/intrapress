# News

A news item is a message with a title and a text. It is written in the name of an area, and meant for certain people. Both are described in [audiences.md](audiences.md), who sees it in [visibility.md](visibility.md), and who may
publish it in [permissions.md](permissions.md#sender-and-audience). Here stands what news have of their own. The module can be [switched off](modules.md).

## What an item has

| Field | Rules |
| --- | --- |
| Title | Required to publish. Lists and links show nothing else. |
| Text, excerpt, featured image | As for posts |
| Sender | Required to publish: the area in whose name it is written. Everybody who sees the item sees the sender. |
| Audience | Required to publish. Only those who may edit the item see it. |
| Urgent, pinned, end | See below |

There are no comments, categories or tags.

## Urgent, pinned, end

| Field | Effect |
| --- | --- |
| Urgent | It stands in front of all others until its end. Without an end it cannot be published as urgent, or it would stand there for years. If other code stores an urgent item without an end, it does not count as urgent. |
| Pinned | It stands behind the urgent ones and in front of the rest, until its end or until somebody takes the pin away. An end is not required. |
| End | A moment, to the minute. From then on the item is in no list any more. Its audience still finds it by search and by its address. |

The end is stored in UTC and entered in the time of the site. An item cannot go live after its end. An end in the past on an item that is out means that it ends now.

## Going live

An item is out when its status is `publish`, `private` or `future`, or one of another plugin. Before that it needs a title, a sender, an audience, and whoever publishes it the right for the sender and everybody it is meant for.
`Audience\Publication` asks for it on `wp_insert_post_data`, which every way of WordPress goes through. **It asks for what is stored at that moment.** So whoever saves a whole item stores everything as a draft and changes the status last.
Otherwise other plugins would hear of an item that nobody may see yet, and a request that dies in between would leave it out for the wrong people or without its end.

| Way | What happens to an item that lacks something |
| --- | --- |
| Block editor, REST API | Nothing is stored. The answer names the field, 400, or 403 without the right. |
| Classic editor | The text is stored as a draft, since a form cannot give it back. The next page says what is missing. |
| Quick edit | Nothing is stored. The reason stands below the fields. |
| Bulk edit | It keeps its status. The next page says how many did. |
| XML-RPC, `wp_insert_post()`, `wp_update_post()` | It keeps its status, a new one is a draft. `Publication::refusal_of()` has the reason. These ways know neither sender nor audience, and publish what has both. |
| Cron, WP-CLI without `--user` | It is not asked: there is nobody whose right counts. |

**What is out is changed as a whole or not at all.**

- The rules that go are taken away before the new text is stored, and the new ones come after it. In between it reaches fewer people and never the wrong ones.
- If sender or audience are refused, nothing is stored. In the classic editor the text becomes an autosave, which WordPress offers on the next page. Only the custom fields are stored all the same if somebody has switched on their box,
  since WordPress does that before it asks anybody.
- It cannot lose its title or its last rule. To take it back there are the draft and the Trash, for whoever may edit or delete it.

**The author** says who typed it and gives no right. Only those with the right to edit in the whole organization choose another one, and the others do not get the list of authors.

## The address

`/news/` has the list, and an item is at `/news/123/`. **The number is its ID, and the title is not in the address.** WordPress would add `-2` to the second item with the same title, and that tells whoever writes it that there is one they
do not see. It also keeps titles out of the logs of servers and proxies. Nobody can type another address: neither editor offers it, and what other code sends is replaced.

If the site has a page with the address `/news/`, the list of the news is shown there and the page is not found any more. WordPress does the same with every post type that has an archive. Give that page another address. There are no feeds, since a program that reads one
has no login.

WordPress keeps the list of all addresses in an option and makes it when it is missing. `Rewrite_Rules` takes it away when the plugin is activated, deactivated or gets new addresses with an update, and when the module is switched on or off.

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
| One with a sender or a rule this version does not know | Nobody | Nobody | Nobody |

- **Having written it gives no right.** Whoever loses their role, or whose item somebody else has extended to another department, reads it still but does not change it: the changed text would reach people they may not write to.
- **To change what is out needs the right to publish,** since the new text is out at once.
- An item somebody does not see they cannot change either. A draft that is for nobody yet is seen by whoever wrote it and by those with a right for the whole organization.
- An item belongs to its area. It stays if the account of whoever wrote it is deleted.
