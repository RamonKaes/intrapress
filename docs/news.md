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
