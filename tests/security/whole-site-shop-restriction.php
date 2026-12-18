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
eval( security_function( $core, 'urcr_is_access_rule_enabled' ) );
eval( security_function( $core, 'urcr_is_action_specified' ) );
eval( security_function( $core, 'urcr_is_target_post' ) );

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
