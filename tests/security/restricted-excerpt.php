<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for restricted post excerpts leaking on archives and the profile completeness gate.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting.ClassComment, Squiz.Commenting.FunctionComment, Squiz.Commenting.VariableComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.PHP.YodaConditions.NotYoda, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Formatting.MultipleStatementAlignment, Generic.CodeAnalysis.UnusedFunctionParameter

require __DIR__ . '/bootstrap.php';

class WP_Post {
	public $ID;
	public $post_content = '';
	public $post_excerpt = '';
	public function __construct( $id ) {
		$this->ID = $id; }
}
class WP_Query {
	private $main;
	public function __construct( $main = false ) {
		$this->main = $main; }
	public function is_feed() {
		return false; }
	public function is_embed() {
		return false; }
	public function is_search() {
		return false; }
	public function get( $key ) {
		return false; }
	public function is_main_query() {
		return $this->main; }
}
function add_action( $hook, $callback ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][] = array( $callback, $priority, $args ); }
function apply_filters( $hook, $value ) {
	if ( 'user_registration_process_smart_tags' === $hook && ! empty( $GLOBALS['smart_tag_hook'] ) ) {
		( $GLOBALS['smart_tag_hook'] )();
	}
	return $value; }
function get_post( $post = null ) {
	if ( null === $post ) {
		return $GLOBALS['post'] ?? null;
	}
	return $post instanceof WP_Post ? $post : ( $GLOBALS['posts'][ (int) $post ] ?? null ); }
function urcr_is_content_access_granted( $post ) {
	$id = $post instanceof WP_Post ? $post->ID : (int) $post;
	return ! in_array( $id, $GLOBALS['restricted'][ $GLOBALS['blog_id'] ] ?? array(), true ); }
function is_feed() {
	return ! empty( $GLOBALS['is_feed'] ); }
function wp_trim_words( $text, $length, $more ) {
	return trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test double.
function get_current_blog_id() {
	return $GLOBALS['blog_id']; }
function get_current_user_id() {
	return $GLOBALS['user_id']; }
function wp_get_current_user() {
	return (object) array( 'ID' => $GLOBALS['user_id'] ); }
function get_user_meta( $id, $key, $single ) {
	return $GLOBALS['completeness'][ $id ] ?? ''; }
function esc_html__( $text, $domain = '' ) {
	return $text; }
function wp_kses_post( $text ) {
	return $text; }
function is_singular() {
	return ! empty( $GLOBALS['is_singular'] ); }
function is_main_query() {
	return ! empty( $GLOBALS['is_main_query'] ); }
function get_queried_object_id() {
	return $GLOBALS['queried_object_id'] ?? 0; }
function apply_shortcodes( $text ) {
	return $text; }
function wp_login_url() {
	return 'login'; }
function wp_registration_url() {
	return 'register'; }
function urcr_paywall_meter_allows( $paywall, $post_id ) {
	return false; }
function urcr_get_template( $name, $args = array() ) {
	echo $args['message']; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.

// The real message sanitiser; with no HTML-tag shortcodes in these cases the core helper passes text through.
if ( ! function_exists( 'do_shortcodes_in_html_tags' ) ) {
	function do_shortcodes_in_html_tags( $content ) {
		return $content; }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	eval( 'function wp_kses_post( $value ) { return $value; }' );
}
$GLOBALS['shortcode_tags'] = $GLOBALS['shortcode_tags'] ?? array();
eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_sanitize_restriction_message' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production function.
eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_is_allow_access' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production function.
function ur_string_to_bool( $value ) {
	return in_array( $value, array( true, '1', 'yes', 'on', 'true' ), true ); }
function post_password_required( $post ) {
	return in_array( (int) $post, $GLOBALS['password_posts'] ?? array(), true ); }
function get_post_meta( $id, $key, $single ) {
	return $GLOBALS['override'][ $id ] ?? ''; }
function urcr_get_published_access_rules() {
	return array(); }
function urcr_find_deciding_rule( $rules, $post ) {
	return array(
		'access_granted'   => false,
		'restriction_rule' => $GLOBALS['rules'][ $post->ID ] ?? null,
	); }
function urcr_is_whole_site_restricted() {
	return ! empty( $GLOBALS['whole_site'] ); }
function urcr_build_paywall_teaser( $post ) {
	// A block inside the teaser can ask for the same post again.
	urcr_get_paywall_teaser( $post->ID );
	return "<p>Teaser {$post->ID}.</p>"; }
foreach ( array( 'urcr_apply_content_restriction', 'urcr_paywall_teaser_posts', 'urcr_get_paywall_teaser', 'urcr_find_paywall_teaser', 'urcr_get_paywall_settings', 'urcr_is_main_singular', 'urcr_get_paywall_teaser_excerpt' ) as $name ) {
	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', $name ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production function.
}
require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-syndication-restriction.php';

// The filters must run late so every theme block and REST read is covered.
security_assert(
	in_array( array( array( 'URCR_Syndication_Restriction', 'filter_excerpt' ), PHP_INT_MAX, 2 ), $GLOBALS['filters']['get_the_excerpt'] ?? array(), true ),
	'The excerpt filter is registered late and with the post argument'
);
security_assert(
	in_array( array( array( 'URCR_Syndication_Restriction', 'filter_content' ), PHP_INT_MAX, 1 ), $GLOBALS['filters']['the_content'] ?? array(), true ),
	'The content filter is registered late on the_content'
);

$GLOBALS['posts']      = array(
	1 => new WP_Post( 1 ),
	2 => new WP_Post( 2 ),
);
$GLOBALS['blog_id']    = 1;
$GLOBALS['restricted'] = array(
	1 => array( 1 ),
	2 => array(),
);
$GLOBALS['user_id']    = 0;
$GLOBALS['options']    = array( 'user_registration_content_restriction_message' => 'Members only.' );

security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret teaser', 1 ), 'A restricted post excerpt is blanked by ID' );
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret teaser', $GLOBALS['posts'][1] ), 'A restricted post excerpt is blanked by object' );
security_assert( 'Public teaser' === URCR_Syndication_Restriction::filter_excerpt( 'Public teaser', 2 ), 'An accessible post keeps its excerpt' );
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( '', 2 ), 'An empty excerpt stays empty' );
security_assert( 'Orphan' === URCR_Syndication_Restriction::filter_excerpt( 'Orphan', 99 ), 'An excerpt with no post behind it is left alone' );

// Switching blogs must not reuse blog 1's cached denial for a post with the same ID on blog 2.
$GLOBALS['blog_id'] = 2;
security_assert( 'Blog 2 teaser' === URCR_Syndication_Restriction::filter_excerpt( 'Blog 2 teaser', 1 ), 'Multisite cache key isolates decisions per blog ID' );
$GLOBALS['blog_id'] = 1;

// Secondary loop / archive content restriction via the_content.
$GLOBALS['is_singular']       = false;
$GLOBALS['is_main_query']     = false;
$GLOBALS['queried_object_id'] = 0;
$GLOBALS['post']              = $GLOBALS['posts'][1];
security_assert(
	false !== strpos( URCR_Syndication_Restriction::filter_content( 'Secret body' ), 'Members only.' ),
	'Restricted post content is replaced with the restriction message in archive/secondary loops'
);

$GLOBALS['post'] = $GLOBALS['posts'][2];
security_assert( 'Public body' === URCR_Syndication_Restriction::filter_content( 'Public body' ), 'Accessible post content is preserved in loops' );

// A post with a list teaser only ever outputs that teaser, even when another block or loop passes the full text.
$GLOBALS['blog_id'] = 3;
$GLOBALS['restricted'][3] = array( 1 );
$GLOBALS['post']          = $GLOBALS['posts'][1];
urcr_paywall_teaser_posts( 1, '<p>First paragraph.</p>' );
security_assert( 'First paragraph.' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 1 ), 'A handwritten excerpt is replaced by the teaser' );
security_assert( '<p>First paragraph.</p>' === URCR_Syndication_Restriction::filter_content( 'Secret body' ), 'The full text of another loop is replaced by the teaser' );
$GLOBALS['is_feed'] = true;
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 1 ), 'A feed never gets the teaser' );
$GLOBALS['is_feed'] = false;
$GLOBALS['blog_id'] = 1;
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 1 ), 'A teaser of one site is not used for the same post ID on another' );

// Single main post is left alone so urcr_apply_content_restriction() keeps ownership.
$GLOBALS['is_singular']       = true;
$GLOBALS['is_main_query']     = true;
$GLOBALS['queried_object_id'] = 1;
$GLOBALS['post']              = $GLOBALS['posts'][1];
$GLOBALS['wp_query']          = (object) array( 'post' => $GLOBALS['post'] );
security_assert( 'Rule custom form' === URCR_Syndication_Restriction::filter_content( 'Rule custom form' ), 'Single main post skips filter_content' );

// A second loop over the same page holds its own copy, which nothing rewrote.
$GLOBALS['post'] = new WP_Post( 1 );
security_assert(
	false !== strpos( URCR_Syndication_Restriction::filter_content( 'Secret body' ), 'Members only.' ),
	'A second loop over the restricted page is restricted too'
);

// The same second loop shows the content to someone the rule lets in.
$GLOBALS['queried_object_id'] = 2;
$GLOBALS['post']              = new WP_Post( 2 );
security_assert( 'Public body' === URCR_Syndication_Restriction::filter_content( 'Public body' ), 'A second loop keeps the content for an allowed user' );
$GLOBALS['queried_object_id'] = 1;

// A secondary query inside a singular public page still restricts restricted posts.
$GLOBALS['is_singular']       = true;
$GLOBALS['is_main_query']     = false;
$GLOBALS['queried_object_id'] = 2;
$GLOBALS['post']              = $GLOBALS['posts'][1];
security_assert(
	false !== strpos( URCR_Syndication_Restriction::filter_content( 'Secret body' ), 'Members only.' ),
	'Secondary query inside a singular page still restricts inaccessible posts'
);

// A list on a normal page or static homepage: no main query ever built a teaser for these posts.
$preview_rule = array(
	'actions' => array(
		array(
			'type'    => 'message',
			'paywall' => array( 'style' => 'preview' ),
		),
	),
);
$card_rule    = array( 'actions' => array( array( 'type' => 'message' ) ) );
$redirect     = $preview_rule;

$redirect['actions'][0]['type'] = 'redirect';

$GLOBALS['blog_id']        = 4;
$GLOBALS['restricted'][4]  = array( 11, 12, 13, 14, 15, 17 );
$GLOBALS['rules']          = array(
	11 => $preview_rule,
	12 => $card_rule,
	13 => $redirect,
	14 => $preview_rule,
	15 => $preview_rule,
	16 => $preview_rule,
	17 => $preview_rule,
);
$GLOBALS['override']       = array( 14 => '1' );
$GLOBALS['password_posts'] = array( 15 );
foreach ( range( 11, 17 ) as $id ) {
	$GLOBALS['posts'][ $id ] = new WP_Post( $id );
}
$list_content = static function ( $id ) {
	$GLOBALS['post'] = $GLOBALS['posts'][ $id ];
	return URCR_Syndication_Restriction::filter_content( 'Secret body' );
};
security_assert( 'Teaser 11.' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 11 ), 'A list on a normal page shows the teaser as excerpt' );
security_assert( '<p>Teaser 11.</p>' === $list_content( 11 ), 'A list on a normal page shows the teaser as content' );
foreach ( array(
	12 => 'A rule without a preview',
	13 => 'A redirect rule',
	14 => 'A post with its own restriction settings',
	15 => 'A password protected post',
) as $id => $name ) {
	security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', $id ), "$name has no teaser excerpt" );
	security_assert( false !== strpos( $list_content( $id ), 'Members only.' ), "$name keeps the restriction message" );
}
// Blog home and archives run the rules on each post of the main loop.
$own_settings = new WP_Post( 14 );
urcr_apply_content_restriction( $preview_rule['actions'], $own_settings );
security_assert( 'Members only.' === $own_settings->post_content, 'An archive shows only the card for a post with its own restriction settings' );
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 14 ), 'An archive keeps no teaser for that post' );

$placeholder = (object) array( 'ID' => 17 );
urcr_apply_content_restriction( $preview_rule['actions'], $placeholder );
security_assert( 'Members only.' === $placeholder->post_content, 'The placeholder of a restricted Posts page shows the card' );

security_assert( 'Secret body' === $list_content( 16 ), 'A visitor with access gets the full post in a list' );
$GLOBALS['whole_site'] = true;
security_assert( '' === URCR_Syndication_Restriction::filter_excerpt( 'Secret excerpt', 17 ), 'No teaser while the whole site is restricted' );
$GLOBALS['whole_site']        = false;
$GLOBALS['queried_object_id'] = 11;
security_assert( null === urcr_get_paywall_teaser( 11 ), 'A post on its own page has no list teaser' );
$GLOBALS['queried_object_id'] = 2;
$GLOBALS['blog_id']           = 1;
$GLOBALS['post']              = $GLOBALS['posts'][1];

// Re-entry while building the restriction message returns empty without recursing.
$inner_result                = null;
$GLOBALS['smart_tag_hook']   = static function () use ( &$inner_result ) {
	$inner_result = URCR_Syndication_Restriction::filter_content( 'Nested content' );
};
$outer_result                = URCR_Syndication_Restriction::filter_content( 'Secret body' );
$GLOBALS['smart_tag_hook']   = null;
security_assert( '' === $inner_result && false !== strpos( $outer_result, 'Members only.' ), 'Re-entrant the_content call returns empty without breaking outer message' );

// core/latest-posts in full_post mode filters restricted posts out of its secondary query.
$secondary_query = new WP_Query( false );
$latest_full     = array(
	'blockName' => 'core/latest-posts',
	'attrs'     => array(
		'displayPostContent'      => true,
		'displayPostContentRadio' => 'full_post',
	),
);
URCR_Syndication_Restriction::enter_latest_posts_block( null, $latest_full );
$filtered = URCR_Syndication_Restriction::filter_posts( array( $GLOBALS['posts'][1], $GLOBALS['posts'][2] ), $secondary_query );
URCR_Syndication_Restriction::leave_latest_posts_block( '' );
security_assert( 1 === count( $filtered ) && 2 === $filtered[0]->ID, 'Full-post Latest Posts block removes restricted posts from its query' );

// After leaving the block, ordinary secondary queries are untouched by filter_posts.
$unfiltered = URCR_Syndication_Restriction::filter_posts( array( $GLOBALS['posts'][1], $GLOBALS['posts'][2] ), $secondary_query );
security_assert( 2 === count( $unfiltered ), 'Secondary queries outside full-post Latest Posts are not removed by filter_posts' );

$gate = array(
	'type'  => 'profile_completeness',
	'value' => 50,
);

$GLOBALS['user_id'] = 0;
security_assert( false === urcr_is_allow_access( $gate, new WP_Post( 1 ) ), 'An anonymous visitor never passes the completeness gate' );

$GLOBALS['user_id']      = 7;
$GLOBALS['completeness'] = array( 7 => '' );
security_assert( false === urcr_is_allow_access( $gate, new WP_Post( 1 ) ), 'An empty stored percentage counts as 0, not 100' );

$GLOBALS['completeness'] = array( 7 => '0' );
security_assert( false === urcr_is_allow_access( $gate, new WP_Post( 1 ) ), 'A stored 0 percent stays 0' );

$GLOBALS['completeness'] = array( 7 => '80' );
security_assert( true === urcr_is_allow_access( $gate, new WP_Post( 1 ) ), 'A completed profile above the threshold passes' );
