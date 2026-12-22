<?php
/**
 * Hreflang Translation Links
 *
 * Handles bidirectional translation linking between posts and automatic
 * hreflang meta tag output for SEO.
 *
 * @package   JPKCom_Simple_Lang
 * @since     1.1.0
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'ABSPATH' ) ) {
	exit;
}

/**
 * Get site default locale
 *
 * Returns the site's default locale, ignoring any temporary locale switches.
 * This is the locale set in Settings > General.
 *
 * @since 1.1.0
 *
 * @return string The site default locale (e.g., 'de_DE', 'en_US').
 */
function jpkcom_simplelang_get_site_default_locale(): string {
	$locale = get_option( 'WPLANG' );

	// If WPLANG is empty, WordPress defaults to en_US
	if ( empty( $locale ) ) {
		$locale = 'en_US';
	}

	return $locale;
}

/**
 * Get language name from locale
 *
 * Converts a locale code to a human-readable language name.
 *
 * @since 1.1.0
 *
 * @param string $locale The locale code (e.g., 'de_DE', 'fr_FR').
 * @return string The language name in native language.
 */
function jpkcom_simplelang_get_language_name( string $locale ): string {
	// Get available translations
	require_once ABSPATH . 'wp-admin/includes/translation-install.php';
	$translations = wp_get_available_translations();

	// Check if we have translation data
	if ( isset( $translations[ $locale ] ) ) {
		return $translations[ $locale ]['native_name'];
	}

	// Handle site default language
	if ( $locale === get_locale() ) {
		return __( 'Default (Site Language)', 'jpkcom-simple-lang' );
	}

	// Handle English
	if ( $locale === 'en_US' ) {
		return 'English (United States)';
	}

	// Fallback to locale code
	return $locale;
}

/**
 * Group posts by language
 *
 * Queries posts and groups them by their assigned language for display
 * in the translation links meta box.
 *
 * Only the post IDs come from WP_Query, so filters other plugins put on the
 * query keep working, while content and meta stay out of memory. The returned
 * objects carry ID, post_title, post_status and post_type only; every other
 * property has its default value.
 *
 * @since 1.1.0
 * @since 1.4.0 No longer loads the content and the meta of every post.
 *
 * @param array<string, mixed> $query_args WP_Query arguments.
 * @return array<string, array<int, WP_Post>> Posts grouped by locale.
 */
function jpkcom_simplelang_group_posts_by_language( array $query_args ): array {
	return jpkcom_simplelang_group_ids_by_language( jpkcom_simplelang_query_ids( $query_args ) );
}

/**
 * Run a post query that returns IDs only
 *
 * @since 1.4.0
 *
 * @param array<string, mixed> $query_args WP_Query arguments.
 * @return int[] Post IDs in query order.
 */
function jpkcom_simplelang_query_ids( array $query_args ): array {
	$query = new WP_Query(
		array_merge(
			$query_args,
			[
				'fields'              => 'ids',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			]
		)
	);

	return array_map( 'intval', $query->posts );
}

/**
 * Group post IDs by language
 *
 * Reads title, status and language in one joined query per 1,000 IDs. The meta
 * API is avoided on purpose: priming its cache loads every meta row of every
 * post, and without the cache it costs one query per post.
 *
 * @since 1.4.0
 *
 * @param int[] $post_ids Post IDs, in the order they should be listed.
 * @return array<string, array<int, WP_Post>> Posts grouped by locale.
 */
function jpkcom_simplelang_group_ids_by_language( array $post_ids ): array {
	global $wpdb;

	$rows = [];

	foreach ( array_chunk( array_unique( array_map( 'intval', $post_ids ) ), 1000 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, p.post_type, l.meta_value AS locale
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} l
					ON l.post_id = p.ID AND l.meta_key = '_jpkcom_simplelang_language'
				WHERE p.ID IN ( {$placeholders} )
				ORDER BY l.meta_id ASC",
				...$chunk
			)
		);

		foreach ( (array) $result as $row ) {
			// The first meta row counts, as in get_post_meta( ..., true ).
			$rows[ (int) $row->ID ] ??= $row;
		}
	}

	$grouped        = [];
	$default_locale = jpkcom_simplelang_get_site_default_locale();

	foreach ( $post_ids as $post_id ) {
		if ( ! isset( $rows[ $post_id ] ) ) {
			continue;
		}

		$row    = $rows[ $post_id ];
		$locale = empty( $row->locale ) ? $default_locale : (string) $row->locale;

		$grouped[ $locale ][] = new WP_Post(
			(object) [
				'ID'          => (int) $row->ID,
				'post_title'  => $row->post_title,
				'post_status' => $row->post_status,
				'post_type'   => $row->post_type,
			]
		);

		unset( $rows[ $post_id ] );
	}

	// Sort by locale code for consistent ordering
	ksort( $grouped );

	return $grouped;
}

/**
 * Validate translation links
 *
 * Ensures that translation links are valid and prevents duplicate languages.
 *
 * @since 1.1.0
 *
 * @param int   $post_id         The current post ID.
 * @param int[] $translation_ids Array of translation post IDs.
 * @return int[] Validated array of translation post IDs.
 */
function jpkcom_simplelang_validate_translations( int $post_id, array $translation_ids ): array {
	// Get current post's language
	$current_locale = get_post_meta( $post_id, '_jpkcom_simplelang_language', true );
	if ( empty( $current_locale ) ) {
		$current_locale = jpkcom_simplelang_get_site_default_locale();
	}

	// Track seen languages
	$seen_languages = [ $current_locale => true ];
	$valid_translations = [];

	foreach ( $translation_ids as $translation_id ) {
		// Get translation's language
		$locale = get_post_meta( $translation_id, '_jpkcom_simplelang_language', true );
		if ( empty( $locale ) ) {
			$locale = jpkcom_simplelang_get_site_default_locale();
		}

		// Skip if language already seen
		if ( isset( $seen_languages[ $locale ] ) ) {
			continue;
		}

		$seen_languages[ $locale ] = true;
		$valid_translations[] = $translation_id;
	}

	return $valid_translations;
}

/**
 * Get translation posts efficiently
 *
 * Fetches multiple posts in a single query to avoid N+1 query problems. Returns
 * published posts of viewable types, and never a post that was not asked for.
 *
 * @since 1.1.0
 *
 * @param int[] $post_ids Array of post IDs to fetch.
 * @return WP_Post[] Array of post objects.
 */
function jpkcom_simplelang_get_translation_posts( array $post_ids ): array {
	$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );

	if ( empty( $post_ids ) ) {
		return [];
	}

	/*
	 * The post types of the given posts, not 'any': 'any' leaves out every type
	 * registered with exclude_from_search, although such a type can be enabled
	 * in the settings and its posts can be linked.
	 */
	_prime_post_caches( $post_ids, false, false );

	$post_types = array_filter( array_unique( array_map( 'get_post_type', $post_ids ) ) );
	$post_types = array_values( array_filter( $post_types, 'is_post_type_viewable' ) );

	if ( empty( $post_types ) ) {
		return [];
	}

	/*
	 * ignore_sticky_posts: a query with only post__in counts as is_home on the
	 * front end, so WordPress would put every sticky post in front of the result.
	 */
	$query = new WP_Query(
		[
			'post__in'            => $post_ids,
			'post_type'           => $post_types,
			'post_status'         => 'publish',
			'posts_per_page'      => -1,
			'orderby'             => 'post__in',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		]
	);

	// Whatever a filter adds to the query: only the requested posts may come back.
	return array_values(
		array_filter(
			$query->posts,
			static fn( mixed $post ): bool => $post instanceof WP_Post && in_array( (int) $post->ID, $post_ids, true )
		)
	);
}

/**
 * Get the locale a post counts as in a translation set
 *
 * @since 1.4.0
 *
 * @param int $post_id Post ID.
 * @return string The post's own locale, or the site default.
 */
function jpkcom_simplelang_get_effective_locale( int $post_id ): string {
	$locale = get_post_meta( $post_id, '_jpkcom_simplelang_language', true );

	return empty( $locale ) ? jpkcom_simplelang_get_site_default_locale() : (string) $locale;
}

/**
 * Get the posts a post links to
 *
 * @since 1.4.0
 *
 * @param int $post_id Post ID.
 * @return int[] IDs of existing posts.
 */
function jpkcom_simplelang_get_linked_ids( int $post_id ): array {
	$ids = array_map( 'intval', (array) get_post_meta( $post_id, '_jpkcom_simplelang_translations', false ) );
	$ids = array_unique( array_diff( $ids, [ 0, $post_id ] ) );

	return array_values( array_filter( $ids, static fn( int $id ): bool => get_post( $id ) instanceof WP_Post ) );
}

/**
 * Get the posts that link to a post
 *
 * @since 1.4.0
 *
 * @param int $post_id Post ID.
 * @return int[] IDs of existing posts.
 */
function jpkcom_simplelang_get_linking_ids( int $post_id ): array {
	global $wpdb;

	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT m.post_id
			FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key = '_jpkcom_simplelang_translations' AND m.meta_value = %s
			ORDER BY m.post_id ASC",
			(string) $post_id
		)
	);

	return array_values( array_diff( array_map( 'intval', $ids ), [ $post_id ] ) );
}

/**
 * Get the translation set a post belongs to
 *
 * Follows mutual links only. A link in one direction does not make two posts a
 * set; see jpkcom_simplelang_resolve_translation_set() for what happens to it.
 *
 * A post that holds no language or was replaced is a member, but the walk ends
 * there: its old links may lead into another set.
 *
 * @since 1.4.0
 *
 * @param int   $post_id Post ID.
 * @param int[] $exclude Posts to treat as not being in the set.
 * @return int[] Members, the post itself first.
 */
function jpkcom_simplelang_get_translation_set( int $post_id, array $exclude = [] ): array {
	$ends = [];

	do {
		$set = [ $post_id ];

		// $set grows while it is walked.
		for ( $i = 0; $i < count( $set ); $i++ ) {
			if ( $i > 0 && ( in_array( $set[ $i ], $ends, true ) || ! jpkcom_simplelang_holds_language( $set[ $i ] ) ) ) {
				continue;
			}

			foreach ( jpkcom_simplelang_get_linked_ids( $set[ $i ] ) as $id ) {
				if (
					! in_array( $id, $set, true )
					&& ! in_array( $id, $exclude, true )
					&& in_array( $set[ $i ], jpkcom_simplelang_get_linked_ids( $id ), true )
				) {
					$set[] = $id;
				}
			}
		}

		$found = array_diff( jpkcom_simplelang_get_replaced( $set ), $ends, [ $post_id ] );
		$ends  = array_merge( $ends, $found );
	} while ( $found !== [] );

	return $set;
}

/**
 * Check whether a post holds its language in a translation set
 *
 * Only posts that can appear in the hreflang tags or are still being worked on
 * do. One in the trash or a private one stays linked, but never keeps another
 * post of the same language out.
 *
 * @since 1.4.0
 *
 * @param int $post_id Post ID.
 * @return bool Whether the post holds its language.
 */
function jpkcom_simplelang_holds_language( int $post_id ): bool {
	return in_array( get_post_status( $post_id ), jpkcom_simplelang_get_offered_statuses(), true );
}

/**
 * Check whether one of two posts links to the other
 *
 * @since 1.4.0
 *
 * @param int $a Post ID.
 * @param int $b Post ID.
 * @return bool Whether there is a link in at least one direction.
 */
function jpkcom_simplelang_are_linked( int $a, int $b ): bool {
	return in_array( $b, jpkcom_simplelang_get_linked_ids( $a ), true ) || in_array( $a, jpkcom_simplelang_get_linked_ids( $b ), true );
}

/**
 * Find the members of a set that were replaced by another post of their language
 *
 * A post in the trash or a private one that the user could not take out of the
 * set keeps its links, and its replacement is linked to everybody but to it. Two
 * posts of one language without a link between them are therefore the old and the
 * new one. As long as only one holds the language, that one counts. When the old
 * one comes back, the replacement wins: the other members linked to it later.
 *
 * @since 1.4.0
 *
 * @param int[] $members Members of a translation set.
 * @return int[] Replaced members.
 */
function jpkcom_simplelang_get_replaced( array $members ): array {
	$replaced = [];

	foreach ( $members as $old ) {
		foreach ( $members as $new ) {
			if (
				$old === $new
				|| jpkcom_simplelang_get_effective_locale( $old ) !== jpkcom_simplelang_get_effective_locale( $new )
				|| jpkcom_simplelang_are_linked( $old, $new )
			) {
				continue;
			}

			if ( jpkcom_simplelang_holds_language( $old ) !== jpkcom_simplelang_holds_language( $new ) ) {
				if ( ! jpkcom_simplelang_holds_language( $old ) ) {
					$replaced[] = $old;
				}

				continue;
			}

			foreach ( $members as $member ) {
				$order = array_flip( jpkcom_simplelang_get_linked_ids( $member ) );

				if ( isset( $order[ $old ], $order[ $new ] ) ) {
					if ( $order[ $old ] < $order[ $new ] ) {
						$replaced[] = $old;
					}

					break;
				}
			}
		}
	}

	return array_values( array_unique( $replaced ) );
}

/**
 * Decide which posts may leave the translation set of a post
 *
 * A post leaves only when the user may edit it and every remaining post that
 * links to it: taking it out changes the links of all of them. A replaced post
 * does not count; its links stay as they are.
 *
 * @since 1.4.0
 *
 * @param int                  $post_id  The post being saved.
 * @param int[]                $leaving  Posts that should leave the set.
 * @param callable(int): bool  $can_edit Whether the user may edit a post.
 * @return int[] Posts that may leave.
 */
function jpkcom_simplelang_get_removable( int $post_id, array $leaving, callable $can_edit ): array {
	$leaving = array_values( array_filter( $leaving, $can_edit ) );

	do {
		$refused = [];
		$members = jpkcom_simplelang_get_translation_set( $post_id, $leaving );

		foreach ( array_diff( $members, jpkcom_simplelang_get_replaced( $members ) ) as $member ) {
			if ( $member !== $post_id && ! $can_edit( $member ) ) {
				$refused = array_merge( $refused, array_intersect( $leaving, jpkcom_simplelang_get_linked_ids( $member ) ) );
			}
		}

		$leaving = array_values( array_diff( $leaving, $refused ) );
	} while ( $refused !== [] );

	return $leaving;
}

/**
 * Work out the translation set of a post after a save
 *
 * Rules, in this order:
 *
 * 1. An explicit removal wins, as far as the user may take the set apart.
 * 2. A set holds one post per language. When the saved post now has the language
 *    of another member, that member leaves; a new post whose language is taken
 *    is refused.
 * 3. Only posts for which jpkcom_simplelang_holds_language() is true take a
 *    language. Any other member gives way to a newly selected post: it leaves the
 *    set when the user may take it out, otherwise it stands aside. Its links stay
 *    as they are, and nobody is linked to it any more.
 * 4. A newly selected post brings its whole set along. If the two sets share a
 *    language, only the selected post changes over and the rest of its old set
 *    stays together - provided the user may edit the posts that lose a link.
 *    A user who may not edit any of them can add a post to one foreign set, but not
 *    connect two foreign sets through it, unless they are linked already.
 * 5. Links in one direction, which versions before 1.4.0 left behind, are
 *    completed when the languages allow it, and left alone otherwise.
 *
 * Reads only; jpkcom_simplelang_sync_translations() writes the result.
 *
 * @since 1.4.0
 *
 * @param int                 $post_id  The post being saved.
 * @param int[]               $selected Selected translations.
 * @param int[]               $removed  Translations that were explicitly removed.
 * @param callable(int): bool $can_edit Whether the user may edit a post.
 * @return array{set: int[], aside: int[], left: int[], moved: array<int, int[]>, refused: array<int, string>}
 *         Members of the set, members that stand aside, posts that left it, per newly added post the
 *         members of its old set it leaves behind, and per refused post the reason: 'language' (taken),
 *         'foreign' (would connect two foreign sets) or 'set' (would take a foreign set apart).
 */
function jpkcom_simplelang_resolve_translation_set( int $post_id, array $selected, array $removed, callable $can_edit ): array {
	$linked   = jpkcom_simplelang_get_linked_ids( $post_id );
	$leaving  = array_values( array_diff( $removed, $selected, [ $post_id ] ) );
	$members  = jpkcom_simplelang_get_translation_set( $post_id, $leaving );
	$replaced = jpkcom_simplelang_get_replaced( $members );
	$locale   = 'jpkcom_simplelang_get_effective_locale';
	$holds    = 'jpkcom_simplelang_holds_language';

	// The result when the saved post was replaced itself: it may only give up its own links.
	$outside = [
		'set'     => [ $post_id ],
		'aside'   => [],
		'left'    => array_values( array_filter( array_intersect( $leaving, $linked ), $can_edit ) ),
		'moved'   => [],
		'refused' => array_fill_keys( array_diff( $selected, $linked ), 'language' ),
	];

	if ( in_array( $post_id, $replaced, true ) ) {
		return $outside;
	}

	// Members whose language another member already has. The saved post counts first,
	// but a post that holds no language does not push out one that does.
	$members = array_values( array_diff( $members, $replaced ) );
	$seen    = [];

	usort( $members, static fn( int $a, int $b ): int => $holds( $b ) <=> $holds( $a ) );

	foreach ( $members as $member ) {
		if ( isset( $seen[ $locale( $member ) ] ) && $member !== $post_id ) {
			$leaving[] = $member;
		}

		$seen[ $locale( $member ) ] = true;
	}

	$left    = jpkcom_simplelang_get_removable( $post_id, $leaving, $can_edit );
	$set     = jpkcom_simplelang_get_translation_set( $post_id, $left );
	$aside   = jpkcom_simplelang_get_replaced( $set );

	// Some of the removals were refused, so the replacement is still around.
	if ( in_array( $post_id, $aside, true ) ) {
		return $outside;
	}

	$set     = array_values( array_diff( $set, $aside ) );
	$moved   = [];
	$refused = [];
	$taken   = array_map( $locale, array_filter( $set, static fn( int $id ): bool => $id === $post_id || $holds( $id ) ) );

	// Members other than the saved post that the user may not edit.
	$foreign = static fn( array $ids ): array => array_filter( $ids, static fn( int $id ): bool => $id !== $post_id && ! $can_edit( $id ) );

	// Members without a hold on their language that are in the way of these languages.
	$idle = static fn( array $ids, array $locales ): array => array_filter(
		$ids,
		static fn( int $id ): bool => $id !== $post_id && ! $holds( $id ) && in_array( $locale( $id ), $locales, true )
	);

	// Takes posts out of the set: for good when $leave is set and the user may do so.
	$give_way = static function ( array $ids, bool $leave, array $around = [] ) use ( &$set, &$aside, &$left, $foreign, $can_edit ): void {
		$around = $foreign( array_diff( array_merge( $set, $around ), $aside ) );

		foreach ( $ids as $id ) {
			$held = array_filter( $around, static fn( int $member ): bool => in_array( $id, jpkcom_simplelang_get_linked_ids( $member ), true ) );

			if ( $leave && $held === [] && $can_edit( $id ) ) {
				$left[] = $id;
			} else {
				$aside[] = $id;
			}
		}

		$set = array_values( array_diff( $set, $ids ) );
	};

	$give_way( $idle( $set, $taken ), false );

	// Adds a post with its whole set when none of the languages is taken. Returns why not, or ''.
	$join = static function ( int $id, array $exclude, bool $leave ) use ( &$set, &$aside, &$left, &$taken, $foreign, $idle, $give_way, $locale, $holds ): string {
		$other    = jpkcom_simplelang_get_translation_set( $id, $exclude );
		$replaced = jpkcom_simplelang_get_replaced( $other );
		$joining  = array_diff( $other, $replaced, $set, $aside );
		$locales  = array_map( $locale, array_filter( $joining, $holds ) );

		if ( count( $locales ) !== count( array_unique( $locales ) ) || array_intersect( $locales, $taken ) !== [] ) {
			return 'language';
		}

		// Whoever holds no language gives way: ours to theirs, then theirs to all others.
		$ours     = $idle( $set, $locales );
		$occupied = array_merge( $taken, $locales, array_map( $locale, array_diff( $set, $ours ) ) );
		$theirs   = [];

		foreach ( $joining as $member ) {
			if ( $idle( [ $member ], $occupied ) !== [] ) {
				$theirs[] = $member;
			}

			$occupied[] = $locale( $member );
		}

		$joining = array_diff( $joining, $theirs );

		if ( ! in_array( $id, $joining, true ) ) {
			return 'language';
		}

		// An own post may join one foreign set, but not connect two of them: their
		// pages would name each other as translations. Unless they do so already.
		$strangers = $foreign( array_diff( $set, $ours ) );
		$known     = $strangers === [];

		foreach ( $foreign( $joining ) as $member ) {
			// $left was checked against the set before it grew. A post that links to one
			// of them and may not be edited would lose that link.
			if ( array_intersect( $left, jpkcom_simplelang_get_linked_ids( $member ) ) !== [] ) {
				return 'set';
			}

			foreach ( $strangers as $stranger ) {
				$known = $known || jpkcom_simplelang_are_linked( $member, $stranger );
			}
		}

		if ( ! $known && $foreign( $joining ) !== [] ) {
			return 'foreign';
		}

		$give_way( array_merge( $ours, $theirs ), $leave, array_diff( $other, $replaced ) );

		$aside = array_values( array_unique( array_merge( $aside, $replaced ) ) );
		$set   = array_merge( $set, array_values( $joining ) );
		$taken = array_merge( $taken, array_values( $locales ) );

		return '';
	};

	foreach ( $selected as $id ) {
		// A link that already exists is no new selection, even if it is one-way.
		if ( in_array( $id, $set, true ) || in_array( $id, $linked, true ) ) {
			continue;
		}

		if ( in_array( $locale( $id ), $taken, true ) ) {
			$refused[ $id ] = 'language';
			continue;
		}

		$reason = $join( $id, $left, true );

		if ( $reason === '' ) {
			continue;
		}

		// Its set does not fit. The post alone changes over, if nobody else's links stand against it.
		$old    = jpkcom_simplelang_get_translation_set( $id, $left );
		$behind = array_values( array_diff( $old, [ $id ], $set, $aside ) );
		$held   = array_filter( $foreign( $behind ), static fn( int $member ): bool => in_array( $id, jpkcom_simplelang_get_linked_ids( $member ), true ) );
		$held   = array_diff( $held, $idle( $held, array_merge( $taken, [ $locale( $id ) ] ) ) );

		// A replaced post comes along, so it must not meet foreign posts here.
		if ( $foreign( $set ) === [] ) {
			$held = array_diff( $held, jpkcom_simplelang_get_replaced( $old ) );
		}

		if ( ! $can_edit( $id ) || $held !== [] ) {
			$refused[ $id ] = $reason === 'language' ? 'set' : $reason;
			continue;
		}

		$give_way( $idle( $set, [ $locale( $id ) ] ), true );

		// These cannot be taken off the post. In the new set they stand aside when their
		// language is taken, and are treated like any other linked post below when not.
		$stay = array_filter( $foreign( $behind ), static fn( int $member ): bool => in_array( $id, jpkcom_simplelang_get_linked_ids( $member ), true ) );

		$set[]        = $id;
		$taken[]      = $locale( $id );
		$aside        = array_merge( $aside, array_values( $idle( $stay, $taken ) ) );
		$moved[ $id ] = array_values( array_diff( $behind, $stay ) );
	}

	// $set changes while it is walked: it grows, and members may give way.
	$behind = $moved === [] ? [] : array_merge( ...array_values( $moved ) );
	$walked = [];

	while ( array_diff( $set, $walked ) !== [] ) {
		$member     = array_values( array_diff( $set, $walked ) )[0];
		$walked[]   = $member;
		$neighbours = array_unique( array_merge( jpkcom_simplelang_get_linked_ids( $member ), jpkcom_simplelang_get_linking_ids( $member ) ) );

		foreach ( $neighbours as $id ) {
			if ( ! in_array( $id, array_merge( $set, $left, $behind, $aside ), true ) ) {
				$join( $id, array_merge( $left, $behind ), false );
			}
		}
	}

	return [
		'set'     => $set,
		'aside'   => array_values( array_diff( array_unique( $aside ), $set, $left ) ),
		'left'    => $left,
		'moved'   => $moved,
		'refused' => $refused,
	];
}

/**
 * Sync translation links bidirectionally
 *
 * Writes the translation set of a post so that every member links to all
 * others. Sets are merged, not overwritten: linking to one member of an existing
 * set joins the whole set. Rules: jpkcom_simplelang_resolve_translation_set().
 *
 * @since 1.1.0
 * @since 1.4.0 Merges sets; added $removed, $can_edit and the return value.
 *
 * @param int                      $post_id          The post ID to sync.
 * @param int[]                    $new_translations Array of translation post IDs.
 * @param int[]|null               $removed          Translations that were explicitly removed. Default: every
 *                                                   current translation missing from $new_translations.
 * @param callable(int): bool|null $can_edit         Whether links of a post may be removed. Links are only
 *                                                   ever added to a post for which it returns false.
 *                                                   Default: no restriction.
 * @return array<int, string> Reason per new translation that was refused: 'language', 'foreign' or 'set',
 *                            see jpkcom_simplelang_resolve_translation_set().
 */
function jpkcom_simplelang_sync_translations( int $post_id, array $new_translations, ?array $removed = null, ?callable $can_edit = null ): array {
	// Prevent infinite loops
	static $syncing = [];

	if ( isset( $syncing[ $post_id ] ) ) {
		return []; // Already syncing this post
	}

	$syncing[ $post_id ] = true;

	try {
		$can_edit       ??= static fn( int $id ): bool => true;
		$new_translations = array_unique( array_diff( array_map( 'intval', $new_translations ), [ 0, $post_id ] ) );
		$new_translations = array_values(
			array_filter( $new_translations, static fn( int $id ): bool => get_post( $id ) instanceof WP_Post )
		);
		$removed        ??= array_diff( jpkcom_simplelang_get_linked_ids( $post_id ), $new_translations );

		$result = jpkcom_simplelang_resolve_translation_set( $post_id, $new_translations, array_map( 'intval', $removed ), $can_edit );

		// The resolver only names links the user may remove. Checked again where they are deleted.
		$unlink = static function ( int $a, int $b ) use ( $post_id, $can_edit ): void {
			foreach ( [ [ $a, $b ], [ $b, $a ] ] as [ $from, $to ] ) {
				if ( $from === $post_id || $can_edit( $from ) ) {
					delete_post_meta( $from, '_jpkcom_simplelang_translations', $to );
				}
			}
		};

		foreach ( $result['left'] as $left_id ) {
			// A post that stands aside and may not be edited keeps its links.
			foreach ( array_merge( $result['set'], array_filter( $result['aside'], $can_edit ) ) as $member ) {
				$unlink( $left_id, $member );
			}
		}

		foreach ( $result['moved'] as $moved_id => $behind ) {
			foreach ( $behind as $member ) {
				$unlink( $moved_id, $member );
			}
		}

		foreach ( $result['set'] as $member ) {
			$linked = array_map( 'intval', (array) get_post_meta( $member, '_jpkcom_simplelang_translations', false ) );

			// Links to posts that were deleted for good.
			if ( $member === $post_id || $can_edit( $member ) ) {
				foreach ( array_diff( $linked, jpkcom_simplelang_get_linked_ids( $member ) ) as $gone ) {
					delete_post_meta( $member, '_jpkcom_simplelang_translations', $gone );
				}
			}

			foreach ( array_diff( $result['set'], $linked, [ $member ] ) as $missing ) {
				add_post_meta( $member, '_jpkcom_simplelang_translations', $missing );
			}
		}

		// A replacement has to be linked later than the post it replaces, see jpkcom_simplelang_get_replaced().
		foreach ( $result['aside'] as $old ) {
			foreach ( $result['set'] as $new ) {
				if (
					jpkcom_simplelang_get_effective_locale( $old ) !== jpkcom_simplelang_get_effective_locale( $new )
					|| jpkcom_simplelang_are_linked( $old, $new )
				) {
					continue;
				}

				foreach ( $result['set'] as $member ) {
					$order = array_flip( jpkcom_simplelang_get_linked_ids( $member ) );

					if ( isset( $order[ $old ], $order[ $new ] ) && $order[ $new ] < $order[ $old ] && ( $member === $post_id || $can_edit( $member ) ) ) {
						delete_post_meta( $member, '_jpkcom_simplelang_translations', $new );
						add_post_meta( $member, '_jpkcom_simplelang_translations', $new );
					}
				}
			}
		}

		return $result['refused'];
	} finally {
		unset( $syncing[ $post_id ] );
	}
}

/**
 * Register translation links meta box
 *
 * Adds the translation links meta box to enabled post types.
 *
 * @since 1.1.0
 * @return void
 */
add_action( 'add_meta_boxes', function(): void {

	$enabled_post_types = get_option( 'jpkcom_simplelang_enabled_post_types', [ 'post', 'page' ] );

	if ( empty( $enabled_post_types ) || ! is_array( $enabled_post_types ) ) {
		return;
	}

	// WordPress fires no save_post for attachments, so the box could never save there.
	foreach ( array_diff( $enabled_post_types, [ 'attachment' ] ) as $post_type ) {
		add_meta_box(
			'jpkcom_simplelang_translation_links',
			__( 'Translation Links', 'jpkcom-simple-lang' ),
			'jpkcom_simplelang_render_translations_meta_box',
			$post_type,
			'side',
			'default'
		);
	}

}, 10 );

/**
 * Post statuses offered in the translation links meta box
 *
 * Posts that are already linked are always listed, whatever their status.
 *
 * @since 1.4.0
 *
 * @return string[] Post statuses.
 */
function jpkcom_simplelang_get_offered_statuses(): array {
	return [ 'publish', 'draft', 'pending', 'future' ];
}

/**
 * Get the posts offered in the translation links meta box
 *
 * Up to the limit every post of the type is listed. Above it the list would be
 * unusable and slow, so it holds the newest posts and the meta box shows a
 * search field that finds the others.
 *
 * @since 1.4.0
 *
 * @param WP_Post $post   Post being edited.
 * @param string  $search Search term, or '' for the initial list.
 * @return array{ids: int[], complete: bool} Post IDs, and whether that is every post of the type.
 */
function jpkcom_simplelang_get_offered_ids( WP_Post $post, string $search = '' ): array {
	/**
	 * Filter how many posts the translation links meta box lists at once.
	 *
	 * Sites with more posts of a type get a search field instead of the full list.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $limit     Number of posts. Default 1000.
	 * @param string $post_type Post type being edited.
	 */
	$limit = max( 1, (int) apply_filters( 'jpkcom_simplelang_translation_list_limit', 1000, $post->post_type ) );

	$query_args = [
		'post_type'      => $post->post_type,
		'post_status'    => jpkcom_simplelang_get_offered_statuses(),
		'posts_per_page' => 100,
		'post__not_in'   => [ $post->ID ],
		'orderby'        => 'title',
		'order'          => 'ASC',
	];

	if ( $search !== '' ) {
		$query_args['s']              = $search;
		$query_args['search_columns'] = [ 'post_title' ];

		return [
			'ids'      => jpkcom_simplelang_query_ids( $query_args ),
			'complete' => false,
		];
	}

	// Unsorted, so that the database can stop at the limit instead of sorting every title.
	$probe = array_merge(
		$query_args,
		[
			'posts_per_page' => $limit + 1,
			'orderby'        => 'none',
		]
	);

	$complete = count( jpkcom_simplelang_query_ids( $probe ) ) <= $limit;
	$order    = $complete
		? [ 'posts_per_page' => $limit ]
		: [
			'posts_per_page' => min( 100, $limit ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

	return [
		'ids'      => jpkcom_simplelang_query_ids( array_merge( $query_args, $order ) ),
		'complete' => $complete,
	];
}

/**
 * Render the options of the translation links select
 *
 * @since 1.4.0
 *
 * @param int[] $post_ids Posts to list.
 * @param int[] $linked   Linked posts, rendered as selected.
 * @param int[] $locked   Linked posts the user cannot unlink, rendered as disabled.
 * @return void
 */
function jpkcom_simplelang_render_translation_options( array $post_ids, array $linked, array $locked ): void {
	foreach ( jpkcom_simplelang_group_ids_by_language( $post_ids ) as $locale => $posts ) {
		printf( '<optgroup label="%s">', esc_attr( jpkcom_simplelang_get_language_name( (string) $locale ) ) );

		foreach ( $posts as $translation_post ) {
			$id = $translation_post->ID;

			printf(
				'<option value="%1$d"%2$s%3$s>%4$s</option>',
				$id,
				in_array( $id, $linked, true ) ? ' selected="selected"' : '',
				in_array( $id, $locked, true ) ? ' disabled="disabled"' : '',
				esc_html( jpkcom_simplelang_get_translation_label( $translation_post ) )
			);
		}

		echo '</optgroup>';
	}
}

/**
 * Get the name of the transient that holds the posts refused in the last save
 *
 * One per post and user. Not deleted when it is shown: the block editor follows
 * the redirect after saving the meta boxes and renders the whole edit screen
 * unseen, before the script asks for the box.
 *
 * @since 1.4.0
 *
 * @param int $post_id The post that was saved.
 * @return string Transient name.
 */
function jpkcom_simplelang_get_refused_key( int $post_id ): string {
	return 'jpkcom_simplelang_refused_' . $post_id . '_' . get_current_user_id();
}

/**
 * Say which posts the last save refused to link, and why
 *
 * @since 1.4.0
 *
 * @param int   $post_id Post being edited.
 * @param int[] $linked  Linked posts.
 * @return void
 */
function jpkcom_simplelang_render_refused_translations( int $post_id, array $linked ): void {
	$refused = get_transient( jpkcom_simplelang_get_refused_key( $post_id ) );
	$refused = is_array( $refused ) ? array_diff_key( $refused, array_flip( $linked ) ) : [];
	$reasons = [
		/* translators: %s: one or more post titles. */
		'language' => __( 'Not linked, because the language is already taken: %s', 'jpkcom-simple-lang' ),
		/* translators: %s: one or more post titles. */
		'foreign'  => __( 'Not linked, because this would connect two sets of posts you may not edit: %s', 'jpkcom-simple-lang' ),
		/* translators: %s: one or more post titles. */
		'set'      => __( 'Not linked, because this would take apart a set of posts you may not edit: %s', 'jpkcom-simple-lang' ),
	];

	foreach ( $reasons as $reason => $message ) {
		$titles = [];

		foreach ( array_keys( $refused, $reason, true ) as $id ) {
			$refused_post = get_post( $id );

			if ( $refused_post instanceof WP_Post ) {
				$titles[] = jpkcom_simplelang_get_translation_label( $refused_post );
			}
		}

		if ( $titles !== [] ) {
			printf(
				'<div class="notice notice-warning inline" role="alert"><p>%s</p></div>',
				esc_html( sprintf( $message, implode( ', ', $titles ) ) )
			);
		}
	}
}

/**
 * Say which linked posts have the same language as the post itself
 *
 * This happens when the language of a post is changed to one that a linked post
 * of somebody else has: that post cannot be taken out of the set, and the other
 * pages keep naming it for the language.
 *
 * @since 1.4.0
 *
 * @param int   $post_id Post being edited.
 * @param int[] $linked  Linked posts.
 * @return void
 */
function jpkcom_simplelang_render_same_language( int $post_id, array $linked ): void {
	if ( ! jpkcom_simplelang_holds_language( $post_id ) ) {
		return;
	}

	$locale = jpkcom_simplelang_get_effective_locale( $post_id );
	$titles = [];

	foreach ( $linked as $id ) {
		$linked_post = get_post( $id );

		if ( $linked_post instanceof WP_Post && jpkcom_simplelang_holds_language( $id ) && jpkcom_simplelang_get_effective_locale( $id ) === $locale ) {
			$titles[] = jpkcom_simplelang_get_translation_label( $linked_post );
		}
	}

	if ( $titles !== [] ) {
		printf(
			'<div class="notice notice-warning inline" role="alert"><p>%s</p></div>',
			/* translators: %s: one or more post titles. */
			esc_html( sprintf( __( 'Linked, but in the same language as this post: %s', 'jpkcom-simple-lang' ), implode( ', ', $titles ) ) )
		);
	}
}

/**
 * Get the label of a post in the translation links meta box
 *
 * @since 1.4.0
 *
 * @param WP_Post $post Post to name.
 * @return string Title with the status, or a neutral label when the user may not read the post.
 */
function jpkcom_simplelang_get_translation_label( WP_Post $post ): string {
	if ( ! in_array( $post->post_status, jpkcom_simplelang_get_offered_statuses(), true ) && ! current_user_can( 'read_post', $post->ID ) ) {
		/* translators: %d: post ID. */
		return sprintf( __( 'Post %d, not visible to you', 'jpkcom-simple-lang' ), $post->ID );
	}

	if ( $post->post_status === 'publish' ) {
		return $post->post_title;
	}

	$status_object = get_post_status_object( $post->post_status );

	return $post->post_title . ' (' . ( $status_object->label ?? $post->post_status ) . ')';
}

/**
 * Render translation links meta box
 *
 * Displays a multi-select dropdown with posts grouped by language.
 *
 * @since 1.1.0
 *
 * @param WP_Post $post Current post object.
 * @return void
 */
function jpkcom_simplelang_render_translations_meta_box( WP_Post $post ): void {

	wp_enqueue_script(
		'jpkcom-simplelang-translation-links',
		JPKCOM_SIMPLELANG_PLUGIN_URL . 'assets/translation-links.js',
		[],
		JPKCOM_SIMPLELANG_VERSION,
		true
	);

	printf( '<div id="jpkcom-simplelang-translation-box" data-post="%d">', $post->ID );
	jpkcom_simplelang_render_translation_fields( $post );
	echo '</div>';
}

/**
 * Render the content of the translation links meta box
 *
 * Separate from the box itself because the block editor never renders a meta box
 * again after saving: the script fetches this part when a save has finished.
 *
 * @since 1.4.0
 *
 * @param WP_Post $post Current post object.
 * @return void
 */
function jpkcom_simplelang_render_translation_fields( WP_Post $post ): void {

	// Add nonce for security
	wp_nonce_field( 'jpkcom_simplelang_save_translations', 'jpkcom_simplelang_translations_nonce' );

	$linked   = jpkcom_simplelang_get_linked_ids( $post->ID );
	$offered  = jpkcom_simplelang_get_offered_ids( $post );
	$can_edit = static fn( int $id ): bool => current_user_can( 'edit_post', $id );
	$locked   = array_values(
		array_filter(
			$linked,
			static fn( int $id ): bool => jpkcom_simplelang_get_removable( $post->ID, [ $id ], $can_edit ) === []
		)
	);

	jpkcom_simplelang_render_refused_translations( $post->ID, $linked );
	jpkcom_simplelang_render_same_language( $post->ID, $linked );

	/*
	 * What the form was rendered with. The save handler treats only a post that
	 * was offered as linked, or was deselected by the script, as removed. Locked
	 * posts are left out: a browser does not submit a disabled option.
	 */
	printf(
		'<input type="hidden" name="jpkcom_simplelang_translations_linked" value="%s" />',
		esc_attr( implode( ',', array_diff( $linked, $locked ) ) )
	);
	echo '<input type="hidden" name="jpkcom_simplelang_translations_removed" value="" />';

	// Check if we have any posts
	if ( $offered['ids'] === [] && $linked === [] ) {
		echo '<p>' . esc_html__( 'No other posts available for translation linking.', 'jpkcom-simple-lang' ) . '</p>';
		return;
	}

	?>
	<p>
		<label for="jpkcom_simplelang_translations">
			<?php esc_html_e( 'Select translations:', 'jpkcom-simple-lang' ); ?>
		</label>
	</p>
	<?php if ( ! $offered['complete'] ) : ?>
		<p>
			<label for="jpkcom_simplelang_translations_search" class="screen-reader-text"><?php esc_html_e( 'Search posts by title', 'jpkcom-simple-lang' ); ?></label>
			<input type="search" id="jpkcom_simplelang_translations_search" autocomplete="off" style="width: 100%;" placeholder="<?php esc_attr_e( 'Search posts by title', 'jpkcom-simple-lang' ); ?>" />
		</p>
		<p class="description" role="status" data-initial="<?php esc_attr_e( 'The list shows the newest posts. Use the search to find others.', 'jpkcom-simple-lang' ); ?>" data-empty="<?php esc_attr_e( 'No posts found.', 'jpkcom-simple-lang' ); ?>" data-failed="<?php esc_attr_e( 'The search failed. Please reload the page and try again.', 'jpkcom-simple-lang' ); ?>"><?php esc_html_e( 'The list shows the newest posts. Use the search to find others.', 'jpkcom-simple-lang' ); ?></p>
	<?php endif; ?>
	<select
		name="jpkcom_simplelang_translations[]"
		id="jpkcom_simplelang_translations"
		multiple
		size="10"
		style="width: 100%; height: auto;"
	>
		<?php
		jpkcom_simplelang_render_translation_options(
			// Every linked post is listed, whatever its status; duplicates are dropped.
			$offered['complete'] ? array_merge( $offered['ids'], $linked ) : array_merge( $linked, $offered['ids'] ),
			$linked,
			$locked
		);
		?>
	</select>
	<p class="description">
		<?php
		esc_html_e(
			'Hold Ctrl (Cmd on Mac) to select multiple translations. Posts are grouped by language. Only published translations will appear in hreflang tags.',
			'jpkcom-simple-lang'
		);
		?>
	</p>
	<p class="description">
		<?php esc_html_e( 'Linked posts form a set with one post per language. Selecting a post adds its whole set, unless a language is taken; then only the selected post is added.', 'jpkcom-simple-lang' ); ?>
	</p>
	<?php if ( $locked !== [] ) : ?>
		<p class="description">
			<?php esc_html_e( 'Greyed out links can only be removed by someone who may edit all linked posts.', 'jpkcom-simple-lang' ); ?>
		</p>
	<?php endif; ?>
	<?php
	if ( ! empty( $linked ) ) {
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of linked translations. */
					_n(
						'%d translation linked',
						'%d translations linked',
						count( $linked ),
						'jpkcom-simple-lang'
					),
					count( $linked )
				)
			);
			?>
		</p>
		<?php
	}
}

/**
 * Answer the script of the translation links meta box
 *
 * With a search term: the matching options. Without one: the whole content of
 * the box as it is stored now.
 *
 * @since 1.4.0
 * @return void
 */
add_action( 'wp_ajax_jpkcom_simplelang_translation_box', function(): void {

	check_ajax_referer( 'jpkcom_simplelang_save_translations', 'nonce' );

	$post               = get_post( isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0 );
	$enabled_post_types = (array) get_option( 'jpkcom_simplelang_enabled_post_types', [ 'post', 'page' ] );

	if (
		! $post instanceof WP_Post
		|| ! in_array( $post->post_type, $enabled_post_types, true )
		|| ! current_user_can( 'edit_post', $post->ID )
	) {
		wp_send_json_error( null, 403 );
	}

	$search = isset( $_POST['search'] ) && is_string( $_POST['search'] )
		? sanitize_text_field( wp_unslash( $_POST['search'] ) )
		: '';

	ob_start();

	if ( $search !== '' ) {
		jpkcom_simplelang_render_translation_options( jpkcom_simplelang_get_offered_ids( $post, $search )['ids'], [], [] );
	} else {
		jpkcom_simplelang_render_translation_fields( $post );
	}

	wp_send_json_success( [ 'html' => (string) ob_get_clean() ] );

} );

/**
 * Read the translation links from a submitted meta box
 *
 * @since 1.4.0
 *
 * @param array<string, mixed> $form    Submitted form fields.
 * @param int                  $post_id The post being saved.
 * @return array{selected: int[], removed: int[]} Selected and explicitly removed posts.
 */
function jpkcom_simplelang_read_translation_form( array $form, int $post_id ): array {
	$to_ids = static fn( mixed $value ): array => array_values(
		array_unique(
			array_filter(
				array_map( 'absint', array_filter( is_array( $value ) ? $value : explode( ',', (string) $value ), 'is_scalar' ) )
			)
		)
	);

	$selected = $to_ids( $form['jpkcom_simplelang_translations'] ?? [] );
	$linked   = jpkcom_simplelang_get_linked_ids( $post_id );

	if ( isset( $form['jpkcom_simplelang_translations_linked'] ) ) {
		$removed = array_merge(
			$to_ids( $form['jpkcom_simplelang_translations_linked'] ),
			$to_ids( $form['jpkcom_simplelang_translations_removed'] ?? [] )
		);
	} else {
		// A form that was opened before the update to 1.4.0: it listed only some statuses.
		$removed = array_filter(
			$linked,
			static fn( int $id ): bool => in_array( get_post_status( $id ), jpkcom_simplelang_get_offered_statuses(), true )
		);
	}

	$enabled_post_types = (array) get_option( 'jpkcom_simplelang_enabled_post_types', [ 'post', 'page' ] );

	// New links only to what the meta box can offer; an existing link stays valid.
	$selected = array_filter(
		$selected,
		static fn( int $id ): bool => in_array( $id, $linked, true ) || (
			in_array( get_post_type( $id ), $enabled_post_types, true )
			&& in_array( get_post_status( $id ), jpkcom_simplelang_get_offered_statuses(), true )
		)
	);

	return [
		'selected' => array_values( $selected ),
		'removed'  => array_values( array_diff( array_unique( $removed ), $selected ) ),
	];
}

/**
 * Save translation links
 *
 * Handles saving translation links when a post is saved, including
 * bidirectional synchronization.
 *
 * @since 1.1.0
 *
 * @param int     $post_id The post ID.
 * @param WP_Post $post    The post object.
 * @return void
 */
add_action( 'save_post', function( int $post_id, WP_Post $post ): void {

	// Check if this is an autosave
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	// Verify nonce
	if ( ! isset( $_POST['jpkcom_simplelang_translations_nonce'] ) ||
	     ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['jpkcom_simplelang_translations_nonce'] ) ),
			'jpkcom_simplelang_save_translations'
		) ) {
		return;
	}

	// Check user capabilities
	$post_type = get_post_type_object( $post->post_type );
	if ( ! $post_type || ! current_user_can( $post_type->cap->edit_post, $post_id ) ) {
		return;
	}

	// Check if post type is enabled
	$enabled_post_types = get_option( 'jpkcom_simplelang_enabled_post_types', [ 'post', 'page' ] );
	if ( ! in_array( $post->post_type, $enabled_post_types, true ) ) {
		return;
	}

	$form = jpkcom_simplelang_read_translation_form( $_POST, $post_id );

	// Sync bidirectionally. Links of posts the user may not edit are only added to.
	$refused = jpkcom_simplelang_sync_translations(
		$post_id,
		$form['selected'],
		$form['removed'],
		static fn( int $id ): bool => current_user_can( 'edit_post', $id )
	);

	// The meta box is rendered in another request.
	if ( $refused !== [] ) {
		set_transient( jpkcom_simplelang_get_refused_key( $post_id ), $refused, 5 * MINUTE_IN_SECONDS );
	} else {
		delete_transient( jpkcom_simplelang_get_refused_key( $post_id ) );
	}

}, 10, 2 );

/**
 * Output hreflang meta tags
 *
 * Adds hreflang link tags to the HTML head for all translation links.
 *
 * @since 1.1.0
 * @return void
 */
add_action( 'wp_head', function(): void {

	// Only on singular pages
	if ( ! is_singular() ) {
		return;
	}

	$post_id = get_the_ID();
	if ( ! $post_id ) {
		return;
	}

	// Check if post type is enabled
	$enabled_post_types = get_option( 'jpkcom_simplelang_enabled_post_types', [ 'post', 'page' ] );
	$post_type = get_post_type( $post_id );

	if ( ! $post_type || ! in_array( $post_type, $enabled_post_types, true ) ) {
		return;
	}

	// Get all translations
	$translation_ids = get_post_meta( $post_id, '_jpkcom_simplelang_translations', false );

	// Need at least one translation to output hreflang
	if ( empty( $translation_ids ) ) {
		return;
	}

	// Output hreflang tags
	jpkcom_simplelang_output_hreflang_tags( $post_id, $translation_ids );

}, 1 );

/**
 * Leave out versions that were replaced by another post of their language
 *
 * Applies when a replaced post is published again, see
 * jpkcom_simplelang_get_replaced(): its page gets no tags, and the other pages
 * name the replacement. Works on the hreflang value and on published posts only.
 * A linked page that names another post for the language of this one is left out
 * as well: search engines ignore a pair that is not confirmed by both sides.
 *
 * A page that shares its language with a post it is linked with is not affected;
 * there the first version wins, as before.
 *
 * @since 1.4.0
 *
 * @param int       $post_id  The current post ID.
 * @param WP_Post[] $versions Published versions including the current post, in link order.
 * @return WP_Post[] Versions to annotate. Empty when the current post was replaced.
 */
function jpkcom_simplelang_drop_replaced_versions( int $post_id, array $versions ): array {
	$tag      = static fn( int $id ): string => jpkcom_simplelang_get_bcp47( jpkcom_simplelang_get_effective_locale( $id ) );
	$links    = static fn( int $id ): array => array_map( 'intval', (array) get_post_meta( $id, '_jpkcom_simplelang_translations', false ) );
	$ids      = array_map( static fn( WP_Post $post ): int => (int) $post->ID, $versions );
	$partners = array_values( array_diff( $ids, [ $post_id ] ) );

	// Whether $new, linked later by $member, replaced $old.
	$replaces = static fn( int $new, int $old, int $member ): bool => $new !== $old
		&& $tag( $new ) === $tag( $old )
		&& in_array( $member, $links( $new ), true )
		&& ! in_array( $old, $links( $new ), true )
		&& ! in_array( $new, $links( $old ), true );

	$dropped = [];

	foreach ( $partners as $position => $old ) {
		foreach ( array_slice( $partners, $position + 1 ) as $new ) {
			if ( $replaces( $new, $old, $post_id ) ) {
				$dropped[] = $old;
			}
		}
	}

	// Posts the partners link to and this page does not. None in a complete set.
	$others = array_diff( array_merge( [], ...array_map( $links, $partners ) ), $links( $post_id ), [ $post_id ] );
	$others = array_map( static fn( WP_Post $post ): int => (int) $post->ID, jpkcom_simplelang_get_translation_posts( $others ) );

	foreach ( $others === [] ? [] : $partners as $partner ) {
		$linked = $links( $partner );
		$own    = array_search( $post_id, $linked, true );
		$newer  = $own === false ? $linked : array_slice( $linked, $own + 1 );

		foreach ( array_intersect( $newer, $others ) as $new ) {
			if ( $replaces( $new, $post_id, $partner ) ) {
				$dropped[] = $partner;
			}
		}
	}

	// Nobody is left who names this page.
	if ( $partners !== [] && array_diff( $partners, $dropped ) === [] ) {
		return [];
	}

	return array_values( array_filter( $versions, static fn( WP_Post $post ): bool => ! in_array( (int) $post->ID, $dropped, true ) ) );
}

/**
 * Generate and output hreflang tags
 *
 * Creates hreflang link tags for all translations including the current post.
 *
 * @since 1.1.0
 *
 * @param int   $post_id         The current post ID.
 * @param int[] $translation_ids Array of translation post IDs.
 * @return void
 */
function jpkcom_simplelang_output_hreflang_tags( int $post_id, array $translation_ids ): void {
	// Prepare array of all versions (including current)
	$all_versions = [ $post_id ];
	foreach ( $translation_ids as $translation_id ) {
		$all_versions[] = (int) $translation_id;
	}

	// Deduplicate and validate
	$all_versions = array_unique( $all_versions );

	// Get all posts in a single query
	$version_posts = jpkcom_simplelang_get_translation_posts( $all_versions );
	$version_posts = jpkcom_simplelang_drop_replaced_versions( $post_id, $version_posts );

	$default_locale = jpkcom_simplelang_get_site_default_locale();

	/*
	 * Build tag data keyed by the BCP 47 tag.
	 *
	 * Up to 1.2.8 this used jpkcom_simplelang_get_language_code(), i.e. only the
	 * language subtag: de_DE and de_AT both came out as "de", so a two-language
	 * set emitted the same hreflang value for two different URLs, which makes
	 * the whole annotation ambiguous. The regional variants are exactly the
	 * case hreflang exists for.
	 *
	 * Keying by tag also means two versions that map to the same tag - two posts
	 * both set to de_DE, or de_DE plus de_DE_formal - contribute one entry
	 * instead of a contradictory pair. First one wins.
	 */
	$hreflang_data = [];
	$default_url   = '';
	$default_tag   = jpkcom_simplelang_get_bcp47( $default_locale );

	foreach ( $version_posts as $version_post ) {
		// Get language
		$locale = get_post_meta( $version_post->ID, '_jpkcom_simplelang_language', true );
		if ( empty( $locale ) ) {
			$locale = $default_locale; // Site default
		}

		$tag = jpkcom_simplelang_get_bcp47( $locale );
		$url = get_permalink( $version_post->ID );

		if ( ! $url ) {
			continue;
		}

		if ( ! isset( $hreflang_data[ $tag ] ) ) {
			$hreflang_data[ $tag ] = $url;
		}

		/*
		 * Remember the version in the site's default language for x-default.
		 * Compared on the BCP 47 tag, not the raw locale: on a de_DE site a page
		 * set to de_DE_formal is still the German version, and comparing the raw
		 * locales would leave such a set without an x-default at all.
		 */
		if ( $default_url === '' && $tag === $default_tag ) {
			$default_url = $url;
		}
	}

	if ( empty( $hreflang_data ) ) {
		return;
	}

	// Sort by tag for consistency
	ksort( $hreflang_data );

	// Output tags
	echo "\n<!-- Hreflang tags by JPKCom Simple Lang -->\n";

	foreach ( $hreflang_data as $tag => $url ) {
		printf(
			'<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
			esc_attr( $tag ),
			esc_url( $url )
		);
	}

	/*
	 * x-default points at the version in the site's default language — the page
	 * to serve when none of the declared languages matches the visitor. Emitted
	 * in addition to that version's own tag, which is how the annotation is
	 * meant to be used. Omitted when no version carries the default language.
	 */
	if ( $default_url !== '' ) {
		printf(
			'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
			esc_url( $default_url )
		);
	}

	echo "<!-- End hreflang tags -->\n\n";
}
