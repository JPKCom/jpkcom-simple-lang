<?php
/**
 * Regression tests for the translation links: meta box, save handler, hreflang query.
 *
 * Runs standalone against a small in-memory WordPress: posts, meta, options, a
 * WP_Query that knows sticky posts, 'any' and statuses, and a per-post edit
 * right. Saving goes through the registered save_post callback with a submitted
 * form, and the form is read back out of the rendered meta box, so the suite
 * checks what an editor sees and what ends up stored.
 *
 * @package JPKCom_Simple_Lang
 * @since 1.4.0
 */

declare(strict_types=1);

/*
 * jpkcom_simplelang_get_language_name() requires a core file. ABSPATH points to
 * a temporary directory that holds an empty one.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/jpkcom-simple-lang-' . getmypid() . '/' );
mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
touch( ABSPATH . 'wp-admin/includes/translation-install.php' );
register_shutdown_function(
	static function (): void {
		unlink( ABSPATH . 'wp-admin/includes/translation-install.php' );
		array_map( 'rmdir', [ ABSPATH . 'wp-admin/includes', ABSPATH . 'wp-admin', ABSPATH ] );
	}
);
define( 'JPKCOM_SIMPLELANG_PLUGIN_URL', 'https://example.test/' );
define( 'JPKCOM_SIMPLELANG_VERSION', '0' );

/** Post types: name => exclude_from_search. */
$GLOBALS['types']   = [ 'post' => false, 'page' => false, 'hidden' => true, 'attachment' => false ];
$GLOBALS['posts']   = [];
$GLOBALS['meta']    = [];
$GLOBALS['hooks']   = [];
$GLOBALS['filters'] = [];
$GLOBALS['queries'] = [];
$GLOBALS['boxes']   = [];
$GLOBALS['locked']  = [];
$GLOBALS['unread']  = [];
$GLOBALS['options'] = [ 'WPLANG' => 'de_DE', 'jpkcom_simplelang_enabled_post_types' => [ 'post', 'page', 'hidden' ] ];

class WP_Post {
	public int $ID              = 0;
	public string $post_title   = '';
	public string $post_status  = 'publish';
	public string $post_type    = 'post';
	public string $post_content = '';

	public function __construct( object $data ) {
		foreach ( get_object_vars( $data ) as $key => $value ) {
			$this->$key = $value;
		}
	}
}

class WP_Query {
	public array $posts = [];

	public function __construct( array $args = [] ) {
		$GLOBALS['queries'][] = $args;

		$types    = $args['post_type'] === 'any' ? array_keys( array_filter( $GLOBALS['types'], static fn( $hidden ) => ! $hidden ) ) : (array) $args['post_type'];
		$statuses = (array) $args['post_status'];
		$pool     = $GLOBALS['posts'];

		if ( isset( $args['post__in'] ) ) {
			// In the requested order, like orderby post__in.
			$pool = array_filter( array_replace( array_fill_keys( $args['post__in'], null ), array_intersect_key( $pool, array_flip( $args['post__in'] ) ) ) );
		}

		$found    = [];

		foreach ( $pool as $id => $post ) {
			if ( in_array( $post->post_type, $types, true ) && in_array( $post->post_status, $statuses, true ) && ! in_array( $id, $args['post__not_in'] ?? [], true )
				&& ( empty( $args['s'] ) || stripos( $post->post_title, $args['s'] ) !== false ) ) {
				$found[ $id ] = $post;
			}
		}

		if ( $args['posts_per_page'] > 0 ) {
			$found = array_slice( $found, 0, $args['posts_per_page'], true );
		}

		// Core puts sticky posts first when the query counts as is_home.
		if ( empty( $args['ignore_sticky_posts'] ) && isset( $args['post__in'] ) ) {
			$sticky = array_intersect_key( $GLOBALS['posts'], array_flip( $GLOBALS['options']['sticky_posts'] ?? [] ) );
			$found  = $sticky + $found;
		}

		$this->posts = ( $args['fields'] ?? '' ) === 'ids' ? array_keys( $found ) : array_values( $found );
	}
}

$GLOBALS['wpdb'] = new class() {
	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';

	public function prepare( string $sql, mixed ...$args ): array {
		return [ $sql, $args ];
	}

	/** Posts linking to a post. */
	public function get_col( array $query ): array {
		$ids = [];

		foreach ( $GLOBALS['meta'] as $id => $meta ) {
			if ( in_array( (int) $query[1][0], array_map( 'intval', $meta['_jpkcom_simplelang_translations'] ?? [] ), true ) ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/** Title, status, type and language of posts. */
	public function get_results( array $query ): array {
		$rows = [];

		foreach ( $query[1] as $id ) {
			if ( isset( $GLOBALS['posts'][ $id ] ) ) {
				$post   = $GLOBALS['posts'][ $id ];
				$rows[] = (object) [
					'ID'          => (string) $id,
					'post_title'  => $post->post_title,
					'post_status' => $post->post_status,
					'post_type'   => $post->post_type,
					'locale'      => $GLOBALS['meta'][ $id ]['_jpkcom_simplelang_language'][0] ?? null,
				];
			}
		}

		return $rows;
	}
};

function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	$GLOBALS['hooks'][ $hook ][] = $callback;
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value;
}
function get_option( string $name, mixed $default_value = false ): mixed {
	return $GLOBALS['options'][ $name ] ?? $default_value;
}
function get_post( mixed $id = null ): ?WP_Post {
	return $id instanceof WP_Post ? $id : ( $GLOBALS['posts'][ $id ] ?? null );
}
function get_post_type( mixed $id = null ): string|false {
	return get_post( $id )->post_type ?? false;
}
function get_post_status( mixed $id = null ): string|false {
	return get_post( $id )->post_status ?? false;
}
function get_post_types( array $args = [], string $output = 'names' ): array {
	$names = array_combine( array_keys( $GLOBALS['types'] ), array_keys( $GLOBALS['types'] ) );

	return $output === 'names' ? $names : array_map( static fn( $name ) => (object) [ 'name' => $name, 'label' => $name ], $names );
}
function get_post_type_object( string $type ): object {
	return (object) [ 'cap' => (object) [ 'edit_post' => 'edit_post' ] ];
}
function is_post_type_viewable( mixed $type ): bool {
	return isset( $GLOBALS['types'][ $type ] );
}
function get_post_status_object( string $status ): object {
	return (object) [ 'label' => $status ];
}
function _prime_post_caches( array $ids, bool $terms = true, bool $meta = true ): void {}
function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
	$values = $GLOBALS['meta'][ $id ][ $key ] ?? [];

	return $single ? ( $values[0] ?? '' ) : array_values( $values );
}
function add_post_meta( int $id, string $key, mixed $value ): void {
	$GLOBALS['meta'][ $id ][ $key ][] = (string) $value;
}
function delete_post_meta( int $id, string $key, mixed $value = '' ): void {
	$GLOBALS['meta'][ $id ][ $key ] = $value === '' ? [] : array_values( array_diff( $GLOBALS['meta'][ $id ][ $key ] ?? [], [ (string) $value ] ) );
}
function current_user_can( string $cap, mixed ...$args ): bool {
	if ( $cap === 'read_post' ) {
		return ! in_array( $args[0], $GLOBALS['unread'], true );
	}

	return isset( $GLOBALS['posts'][ $args[0] ] ) && ! in_array( $args[0], $GLOBALS['locked'], true );
}
function get_permalink( mixed $id = 0 ): string {
	return 'https://example.test/' . $id . '/';
}
function get_available_languages(): array {
	return [ 'de_DE', 'fr_FR', 'it_IT' ];
}
function wp_get_available_translations(): array {
	return [];
}
function get_locale(): string {
	return 'de_DE';
}
function wp_verify_nonce( mixed $nonce, mixed $action ): bool {
	return $nonce === 'ok';
}
function wp_nonce_field( string $action, string $name ): void {
	echo '<input type="hidden" name="' . $name . '" value="ok" />';
}
function sanitize_text_field( string $text ): string {
	return $text;
}
function sanitize_key( string $key ): string {
	return $key;
}
function wp_unslash( mixed $value ): mixed {
	return $value;
}
function absint( mixed $value ): int {
	return abs( (int) $value );
}
function esc_html( mixed $text ): string {
	return htmlspecialchars( (string) $text );
}
function esc_attr( mixed $text ): string {
	return htmlspecialchars( (string) $text );
}
function esc_url( string $url ): string {
	return $url;
}
function __( string $text, string $domain = '' ): string {
	return $text;
}
function _n( string $one, string $many, int $count, string $domain = '' ): string {
	return $count === 1 ? $one : $many;
}
function esc_html__( string $text, string $domain = '' ): string {
	return $text;
}
function esc_html_e( string $text, string $domain = '' ): void {
	echo $text;
}
function esc_attr_e( string $text, string $domain = '' ): void {
	echo $text;
}
function selected( mixed $a, mixed $b = true ): string {
	echo $a === $b ? ' selected="selected"' : '';
	return '';
}
function checked( mixed $a, mixed $b = true ): void {}
function wp_enqueue_script( mixed ...$args ): void {}
function add_meta_box( string $id, string $title, callable $callback, string $type, mixed ...$args ): void {
	$GLOBALS['boxes'][] = $type;
}

require dirname( __DIR__ ) . '/includes/frontend-language.php';
require dirname( __DIR__ ) . '/includes/admin-settings.php';
require dirname( __DIR__ ) . '/includes/hreflang-translations.php';

$passed = 0;
$failed = 0;

function check( string $name, mixed $actual, mixed $expected ): void {
	global $passed, $failed;

	if ( $actual === $expected ) {
		++$passed;
		echo "  ok   {$name}\n";
		return;
	}

	++$failed;
	echo "  FAIL {$name}\n         expected " . json_encode( $expected ) . "\n         got      " . json_encode( $actual ) . "\n";
}

/**
 * Start over with these posts: id => [ locale, links, status, type ].
 */
function site( array $posts, array $locked = [], array $unread = [] ): void {
	$GLOBALS['posts']  = [];
	$GLOBALS['meta']   = [];
	$GLOBALS['locked'] = $locked;
	$GLOBALS['unread'] = $unread;
	unset( $GLOBALS['options']['sticky_posts'] );

	foreach ( $posts as $id => $post ) {
		$GLOBALS['posts'][ $id ] = new WP_Post(
			(object) [
				'ID'          => $id,
				'post_title'  => 'Title ' . $id,
				'post_status' => $post[2] ?? 'publish',
				'post_type'   => $post[3] ?? 'post',
			]
		);
		$GLOBALS['meta'][ $id ]  = [
			'_jpkcom_simplelang_language'     => $post[0] === '' ? [] : [ $post[0] ],
			'_jpkcom_simplelang_translations' => array_map( 'strval', $post[1] ?? [] ),
		];
	}
}

/** All links, sorted. */
function links(): array {
	$out = [];

	foreach ( array_keys( $GLOBALS['posts'] ) as $id ) {
		$ids = array_map( 'intval', get_post_meta( $id, '_jpkcom_simplelang_translations' ) );
		sort( $ids );
		$out[ $id ] = $ids;
	}

	return $out;
}

/** The rendered meta box of a post. */
function box( int $id ): string {
	ob_start();
	jpkcom_simplelang_render_translations_meta_box( $GLOBALS['posts'][ $id ] );
	return (string) ob_get_clean();
}

/** What a browser submits for a rendered box. */
function form( string $html ): array {
	$form = [];

	preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $html, $inputs, PREG_SET_ORDER );
	foreach ( $inputs as $input ) {
		$form[ $input[1] ] = $input[2];
	}

	preg_match_all( '/<option\s+value="(\d+)"([^>]*)>/', $html, $options, PREG_SET_ORDER );
	foreach ( $options as $option ) {
		if ( str_contains( $option[2], 'selected' ) && ! str_contains( $option[2], 'disabled' ) ) {
			$form['jpkcom_simplelang_translations'][] = $option[1];
		}
	}

	return $form;
}

/** Submit a form for a post. */
function submit( int $id, array $form ): void {
	$_POST = $form;
	foreach ( $GLOBALS['hooks']['save_post'] as $callback ) {
		$callback( $id, $GLOBALS['posts'][ $id ] );
	}
}

/** Open the box, change the selection, save. */
function save( int $id, array $add = [], array $remove = [] ): void {
	$form = form( box( $id ) );
	$form['jpkcom_simplelang_translations'] = array_diff( array_merge( $form['jpkcom_simplelang_translations'] ?? [], $add ), $remove );
	submit( $id, $form );
}

/** href per hreflang value. */
function tags( int $id, array $links ): array {
	ob_start();
	jpkcom_simplelang_output_hreflang_tags( $id, $links );
	preg_match_all( '/hreflang="([^"]+)" href="[^"]*\/(\d+)\/"/', (string) ob_get_clean(), $found );
	return array_combine( $found[1], array_map( 'intval', $found[2] ) );
}

echo "jpkcom-simple-lang: translation links\n";

/* --- hreflang query ----------------------------------------------------- */

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'fr_FR', [ 1 ] ], 8 => [ 'de_DE' ], 9 => [ 'it_IT' ] ] );
$expected = [ 'de-DE' => 1, 'fr-FR' => 2, 'x-default' => 1 ];
check( 'a linked pair is annotated', tags( 1, [ 2 ] ), $expected );
$GLOBALS['options']['sticky_posts'] = [ 8, 9 ];
check( 'sticky posts do not replace or extend the annotation', tags( 1, [ 2 ] ), $expected );
check( 'nor on the other page of the pair', tags( 2, [ 1 ] ), $expected );

site( [ 1 => [ 'de_DE', [ 2 ], 'publish', 'hidden' ], 2 => [ 'fr_FR', [ 1 ], 'publish', 'hidden' ] ] );
check( 'a type excluded from search is annotated', tags( 1, [ 2 ] ), $expected );

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'fr_FR', [ 1 ], 'draft' ] ] );
check( 'a draft is not annotated', tags( 1, [ 2 ] ), [ 'de-DE' => 1, 'x-default' => 1 ] );

/* --- attachments --------------------------------------------------------- */

check( 'attachments cannot be enabled', jpkcom_simplelang_sanitize_post_types( [ 'post', 'attachment', 'hidden' ] ), [ 'post', 'hidden' ] );
ob_start();
jpkcom_simplelang_enabled_post_types_field();
check( 'attachments are not offered in the settings', str_contains( (string) ob_get_clean(), 'attachment' ), false );
$GLOBALS['options']['jpkcom_simplelang_enabled_post_types'][] = 'attachment';
foreach ( $GLOBALS['hooks']['add_meta_boxes'] as $callback ) {
	$callback();
}
check( 'a stored attachment setting shows no meta box', array_unique( $GLOBALS['boxes'] ), [ 'post', 'page', 'hidden' ] );
array_pop( $GLOBALS['options']['jpkcom_simplelang_enabled_post_types'] );

/* --- merging sets --------------------------------------------------------- */

site( [ 1 => [ 'de_DE' ], 2 => [ 'en_US', [ 3 ] ], 3 => [ 'fr_FR', [ 2 ] ] ] );
save( 1, [ 2 ] );
check( 'linking to one member joins the whole set', links(), [ 1 => [ 2, 3 ], 2 => [ 1, 3 ], 3 => [ 1, 2 ] ] );
save( 1, [], [ 3 ] );
check( 'an explicit removal wins', links(), [ 1 => [ 2 ], 2 => [ 1 ], 3 => [] ] );
save( 1, [], [ 2 ] );
check( 'removing the last link empties both sides', links(), [ 1 => [], 2 => [], 3 => [] ] );

site( [ 1 => [ 'de_DE', [ 2, 3 ] ], 2 => [ 'en_US', [ 1, 3 ] ], 3 => [ 'fr_FR', [ 1, 2 ] ] ] );
save( 1, [], [ 2, 3 ] );
check( 'leaving a set keeps the others together', links(), [ 1 => [], 2 => [ 3 ], 3 => [ 2 ] ] );

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ] ], 3 => [ 'fr_FR', [ 4 ] ], 4 => [ 'it_IT', [ 3 ] ] ] );
save( 1, [ 3 ] );
check( 'two sets without a common language are merged', links(), [ 1 => [ 2, 3, 4 ], 2 => [ 1, 3, 4 ], 3 => [ 1, 2, 4 ], 4 => [ 1, 2, 3 ] ] );

$two_english = [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ] ], 3 => [ 'fr_FR', [ 4, 5 ] ], 4 => [ 'en_US', [ 3, 5 ] ], 5 => [ 'it_IT', [ 3, 4 ] ] ];
site( $two_english );
save( 1, [ 3 ] );
check( 'with a common language only the selected post changes over', links(), [ 1 => [ 2, 3 ], 2 => [ 1, 3 ], 3 => [ 1, 2 ], 4 => [ 5 ], 5 => [ 4 ] ] );
site( $two_english );
save( 1, [ 3, 5 ] );
check( 'and every other post selected with it', links(), [ 1 => [ 2, 3, 5 ], 2 => [ 1, 3, 5 ], 3 => [ 1, 2, 5 ], 4 => [], 5 => [ 1, 2, 3 ] ] );

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ] ], 3 => [ 'en_US' ], 4 => [ 'de_DE' ] ] );
$before = links();
save( 1, [ 3, 4 ] );
check( 'a language that is taken is not added a second time', links(), $before );

site( [ 1 => [ 'en_US', [ 2, 3 ] ], 2 => [ 'en_US', [ 1, 3 ] ], 3 => [ 'fr_FR', [ 1, 2 ] ] ] );
save( 1 );
check( 'changing the language to a taken one drops the other post', links(), [ 1 => [ 3 ], 2 => [], 3 => [ 1 ] ] );

/* --- sets broken by older versions ---------------------------------------- */

$broken = [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ] ], 3 => [ 'fr_FR', [ 2 ] ] ];
$healed = [ 1 => [ 2, 3 ], 2 => [ 1, 3 ], 3 => [ 1, 2 ] ];
foreach ( [ 1, 2, 3 ] as $id ) {
	site( $broken );
	save( $id );
	check( "a broken set heals when post {$id} is saved", links(), $healed );
}

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 3 ] ], 3 => [ 'de_DE', [ 2 ] ] ] );
$before = links();
save( 1 );
check( 'an unchanged save does not take a post out of an intact set', links(), $before );

site( [ 1 => [ 'de_DE', [ 2, 99 ] ], 2 => [ 'en_US', [ 1, 99 ] ] ] );
save( 1 );
check( 'links to deleted posts are cleaned up', links(), [ 1 => [ 2 ], 2 => [ 1 ] ] );

/* --- posts the user cannot edit -------------------------------------------- */

site( [ 6 => [ 'de_DE', [ 7 ] ], 7 => [ 'fr_FR', [ 6 ] ], 9 => [ 'de_DE', [], 'draft' ] ], [ 6, 7 ] );
$before = links();
save( 9, [ 7 ] );
check( 'a foreign pair is not taken apart by a competing translation', links(), $before );

site( [ 6 => [ 'de_DE', [ 7 ] ], 7 => [ 'fr_FR', [ 6 ] ], 9 => [ 'it_IT', [], 'draft' ] ], [ 6, 7 ] );
save( 9, [ 7 ] );
check( 'a missing language can be added to a foreign set', links(), [ 6 => [ 7, 9 ], 7 => [ 6, 9 ], 9 => [ 6, 7 ] ] );
check( 'and the box shows these links as fixed', substr_count( box( 9 ), 'disabled="disabled"' ), 2 );
$before = links();
save( 9 );
check( 'saving again keeps them', links(), $before );
save( 9, [], [ 6, 7 ] );
check( 'a crafted removal is refused', links(), $before );
submit( 9, [ 'jpkcom_simplelang_translations_nonce' => 'ok', 'jpkcom_simplelang_translations_linked' => '6,7', 'jpkcom_simplelang_translations_removed' => '6,7' ] );
check( 'also through the list of removals', links(), $before );

site( [ 1 => [ 'de_DE', [ 2, 3 ] ], 2 => [ 'en_US', [ 1, 3 ] ], 3 => [ 'fr_FR', [ 1, 2 ] ] ], [ 3 ] );
$before = links();
save( 1, [], [ 2 ] );
check( 'nothing leaves a set that a foreign post links to', links(), $before );

site( [ 1 => [ 'fr_FR', [ 2, 3 ] ], 2 => [ 'en_US', [ 1, 3 ] ], 3 => [ 'fr_FR', [ 1, 2 ] ] ], [ 3 ] );
$before = links();
save( 1 );
check( 'nor when the language changes to a taken one', links(), $before );

// One foreign set may gain a post, two foreign sets are not connected through it.
site( [ 6 => [ 'de_DE', [] ], 7 => [ 'fr_FR', [] ], 9 => [ 'it_IT', [], 'draft' ] ], [ 6, 7 ] );
save( 9, [ 6, 7 ] );
check( 'an own post does not connect two foreign posts', links(), [ 6 => [ 9 ], 7 => [], 9 => [ 6 ] ] );
site( [ 6 => [ 'de_DE', [] ], 7 => [ 'fr_FR', [] ], 9 => [ 'it_IT', [], 'draft' ] ], [ 6 ] );
save( 9, [ 6, 7 ] );
check( 'with the right to edit one of them it does', links(), [ 6 => [ 7, 9 ], 7 => [ 6, 9 ], 9 => [ 6, 7 ] ] );

// 2 leaves in the same save in which 3 would join, and 3 may not be edited.
site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ] ], 3 => [ 'fr_FR', [ 2 ] ] ], [ 3 ] );
save( 1, [ 3 ], [ 2 ] );
check( 'a foreign post that joins keeps its link to a post that leaves', in_array( 2, links()[3], true ), true );

/* --- what may be submitted -------------------------------------------------- */

site( [ 1 => [ 'de_DE' ], 2 => [ 'en_US', [], 'private' ], 3 => [ 'fr_FR', [], 'publish', 'attachment' ], 4 => [ 'it_IT', [], 'trash' ] ] );
save( 1, [ 2, 3, 4, 77, 1 ] );
check( 'only existing posts of enabled types and offered statuses are linked', links(), [ 1 => [], 2 => [], 3 => [], 4 => [] ] );

/* --- linked posts with another status ---------------------------------------- */

foreach ( [ 'private', 'trash', 'archived' ] as $status ) {
	site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ], $status ] ] );
	check( "a linked {$status} post is offered", str_contains( box( 1 ), 'Title 2 (' . $status . ')' ), true );
	save( 1 );
	check( "saving keeps the link to a {$status} post", links(), [ 1 => [ 2 ], 2 => [ 1 ] ] );
	save( 1, [], [ 2 ] );
	check( "a {$status} post can be unlinked", links(), [ 1 => [], 2 => [] ] );
}

site( [ 1 => [ 'de_DE', [ 2 ] ], 2 => [ 'en_US', [ 1 ], 'private' ] ], [ 2 ], [ 2 ] );
check( 'the title of a private post stays hidden from users who may not read it', str_contains( box( 1 ), 'Title 2' ), false );
check( 'the post is still listed', str_contains( box( 1 ), 'value="2"' ), true );

/* --- several saves from one block editor session -------------------------------- */

site( [ 1 => [ 'de_DE' ], 2 => [ 'en_US', [ 3 ] ], 3 => [ 'fr_FR', [ 2 ] ] ] );
$form = form( box( 1 ) );
$form['jpkcom_simplelang_translations'] = [ '2' ];
submit( 1, $form );
submit( 1, $form );
check( 'a second save of the same form does not drop joined posts', links(), [ 1 => [ 2, 3 ], 2 => [ 1, 3 ], 3 => [ 1, 2 ] ] );
$form['jpkcom_simplelang_translations']         = [];
$form['jpkcom_simplelang_translations_removed'] = '2';
submit( 1, $form );
check( 'a post deselected after the first save is removed', links(), [ 1 => [ 3 ], 2 => [], 3 => [ 1 ] ] );

site( [ 1 => [ 'de_DE', [ 2, 3 ] ], 2 => [ 'en_US', [ 1, 3 ], 'private' ], 3 => [ 'fr_FR', [ 1, 2 ] ] ] );
submit( 1, [ 'jpkcom_simplelang_translations_nonce' => 'ok' ] );
check( 'a form opened before the update removes only what it offered', links(), [ 1 => [ 2 ], 2 => [ 1 ], 3 => [] ] );

/* --- size of the meta box --------------------------------------------------------- */

$many = [ 1 => [ 'de_DE', [ 25 ] ] ];
for ( $i = 2; $i <= 30; $i++ ) {
	$many[ $i ] = [ 'en_US' ];
}
$many[25] = [ 'fr_FR', [ 1 ] ];
site( $many );
$GLOBALS['queries'] = [];
$html = box( 1 );
check( 'below the limit every post is listed', substr_count( $html, '<option' ), 29 );
check( 'and there is no search field', str_contains( $html, 'type="search"' ), false );
check( 'the query fetches IDs only', array_unique( array_map( static fn( $args ) => $args['fields'] ?? '', $GLOBALS['queries'] ) ), [ 'ids' ] );
$GLOBALS['filters']['jpkcom_simplelang_translation_list_limit'] = static fn() => 10;
$html = box( 1 );
check( 'above the limit the list is short', substr_count( $html, '<option' ), 11 );
check( 'has a search field', str_contains( $html, 'type="search"' ), true );
check( 'and still holds the linked post', (bool) preg_match( '/value="25"[^>]*selected/', $html ), true );
$before = links();
save( 1 );
check( 'saving the short list changes nothing', links(), $before );

printf( "\n  %d passed, %d failed\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
