<?php
/**
 * Measures who sees which contents and who belongs to them, with the classes of the plugin and the queries of WordPress.
 *
 * Call: `npm run measure:audiences -- 50000`
 *
 * The number is that of the contents, 50000 if there is none. It takes about ten minutes. Method and results stand in
 * docs/data-model.md. It works in tables with a prefix of its own in the database of the development site, which it creates and
 * drops; the site itself is not touched.
 *
 * @package IntraPress
 */

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Breadcrumbs;
use IntraPress\Info_Pages\Navigation;
use IntraPress\Info_Pages\Page_Areas;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Measure\Area_Pages;
use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\Rows;
use IntraPress\Tests\Measure\Stock;
use IntraPress\Visibility\Reader;
use IntraPress\Visibility\Tree;

foreach ( array( 'bench', 'stock', 'rows', 'area-pages' ) as $intrapress_file ) {
	require_once __DIR__ . "/class-$intrapress_file.php";
}

( static function ( int $size ): void {
	global $wpdb;
	// The reference holds the whole organization in memory.
	add_filter( 'admin_memory_limit', static fn (): string => '1G' );
	wp_raise_memory_limit();
	Bench::open();
	update_option( Options::DB_VERSION, Schema::VERSION );
	update_option( Options::AUDIENCE_REGIONS, '1' );
	update_option( Options::MODULE_INFO_PAGES, '1' );
	// The documents are of a module of their own, as info pages are.
	foreach ( array( 'measure_news' => 'news', 'measure_document' => 'info_pages' ) as $type => $module ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		register_post_type(
			$type,
			array(
				'taxonomies'        => Term_Store::names(),
				'intrapress_module' => $module,
			)
		);
	}

	$stock = new Stock();
	// WordPress asks for those who belong to a content now, so the reference does as well.
	$now   = time();
	$today = gmdate( 'Y-m-d H:i:s', $now );

	// The departments keep their numbers as terms. Positions and locations get others, since a term and a post can have the same ID as well.
	$slugs = static fn ( string $name, int $count ): array => array_map( static fn ( int $id ): array => array( 0, "$name-$id" ), range( 1, $count ) );
	Rows::relate( Departments::NAME, $slugs( 'department', Stock::DEPARTMENTS ) );
	Rows::relate( Positions::NAME, $slugs( 'position', Stock::POSITIONS ) );
	foreach ( $stock->parents as $id => $parent ) {
		$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $parent ), array( 'term_id' => $id ) );
	}
	$position = static fn ( int $id ): int => 0 === $id ? 0 : Stock::DEPARTMENTS + $id;
	$place    = static fn ( int $id ): int => 0 === $id ? 0 : 1000000 + $id;
	// Five regions with ten locations each.
	$region    = static fn ( int $location ): int => intdiv( $location - 1, 10 );
	Rows::relate( Post_Type::REGION, array_map( static fn ( int $id ): array => array( $place( $id ), "region-{$region( $id )}" ), range( 1, Stock::LOCATIONS ) ) );
	$region_id = static fn ( int $location ): int => Stock::DEPARTMENTS + Stock::POSITIONS + 1 + $region( $location );

	$users = array();
	$extra = array();
	$rows  = array();
	for ( $person = 1; $person <= Stock::PEOPLE; $person++ ) {
		$users[] = array( $person, "person$person", "person$person@example.org", "person$person", "Name $person", '2020-01-01 00:00:00' );
		$extra[] = array( $person, $wpdb->get_blog_prefix() . 'capabilities', 'a:1:{s:10:"subscriber";b:1;}' );
		for ( $field = 1; $field <= 15; $field++ ) {
			$extra[] = array( $person, "field_$field", 'value' );
		}
		foreach ( $stock->assignments[ $person ] as list( $department, $location, $task, $start, $end ) ) {
			$rows[] = array( $person, $department, $place( $location ), $position( $task ), substr( $start, 0, 10 ), null === $end ? null : gmdate( 'Y-m-d', strtotime( "$end UTC" ) - 1 ), $start, $end );
		}
	}
	Rows::insert( $wpdb->users, 'ID,user_login,user_email,user_nicename,display_name,user_registered', $users );
	Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $extra );
	// Human resources, somebody who wrote every tenth content, the head of the largest division, and an administrator. 200 others wrote the rest.
	list( $hr, $writer, $head, $administrator ) = array( Stock::PEOPLE - 3, Stock::PEOPLE - 2, Stock::PEOPLE - 1, Stock::PEOPLE );
	$sizes                                      = array_map( static fn ( int $department ): int => count( $stock->with_descendants( $department ) ), range( 1, 20 ) );
	$division                                   = 1 + (int) array_search( max( $sizes ), $sizes, true );
	$below                                      = $stock->with_descendants( $division );
	Rows::insert( Schema::table( 'grants' ), 'user_id,role,scope,scope_id,location_id,first_day,starts_at', array( array( $hr, 'human_resources', 'organization', 0, 0, '2020-01-01', '2020-01-01 00:00:00' ), array( $head, 'head_of_department', 'department', $division, 0, '2020-01-01', '2020-01-01 00:00:00' ), array( $administrator, Roles::ADMINISTRATOR, 'organization', 0, 0, '2020-01-01', '2020-01-01 00:00:00' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line for each.
	Rows::insert( Schema::table( 'assignments' ), 'user_id,department_id,location_id,position_id,first_day,last_day,starts_at,ends_at', $rows );

	// Of the rules one in five leaves the sub-departments out, and one in five with a location has its region instead. Nobody is in a committee yet.
	// One content in forty is written in the name of human resources, every other one in that of the area it is for first.
	$rules   = array();
	$pairs   = array();
	$senders = array();
	foreach ( $stock->grow( $size ) as $content ) {
		list( $department, $location, , $committee ) = $stock->rules[ $content ][0];
		$senders[ $content ]                         = match ( true ) {
			7 === $content % 40 => Scope::human_resources(),
			$committee > 0      => Scope::committee( $committee ),
			$department > 0     => Scope::of_place( $department, $place( $location ) ),
			default             => 0 === $location ? Scope::organization() : Scope::location( $place( $location ) ),
		};
		foreach ( $stock->rules[ $content ] as $index => list( $department, $location, $task, $committee ) ) {
			$case = ( $content + $index ) % 5;
			$rule = match ( true ) {
				$committee > 0                          => Rule::committee( $committee ),
				0 === $department + $location + $task   => Rule::organization(),
				default                                 => Rule::place( $department, 1 === $case ? 0 : $place( $location ), 1 === $case && $location > 0 ? $region_id( $location ) : 0, $position( $task ), 2 !== $case ),
			};
			$rules[ $content ][ $rule->key() ]  = array( $rule, $department, 2 !== $case, $location, 1 === $case, $task, $committee );
			$pairs[ "$content {$rule->key()}" ] = array( $content, $rule->key() );
		}
	}
	$text   = str_repeat( 'A sentence of an article on the intranet. ', 75 );
	$author = static fn ( int $content ): int => 0 === $content % 10 ? $writer : 1 + $content % 200;
	$posts  = static function () use ( $rules, $text, $author ): Generator {
		foreach ( array_keys( $rules ) as $content ) {
			list( $type, $status ) = Stock::kind( $content );
			$date                  = gmdate( 'Y-m-d H:i:s', 1500000000 + $content * 600 );
			yield array( $content, $author( $content ), $date, $date, $text, "Title $content", $status, "title-$content", $type, $date, $date, '', '', '', '' );
		}
	};
	Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', $posts() );
	foreach ( array_chunk( $pairs, 20000 ) as $part ) {
		Rows::relate( Audiences::TAXONOMY, $part );
	}
	Rows::relate( Senders::TAXONOMY, array_map( static fn ( int $content ): array => array( $content, Senders::key( $senders[ $content ] ) ), array_keys( $senders ) ) );
	$commented = static fn ( int $comment ): int => 1 + ( $comment * 7919 ) % $size;
	Rows::insert( $wpdb->comments, 'comment_ID,comment_post_ID,comment_author,comment_date,comment_date_gmt,comment_content,comment_approved,comment_type', array_map( static fn ( int $id ): array => array( $id, $commented( $id ), 'Name', gmdate( 'Y-m-d H:i:s', 1600000000 + $id * 60 ), gmdate( 'Y-m-d H:i:s', 1600000000 + $id * 60 ), 'A comment.', '1', 'comment' ), range( 1, 5000 ) ) );
	Bench::analyze();

	// The answer in plain PHP, without a class of the plugin.
	$belongs = static function ( int $person, array $rules ) use ( $stock, $region, $today ): bool {
		foreach ( $rules as list( , $department, $with_sub_departments, $location, $is_region, $task, $committee ) ) {
			if ( $committee > 0 ) {
				continue;
			}
			foreach ( $stock->assignments[ $person ] as list( $own_department, $own_location, $own_task, $start, $end ) ) {
				if ( $start <= $today && ( null === $end || $end > $today )
					&& ( 0 === $department || $department === $own_department || ( $with_sub_departments && in_array( $department, $stock->with_ancestors( $own_department ), true ) ) )
					&& ( 0 === $location || ( 0 === $own_location ? 0 !== $department : ( $is_region ? $region( $own_location ) === $region( $location ) : $own_location === $location ) ) )
					&& ( 0 === $task || $task === $own_task ) ) {
					return true;
				}
			}
		}
		return false;
	};

	// The division of the head reaches everything in it, whatever the inheritance, since none is switched off here.
	$is_seen = static function ( int $person, int $content ) use ( $rules, $senders, $belongs, $author, $below, $hr, $head, $administrator ): bool {
		$own       = $rules[ $content ];
		$sender    = $senders[ $content ];
		$is_public = 'publish' === Stock::kind( $content )[1];
		$is_open   = array() === array_filter( $own, static fn ( array $rule ): bool => $rule[6] > 0 );
		return ( $is_public && $belongs( $person, $own ) )
			|| ( $is_open && ( ! $sender->type->is_protected() && $author( $content ) === $person ) )
			|| ( $is_open && $administrator === $person && ( $is_public || ! $sender->type->is_protected() ) )
			|| ( $is_open && $hr === $person && $sender->equals( Scope::human_resources() ) )
			|| ( $head === $person && ( $is_public || in_array( $sender->id, $below, true ) ) && array() === array_filter( $own, static fn ( array $rule ): bool => ! in_array( $rule[1], $below, true ) ) );
	};
	$seen    = static function ( int $person, string $type, bool $is_published = true ) use ( $size, $is_seen ): array {
		$found = array();
		for ( $content = $size; $content > 0; $content-- ) {
			list( $own_type, $status ) = Stock::kind( $content );
			if ( $type === $own_type && ( ! $is_published || 'publish' === $status ) && $is_seen( $person, $content ) ) {
				$found[] = $content;
			}
		}
		return $found;
	};

	mt_srand( 7 );
	// Those who wrote nothing are most people.
	$persons  = array_map( static fn (): int => mt_rand( 201, Stock::PEOPLE - 4 ), range( 1, 110 ) );
	$contents = array_map( static fn (): int => mt_rand( 1, $size ), range( 1, 110 ) );
	$ordinary = array_slice( $persons, 0, 5 );

	$query = static function ( int $person, array $arguments ): array {
		// As in a request: nothing is known about anybody.
		Access::forget();
		wp_set_current_user( 0 );
		wp_set_current_user( $person );
		$found = new WP_Query(
			$arguments + array(
				'post_type'              => 'measure_news',
				'post_status'            => 'publish',
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array( $found->posts, (int) $found->found_posts );
	};
	$bench = new Bench();
	$ask   = static function ( string $question, array $people, array $arguments, Closure $answer ) use ( $bench, $query ): void {
		$right = array();
		foreach ( array_slice( $people, 0, 5 ) as $index => $person ) {
			$right[ $index ] = $answer( $person );
		}
		$bench->compare( $question, array( 'plugin' => static fn ( int $round ): array => $query( $people[ $round % count( $people ) ], $arguments ) ), $right );
	};
	$page  = static fn ( array $found, bool $is_counted = true, int $size = 10 ): array => array( array_slice( $found, 0, $size ), $is_counted ? count( $found ) : 0 );
	foreach ( array(
		'an employee'               => $persons,
		'somebody who wrote 10 %'   => array( $writer ),
		'somebody in HR'            => array( $hr ),
		'the head of a division'    => array( $head ),
		'an intranet administrator' => array( $administrator ),
	) as $who => $people ) {
		$ask( "Newest 10 news: $who", $people, array( 'no_found_rows' => true ), static fn ( int $person ): array => $page( $seen( $person, 'measure_news' ), false ) );
		$ask( "Page 1 of the news, counted: $who", $people, array(), static fn ( int $person ): array => $page( $seen( $person, 'measure_news' ) ) );
	}
	// Every role gives the same rights in both modules, so they share one condition. Here one of them is off, and then the rights differ.
	$defined = Roles::all();
	$roles   = new ReflectionProperty( Roles::class, 'roles' );
	$news    = static fn ( array $rights ): array => array_diff_key( $rights, array( 'info_pages' => true ) );
	foreach ( array( 'the other module is off', 'no right in the other module' ) as $index => $case ) {
		update_option( Options::MODULE_INFO_PAGES, (string) $index );
		$roles->setValue( null, 0 === $index ? $defined : array_map( static fn ( Role $role ): Role => new Role( $role->key, $role->scopes, $news( $role->rights ), $role->grants, $role->name, $news( $role->name_rights ) ), $defined ) );
		foreach ( array(
			'an employee'               => $persons,
			'somebody in HR'            => array( $hr ),
			'the head of a division'    => array( $head ),
			'an intranet administrator' => array( $administrator ),
		) as $who => $people ) {
			$ask( "Page 1 of the news, counted, $case: $who", $people, array(), static fn ( int $person ): array => $page( $seen( $person, 'measure_news' ) ) );
		}
	}
	$roles->setValue( null, $defined );
	$statuses = array( 'publish', 'future', 'draft', 'pending', 'private' );
	foreach ( array(
		'somebody who wrote 10 %'   => $writer,
		'somebody in HR'            => $hr,
		'the head of a division'    => $head,
		'an intranet administrator' => $administrator,
	) as $who => $person ) {
		$ask(
			"Admin list with drafts, counted: $who",
			array( $person ),
			array(
				'post_status'    => $statuses,
				'posts_per_page' => 20,
			),
			static fn ( int $person ): array => $page( $seen( $person, 'measure_news', false ), true, 20 )
		);
	}
	$ask(
		'Newest 10 news together with posts: an employee',
		$persons,
		array(
			'post_type'     => array( 'post', 'measure_news' ),
			'no_found_rows' => true,
		),
		static fn ( int $person ): array => $page( $seen( $person, 'measure_news' ), false )
	);
	$ask( 'Documents, counted: an employee', $persons, array( 'post_type' => 'measure_document' ), static fn ( int $person ): array => $page( $seen( $person, 'measure_document' ) ) );
	$ask( 'Search in titles and texts, counted: an employee', $persons, array( 's' => 'Title 4711' ), static fn ( int $person ): array => $page( array_values( array_filter( $seen( $person, 'measure_news' ), static fn ( int $content ): bool => str_contains( (string) $content, '4711' ) ) ) ) );
	$ask(
		'One content: an employee',
		$persons,
		array(
			'p'             => $contents[0],
			'post_type'     => array( 'measure_news', 'measure_document' ),
			'no_found_rows' => true,
		),
		static fn ( int $person ): array => array( 'publish' === Stock::kind( $contents[0] )[1] && $is_seen( $person, $contents[0] ) ? array( $contents[0] ) : array(), 0 )
	);
	$bench->compare(
		'May somebody read a content',
		array(
			'plugin' => static function ( int $round ) use ( $persons, $contents ): bool {
				Access::forget();
				return user_can( $persons[ $round ], 'read_post', $contents[ $round ] );
			},
		),
		array_map( static fn ( int $index ): bool => $is_seen( $persons[ $index ], $contents[ $index ] ), range( 0, 109 ) )
	);
	$as    = static function ( Closure $request ) use ( $persons ): Closure {
		return static function ( int $round ) use ( $persons, $request ): mixed {
			Access::forget();
			wp_set_current_user( $persons[ $round ] );
			return $request( $round );
		};
	};
	$count = $as( static fn (): int => (int) wp_count_posts( 'measure_news' )->publish );
	$next  = $as(
		static function ( int $round ) use ( $contents ): int {
			$GLOBALS['post'] = get_post( $contents[ $round ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on the page of a content.
			$next            = get_next_post();
			return $next instanceof WP_Post ? $next->ID : 0;
		}
	);
	// WordPress asks for this on every screen of somebody who may write.
	$comments = $as( static fn (): int => wp_count_comments()->approved );
	$newest   = $as( static fn (): array => array_map( 'intval', get_comments( array( 'number' => 5, 'fields' => 'ids', 'orderby' => 'comment_date_gmt' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
	$on_seen  = array_map( static fn ( int $person ): array => array_values( array_filter( range( 5000, 1 ), static fn ( int $comment ): bool => $is_seen( $person, $commented( $comment ) ) ) ), $ordinary );
	$bench->compare( 'Numbers by status: an employee', array( 'plugin' => $count ), array_map( static fn ( int $person ): int => count( $seen( $person, 'measure_news' ) ), $ordinary ) );
	$bench->compare( 'Number of comments, 5,000: an employee', array( 'plugin' => $comments ), array_map( 'count', $on_seen ) );
	$bench->compare( 'Newest 5 comments: an employee', array( 'plugin' => $newest ), array_map( static fn ( array $ids ): array => array_slice( $ids, 0, 5 ), $on_seen ) );
	$bench->compare(
		'The next content: an employee',
		array( 'plugin' => $next ),
		array_map(
			static function ( int $index ) use ( $persons, $contents, $seen ): int {
				$later = array_filter( $seen( $persons[ $index ], Stock::kind( $contents[ $index ] )[0] ), static fn ( int $content ): bool => $content > $contents[ $index ] );
				return array() === $later ? 0 : min( $later );
			},
			range( 0, 4 )
		)
	);
	$bench->compare(
		'What somebody sees, which is part of all of these',
		array(
			'plugin' => static function ( int $round ) use ( $persons, $now ): int {
				Access::forget();
				return strlen( Reader::of( $persons[ $round ], $now )->where( $GLOBALS['wpdb']->posts, array( 'measure_news' ) ) );
			},
		),
		array()
	);

	// The documents stand below each other in groups of a hundred: five below each, and in every fifth group in chains of ten.
	register_post_type(
		'measure_document',
		array(
			'hierarchical'      => true,
			'show_ui'           => true,
			'taxonomies'        => Term_Store::names(),
			'intrapress_module' => 'info_pages',
		)
	);
	$documents = array_values( array_filter( range( 1, $size ), static fn ( int $content ): bool => 'measure_document' === Stock::kind( $content )[0] ) );
	$above     = array();
	foreach ( $documents as $index => $document ) {
		$rank               = $index % 100;
		$is_chain           = 0 === intdiv( $index, 100 ) % 5 && $rank % 10 > 0;
		$above[ $document ] = $is_chain ? $documents[ $index - 1 ] : ( 0 === $rank ? 0 : $documents[ $index - $rank + intdiv( $rank - 1, 5 ) ] );
	}
	foreach ( array_chunk( $above, 1000, true ) as $part ) {
		$wpdb->query( "UPDATE $wpdb->posts SET post_parent = CASE ID " . implode( ' ', array_map( static fn ( int $id, int $other ): string => "WHEN $id THEN $other", array_keys( $part ), $part ) ) . ' END WHERE ID IN ( ' . implode( ',', array_keys( $part ) ) . ' )' );
	}
	Bench::analyze();
	$shown  = static function ( int $person, int $document ) use ( $above, $is_seen ): int {
		do {
			$document = $above[ $document ];
		} while ( $document > 0 && ! $is_seen( $person, $document ) );
		return $document;
	};
	$tree   = static fn ( int $person ): array => array_map( static fn ( int $document ): int => $shown( $person, $document ), array_combine( $seen( $person, 'measure_document' ), $seen( $person, 'measure_document' ) ) );
	$titles = static function ( array $found ): array {
		// WordPress sorts the titles as text.
		uksort( $found, static fn ( int $one, int $other ): int => strcmp( "$one", "$other" ) );
		return $found;
	};
	foreach ( array(
		'an employee'               => $persons,
		'an intranet administrator' => array( $administrator ),
	) as $who => $people ) {
		$places = array_map( static fn ( int $person ): array => $tree( $person ), array_slice( $people, 0, 5 ) );
		// One with something below it for each of the first five, the others ask for those of all.
		$asked = array_map( static fn ( array $found ): int => (int) max( $found ), $places );
		$bench->compare(
			"Documents below a document, counted: $who",
			array( 'plugin' => static fn ( int $round ): array => $query( $people[ $round % count( $people ) ], array( 'post_type' => 'measure_document', 'post_parent' => $asked[ $round % count( $asked ) ] ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
			array_map( static fn ( int $index ): array => $page( array_keys( $places[ $index ], $asked[ $index ], true ) ), array_keys( $places ) )
		);
		$bench->compare(
			"Documents at the top, counted: $who",
			array( 'plugin' => static fn ( int $round ): array => $query( $people[ $round % count( $people ) ], array( 'post_type' => 'measure_document', 'post_parent' => 0 ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
			array_map( static fn ( array $found ): array => $page( array_keys( $found, 0, true ) ), $places )
		);
		$bench->compare(
			"All documents with what is above them: $who",
			array(
				'plugin' => static function ( int $round ) use ( $people, $query ): array {
					$found = $query( $people[ $round % count( $people ) ], array( 'post_type' => 'measure_document', 'posts_per_page' => -1, 'fields' => 'id=>parent', 'orderby' => 'title', 'order' => 'ASC' ) )[0]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
					return array_map( 'intval', array_column( $found, 'post_parent', 'ID' ) );
				},
			),
			array_map( $titles, $places )
		);
	}
	$deep = array_values( array_filter( $documents, static fn ( int $document ): bool => 'publish' === Stock::kind( $document )[1] && $is_seen( $administrator, $document ) && $above[ $document ] > 0 ) );
	$way  = static function ( int $person, int $document ) use ( $shown ): array {
		$found = array();
		for ( $next = $shown( $person, $document ); $next > 0; $next = $shown( $person, $next ) ) {
			$found[] = $next;
		}
		return $found;
	};
	$bench->compare( 'All that is above a document: an employee', array( 'plugin' => $as( static fn ( int $round ): array => Tree::all_above( get_post( $deep[ ( 9 + $round * 100 ) % count( $deep ) ] ) ) ) ), array_map( static fn ( int $index ): array => $way( $persons[ $index ], $deep[ ( 9 + $index * 100 ) % count( $deep ) ] ), range( 0, 4 ) ) );
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	// The list writes the address of the screen into its links.
	$_SERVER['HTTP_HOST'] = 'localhost';
	// WP-CLI takes the query of the list for one of a page of a site that is not installed, and stops.
	remove_all_filters( 'nocache_headers' );
	$table = static function () use ( $administrator ): array {
		Access::forget();
		wp_set_current_user( $administrator );
		$GLOBALS['hook_suffix'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on the screen.
		$GLOBALS['typenow']     = 'measure_document'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on the screen.
		$_GET                   = array( 'post_type' => 'measure_document' );
		$_REQUEST               = $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- As in a request.
		set_current_screen( 'edit-measure_document' );
		$list = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-measure_document' ) );
		$list->prepare_items();
		ob_start();
		$list->display();
		preg_match_all( '/<tr id="post-(\d+)" class="[^"]*? level-(\d+)/', (string) ob_get_clean(), $lines, PREG_SET_ORDER );
		return array_map( static fn ( array $line ): array => array( (int) $line[1], (int) $line[2] ), $lines );
	};
	$walk  = static function ( array $found, int $top, int $level ) use ( &$walk ): array {
		$lines = array();
		foreach ( array_keys( $found, $top, true ) as $document ) {
			$lines = array( ...$lines, array( $document, $level ), ...$walk( $found, $document, $level + 1 ) );
			// A page has 20 of them.
			if ( count( $lines ) >= 20 ) {
				break;
			}
		}
		return array_slice( $lines, 0, 20 );
	};
	$all   = $seen( $administrator, 'measure_document', false );
	$bench->compare( 'Admin list of documents, page 1: an intranet administrator', array( 'plugin' => $table ), array_fill( 0, 5, $walk( $titles( array_map( static fn ( int $document ): int => $shown( $administrator, $document ), array_combine( $all, $all ) ) ), 0, 0 ) ) );

	// What WordPress needs by itself: without an audience the plugin does nothing.
	foreach ( array( 'measure_news', 'measure_document' ) as $type ) {
		unregister_taxonomy_for_object_type( Audiences::TAXONOMY, $type );
	}
	foreach ( array(
		'Newest 10 news'                      => array( 'no_found_rows' => true ),
		'Page 1 of the news, counted'         => array(),
		'Search in titles and texts, counted' => array( 's' => 'Title 4711' ),
	) as $question => $arguments ) {
		$bench->compare( "$question: WordPress without an audience", array( 'WordPress' => static fn ( int $round ): array => $query( $persons[ $round ], $arguments ) ), array() );
	}
	$bench->compare( 'Admin list of documents, page 1: WordPress without an audience', array( 'WordPress' => $table ), array() );
	foreach ( array(
		'Documents below a document, counted'   => array( 'post_parent' => $asked[0] ),
		'Documents at the top, counted'         => array( 'post_parent' => 0 ),
		'All documents with what is above them' => array( 'posts_per_page' => -1, 'fields' => 'id=>parent', 'orderby' => 'title' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
	) as $question => $arguments ) {
		$bench->compare( "$question: WordPress without an audience", array( 'WordPress' => static fn ( int $round ): int => count( $query( $persons[ $round ], $arguments + array( 'post_type' => 'measure_document' ) )[0] ) ), array() );
	}
	foreach ( array(
		'Numbers by status'         => $count,
		'Number of comments, 5,000' => $comments,
		'Newest 5 comments'         => $newest,
		'The next content'          => $next,
	) as $question => $request ) {
		$bench->compare( "$question: WordPress without an audience", array( 'WordPress' => $request ), array() );
	}
	foreach ( array( 'measure_news', 'measure_document' ) as $type ) {
		register_taxonomy_for_object_type( Audiences::TAXONOMY, $type );
	}

	// The documents are info pages from here on, with a tree in each area.
	Info_Pages::register_type();
	// Their lists name the locations. WordPress would ask again and again for one that is not there.
	Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', array_map( static fn ( int $id ): array => array( $place( $id ), 1, $today, $today, '', "Location $id", 'publish', "location-$id", Post_Type::NAME, $today, $today, '', '', '', '' ), range( 1, Stock::LOCATIONS ) ) );
	$pages = new Area_Pages( $documents, $senders, $is_seen );
	$by    = static function ( array $people, Closure $request ): Closure {
		return static function ( int $round ) use ( $people, $request ): mixed {
			$person = $people[ $round % count( $people ) ];
			Access::forget();
			wp_set_current_user( 0 );
			wp_set_current_user( $person );
			return $request( $person );
		};
	};
	$ids   = static function ( string $html ): array {
		preg_match_all( '/page-item-(\d+)/', $html, $found );
		return array_map( 'intval', $found[1] );
	};
	foreach ( array(
		'an employee'               => $ordinary,
		'an intranet administrator' => array( $administrator ),
	) as $who => $people ) {
		foreach ( array_keys( Area_Pages::SIZES ) as $location ) {
			$key  = "location-$location";
			$size = count( $pages->outline( $administrator, $key ) );
			$at   = array_combine( $people, array_map( static fn ( int $person ): int => $pages->page( $person, $key ), $people ) );
			$bench->compare( "Navigation of an area with $size pages, next to one: $who", array( 'plugin' => $by( $people, static fn ( int $person ): array => $ids( Navigation::of( $key, false, $at[ $person ] )['list'] ) ) ), array_map( static fn ( int $person ): array => $pages->outline( $person, $key, $at[ $person ] ), $people ) );
			$bench->compare( "Navigation of an area with $size pages, all levels: $who", array( 'plugin' => $by( $people, static fn ( int $person ): array => $ids( Navigation::of( $key, true, $at[ $person ] )['list'] ) ) ), array_map( static fn ( int $person ): array => $pages->outline( $person, $key ), $people ) );
			$bench->compare( "Breadcrumbs in an area with $size pages: $who", array( 'plugin' => $by( $people, static fn ( int $person ): int => substr_count( Breadcrumbs::html( $at[ $person ] ), '<a ' ) ) ), array_map( static fn ( int $person ): int => 2 + count( $pages->way( $person, $key, $at[ $person ] ) ), $people ) );
			$bench->compare(
				"List of an area with $size pages, page 1, counted: $who",
				array(
					'plugin' => $by(
						$people,
						static function () use ( $key ): array {
							$GLOBALS['wp_the_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
							$GLOBALS['wp_query']     = $GLOBALS['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
							$found                   = $GLOBALS['wp_query']->query( array( 'post_type' => Info_Pages::NAME, Area_Page::VARIABLE => $key, 'posts_per_page' => 10 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
							return array( wp_list_pluck( $found, 'ID' ), (int) $GLOBALS['wp_query']->found_posts );
						}
					),
				),
				array_map( static fn ( int $person ): array => $page( $pages->outline( $person, $key ) ), $people )
			);
		}
		$GLOBALS['wp_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No area any more.
		$bench->compare(
			'The ' . number_format( count( $pages->areas( $administrator ) ) ) . ' areas with one of ' . number_format( count( $documents ) ) . " pages: $who",
			array(
				'plugin' => $by(
					$people,
					static function (): array {
						$keys = array_keys( Page_Areas::names() );
						sort( $keys );
						return $keys;
					}
				),
			),
			array_map( static fn ( int $person ): array => $pages->areas( $person ), $people )
		);
	}
	$wpdb->update( $wpdb->posts, array( 'post_type' => 'measure_document' ), array( 'post_type' => Info_Pages::NAME ) );

	$bench->compare(
		'Does somebody belong to a content, and why',
		array( 'plugin' => static fn ( int $round ): bool => array() !== Membership::reasons( $persons[ $round ], Audiences::of( $contents[ $round ] ), $now ) ),
		array_map( static fn ( int $index ): bool => $belongs( $persons[ $index ], $rules[ $contents[ $index ] ] ), range( 0, 109 ) )
	);
	$bench->compare(
		'How many people a content reaches',
		array( 'plugin' => static fn ( int $round ): int => Reach::count( Audiences::of( $contents[ $round ] ), $now ) ),
		array_map( static fn ( int $index ): int => count( array_filter( range( 1, Stock::PEOPLE ), static fn ( int $person ): bool => $belongs( $person, $rules[ $contents[ $index ] ] ) ) ), range( 0, 9 ) )
	);

	$times = array();
	for ( $count = 0; $count < 100; $count++ ) {
		wp_cache_flush();
		$start  = hrtime( true );
		$result = Editor::set( $contents[ $count ], array( Rule::organization() ) );
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$times[] = ( hrtime( true ) - $start ) / 1e6;
	}
	$bench->add( 'Change the audience of a content, with lock and log', 'plugin', $times );

	$bench->report( number_format( $size ) . ' contents, ' . number_format( count( $pairs ) ) . ' rules, ' . number_format( count( array_unique( array_column( $pairs, 1 ) ) ) ) . ' of them different, ' . number_format( count( array_unique( array_map( array( Senders::class, 'key' ), $senders ) ) ) ) . ' senders' );
	$bench->finish();
} )( array() === $args ? 50000 : (int) $args[0] );
