# Data model

What IntraPress stores, where, and why there. The rule comes from the
[plugin handbook](https://developer.wordpress.org/plugins/creating-tables-with-plugins/): use the
structures of WordPress, and create a table only where they do not fit. IntraPress adds: a table
also has to be measurably faster, otherwise there is none.

## Decision

| Data | Place | Reason |
| --- | --- | --- |
| Who works where (assignments) | Table `intrapress_assignments` | Measured: four to ten times faster than the best form in WordPress structures, see below. Each assignment has a start and an end, which a term relationship cannot hold, so WordPress structures would keep every assignment four times: as user meta with the dates, and as three terms to search by. A unique key that rules out doubles is not possible there. |
| Members of committees | Table, with step 13 | The same kind of data as assignments, with the same questions. |
| Audience rules of a content | **No table.** Hidden taxonomy `intrapress_audience` | Measured: a taxonomy is as fast as a table if it is asked the same way. A term stands for a whole rule, such as "department 12 at location 3". Measured again with the code of the plugin, see [below](#audiences). |
| Granted roles | Table `intrapress_grants` | Like an assignment, a grant has a person, an area, a start and an end. What WordPress asks in each request, the rights of one person, is as fast in user meta. The questions about many people are not: measured with 20,000 grants, the list takes 107 to 135 ms instead of 41, and no form of user meta is good at all of them, see [below](#granted-roles). |
| Audit log | Table `intrapress_audit_log` | It is no content and no property of one: entries are only added, never edited, have no page and no revisions, are searched by time, person and object, and are deleted by age. Measured: a question about a person or an object is 200 to 300 times faster than with posts and post metas, writing an entry 19 times, see [below](#the-audit-log). |
| Locations and regions | Post type `intrapress_location`, taxonomy `intrapress_region` | WordPress has a structure for them, and there are few: an organization of 5,000 people has about 50. See [locations.md](locations.md). |
| Departments and positions | Taxonomies `intrapress_department` and `intrapress_position` | They are names, the departments in a tree. Measured with 200 departments. See [departments.md](departments.md#why-it-is-built-this-way). |
| Everything else | Post types, taxonomies, user meta, options | WordPress has a structure for it. |

A table is created with the step that uses it, not in advance: its columns are settled together
with its rules, and every such step runs the upgrade that sites will run. `intrapress_assignments`
was there earlier than step 6 needed it, because the measurement reads its definition from the
plugin and because the installation had to be tested with a real table.

## Measurement

The code is in `tests/measure/`; `npm run measure -- 50000 100000` repeats it. It works in tables
with a prefix of its own in the development site and removes them afterwards.

**Data:** 5,000 people, 50 locations, 200 departments on three levels, 20 committees, 15
positions; 50,000 contents with 79,185 rules, then grown to 100,000 with 158,863. Three in ten
contents have two to four rules. Some assignments are over, some have not begun. A content is 3 kB
long, a person has 15 other user metas, a content three other post metas.

**Method:** Every variant answers the same questions for the same 100 people. A question includes
reading the assignments of the person, with an empty object cache. Each variant has the database
to itself, ten rounds to warm up and 50 that count, and later the same again in the opposite order;
a variant that takes more than 100 ms is asked 20 times altogether. "Rows" are the rows the server
read (`Handler_read_*`). All variants must return the same contents and totals, and for ten people
also those of a reference in plain PHP.

**Environment:** 2026-12-22, MariaDB 12.3.4 with its default settings (128 MB buffer pool),
WordPress 7.2, PHP 8.4, wp-env on a laptop with 8 threads and an SSD. The times hold for this
computer; the rows and the ratios are what carries over.

### Which contents may this person see?

The target is 50 ms for 95 % of the queries with 50,000 contents.

| Question | Variant | 50,000: median / 95 % | Rows (95 %) | 100,000: median / 95 % |
| --- | --- | --- | --- | --- |
| Newest 10 news | Table for the rules | 3.4 / 3.9 ms | 5,970 | 5.8 / 7.1 ms |
| | **Taxonomy, own condition** | 3.5 / 4.7 ms | 6,167 | 5.3 / 7.0 ms |
| | Taxonomy, `tax_query` | 751 / 846 ms | 14,382 | 1,532 / 1,735 ms |
| | Post meta, `meta_query` | 346 / 357 ms | 248,920 | 830 / 979 ms |
| Page 1 of the news, with the total | Table for the rules | 24.7 / 25.8 ms | 75,901 | 48.8 / 72.6 ms |
| | **Taxonomy, own condition** | 24.4 / 28.6 ms | 76,077 | 48.2 / 57.9 ms |
| | Taxonomy, `tax_query` | 724 / 807 ms | 18,010 | 1,490 / 1,747 ms |
| | Post meta, `meta_query` | 352 / 372 ms | 252,548 | 842 / 987 ms |
| Documents, with the total | Table for the rules | 9.5 / 11.7 ms | 25,901 | 18.4 / 21.1 ms |
| | **Taxonomy, own condition** | 9.6 / 10.8 ms | 26,077 | 17.9 / 20.4 ms |
| | Taxonomy, `tax_query` | 684 / 807 ms | 12,835 | 1,481 / 1,709 ms |
| | Post meta, `meta_query` | 63 / 89 ms | 68,291 | 149 / 160 ms |
| One content | Table for the rules | 1.4 / 2.3 ms | 40 | 1.3 / 1.7 ms |
| | **Taxonomy, own condition** | 3.1 / 8.3 ms | 279 | 1.9 / 3.3 ms |
| | Taxonomy, `tax_query` | 2.7 / 7.4 ms | 286 | 1.6 / 2.9 ms |
| | Post meta, `meta_query` | 1.8 / 4.6 ms | 37 | 1.2 / 2.0 ms |

The first two variants take the assignments of the person from the table, the others from user
meta. The table for the rules is a little ahead for a single content only, by less than 2 ms in
the median; that does not justify a table.

### Which people are meant?

| Question | Variant | Median / 95 % | Rows (95 %) |
| --- | --- | --- | --- |
| Reach of a content (number of people) | **Table** | 0.4 / 2.2 ms | 10,976 |
| | User meta with three terms per assignment | 3.5 / 18.1 ms | 15,313 |
| | User meta | 32.7 / 132.2 ms | 345,410 |
| First 20 people of a department at a location by name, with the total | **Table** | 0.3 / 0.5 ms | 243 |
| | User meta with three terms per assignment | 1.4 / 6.8 ms | 5,706 |
| | User meta | 40.7 / 41.5 ms | 101,228 |

### The audit log

`npm run measure:audit-log -- 100000 1000000` compares the table with posts that have the same data
in post metas. Method and environment are the same as above.

**Data:** 5,000 people, of whom ten make most of the changes; entries over 360 days, three in each
second that has any. 100,000 entries are 20 changes per person and year, more than a company of that
size should have. A million is ten times that, for the table only.

The target is 50 ms for 95 % of the queries with 100,000 entries.

| Page 1 of 20 entries, with the total | Table, 100,000: median / 95 % | Posts, 100,000: median / 95 % | Table, 1,000,000: median / 95 % |
| --- | --- | --- | --- |
| All | 17.7 / 18.0 ms | 54.3 / 56.0 ms | 167 / 178 ms |
| All, last page | 43.3 / 43.9 ms | 53.2 / 55.9 ms | 423 / 439 ms |
| One week | 1.3 / 1.5 ms | 3.3 / 4.2 ms | 5.1 / 5.9 ms |
| Made by an administrator | 2.7 / 3.1 ms | 16.2 / 29.4 ms | 17.2 / 19.1 ms |
| About a person | 1.2 / 1.8 ms | 239 / 241 ms | 1.5 / 2.4 ms |
| By or about 100 people (search) | 6.4 / 7.0 ms | 300 / 305 ms | 41.5 / 58.4 ms |
| One object | 0.8 / 1.0 ms | 233 / 241 ms | 1.2 / 2.3 ms |
| Most frequent action | 27.7 / 29.5 ms | 375 / 384 ms | 272 / 277 ms |

| Work | Table, 100,000 | Posts, 100,000 | Table, 1,000,000 |
| --- | --- | --- | --- |
| Write an entry | 1.2 / 2.1 ms | 22.8 / 33.0 ms | 1.9 / 2.2 ms |
| Delete 1,000 entries | 11.5 / 14.9 ms | 12.7 / 20.8 s | 50 / 159 ms |
| Size | 32 MB | 96 MB | 300 MB |

- What takes long with a million entries is the total, not the page: the database counts every
  entry. That is the price of page numbers, as in every list of WordPress.
- The search for people asks for those who made a change and those it is about one after the other
  and joins both with `UNION`. A single condition with `OR` gave the same answers and took 1.3 s with
  a million entries.

### Assignments

`npm run measure:assignments` asks the questions of later steps with the classes of the plugin, not with statements of its own. A
reference in plain PHP must give the same answers. The environment is the same as above.

**Data:** 5,000 people, 200 departments on three levels, 50 locations; 14,000 assignments, of which 11,000 hold now. Everybody
has a main location and a task, half of them had another task before, one in five has a second one, one in ten is transferred
soon, and one in a hundred works at all locations.

| Question | Median / 95 % | Rows (95 %) |
| --- | --- | --- |
| What a person has now | 0.2 / 0.3 ms | 7 |
| How many people: a local team | 0.2 / 0.3 ms | 45 |
| How many people: a location | 0.4 / 0.5 ms | 590 |
| How many people: a division with all below it | 1.5 / 1.8 ms | 2,753 |
| How many people: two divisions, a team and three locations together | 4.3 / 5.0 ms | 8,560 |
| First 20 people by name, with the total: a local team | 0.4 / 0.5 ms | 118 |
| First 20 people by name, with the total: a division with all below it | 4.2 / 5.0 ms | 7,063 |
| First 20 people by name, with the total: the six together | 11.7 / 12.8 ms | 20,485 |
| The list of assignments: a page of all by name | 19.9 / 21.3 ms | 48,843 |
| The list of assignments: a division | 3.9 / 4.8 ms | 4,021 |
| How many roles by position wait: an intranet administrator | 9.0 / 9.4 ms | 14,078 |
| How many roles by position wait: the head of a division | 4.5 / 5.0 ms | 1,886 |

The lists for those who may see some areas only were measured on 2026-12-28, with 50,000 contents in the table of the posts as well. The division has 25 departments and 1,160 assignments, the
team is a department with five below it at one location and has five. The rights are asked anew each time.

| Question | Median / 95 % | Rows (95 %) |
| --- | --- | --- |
| The head of a division: a page by name, with the total | 6.9 / 7.2 ms | 5,356 |
| The head of a division: the number of each status | 3.4 / 3.6 ms | 1,811 |
| The head of a division: a search by name | 7.7 / 8.4 ms | 5,327 |
| The lead of a team: a page by name, with the total | 1.7 / 2.0 ms | 637 |
| The lead of a team: the number of each status | 1.8 / 2.1 ms | 637 |
| The lead of a team: a search by name | 1.7 / 2.0 ms | 642 |

| The whole answer, 20 rows | REST API: median / 95 % | Queries | Screen: median / 95 % | Queries |
| --- | --- | --- | --- | --- |
| An intranet administrator | 35.6 / 37.0 ms | 12 | 53.1 / 54.8 ms | 28 |
| The head of a division | 18.3 / 18.7 ms | 13 | 28.3 / 30.1 ms | 27 |
| The lead of a team, five rows | 5.7 / 6.2 ms | 13 | 14.4 / 15.0 ms | 30 |

A page of 100 rows takes the same number of queries; the measurement fails if it takes more. They were counted once everything WordPress keeps for the first request was loaded.

| Work | Median / 95 % |
| --- | --- |
| Add an assignment, with the lock and the entry in the audit log | 6.4 / 12.0 ms |
| Check the moments of all assignments, once a day | 140 / 186 ms |
| Work out all moments again after the site got another time zone, measured twice | 341 and 1,132 ms |

The last two questions are the number in the menu, so they are asked with every page of the admin for those who may grant. A role waits for one assignment in twenty. A key on `position_id` was measured as well and
made no difference, so there is none.

The units of a question are asked one by one and joined with `UNION`, so each uses its own key. For the last row of the work, days that
follow each other and are wrong in the same way are changed with one statement. One statement per day took 12 seconds.

### Granted roles

`npm run measure:grants -- 2000 20000` compares the table with two forms of user meta. Method and environment are the same as above, on
2026-12-25.

- **One key:** all grants of a person under one key, with days, role and area in the value.
- **By place:** the area is a part of the key, so that a place can be searched by the index of the keys.

**Data:** 5,000 people with 15 other user metas, 200 departments on three levels, 50 locations, 20 committees. 2,000 grants are what
an organization of that size should have; 20,000 are ten times that. Six in ten hold now.

| Question, median / 95 % | Table, 2,000 | One key | By place | Table, 20,000 | One key | By place |
| --- | --- | --- | --- | --- | --- | --- |
| Load a person and what they may do | 0.3 / 0.7 ms | 0.2 / 0.4 | 0.2 / 0.3 | 0.3 / 0.5 ms | 0.2 / 0.3 | 0.2 / 0.4 |
| Who is administrator | 0.1 / 0.2 ms | 2.7 / 2.8 | 0.4 / 0.4 | 1.1 / 1.1 ms | 36.6 / 37.1 | 3.7 / 6.1 |
| Who may approve something of a team | 0.5 / 0.5 ms | 2.8 / 3.5 | 0.5 / 0.6 | 3.1 / 3.2 ms | 43.2 / 44.4 | 3.9 / 4.1 |
| Was anything granted for this department | 0.1 / 0.1 ms | 0.6 / 2.3 | 0.1 / 0.1 | 0.1 / 0.1 ms | 0.8 / 2.9 | 0.1 / 0.1 |
| What ends within 14 days | 0.4 / 0.4 ms | 2.5 / 2.6 | 10.5 / 11.3 | 2.9 / 3.0 ms | 37.7 / 38.8 | 46.9 / 49.0 |
| List: a page of all by name, with the total | 5.2 / 5.4 ms | 8.7 / 9.1 | 23.1 / 23.7 | 40.7 / 43.2 ms | 106.6 / 123.6 | 135.4 / 140.6 |
| List: a role | 2.8 / 3.6 ms | 6.8 / 7.4 | 22.2 / 22.9 | 18.5 / 18.9 ms | 89.0 / 92.7 | 115.7 / 119.5 |
| List: a division with all below it | 1.2 / 1.3 ms | 5.6 / 5.7 | 1.0 / 1.1 | 4.5 / 4.8 ms | 75.0 / 77.2 | 5.0 / 5.3 |
| Add a grant, without lock and log | 1.2 / 1.6 ms | 2.0 / 2.6 | 2.3 / 2.8 | 1.4 / 1.7 ms | 2.0 / 2.6 | 1.9 / 2.4 |

- **Speed alone is no reason at 2,000 grants.** There each question stays below 25 ms in every form. The table is ahead because it
  is good at all questions, while each form of user meta has some at which it reads every row.
- **What a value cannot do** decides with it: a unique key that rules out the same grant twice, a date to compare, and an ID in a column
  that says whether a department may be deleted.
- User meta is loaded with every person of a list. The table is read only for those whose rights are asked for.

### Audiences

`npm run measure:audiences -- 50000` asks the questions of [audiences.md](audiences.md) with the classes of the plugin. Method and environment are the same as above, on 2026-12-26. All
answers are compared with a reference in plain PHP that knows nothing of the taxonomy.

**Data:** the people, departments and assignments of the first measurement, five regions with ten locations each; 50,000 contents with 79,656 rules, of which 11,386 are different, then
100,000 with 159,765 and 15,314. The rules name departments with and without what is below them, locations, regions, positions and what can be combined of these.

The target is 50 ms for 95 % of the queries with 50,000 contents.

| Question | 50,000: median / 95 % | Rows (95 %) |
| --- | --- | --- |
| Whether somebody belongs to a content, and why | 1.0 / 1.7 ms | 404 |
| How many people a content reaches | 1.3 / 6.7 ms | 20,983 |
| Change the audience of a content, with lock and log | 16.7 / 37.7 ms | – |

With 100,000 contents these took about as long: 1.1 / 1.7 ms, 1.2 / 5.6 ms and 20.5 / 28.0 ms. What somebody gets to see is the next section.

- **The condition is worked out once for each person** and kept until something it depends on changes, so it does not take its 8 ms in every request if the site has a persistent object cache.
- **Only rules that could fit are read.** The keys of the rules begin with what a person has, so the database finds them by the index of the slugs. Reading every rule instead gave the
  same answers and took 307 ms for the newest ten.
- **WordPress counts the contents of a term whenever it gets or loses one.** For the whole organization that meant reading every content, 313 to 338 ms for each change. Nobody
  sees that number, so the taxonomy counts the relations only, with a function of WordPress.

### Who sees what

The same command asks real queries of WordPress as people who see contents for different reasons, see [visibility.md](visibility.md), with 5,000 comments in addition. Before each question
everything is forgotten, as in a request on a site without a persistent object cache, so the time to find out what somebody may see is part of every line. On 2026-12-28, on a computer that did nothing else.

**The senders** are 5,331 different ones: one content in forty is written by human resources, every other one by the area its first rule names. That is far more than an organization with 5,000 people has, since hardly every department at every
location writes something.

| Question | Median / 95 % | Rows (95 %) | WordPress without an audience |
| --- | --- | --- | --- |
| Newest 10 news, an employee | 12.6 / 23.4 ms | 8,257 | 0.8 / 0.9 ms |
| … somebody who wrote every tenth content | 35.8 / 36.9 ms | 58,352 | |
| … somebody in human resources | 46.0 / 47.2 ms | 62,158 | |
| … the head of the largest division | 58.1 / 60.0 ms | 58,557 | |
| … an intranet administrator | 39.6 / 40.8 ms | 56,440 | |
| Page 1 of the news with the total, an employee | 42.5 / 50.3 ms | 78,331 | 16.5 / 17.0 ms |
| … somebody who wrote every tenth content | 69.3 / 71.5 ms | 159,829 | |
| … somebody in human resources | 79.5 / 81.3 ms | 163,882 | |
| … the head of the largest division | 93.1 / 95.5 ms | 159,037 | |
| … an intranet administrator | 82.0 / 84.9 ms | 185,186 | |
| Admin list with drafts and the total, somebody who wrote every tenth content | 68.3 / 69.7 ms | 169,849 | |
| … somebody in human resources | 80.8 / 83.5 ms | 173,902 | |
| … the head of the largest division | 107 / 109 ms | 187,648 | |
| … an intranet administrator | 82.8 / 85.5 ms | 199,840 | |
| Newest 10 news together with posts, an employee | 39.3 / 45.1 ms | 78,342 | |
| Documents with the total, an employee | 21.2 / 27.8 ms | 28,331 | |
| One content, an employee | 9.9 / 16.0 ms | 1,122 | |
| `current_user_can( 'read_post', … )` | 16.9 / 23.2 ms | 1,544 | |
| Numbers by status, an employee | 51.2 / 58.6 ms | 123,330 | 13.5 / 14.0 ms |
| Number of 5,000 comments, an employee | 65.4 / 71.5 ms | 113,751 | 2.8 / 3.1 ms |
| Newest 5 comments, an employee | 55.6 / 62.5 ms | 103,560 | 0.6 / 0.8 ms |
| The next content, an employee | 409 / 984 ms | 71,037 | 429 / 836 ms |
| Search in titles and texts, an employee | 1,806 / 1,823 ms | 58,088 | 1,793 / 1,815 ms |
| What somebody may see, which is part of all of these | 7.5 / 12.5 ms | 1,114 | |

**What the sender costs.** Two days before, without it, the newest ten took a median of 33 ms for the author, 36 for the administrator and 45 for the head. It costs employees nothing, since they have no right in whose area a sender could
lie. The head of the largest division misses the target now, by 8 ms in the median: about half of the 58 ms goes into the rules and senders of 20 departments, the other half into the contents of that area, of which the sender takes 1.5 ms. A
persistent object cache keeps the first half. The first version took 308 ms for the head and 103 to 202 for the others, since every sender was read twice and looked at in PHP. What helped:

- **The database leaves out the keys that are known and open,** with a regular expression. Whoever wrote something needs the closed ones only, 20 of 5,331, and so many rows are not handed over.
- **Rules and senders of an area are read at once,** since their keys name it in the same way.
- **It begins with the terms, by `STRAIGHT_JOIN`.** On its own MariaDB began with the taxonomy as soon as two of them were asked for: 27 ms instead of 11.

The target of 50 ms is met by what employees open all day, and by the newest contents for everybody but the head of a very large division. It is missed by lists **with a total** for people with rights and for authors, and by numbers: every content that fits has to be found for them, and
WordPress asks for the total with `SQL_CALC_FOUND_ROWS`. What helps is what WordPress offers: `no_found_rows` where nobody needs the number of pages, and a persistent object cache, which keeps a
result until a content or an audience changes.

**There is no other clean way in WordPress to make the total faster**, so with 50,000 contents the target stays missed for heads, authors and administrators. A statement of its own for the total, which the hook `found_posts_query` would
allow, was tried on 2026-12-27 for the head: 187 ms instead of 157 under the same load, since the contents have to be found twice. A table of who sees what would have to be written again with every assignment, right and day, for which
WordPress has nothing.

The cross-check asked all of these questions once more on that day, while other tests ran on the computer: the same answers, practically the same number of rows, and most medians about twice as long, for WordPress without an audience as
well. So it confirms the rows and the proportions, but not the times themselves.

**Search and the next content are slow in WordPress itself.** The search reads every text, and the way to the next content reads the rows of the later ones. Neither is slower with an audience. A search across all modules needs an
index of its own.

**The form of the condition decides, not its place.** `wp_posts` has long rows that do not fit into the memory of a default installation, so what matters is that the database answers from the index of type, status and date:

- A condition with the audience alone made MariaDB 12.3 begin with the audience and read each content from the table: 630 ms instead of 20. So there are always two parts joined by OR, the second one empty for
  whoever wrote nothing. `STRAIGHT_JOIN` had the same effect in step 10, but WordPress has no hook for it in every statement.
- The author is asked for in a query of its own, `ID IN ( SELECT ID … WHERE post_author = … )`. As a column in the condition it would read every row as well.
- Whoever asks for contents and posts together does not ask for files. With files in the condition ten posts took 1,700 to 3,000 ms, since the parent of a file is in no index together with the type.
- To count comments the database looked at the post of each: 880 ms for 5,000 comments, and WordPress does so on every screen of those who may write. Now it makes a list of the hidden contents once. The `LIMIT` with
  the highest number there is keeps it from taking the list apart again. For the comments of a single content it still looks at the one post.
- A shorter form for comments on files, with the parent as a value, gave wrong answers in MariaDB 12.3 for 46 of 98,000 comments. So nothing is asked in that way, and the random test compares comments as well.

**A second module costs nothing.** Since 2026-12-30 the documents among these contents are of a module of their own, as info pages are. Every role gives the same rights in both, so one condition is enough for both, and only the list of types in it is longer. The command asks for page 1 of the news with
the total in three cases:

| Median / rows (95 %) | Both modules on | The other one off | Rights in the news only |
| --- | --- | --- | --- |
| An employee | 43.6 ms / 78,332 | 54.3 ms / 78,332 | 43.3 ms / 78,332 |
| Somebody in human resources | 81.4 ms / 163,883 | 78.8 ms / 163,883 | 79.4 ms / 163,883 |
| The head of the largest division | 111 ms / 159,038 | 91.6 ms / 159,038 | 92.3 ms / 159,038 |
| An intranet administrator | 82.9 ms / 185,187 | 80.3 ms / 185,187 | 81.8 ms / 185,187 |

The database reads the same rows in each case. Tests ran on the computer from time to time, so the times differ more than the cases do: asked four times in turns, none of the three was faster than the others. The other questions read the rows of 2026-12-28.

**The condition stands in a join since 2026-12-29,** so that nothing another plugin adds to `WHERE` lets a content past it, see [visibility.md](visibility.md#one-place-decides). Both versions were measured in turns, each question in a process of its own, while tests ran on the computer:

| Median | In `WHERE` | In a join |
| --- | --- | --- |
| Newest 10 news, an employee | 7.0 ms | 6.8 ms |
| Page 1 of the news with the total, an employee | 43.4 ms | 42.9 ms |
| … somebody in human resources | 120 ms | 119 ms |
| … the head of the largest division | 140 ms | 143 ms |
| Archive of the news with the total, an employee | 76.1 ms | 74.6 ms |
| … somebody in human resources | 128 ms | 127 ms |
| The next content, an employee | 301 ms | 308 ms |
| Page 1 of 5,000 blog posts with the total | 3.9 ms | 4.5 ms |
| The same, while another plugin adds an OR | 359 ms, one content too many | 5.8 ms |

- MySQL 8.4 answers the same statements with the same rows, and each of them takes as long in both forms.
- A list with a total asks one short question more: the database counts before another plugin can ask it anything.

**What stays slow:** a media library with 10,000 files attached to contents takes 260 to 440 ms, since the content of each file has to be found. Files whose content was deleted add nothing to that: the database makes a list of them once. To look for
each file by itself took two to five times as long, with 1,000 contents and 11,000 files.

Counting 100,000 comments, of which one in twenty is on a file, takes 500 to 770 ms, without comments on files 90 to 110 ms.

**MySQL 8.4 gives the same answers and is slower.** On 2026-12-28 both were measured one after the other on the same computer, each with 128 MB of memory for InnoDB.

| Question, 95 % | MySQL 8.4 | MariaDB 12.3 |
| --- | --- | --- |
| Newest 10 news, an employee | 25.4 ms | 23.4 ms |
| … somebody who wrote every tenth content | 68.8 ms | 36.9 ms |
| … somebody in human resources | 85.5 ms | 47.2 ms |
| … the head of the largest division | 51.5 ms | 60.0 ms |
| … an intranet administrator | 76.4 ms | 40.8 ms |
| Page 1 of the news with the total, an employee | 55.4 ms | 50.3 ms |
| … the head of the largest division | 227 ms | 95.5 ms |
| Admin list with drafts and the total, the head | 186 ms | 109 ms |
| Newest 10 news together with posts, an employee | 100 ms | 45.1 ms |
| One content, an employee | 18.4 ms | 16.0 ms |
| Numbers by status, an employee | 87.7 ms | 58.6 ms |
| Newest 5 comments, an employee | 119 ms | 62.5 ms |
| Search in titles and texts, an employee | 1,082 ms | 1,823 ms |
| Does somebody belong to a content, and why | 6.6 ms | 1.6 ms |
| How many people a content reaches | 17.6 ms | 5.9 ms |

So with MySQL the target is met by the newest news and by a single content for employees. The page with the total misses it by a little, and so does everything for authors and people with rights by more. The plans show where the time goes:

- The list of posts comes from the index of type, status and date in both, and the audience of an employee is made into a list once.
- For the rights of a head MariaDB makes a list of the contents within the area once. MySQL asks for each content that is not in the audience, 30,000 times here: on the day before, 133 ms instead of 47 for the page with the total.
- Until then MySQL began with the taxonomy and looked up each term, 34 ms for 11,386 rules. Since it has to begin with the terms, the newest ten take 51.5 ms for the head instead of 83.7, although the senders have come in addition. A
  persistent object cache keeps both lists until a term or a department changes.

Not measured: databases older than these two. The integration tests do run on MariaDB 5.5, see [review.md](review.md).

### Contents below others

What a hierarchical type costs, see [visibility.md](visibility.md#contents-below-others). The same command measured it on 2026-12-30 with the same people: the 10,000 documents among the 50,000 contents stand below each other in groups of a hundred, five below each, and in every fifth group in
chains of ten. An employee sees some of them only, so hidden ones stand in between everywhere.

| Question | Median / 95 % | Rows (95 %) | WordPress without an audience |
| --- | --- | --- | --- |
| Documents below a document, an employee | 11.5 / 16.7 ms | 1,506 | 1.0 / 1.3 ms |
| … an intranet administrator | 32.4 / 33.1 ms | 43,338 | |
| All that is above a document, an employee | 12.2 / 18.1 ms | 1,149 | |
| Documents at the top with the total, an employee | 380 / 415 ms | 158,992 | 214 / 232 ms |
| … an intranet administrator | 463 / 500 ms | 202,836 | |
| All documents with what is above them, an employee | 700 / 772 ms | 79,530 | 1,123 / 1,173 ms |
| … an intranet administrator | 1,079 / 1,158 ms | 147,809 | |
| Admin list, page 1, an intranet administrator | 1,136 / 1,234 ms | 260,279 | 957 / 1,137 ms |

- **What stands below or above one content meets the target of 50 ms.** Most of that time is what every question needs, to find out what somebody may see.
- **What is at the top does not,** nor does it in WordPress alone: `post_parent` is 0 for news and posts as well, and it is in no index together with the type. A hidden content at the top has others below it that belong to the top as well, so all hidden ones are read at once. To go down level by level took
  1,270 ms for an employee. Below a single content that is the faster way.
- **The admin list takes as long as in WordPress.** For a hierarchical type WordPress reads all contents for each page of the list, sorted by title. With some thousand contents in one such type the list is slow, with the plugin or without.
- The other questions of the same run took as long as on 2026-12-28.

### The pages of an area

What readers need to find their way through the info pages, see [info-pages.md](info-pages.md#how-readers-find-their-way). Measured on 2027-01-02 with the same people and 50,000 contents, of which 10,000 are info pages in 1,478 areas. In one location there are 323 of them, in another
2,964, five at the top and five below each. In a third one 85 stand in a single chain, each below the one before. An employee sees some of them only. Each time is that of the finished list with everything that is needed before, such as what somebody may see.

| Median / 95 % | An employee, MariaDB 12.3 | An employee, MySQL 8.4 | An administrator, MariaDB | An administrator, MySQL |
| --- | --- | --- | --- | --- |
| **323 pages:** navigation next to one | 36.5 / 45.7 ms | 44.7 / 56.2 ms | 63.4 / 68.1 ms | 94.6 / 100.0 ms |
| … all levels | 39.3 / 49.5 ms | 47.9 / 60.3 ms | 284.5 / 292.0 ms | 318.7 / 327.6 ms |
| … breadcrumbs | 12.6 / 18.3 ms | 15.8 / 22.6 ms | 39.6 / 41.4 ms | 71.1 / 73.7 ms |
| … list of the area, page 1 with the total | 18.9 / 24.9 ms | 22.6 / 30.1 ms | 50.1 / 52.2 ms | 82.6 / 86.7 ms |
| **2,964 pages:** navigation next to one | 166.4 / 231.0 ms | 211.1 / 234.5 ms | 217.2 / 259.2 ms | 157.3 / 164.0 ms |
| … all levels | 246.3 / 321.8 ms | 290.8 / 351.3 ms | 2,281 / 2,320 ms | 2,366 / 2,392 ms |
| … breadcrumbs | 14.4 / 20.4 ms | 16.0 / 22.7 ms | 41.5 / 43.4 ms | 72.1 / 74.7 ms |
| … list of the area, page 1 with the total | 30.9 / 39.5 ms | 45.7 / 54.7 ms | 205.1 / 214.0 ms | 186.9 / 195.5 ms |
| **A chain of 85 pages:** navigation next to one | 86.1 / 96.2 ms | 99.7 / 108.8 ms | 166.0 / 173.0 ms | 199.1 / 205.8 ms |
| … breadcrumbs | 25.3 / 77.1 ms | 29.2 / 81.0 ms | 142.5 / 146.6 ms | 173.5 / 178.9 ms |
| **The names of the areas** for `/info/` | 43.1 / 50.7 ms | 59.5 / 70.6 ms | 202.3 / 210.7 ms | 267.0 / 270.8 ms |

- **An area with some hundred pages meets the target of 50 ms for employees.** For an administrator 40 to 70 ms of each time go into finding out what somebody may see. Every page with contents needs that once, so it is not added again for a second list.
- **The length of the list decides, not the size of the area.** Each line costs about a millisecond, since WordPress asks for its address and its title, and the plugin each time whether somebody may see it. That is why the navigation opens only the way to the page, and why all levels of 2,964 pages take an administrator over two
  seconds. The setting **Show all levels** is for areas with few pages.
- **`/info/` stays below 50 ms for an employee up to about 10,000 info pages on MariaDB and somewhat fewer on MySQL.** With 4,445 pages it took 20 ms on MariaDB before, with 40,000 in 4,837 areas 170 ms. An administrator sees all of them: 115 ms with 4,445, 202 ms with 10,000, 547 ms with 40,000. From some
  thousand pages on it is noticeable for them.
- **What an area has beside info pages counts as well.** The database takes the contents of an area first and looks at each to see whether it is an info page. The organization, with 4,790 contents of which 341 are info pages, took 15 to 54 ms on 2027-01-01, and up to 600 ms when the contents did not fit into the memory of the
  database, which is 128 MB as it is delivered. Other forms of the statement did not help.
- **Nothing else may run on the database server while this is measured.** An open transaction, such as that of a test, keeps the database from answering out of an index alone, and the same questions take several times as long.

### News

Measured on 2026-12-28 with the same people and contents: 40,000 news, of which 35,000 are published. 2,000 of them are urgent, 40 at the moment, 400 are pinned, and 7,500 have an end. That is far more than an organization has. Each time contains the
question which items stand in front, 13 ms, which a persistent object cache keeps for a minute.

| Page 1 of the news with the total | In the order of the date: median / 95 % | Urgent and pinned first, without what has ended |
| --- | --- | --- |
| An employee | 31.2 / 32.2 ms | 57.4 / 58.1 ms |
| Somebody who wrote every tenth content | 31.7 / 33.9 ms | 57.9 / 60.3 ms |
| Somebody in human resources | 43.8 / 44.3 ms | 69.4 / 70.5 ms |
| The head of the largest division | 61.5 / 64.6 ms | 87.7 / 89.8 ms |
| An intranet administrator | 45.1 / 47.2 ms | 79.8 / 81.5 ms |

- **What stands in front is looked for first,** and the list is ordered by these IDs. To ask each item in the order took 65 to 305 ms.
- **The ID decides between items with the same date,** in the direction of the date. That costs nothing: a list the database can read from the index of type, status and date still comes from there, since that index ends with the ID, and every other one is sorted in any case. Both statements were compared in turns on 2027-01-01, for the same readers, in the archive, the sections and the newest ten, with the newest and with the oldest first, on MariaDB 12.3 and MySQL 8.4. The
  database read exactly as many rows each time, and the times showed no difference beyond their scatter.
- **What has ended is left out with `NOT IN`,** after the audience. That adds 10 ms. With `NOT EXISTS` MariaDB asks for each item again as soon as the condition stands in a join: 180 to 230 ms for the archive in place of 40. The end is compared with a whole minute, so the statement stays the same for a minute and `WP_Query` can keep its result.
- **A list names the status.** Without it WordPress asks for `post_status = 'publish' OR ( post_author = … AND post_status = 'private' )` as soon as somebody is logged in. No index has type, status, date and author, so the database reads all items: 351 ms for
  the first page and 854 ms for the newest ten, instead of 16 and 0.1, in WordPress alone and without an audience. The tables above name the status as well.

**Lists on a page.** The same contents, with 20 channels, of which the first has 10,000 items. Each time is that of the finished HTML of a block with five items (three for the urgent ones), with title, sender, date and excerpt. "Nothing known" is a request without a persistent object cache, "again" the median
with such a cache after somebody has asked before.

| Median / 95 %, nothing known | Urgent | For everybody | Own area | Channel | The first three on a page | These three again |
| --- | --- | --- | --- | --- | --- | --- |
| An employee | 27.6 / 28.7 ms | 68.3 / 71.2 ms | 76.3 / 79.1 ms | 87.7 / 133.7 ms | 156.9 / 175.1 ms | 34.0 ms |
| Somebody who wrote every tenth content | 40.0 / 41.2 ms | 87.8 / 90.9 ms | 89.4 / 92.8 ms | 92.1 / 94.1 ms | 157.9 / 162.4 ms | 31.7 ms |
| Somebody in human resources | 63.2 / 71.3 ms | 125.7 / 130.9 ms | 126.6 / 131.0 ms | 127.2 / 130.3 ms | 210.2 / 216.8 ms | 62.5 ms |
| The head of the largest division | 58.7 / 61.5 ms | 135.8 / 139.7 ms | 138.5 / 144.1 ms | 140.1 / 144.4 ms | 244.5 / 255.1 ms | 58.2 ms |
| An intranet administrator | 60.5 / 63.3 ms | 134.7 / 143.1 ms | 139.6 / 143.6 ms | 142.3 / 148.6 ms | 235.5 / 242.3 ms | 62.1 ms |

**News of the area of a page.** The same list with the sender of an area, on MariaDB 12.3 and MySQL 8.4. The location is the sender of 277 contents, drafts and other types included, the department of 108, human resources of 1,250 and the organization of 4,790.

| Median, nothing known, MariaDB / MySQL | Own area, for comparison | A location | A department | Human resources | The organization |
| --- | --- | --- | --- | --- | --- |
| An employee | 80 / 155 ms | 41 / 60 ms | 35 / 47 ms | 39 / 62 ms | 80 / 126 ms |
| Somebody who wrote every tenth content | 108 / 178 ms | 59 / 79 ms | 58 / 66 ms | 60 / 79 ms | 99 / 145 ms |
| Somebody in human resources | 139 / 254 ms | 87 / 127 ms | 79 / 114 ms | 99 / 177 ms | 139 / 220 ms |
| The head of the largest division | 157 / 340 ms | 79 / 97 ms | 69 / 90 ms | 85 / 108 ms | 150 / 307 ms |
| An intranet administrator | 160 / 266 ms | 89 / 134 ms | 86 / 128 ms | 92 / 156 ms | 157 / 234 ms |

- **With an area that has few contents the database does begin.** Up to 2,000 of them the condition has no second half, so the database reads those of the area and not all news: for a location 1,900 rows in place of 90,500. The statement alone then takes 2 to 12 ms and not 40 to 120. With more it has one, as the other sections do: without it the list of the
  organization took an administrator 488 ms on MariaDB. The number is the one WordPress keeps for each term.
- **MariaDB must not begin with a section.** It took a condition for the items of a term as the start and read each of them from the table: 565 ms for the list for everybody and 780 ms for a channel, in some requests and not in others. The condition has a second half now that finds nothing, as the one of the
  audience has. `NewsSectionsTest` holds the form of both statements.
- **The channels are asked for in a condition of our own.** WordPress joins the tables and groups the result. `/intrapress/v1/news?channels=12` without `section` still does it as WordPress has it.
- **Most of the time goes into the order,** since urgent and pinned items stand in front of the others. Without that the database could stop after the first five. The home page has more than three lists later and is measured again then.

## Tables

Each site has its own tables, with its table prefix. Dates are in UTC. A reference to nothing is
0, as in the tables of WordPress, because a unique key lets any number of `NULL` through. There
are no foreign keys, as WordPress has none.

### `intrapress_assignments`

Who works where, and when. The main location of a person is an assignment without a department.

| Column | Content |
| --- | --- |
| `id` | ID |
| `user_id` | Person, ID of the WordPress user |
| `department_id` | Department, or 0 |
| `location_id` | Location, or 0 for all locations |
| `position_id` | Position, or 0 |
| `is_primary` | 1 for the main task of the person |
| `first_day` | First day |
| `last_day` | Last day, which still counts, or `NULL` for open |
| `starts_at` | First moment, worked out from the first day |
| `ends_at` | Moment from which it no longer holds, worked out from the last day, or `NULL` for open |
| `role` | Role somebody has decided about, which came with the position; empty if nobody has |
| `role_first_day` | First day for which it was confirmed, or `NULL` for none |
| `role_last_day` | Last day for which it was confirmed, or `NULL` for open |
| `role_declined` | 1 if the days that are not confirmed were declined |
| `role_decided_by` | Who decided, ID of the WordPress user, or 0. It stays after that account is deleted. |

The last five are the decision about the role that comes with the position, see [permissions.md](permissions.md#roles-by-position). They stand in this table and not in
that of the grants, so that place and decision are written in one statement. They are from version 5 of the tables.

The days are what somebody entered, the moments are what a query compares, as `post_date` and `post_date_gmt` of `wp_posts`.
Which moment a day begins depends on the time zone of the location, so if that changes, the moments are worked out
again; see [assignments.md](assignments.md#days-and-time-zones).

| Key | For |
| --- | --- |
| `assignment`, unique: person, department, location, position, start | The assignments of a person; the same one cannot be stored twice, not even by a double click |
| `department_location`: department, location | The people of a department, also at one location |
| `location_id`: location | The people of a location |

That a person has only one main task and one main location at a time is not held by the database. `Rules` checks it while
one request alone may change assignments, see [assignments.md](assignments.md#one-change-at-a-time).

### `intrapress_grants`

Who has which role in which area, and when. What a role may do is in the code and not in the database, see
[permissions.md](permissions.md#roles).

| Column | Content |
| --- | --- |
| `id` | ID |
| `user_id` | Person, ID of the WordPress user |
| `role` | Key of the role, see `Roles` |
| `scope` | Kind of the area, a key of `Scope_Type` |
| `scope_id` | Department or committee, or 0 |
| `location_id` | Location, or 0 |
| `first_day` | First day |
| `last_day` | Last day, which still counts, or `NULL` for open |
| `starts_at` | First moment, worked out from the first day |
| `ends_at` | Moment from which it no longer holds, worked out from the last day, or `NULL` for open |
| `granted_by` | Who granted it, ID of the WordPress user, or 0 if nobody was logged in. It stays after that account is deleted. |

| Area | Kind | ID | Location |
| --- | --- | --- | --- |
| The whole organization | `organization` | 0 | 0 |
| A location | `location` | 0 | Its ID |
| A department | `department` | Its ID | 0 |
| A department at one location | `team` | ID of the department | ID of the location |
| A committee | `committee` | Its ID | 0 |

| Key | For |
| --- | --- |
| `granted`, unique: person, role, area, start | The grants of a person; the same one cannot be stored twice |
| `scope`: kind, ID, location | Who has a role in an area, and whether anybody has |
| `role`: role | Who has a role |

That the days of the same grant do not overlap and that there is always an administrator is not held by the database. `Permissions\Editor`
checks it under the [lock](assignments.md#one-change-at-a-time).

### `intrapress_audit_log`

Who changed which right or setting, and when. What gets in, and how to write to it, is described in
[audit-log.md](audit-log.md).

| Column | Content |
| --- | --- |
| `id` | ID |
| `created_at` | Moment of the change |
| `actor_id` | User who made it, or 0 |
| `origin` | `web`, `cli` or `cron`, see `Origin` |
| `action` | What was done, a key of `Action` |
| `object_type` | Kind of the object, a key of `Object_Type` |
| `object_id` | ID of the object, or 0 |
| `user_id` | User the change is about, or 0 |
| `old_values` | Values before the change, by field; empty for none |
| `new_values` | Values after it |

| Key | For |
| --- | --- |
| `created_at`: time, ID | All entries by time, a period, and the deletion of old ones |
| `actor_id`: person, time, ID | What somebody changed |
| `user_id`: person, time, ID | What was changed about somebody |
| `object`: kind, object, time, ID | What happened to an object |
| `action`: action, time, ID | All changes of one kind |

Every key ends with time and ID, as `type_status_date` of `wp_posts` does, so a page is found in the
key without sorting. The ID puts entries of the same second in order.

**Values** are a short text such as `{"role":"editor"}`. It is JSON in a `text` column, because the oldest
databases of WordPress have no type for JSON, and nothing asks the database for a value: whatever
is searched has a column. That is also why a person is never a value but always in `actor_id` or
`user_id`, or the privacy tools could not find them. A second table with a row per field, as post meta,
would have made an entry two statements, of which the second can fail.

## Contents and terms

| Name | Content |
| --- | --- |
| `intrapress_location` | Post type for the locations, with revisions |
| `intrapress_news` | Post type for the news, with revisions |
| `intrapress_page` | Post type for the info pages, with revisions, hierarchical, see [info-pages.md](info-pages.md) |
| `intrapress_region` | Taxonomy for the regions, hierarchical |
| `intrapress_department` | Taxonomy for the departments, hierarchical, without a post type |
| `intrapress_position` | Taxonomy for the positions, without a post type |
| `intrapress_channel` | Taxonomy for the channels of the news, see [news.md](news.md#channels) |
| `intrapress_audience` | Taxonomy for the audiences of contents, without any screen. A term is a rule, and its slug says which, see [audiences.md](audiences.md#rules). A term that no content has any more stays and does no harm. |
| `intrapress_sender` | Taxonomy for the area in whose name a content is written, hidden in the same way, see [audiences.md](audiences.md#the-sender) |

Fields of a location are post meta. The rules are in [locations.md](locations.md#what-a-location-has).

| Post meta | Content |
| --- | --- |
| `_intrapress_address` | Text with line breaks |
| `_intrapress_country` | Code such as `DE` |
| `_intrapress_time_zone` | Name such as `Europe/Berlin` |
| `_intrapress_languages` | List of language tags, the main language first |

Fields of a news item are post meta too. The rules are in [news.md](news.md#urgent-pinned-end). There is a row only for what is set.

| Post meta | Content |
| --- | --- |
| `_intrapress_urgent` | `1` if it is urgent |
| `_intrapress_pinned` | `1` if it is pinned |
| `_intrapress_end` | Moment at which it leaves the lists, in UTC as `2026-12-31 22:59:00`, a whole minute |

Fields of an info page are post meta as well. The rules are in [info-pages.md](info-pages.md#responsible-person-and-review-date). There is a row only for what is set.

| Post meta | Content |
| --- | --- |
| `_intrapress_responsible` | ID of the account of whoever is responsible |
| `_intrapress_review` | Day from which the page is due for review, as `2027-12-31` |
| `_intrapress_suggestion` | Name of the [suggestion](info-pages.md#suggested-info-pages) the page was made from, such as `intrapress/page-tasks`. Only **Suggested Info Pages** and an import write it. |

A file has one field as well, if the content it was attached to is deleted, see [visibility.md](visibility.md#one-place-decides).

| Post meta | Content |
| --- | --- |
| `_intrapress_closed` | ID of the content, a colon and its type, such as `12:news`. If it was for a committee, `#uploader-` and the ID of whoever uploaded the file in place of the type. `#cover` alone for the cover of a sound or a video until it is known where that belongs. Without meaning while the file is attached to that content |

Fields of a department are term meta. The rules are in [departments.md](departments.md#what-a-department-has).

| Term meta | Content |
| --- | --- |
| `_intrapress_locations` | List of IDs of locations; only 0 for all, empty as long as it is not stated |
| `_intrapress_inheritance` | `1` or empty; without a value it is on |
| `_intrapress_archived` | `1` if a department or position is archived; empty or missing if not |
| `_intrapress_role` | Key of the role that comes with a position; empty or missing for none |

## Options

| Option | Content | Loaded on every request |
| --- | --- | --- |
| `intrapress_db_version` | Version of the tables | Yes |
| `intrapress_db_upgrade_failed` | Time of the last upgrade that could not be finished | No |
| `intrapress_db_upgrade.lock` | Lock of a running upgrade | No |
| `intrapress_delete_data_on_uninstall` | `1` if deleting the plugin deletes the data of the site; under Settings > IntraPress | Yes |
| `intrapress_audit_log_retention_days` | Days after which entries of the audit log are deleted, 30 to 3,650; 365 if there is none | Yes |
| `intrapress_audit_log_failed` | Time at which an entry of the audit log could last not be written | No |
| `intrapress_headquarters` | ID of the location that is the headquarters | Yes |
| `intrapress_audience_regions` | `1` if a content can be meant for a region; under Settings > IntraPress | Yes |
| `intrapress_module_news` | `0` if the module for news is switched off; on without a value, off with any other than `1`; under Settings > IntraPress | Yes |
| `intrapress_module_info_pages` | `1` if the module for info pages is on; off without a value and with any other. It has no switch yet, see [modules.md](modules.md) | Yes |
| `intrapress_news_channels` | `1` if the news are sorted into channels; under Settings > IntraPress | Yes |
| `intrapress_region_children` | Regions with the regions in them, which WordPress keeps for every hierarchical taxonomy | Yes |
| `intrapress_department_children` | The same for the departments | Yes |
| `intrapress_channel_children` | The same for the channels of the news | Yes |
| `intrapress_organization.lock` | Lock of the request that changes assignments, granted roles, roles by position or audiences, moves departments, or deletes a location, region, department, position or intranet administrator; `0` while nobody does | No |
| `intrapress_site_` | On a network, with the site ID behind it: network option of the main network that notes a site with tables | No |

## User meta

What users choose for a screen or a notice. It holds on all sites of a network, as WordPress stores it.

| Key | Content |
| --- | --- |
| `intrapress_audit_log_per_page` | Entries per page of the audit log |
| `managetools_page_intrapress-audit-logcolumnshidden` | Columns of the audit log that are hidden; WordPress makes the name from the ID of the screen |
| `intrapress_assignments_per_page` | Assignments per page |
| `manageintrapress_location_page_intrapress-assignmentscolumnshidden` | Columns of the list of assignments that are hidden |
| `intrapress_grants_per_page` | Granted roles per page |
| `manageintrapress_location_page_intrapress-grantscolumnshidden` | Columns of the list of granted roles that are hidden |
| `intrapress_position_roles_per_page` | Roles by position per page |
| `manageintrapress_location_page_intrapress-position-rolescolumnshidden` | Columns of the list of roles by position that are hidden |
| `intrapress_no_administrator_reminder` | `1` if somebody does not want to be reminded that they are not intranet administrator |
| `edit_intrapress_location_per_page` | Locations per page |
| `manageedit-intrapress_locationcolumnshidden` | Columns of the list of locations that are hidden |
| `closedpostboxes_intrapress_location` | Boxes of the form that are closed |
| `metaboxhidden_intrapress_location` | Boxes of the form that are hidden |
| `meta-box-order_intrapress_location` | Order of the boxes |
| `screen_layout_intrapress_location` | Columns of the form |
| `edit_intrapress_news_per_page` | News per page |
| `manageedit-intrapress_newscolumnshidden` | Columns of the list of news that are hidden |
| `closedpostboxes_intrapress_news` | Boxes of the form that are closed |
| `metaboxhidden_intrapress_news` | Boxes of the form that are hidden |
| `meta-box-order_intrapress_news` | Order of the boxes |
| `screen_layout_intrapress_news` | Columns of the form |
| `edit_intrapress_page_per_page` | Info pages per page |
| `manageedit-intrapress_pagecolumnshidden` | Columns of the list of info pages that are hidden |
| `closedpostboxes_intrapress_page` | Boxes of the form that are closed |
| `metaboxhidden_intrapress_page` | Boxes of the form that are hidden |
| `meta-box-order_intrapress_page` | Order of the boxes |
| `screen_layout_intrapress_page` | Columns of the form |
| `edit_intrapress_region_per_page` | Regions per page |
| `manageedit-intrapress_regioncolumnshidden` | Columns of the list of regions that are hidden |
| `edit_intrapress_department_per_page` | Departments per page |
| `manageedit-intrapress_departmentcolumnshidden` | Columns of the list of departments that are hidden |
| `edit_intrapress_position_per_page` | Positions per page |
| `manageedit-intrapress_positioncolumnshidden` | Columns of the list of positions that are hidden |
| `edit_intrapress_channel_per_page` | Channels per page |
| `manageedit-intrapress_channelcolumnshidden` | Columns of the list of channels that are hidden |

## Life of the data

| Event | What happens | Counterpart in WordPress |
| --- | --- | --- |
| Activation | The tables of the current site are created. | `register_activation_hook()`, `dbDelta()` |
| Activation for a network | The same on the main site. Every other site follows on its own next request, so that the size of the network does not matter. | Sites are upgraded one by one (`wp-admin/network/upgrade.php`) |
| Update of the plugin | The next request of a site compares the versions and upgrades, without a new activation. | `db_version` and `$wp_db_version` |
| The table of the granted roles is new, or the plugin is activated while nobody is intranet administrator | Everybody with `manage_options` on the site becomes intranet administrator. If that fails or stops halfway, the upgrade is not done, and the next try appoints the others. | `populate_roles()` |
| Two requests at once | One takes a lock and upgrades, the other goes on. A lock whose request died is taken over after 15 minutes. | `WP_Upgrader::create_lock()` |
| `dbDelta()` fails | The version is not recorded. The next try comes after an hour, or at once with a new activation. | – |
| New site | It gets its tables at once if the plugin is active for the network. | `wp_initialize_site` |
| Deleted site | WordPress removes all members, the last intranet administrator included, and drops our tables together with its own. If the plugin was not loaded, because it is active on other sites only, the daily cleaning of any site with the plugin does it, once the database confirms that the site is gone. | `wpmu_drop_tables`, `wp_scheduled_delete` |
| Every day | Entries of the audit log whose time is over are deleted, 1,000 per statement. If 20 seconds are not enough, the next run comes a minute later. | `wp_scheduled_delete` |
| A location is deleted | Refused while an assignment or a granted role refers to it, also one that is over, a department exists there, or a content is meant for it or written in its name. Otherwise WordPress deletes fields and revisions with it. | `pre_delete_post` |
| An account is deleted, or on a network leaves the site | Refused for the last intranet administrator. Otherwise its assignments and granted roles are deleted with it, whoever inherits the contents. What was missed, for example while the plugin was off, is made up for once a day. | `wp_delete_user()` deletes the user meta |
| A location or the site gets another time zone | The days of the assignments and granted roles stay, and their moments are worked out again; once a day as well, in case a country changes its clocks. | – |
| A department or position is deleted | Refused while an assignment or a granted role refers to it, a department is below it, or a content is meant for it or written in its name. Otherwise WordPress deletes the fields with it. | `map_meta_cap`, `pre_delete_term` |
| A region is deleted | Refused while a content is meant for it. Otherwise the regions below it move up. | `pre_delete_term`, `wp_delete_term()` |
| A content is deleted | WordPress deletes its rules with it. | `wp_delete_object_term_relationships()` |
| Every day | Locations that are in the Trash for 30 days and in use stay there; WordPress deletes the others. | `wp_scheduled_delete` |
| Deactivation | Nothing is deleted. The daily events of the site end; on a network that is the main site, and on the others they do nothing. | `wp_clear_scheduled_hook()` |
| Deleting the plugin | Everything but the daily events stays, unless the site chose otherwise with `intrapress_delete_data_on_uninstall`. On a network each site decides for itself, and the user meta goes once no site keeps its data. | `uninstall.php` |

Until a site has chosen under **Settings > IntraPress**, its data survives the plugin. Only who may delete plugins
can choose: on a network its administrators, for each site. The REST API leaves the setting out, because
`/wp/v2/settings` asks for `manage_options` only. `wp option update intrapress_delete_data_on_uninstall 1` does the
same as the box.

### Changing a table

1. Change the definition in `includes/database/class-schema.php` and raise `Schema::VERSION`.
2. Add the new definitions to `tests/fixtures/schema.php`. Never change an older entry.
3. `dbDelta()` adds tables, columns and keys. It does not remove or rename any, and does not change
   rows; that needs a statement of its own in `Installer::upgrade()` that can be repeated, because
   two requests that take over the same dead lock can both run it.
