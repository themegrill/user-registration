<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression for restricted page-builder pages staying public.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting.ClassComment, Squiz.Commenting.FunctionComment, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Generic.CodeAnalysis.UnusedFunctionParameter

require __DIR__ . '/bootstrap.php';

define( 'WPINC', 'wp-includes' );

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][] = $callback; }
function apply_filters( $hook, $value ) {
	return $GLOBALS['forced'][ $hook ] ?? $value; }
function apply_shortcodes( $text ) {
	return $text; }
function do_shortcode( $text ) {
	return $text; }
function get_permalink( $id ) {
	return ''; }
function wp_login_url() {
	return ''; }
function wp_registration_url() {
	return ''; }
function get_posts( $args ) {
	return array(); }
function ur_string_to_bool( $value ) {
	return (bool) $value; }
function urcr_get_template( $name, $args ) {
	echo 'CARD:' . $args['message']; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
function urcr_locate_template( $name ) {
	return $name; }
function get_post_meta( $id, $key, $single ) {
	return $GLOBALS['meta'][ $key ] ?? ''; }
function is_singular( $type = '' ) {
	return $GLOBALS['singular'] && ( ! $type || $type === $GLOBALS['type'] ); }
function is_embed() {
	return $GLOBALS['embed']; }
function get_queried_object_id() {
	return 7; }
function wpautop( $text ) {
	return $text; }
function shortcode_unautop( $text ) {
	return $text; }
function wp_is_block_theme() {
	return $GLOBALS['block_theme']; }

foreach ( array( 'urcr_set_restricted_page', 'urcr_get_restricted_page_content', 'urcr_should_replace_page_template', 'urcr_apply_content_restriction' ) as $name ) {
	eval( security_function( 'modules/content-restriction/functions-urcr-core.php', $name ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production function.
}
foreach ( array( 'replace_restricted_page_template', 'urcr_apply_restriction_template_to_post' ) as $name ) {
	eval( security_function( 'modules/content-restriction/class-urcr-frontend.php', $name ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production function.
}

eval( 'class DripRunner { ' . str_replace( 'function show', 'public static function show', security_function( 'modules/content-drip/includes/Frontend.php', 'show_content_drip_message' ) ) . ' }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads the exact production method.

/** Restrict post 7 through the real handler and return the template WordPress would load. */
function restricted_template( $content, $action, $state = array() ) {
	unset( $GLOBALS['urcr_restricted_page'] );
	$defaults = array(
		'filters'     => array(),
		'forced'      => array(),
		'meta'        => array(),
		'caps'        => array(),
		'singular'    => true,
		'type'        => 'page',
		'embed'       => false,
		'block_theme' => false,
	);
	foreach ( array_merge( $defaults, $state ) as $key => $value ) {
		$GLOBALS[ $key ] = $value;
	}

	$target = (object) array(
		'ID'           => $state['post_id'] ?? 7,
		'post_content' => $content,
	);
	if ( 'drip' === $action ) {
		DripRunner::show_content_drip_message( array( 'message' => 'Members' ), $target );
	} elseif ( 'legacy' === $action ) {
		urcr_apply_restriction_template_to_post( $target, 'Members' );
	} else {
		urcr_apply_content_restriction( array( $action ), $target );
	}
	return replace_restricted_page_template( 'builder.php' );
}

$message    = array(
	'type'    => 'message',
	'message' => 'Members',
);
$form       = array(
	'type'    => 'ur-form',
	'ur_form' => 3,
);
$shortcodes = array(
	'type'      => 'shortcode',
	'shortcode' => array(
		'tag'  => 'x',
		'args' => '1',
	),
);

foreach ( array( $message, $form, $shortcodes, 'legacy', 'drip' ) as $case ) {
	$label = is_array( $case ) ? $case['type'] : $case;
	security_assert( 'urcr-restricted-page.php' === restricted_template( '', $case ), "A builder page is replaced: $label" );
	security_assert( 'builder.php' === restricted_template( 'Real content', $case ), "An ordinary page keeps its template: $label" );
}
security_assert( 'urcr-restricted-page.php' === restricted_template( '', $message, array( 'type' => 'portfolio' ) ), 'Custom post types are covered' );

// The first rule decides whether the page was empty, because a second one sees the message.
restricted_template( '', $message );
$again = (object) array(
	'ID'           => 7,
	'post_content' => 'CARD:Members',
);
urcr_apply_content_restriction( array( $message ), $again );
security_assert( 'urcr-restricted-page.php' === replace_restricted_page_template( 'builder.php' ), 'A second rule does not reopen the page' );

// Beaver Builder and SiteOrigin keep text in post_content.
security_assert( 'builder.php' === restricted_template( 'Text', $message, array( 'meta' => array( '_fl_builder_enabled' => 1 ) ) ), 'Leftover Beaver Builder data is ignored when the builder is off' );
eval( 'class FLBuilder {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Defines the builder only from here on.
define( 'SITEORIGIN_PANELS_VERSION', '1' );
security_assert( 'urcr-restricted-page.php' === restricted_template( 'Text', $message, array( 'meta' => array( '_fl_builder_enabled' => 1 ) ) ), 'Beaver Builder pages are replaced' );
security_assert( 'urcr-restricted-page.php' === restricted_template( 'Text', $message, array( 'meta' => array( 'panels_data' => array( 1 ) ) ) ), 'SiteOrigin pages are replaced' );
security_assert( 'urcr-restricted-page.php' === restricted_template( 'Text', $message, array( 'forced' => array( 'urcr_replace_restricted_page_template' => true ) ) ), 'Other builders can opt in through the filter' );

// Paths that must stay as they were.
security_assert( 'builder.php' === restricted_template( '', $message, array( 'caps' => array( 'edit_post' ) ) ), 'People who can edit the page can still open its builder' );
security_assert( 'builder.php' === restricted_template( '', $message, array( 'type' => 'product' ) ), 'Products keep the WooCommerce template' );
security_assert( 'builder.php' === restricted_template( '', $message, array( 'singular' => false ) ), 'Archives keep their template' );
security_assert( 'builder.php' === restricted_template( '', $message, array( 'post_id' => 8 ) ), 'A restricted post in a secondary loop does not replace the page' );
security_assert( 'builder.php' === restricted_template( '', $message, array( 'embed' => true ) ), 'Embeds keep their template' );

// Classic themes print the message once, so a header that runs the_content must not get it again.
restricted_template( '', $message );
security_assert( empty( $GLOBALS['filters']['the_content'] ), 'Classic themes do not filter the_content' );

// Block themes keep a template that has a Post Content block and only replace that block.
$canvas = ABSPATH . 'wp-includes/template-canvas.php';
$own    = '<!-- wp:post-title /--><!-- wp:post-content /-->';

$GLOBALS['_wp_current_template_content'] = $own;
security_assert( restricted_template( '', $message, array( 'block_theme' => true ) ) === $canvas, 'Block themes keep the block template' );
security_assert( $GLOBALS['_wp_current_template_content'] === $own, 'A template with a Post Content block is untouched' );
$filter   = $GLOBALS['filters']['render_block_core/post-content'][0];
$instance = (object) array( 'context' => array( 'postId' => 7 ) );
security_assert( '<main class="x">CARD:Members</main>' === $filter( '<main class="x">Builder layout</main>', array(), $instance ), 'The builder layout is replaced inside its wrapper' );
security_assert( 'CARD:Members' === $filter( '', array(), $instance ), 'An empty block still shows the message' );
$instance->context['postId'] = 8;
security_assert( 'Other post' === $filter( 'Other post', array(), $instance ), 'Other posts on the page are left alone' );

// A template without that block holds the restricted content itself, and a PHP template sets none.
foreach ( array( '<p>SECRET</p>', null ) as $own ) {
	$GLOBALS['_wp_current_template_content'] = $own;
	restricted_template( '', $message, array( 'block_theme' => true ) );
	security_assert( false === strpos( $GLOBALS['_wp_current_template_content'], 'SECRET' ) && false !== strpos( $GLOBALS['_wp_current_template_content'], 'wp:post-content' ), 'A template without a Post Content block is replaced' );
}

eval( 'namespace Elementor; class Plugin {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Defines Elementor only from here on.
function urcr_is_elementor_content_restricted() {
	return false; }
security_assert( 'builder.php' === restricted_template( '', $message, array( 'meta' => array( '_elementor_edit_mode' => 'builder' ) ) ), 'Elementor pages keep their own handling' );
