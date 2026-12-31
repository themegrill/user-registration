<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression: a Whole Site rule must reach the WooCommerce shop page handler for a non-member.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Squiz.PHP.Eval.Discouraged

require __DIR__ . '/bootstrap.php';

class WP_Post {
	public $ID;
	public $post_type    = 'product';
	public $post_content = 'Product content';
	public function __construct( $id ) {
		$this->ID = $id; }
}

function is_embed() {
	return false; }
function is_singular() {
	return false; }
function is_super_admin() {
	return false; }
function is_plugin_active( $plugin ) {
	return false; }
function get_queried_object_id() {
	return 0; }
function get_queried_object() {
	return null; }
function get_post( $id ) {
	return new WP_Post( $id ); }
function get_post_meta( $id, $key, $single = false ) {
	return ''; }
function do_action( $hook ) {}
function wp_list_pluck( $list, $field ) {
	return array_column( $list, $field ); }
function ur_string_to_bool( $value ) {
	return true === $value || 'yes' === $value || '1' === $value; }
function urcr_get_access_rule_posts() {
	return array_map(
		function ( $rule ) {
			return (object) array( 'post_content' => json_encode( $rule ) ); },
		$GLOBALS['access_rules']
	); }
function urcr_is_allow_access( $logic_map, $target_post ) {
	return $GLOBALS['user_is_member']; }
function urcr_apply_content_restriction( $actions, &$target_post = null ) {
	$target_post->post_content = 'Members only.';
	return true; }
function apply_filters( $hook, $value ) {
	if ( 'urcr_restrict_page' === $hook ) {
		$GLOBALS['restrict_page_calls'] = ( $GLOBALS['restrict_page_calls'] ?? 0 ) + 1;
		return ! empty( $GLOBALS['is_shop'] );
	}
	return $value; }
function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['filters'][ $hook ][] = $callback; }

$core = 'modules/content-restriction/functions-urcr-core.php';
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
eval( security_function( $core, 'urcr_is_access_rule_enabled' ) );
eval( security_function( $core, 'urcr_is_action_specified' ) );
eval( security_function( $core, 'urcr_is_target_post' ) );
eval( security_function( $core, 'urcr_uses_legacy_restrict_rules' ) );
eval( security_function( $core, 'urcr_is_rule_neutral' ) );

$frontend = 'modules/content-restriction/class-urcr-frontend.php';
eval(
	'class WholeSiteShopRunner { private $restricted_post_ids = array(); private '
	. security_function( $frontend, 'get_all_access_rules' )
	. ' private '
	. security_function( $frontend, 'apply_loop_content_restriction' )
	. ' private '
	. security_function( $frontend, 'replace_loop_content' )
	. ' public '
	. security_function( $frontend, 'restrict_whole_site' )
	. ' }'
);

function whole_site_run( $is_shop, $is_member ) {
	$GLOBALS['is_shop']             = $is_shop;
	$GLOBALS['user_is_member']      = $is_member;
	$GLOBALS['filters']             = array();
	$GLOBALS['restrict_page_calls'] = 0;
	$GLOBALS['post']                = new WP_Post( 10 );
	$template                       = ( new WholeSiteShopRunner() )->restrict_whole_site( 'archive-product.php' );
	return array(
		'template' => $template,
		'loop'     => isset( $GLOBALS['filters']['the_content'] ),
	);
}

$GLOBALS['access_rules'] = array(
	array(
		'enabled'         => true,
		'logic_map'       => array(
			'type'       => 'group',
			'logic_gate' => 'AND',
			'conditions' => array(
				array(
					'type'  => 'roles',
					'value' => array( 'editor' ),
				),
			),
		),
		'target_contents' => array( array( 'type' => 'whole_site' ) ),
		'actions'         => array(
			array(
				'type'           => 'message',
				'access_control' => 'access',
			),
		),
	),
);

// Shop page, visitor without access: the shop handler runs, so the product loop is replaced by the message.
$result = whole_site_run( true, false );
security_assert( 1 === $GLOBALS['restrict_page_calls'], 'The Whole Site rule reaches the urcr_restrict_page shop handler' );
security_assert( ! $result['loop'], 'A handled shop page is not also run through the loop content replacement' );
security_assert( 'archive-product.php' === $result['template'], 'The theme template is kept on the shop page' );

// Other archive, visitor without access: the handler declines and the loop message is used, as before.
$result = whole_site_run( false, false );
security_assert( 1 === $GLOBALS['restrict_page_calls'], 'The handler is asked about every archive' );
security_assert( $result['loop'], 'A non shop archive still gets the loop content replacement' );

// Shop page, visitor with access: nothing is restricted.
$result = whole_site_run( true, true );
security_assert( 0 === $GLOBALS['restrict_page_calls'] && ! $result['loop'], 'A visitor with access keeps the shop page untouched' );

class WP_Query {
	public $posts         = array( 'product' );
	public $post_count    = 1;
	public $found_posts   = 1;
	public $max_num_pages = 1;
}
function is_shop() {
	return 'shop' === $GLOBALS['view']; }
function is_post_type_archive( $type ) {
	return 'archive' === $GLOBALS['view']; }
function is_product_taxonomy() {
	return 'taxonomy' === $GLOBALS['view']; }
function remove_all_actions( $hook ) {}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][]                = $hook;
	$GLOBALS['accepted_args'][ $hook ][] = array( $callback, $args ); }
function do_shortcode( $content ) {
	return $content; }
/** Evaluate a fresh copy of the real handler, since it keeps a once-per-request static. */
function load_shop_handler() {
	static $copies = 0;
	++$copies;
	$name = "urwc_handle_shop_restriction_copy{$copies}";
	eval( str_replace( 'function urwc_handle_shop_restriction(', "function {$name}(", security_function( 'modules/functions-ur-modules.php', 'urwc_handle_shop_restriction' ) ) );
	return $name;
}

function shop_handler_run( $view, $calls = 1 ) {
	$GLOBALS['view']     = $view;
	$GLOBALS['actions']  = array();
	$GLOBALS['wp_query'] = new WP_Query();
	$handler             = load_shop_handler();
	for ( $i = 0; $i < $calls; $i++ ) {
		$handled = $handler( false, array( 'actions' => array( array( 'type' => 'message' ) ) ), null );
	}
	return array( $handled, $GLOBALS['wp_query']->post_count, $GLOBALS['actions'] );
}

// The real shop handler hides the product loop on the shop and on product taxonomy archives, and ignores other views.
foreach ( array( 'shop', 'archive', 'taxonomy' ) as $view ) {
	list( $handled, $count, $actions ) = shop_handler_run( $view );
	security_assert( true === $handled && 0 === $count, "The product loop is emptied on the {$view} view" );
	security_assert( in_array( 'woocommerce_before_main_content', $actions, true ), "The rule message is queued on the {$view} view" );
}
// Astra passes an empty string to this hook, so ob_start must accept no arguments or it reads it as an output callback.
shop_handler_run( 'shop' );
foreach ( $GLOBALS['accepted_args']['woocommerce_no_products_found'] as $registered ) {
	if ( 'ob_start' === $registered[0] ) {
		security_assert( 0 === $registered[1], 'ob_start is registered with zero accepted arguments' );
		$ob_start_registered = true;
	}
}
security_assert( ! empty( $ob_start_registered ), 'ob_start is registered on woocommerce_no_products_found' );

list( $handled, $count, $actions ) = shop_handler_run( 'other' );
security_assert( false === $handled && 1 === $count && array() === $actions, 'Any other view is left alone by the shop handler' );

// Whole Site and Shop page rules can both reach the handler on one request: one message, and the second caller sees it handled.
list( $handled, $count, $actions ) = shop_handler_run( 'shop', 2 );
security_assert( true === $handled, 'A second call on the same request still reports the shop view as handled' );
security_assert( 1 === count( array_keys( $actions, 'woocommerce_before_main_content', true ) ), 'The rule message is queued once per request, not once per caller' );
