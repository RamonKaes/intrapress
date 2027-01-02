# Hooks

Hooks for other plugins. Their names start with `intrapress_`.

## Actions

| Hook | When | Values | Since |
| --- | --- | --- | --- |
| `intrapress_loaded` | IntraPress is loaded, during `plugins_loaded` | none | 0.1.0 |

## Filters

| Hook | What it changes | Values | Since |
| --- | --- | --- | --- |
| `intrapress_review_months` | After how many months a new info page is due for its first review, see [info-pages.md](info-pages.md#responsible-person-and-review-date) | `int $months`, 12 at first. Return a number from 1 to 1200. A larger one counts as 1200, anything else as 12. | 0.1.0 |

## Hooks of WordPress that IntraPress answers last

To keep contents from people outside their audience, IntraPress uses the hooks of WordPress with the highest priorities, `PHP_INT_MAX` and the one below it, so that what others change comes before. On `posts_request`, `posts_request_ids` and `found_posts_query` it stands first as well (`PHP_INT_MIN`), to keep what WordPress wrote and counted. [visibility.md](visibility.md) names them by the way they close. What follows from it for
a plugin or theme:

| If you use | Then |
| --- | --- |
| `posts_where`, `posts_clauses` and the others for a part of the statement | What you add stays, and the condition of IntraPress holds beside it. It stands in the joins: whoever throws these away gets an empty list for contents. |
| `posts_request`, `posts_request_ids` | For a query that can find contents the statement is the one WordPress wrote. Change its parts instead. |
| `found_posts_query`, `found_posts` | You can lower the total of such a query, but not raise it. Do not count with the parts of the statement by yourself: the condition of IntraPress joins them last, so your number has contents somebody does not see. |
| `posts_pre_query`, such as a search service | Your answer is not used for a query that can find contents. |
| `suppress_filters` | It is switched off for such a query. `$query->get( 'suppress_filters' )` tells. |
| `map_meta_cap` for one post | `do_not_allow` stands for whoever does not see the content, and `exist` for `read_post` of whoever does. |
| `get_post_metadata` and `delete_post_metadata` for `_thumbnail_id` | Whoever does not see the picture gets the answer for a post without one, and does not take it away. |
| `the_title`, `get_the_excerpt`, `post_type_link`, `page_link` | They are empty, or the address with the ID, for a content that is hidden from whoever is logged in. A page below such a content has the address with the ID as well. |
| `the_posts` and the posts of a query | For a hierarchical type with an audience they are copies whose `post_parent` is the one somebody sees, see [visibility.md](visibility.md#contents-below-others). `posts_results` and a function on `the_posts` that does not come last still have the parent of the database. `$post->intrapress_shown_parent` has the number that is shown. Leave it there if you save the post, and it stays where it is, until you have moved it in the same request. |
| `parse_query`, `pre_get_posts` with `post_parent`, `post_parent__in` or `post_parent__not_in` | Name the parent somebody sees. While the statement is built, the arguments have the parents of the database, and `post_parent` can be in the list `post_parent__in`; before and after that they are as you wrote them. In a query for comments they stay in `query_vars`, so do not show them. |
| `wp_insert_post_parent` | IntraPress stands at priority 9 for such a type, right before WordPress looks for a circle: what you return after that is stored as it is. If a content stays where it is, the values have no `post_parent` from `pre_post_update` on. |
| `get_ancestors`, `page_attributes_dropdown_pages_args`, `wp_dropdown_pages` | They have what somebody sees above. In the form of a content the last one adds the hidden field `intrapress_shown_parent`: keep it if you change the HTML. |
| `wp_list_table_class_name` | For the list of such a type the class is `IntraPress\Admin\Contents_List_Table`, which extends the one of WordPress, unless you choose another one. |

A query for posts without an audience, such as blog posts, finds none of the contents, whatever you add to it. Name their type in `post_type` if you want them, see [visibility.md](visibility.md#queries-other-plugins-change). Everything else about it is left as it is. On a site without a content type that has an audience, all of this does nothing.

## Arguments of `WP_Query`

| Argument | Effect | Since |
| --- | --- | --- |
| `'intrapress_news_list' => true` | With `'post_type' => 'intrapress_news'`: urgent and pinned items first, without what has ended, and with the ID as the last order behind the date, see [news.md](news.md#lists). The archive and the block Query Loop have it by themselves. | 0.1.0 |
| `'intrapress_news_section' => 'own_area'` | Only the items of a section, `urgent`, `organization`, `own_area`, `channel` or `area`, see [news.md](news.md#sections). With the one above they come in the order of the pages and without what has ended, and alone in that of WordPress. For a channel, name it in `tax_query`, and for an area in the argument below. | 0.1.0 |
| `'intrapress_news_area' => 'location-3'` | The area for the section `area`, as the REST API gives it in the field `sender`. Without one, and with one nobody has written for, the result is empty. | 0.1.0 |

## Arguments of a content type

| What it says | Argument of `register_post_type()` | Since |
| --- | --- | --- |
| The type has an audience, see [audiences.md](audiences.md#connecting-a-content-type) | `taxonomies` with `intrapress_audience` | 0.1.0 |
| Whose rights open its contents, see [visibility.md](visibility.md#connecting-a-content-type), and with which switch they go, see [modules.md](modules.md) | `intrapress_module` | 0.1.0 |
| What a content needs to go live besides a title, a sender and an audience, see [news.md](news.md#going-live) | `intrapress_publication`, a function `( int $post_id, ?int $start, bool $is_planned ): ?WP_Error`. `$start` is the moment at which it goes live as Unix time, or null if it is out already. `$is_planned` says that it was scheduled for that moment before | 0.1.0 |
| For a hierarchical type with an audience: below which contents another one cannot stand, see [info-pages.md](info-pages.md#the-same-area-as-the-page-above) | `intrapress_parent`, a function `( int $post_id, int $above ): ?WP_Error`. It is asked when a content is moved and when it gets an area, and when a type asks for that with `Tree_Changes::repair()` after saving, under the lock before anything is stored. What stands below the content is asked about once for all that have the same sender, so the answer may depend on the senders and the two types only. A new content has no ID yet when its parent is stored, so it is asked with 0 then, and again with the area. An error with another status than 400 says that the answer is not known: what stands there stays, and nothing new is put there. From 500 on the database has not answered, and nothing moves at all | 0.1.0 |
| Its own words for the sender in both editors, in the list and in refusals. An info page has an area there. | `labels` with `intrapress_sender`, `intrapress_sender_and_audience`, `intrapress_sender_field`, `intrapress_sender_is`, `intrapress_sender_help`, `intrapress_sender_missing` and `intrapress_sender_kept`. What is missing is as for news. | 0.1.0 |
