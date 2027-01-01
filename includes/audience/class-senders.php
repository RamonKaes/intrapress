<?php
/**
 * Senders of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Assignments\Labels;
use IntraPress\Database\Lookup;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Knows in whose name a content is written: an area, such as a department or human resources, and not the person who typed it.
 *
 * Who may write in whose name, and to whom, is decided by `Permissions\Publishing`, and `Editor` writes it. The sender is a term of a hidden taxonomy, as the audience is, since the condition for a list of contents needs it.
 *
 * A content has one sender. If other code gave it several, a right is needed for each of them.
 *
 * @since 0.1.0
 */
final class Senders {

	/**
	 * Name of the taxonomy. A content type that has a sender names it in `taxonomies` when it is registered.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const TAXONOMY = 'intrapress_sender';

	/**
	 * Keys of senders that are known and are no committee, as `Rule::OPEN_KEYS`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const OPEN_KEYS = '^(organization|human_resources|location-[1-9][0-9]{0,17}|department-[1-9][0-9]{0,17}(-location-[1-9][0-9]{0,17})?)$';

	/**
	 * Returns the content types that have a sender.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> Names of post types.
	 */
	public static function types(): array {
		return Term_Store::types( self::TAXONOMY );
	}

	/**
	 * Returns a text about the sender in the words of a content type. News are written in the name of an area, a page belongs to one.
	 *
	 * A type says its own words in the `labels` it is registered with, by the names below with `intrapress_` in front.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @param string $name Name of the text.
	 * @return string
	 *
	 * @phpstan-param 'sender'|'sender_and_audience'|'sender_field'|'sender_is'|'sender_help'|'sender_missing'|'sender_kept' $name
	 */
	public static function label( string $type, string $name ): string {
		$labels = get_object_vars( (object) ( get_post_type_object( $type )->labels ?? null ) );
		$own    = $labels[ "intrapress_$name" ] ?? null;

		return is_string( $own ) ? $own : match ( $name ) {
			'sender'              => __( 'Sender', 'intrapress' ),
			'sender_and_audience' => __( 'Sender and audience', 'intrapress' ),
			'sender_field'        => __( 'Written in the name of', 'intrapress' ),
			/* translators: %s: name of the area in whose name a content is written. */
			'sender_is'           => __( 'Written in the name of: %s', 'intrapress' ),
			'sender_help'         => __( 'Everybody who gets it reads this name above it.', 'intrapress' ),
			'sender_missing'      => __( 'Choose in whose name you write before you publish.', 'intrapress' ),
			/* translators: %s: reason, a whole sentence. */
			'sender_kept'         => __( 'Sender and audience were not changed. %s', 'intrapress' ),
		};
	}

	/**
	 * Returns the key of a sender. It is stored and never changes its form.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $sender Area.
	 * @return string Empty for a person, who is no sender.
	 */
	public static function key( Scope $sender ): string {
		return match ( $sender->type ) {
			Scope_Type::Organization, Scope_Type::Human_Resources => $sender->type->value,
			Scope_Type::Location   => "location-$sender->location_id",
			Scope_Type::Department => "department-$sender->id",
			Scope_Type::Team       => "department-$sender->id-location-$sender->location_id",
			Scope_Type::Committee  => "committee-$sender->id",
			Scope_Type::Person     => '',
		};
	}

	/**
	 * Returns the sender with a key.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return Scope|null Null if this version does not know it. Nobody has a right for such a sender.
	 */
	public static function from_key( string $key ): ?Scope {
		if ( Scope_Type::Organization->value === $key ) {
			return Scope::organization();
		}
		if ( Scope_Type::Human_Resources->value === $key ) {
			return Scope::human_resources();
		}
		if ( 1 !== preg_match( '/^(?:committee-(?<committee>\d+)|department-(?<department>\d+)(?:-location-(?<at>\d+))?|location-(?<location>\d+))$/D', $key, $found, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		$sender = null !== $found['committee'] ? Scope::committee( (int) $found['committee'] ) : Scope::of_place( (int) $found['department'], (int) ( $found['at'] ?? $found['location'] ) );

		// An ID with a zero in front, or one that is no ID, is not what this version writes.
		return self::key( $sender ) === $key && $sender->id + $sender->location_id > 0 && ! str_contains( $key, '-0' ) ? $sender : null;
	}

	/**
	 * Tells whether a sender is closed: a committee, or one this version does not know, since it could be one.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_closed( string $key ): bool {
		return self::from_key( $key )?->type->is_protected() ?? true;
	}

	/**
	 * Returns the sender of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id   ID of the content.
	 * @param bool $is_stored Whether to read it past the cache, for a question that is asked under the lock.
	 * @return Scope|WP_Error|null Null if it has none. An error if it has one this version does not know, or several, so that nobody takes that for none.
	 */
	public static function of( int $post_id, bool $is_stored = false ): Scope|WP_Error|null {
		$keys = $is_stored ? Term_Store::stored( $post_id, self::TAXONOMY ) : Term_Store::keys( $post_id, self::TAXONOMY );

		return $keys instanceof WP_Error ? $keys : self::from_keys( $keys );
	}

	/**
	 * Returns every sender a content has. One is the rule. Two are left if a request dies while one takes the place of the other, or if other code adds one. Whoever asks for a right asks for each of them.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]|WP_Error $keys Keys.
	 * @return list<Scope>|WP_Error An error if this version does not know one of them, since nobody has a right for that.
	 *
	 * @phpstan-param list<string>|WP_Error $keys
	 */
	public static function all( array|WP_Error $keys ): array|WP_Error {
		if ( $keys instanceof WP_Error ) {
			return $keys;
		}
		$senders = array_values( array_filter( array_map( array( self::class, 'from_key' ), $keys ) ) );

		return count( $senders ) === count( $keys ) ? $senders
			: new WP_Error( 'intrapress_sender_unclear', __( 'This content has a sender that this version does not know.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Returns the names of the senders if a content has several, so that somebody can choose one of them.
	 *
	 * Readers are not told them, and whoever may not change the content neither.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<string> None if it has one, or none, or one this version does not know.
	 */
	public static function several( int $post_id ): array {
		$senders = self::all( Term_Store::keys( $post_id, self::TAXONOMY ) );

		return $senders instanceof WP_Error || count( $senders ) < 2 || ! current_user_can( 'edit_post', $post_id ) ? array() : array_map( array( self::class, 'name' ), $senders );
	}

	/**
	 * Says what has to be done with a content that has several senders, for both editors.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $names Their names.
	 * @return string It is no HTML.
	 *
	 * @phpstan-param list<string> $names
	 */
	public static function advice( array $names ): string {
		/* translators: %s: names of areas, such as "Sales; IT". */
		return sprintf( __( 'Several areas are stored here: %s. Choose one. Before that, nobody can be added to the audience, and nobody can publish it.', 'intrapress' ), implode( '; ', $names ) );
	}

	/**
	 * Returns the sender of a content from the keys it has.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $keys Keys.
	 * @return Scope|WP_Error|null As `of()`.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public static function from_keys( array $keys ): Scope|WP_Error|null {
		$senders = self::all( $keys );
		if ( $senders instanceof WP_Error || count( $senders ) < 2 ) {
			return $senders instanceof WP_Error ? $senders : $senders[0] ?? null;
		}

		return new WP_Error( 'intrapress_sender_several', __( 'Several areas are stored for this content. Choose one of them first.', 'intrapress' ), array( 'status' => 409 ) );
	}

	/**
	 * Returns the name of a sender, as it stands above a content. Everybody who sees the content reads it, so it has the names of the area and nothing about its rights.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope|null $sender Area, or null for one this version does not know.
	 * @return string
	 */
	public static function name( ?Scope $sender ): string {
		return match ( $sender?->type ) {
			Scope_Type::Location   => Labels::location( $sender->location_id ),
			Scope_Type::Department => Labels::department( $sender->id ),
			Scope_Type::Organization => __( 'Organization', 'intrapress' ),
			default                => Labels::area( $sender ),
		};
	}

	/**
	 * Checks a sender before it is stored: the right for it and for the one the content had, each with everybody the content is meant for, then whether it exists and is offered for new contents. In this order, so that nobody learns what there is where they have no right.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope                                     $sender Sender.
	 * @param string[]                                  $before Keys the content has.
	 * @param Scope[]|WP_Error                          $areas  Areas the content is meant for. An error is told only to whoever may write in the name of the senders.
	 * @param (callable(Scope, list<Scope>): bool)|null $may    Whether whoever wants it may write in the name of an area to all of these areas, or null for a change by the system.
	 * @param Scope[]|WP_Error|null                     $after  Areas it is meant for afterwards, if the audience is changed as well. The new sender is asked for these, the old one for those before.
	 * @return WP_Error|null Null if it is possible.
	 *
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<Scope>|WP_Error $areas
	 * @phpstan-param list<Scope>|WP_Error|null $after
	 */
	public static function check( Scope $sender, array $before, array|WP_Error $areas, ?callable $may, array|WP_Error|null $after = null ): ?WP_Error {
		return self::check_right( $sender, $before, $areas, $after ?? $areas, $may ) ?? self::check_type( $sender )
			?? ( $sender->is_in_department() ? self::check_department( $sender->id ) : null )
			?? ( $sender->location_id > 0 ? self::check_location( $sender->location_id ) : null );
	}

	/**
	 * Checks the right for the sender a content had and for the new one. Nobody has it for one this version does not know.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope                                     $sender New sender.
	 * @param string[]                                  $before Keys the content has.
	 * @param Scope[]|WP_Error                          $areas  Areas the content is meant for.
	 * @param Scope[]|WP_Error                          $after  Areas it is meant for afterwards.
	 * @param (callable(Scope, list<Scope>): bool)|null $may    Whether whoever wants it may write in the name of an area to all of these areas.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<Scope>|WP_Error $areas
	 * @phpstan-param list<Scope>|WP_Error $after
	 */
	private static function check_right( Scope $sender, array $before, array|WP_Error $areas, array|WP_Error $after, ?callable $may ): ?WP_Error {
		if ( null === $may ) {
			return null;
		}
		$old = array();
		foreach ( array( ...array_map( array( self::class, 'from_key' ), $before ), $sender ) as $scope ) {
			if ( null === $scope || ! $may( $scope, array() ) ) {
				return self::refuse( __( 'You are not allowed to write in the name of this area.', 'intrapress' ), rest_authorization_required_code() );
			}
			$old[] = $scope;
		}
		if ( $areas instanceof WP_Error ) {
			return $areas;
		}
		if ( $after instanceof WP_Error ) {
			return $after;
		}
		array_pop( $old );
		foreach ( array( array( $sender, $after ), ...array_map( static fn ( Scope $scope ): array => array( $scope, $areas ), $old ) ) as list( $scope, $reached ) ) {
			if ( array() !== $reached && ! $may( $scope, $reached ) ) {
				return self::refuse( __( 'You are not allowed to write to everybody this content is meant for in the name of this area.', 'intrapress' ), rest_authorization_required_code() );
			}
		}

		return null;
	}

	/**
	 * Checks that the kind of area can be a sender.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $sender Sender.
	 * @return WP_Error|null
	 */
	private static function check_type( Scope $sender ): ?WP_Error {
		return match ( $sender->type ) {
			Scope_Type::Committee => self::refuse( __( 'There are no committees yet.', 'intrapress' ) ),
			Scope_Type::Person    => self::refuse( __( 'A person cannot be the sender. Choose the area in whose name you write.', 'intrapress' ) ),
			default               => null,
		};
	}

	/**
	 * Checks that a department exists and is not archived.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID.
	 * @return WP_Error|null
	 */
	private static function check_department( int $department_id ): ?WP_Error {
		return match ( Lookup::has_term( $department_id, Departments::NAME ) ) {
			null  => Audiences::unreadable(),
			false => self::refuse( __( 'The department does not exist.', 'intrapress' ) ),
			true  => Archive::has( $department_id ) ? self::refuse( __( 'The department is archived, so no new content can be written in its name.', 'intrapress' ) ) : null,
		};
	}

	/**
	 * Checks that a location exists and is active.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID.
	 * @return WP_Error|null
	 */
	private static function check_location( int $location_id ): ?WP_Error {
		return match ( Lookup::location_status( $location_id ) ) {
			null      => Audiences::unreadable(),
			''        => self::refuse( __( 'The location does not exist.', 'intrapress' ) ),
			'publish' => null,
			default   => self::refuse( __( 'The location is a draft or in the Trash. No new content can be written in its name until it is active.', 'intrapress' ) ),
		};
	}

	/**
	 * Returns a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason, a whole sentence.
	 * @param int    $status Status of the REST API.
	 * @return WP_Error
	 */
	public static function refuse( string $reason, int $status = 400 ): WP_Error {
		return new WP_Error(
			'intrapress_sender_refused',
			$reason,
			array(
				'status' => $status,
				'params' => array( 'sender' => $reason ),
			)
		);
	}

	/**
	 * Returns the departments or locations in whose name a content is written, contents in the Trash included. For whoever wants to delete one of them.
	 *
	 * @since 0.1.0
	 *
	 * @param string $part `department` or `location`.
	 * @return list<int>|null IDs. Null if the database did not answer.
	 */
	public static function named( string $part ): ?array {
		$keys = Term_Store::used( self::TAXONOMY, "%$part-%" );
		if ( null === $keys ) {
			return null;
		}
		$ids = array_map(
			static function ( string $key ) use ( $part ): int {
				$sender = self::from_key( $key );

				return match ( true ) {
					null === $sender     => 0,
					'location' === $part => $sender->location_id,
					default              => $sender->is_in_department() ? $sender->id : 0,
				};
			},
			$keys
		);

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Tells whether any content is written in the name of a department or location, or of a department there.
	 *
	 * @since 0.1.0
	 *
	 * @param string $part `department` or `location`.
	 * @param int    $id   ID.
	 * @return bool|null Null if the database did not answer. That is no proof that none is.
	 */
	public static function have( string $part, int $id ): ?bool {
		$found = self::named( $part );

		return null === $found ? null : in_array( $id, $found, true );
	}
}
