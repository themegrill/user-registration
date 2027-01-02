<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Isolated regression: a page rule must still restrict that page when it is the Posts page.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

require __DIR__ . '/bootstrap.php';

class WP_Post {
	public $ID;
	public $post_type    = 'page';
	public $post_content = 'Page content';
	public function __construct( $id ) {
		$this->ID = $id; }
}
class Security_WPDB {
	public $posts = 'wp_posts';
	public function prepare( $query ) {
		return $query; }
	public function get_results( $query ) {
		return array_map(
			function ( $rule ) {
				return (object) array( 'post_content' => json_encode( $rule ) ); },
			$GLOBALS['access_rules']
		); }
}
$GLOBALS['wpdb'] = new Security_WPDB();

function is_super_admin() {
	return false; }
function is_singular() {
	return false; }
function is_home() {
	return ! empty( $GLOBALS['is_home'] ); }
function is_wp_error( $thing ) {
	return false; }
function apply_filters( $hook, $value ) {
	return $value; }
function do_action( $hook ) {}
function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['filters'][ $hook ][] = $callback; }
function wp_list_pluck( $list, $field ) {
	return array_column( $list, $field ); }
function ur_string_to_bool( $value ) {
	return true === $value || 'yes' === $value || '1' === $value; }
function urcr_is_allow_access( $logic_map, $target_post ) {
	return $GLOBALS['user_is_member']; }
function urcr_apply_content_restriction( $actions, &$target_post = null ) {
	$GLOBALS['restricted_ids'][] = $target_post->ID;
	$target_post->post_content   = 'Members only.';
	return true; }

$core = 'modules/content-restriction/functions-urcr-core.php';
eval( security_function( $core, 'urcr_is_access_rule_enabled' ) );
eval( security_function( $core, 'urcr_is_action_specified' ) );
eval( security_function( $core, 'urcr_normalize_taxonomy_target' ) );
eval( security_function( $core, 'urcr_is_target_post' ) );
eval( security_function( $core, 'urcr_get_access_rule_posts' ) );

$frontend = 'modules/content-restriction/class-urcr-frontend.php';
eval(
	'class PostsPageRestrictionRunner { private '
	. security_function( $frontend, 'get_all_access_rules' )
	. ' private '
	. security_function( $frontend, 'apply_loop_content_restriction' )
	. ' private '
	. security_function( $frontend, 'replace_loop_content' )
	. ' public '
	. security_function( $frontend, 'advanced_restriction_wc_with_access_rule' )
	. ' }'
);

function posts_page_run( $is_home, $is_member ) {
	$GLOBALS['is_home']        = $is_home;
	$GLOBALS['user_is_member'] = $is_member;
	$GLOBALS['filters']        = array();
	$GLOBALS['restricted_ids'] = array();
	$page                      = new WP_Post( 119 );
	$runner                    = new PostsPageRestrictionRunner();
	$template                  = $runner->advanced_restriction_wc_with_access_rule( 'index.php', $page );
	$content_filter            = $GLOBALS['filters']['the_content'][0] ?? null;
	return array(
		'template' => $template,
		'page'     => $page,
		'loop'     => $content_filter ? $content_filter( 'Secret post body' ) : 'Secret post body',
		'excerpt'  => isset( $GLOBALS['filters']['get_the_excerpt'] ),
	);
}

$GLOBALS['options']      = array( 'page_for_posts' => '119' );
$GLOBALS['access_rules'] = array(
	array(
		'enabled'         => true,
		'logic_map'       => array(
			'type'       => 'group',
			'logic_gate' => 'AND',
			'conditions' => array(
				array(
					'type'  => 'membership',
					'value' => array( '202' ),
				),
			),
		),
		'target_contents' => array(
			array(
				'type'  => 'wp_pages',
				'value' => array( '119' ),
			),
		),
		'actions'         => array(
			array(
				'type'           => 'message',
				'access_control' => 'access',
			),
		),
	),
);

// Blog index, visitor is not a member: every post in the loop shows the message.
$result = posts_page_run( true, false );
security_assert( 'index.php' === $result['template'], 'The theme template is kept on the Posts page' );
security_assert( 'Members only.' === $result['loop'], 'Loop post content is replaced with the restriction message on the Posts page' );
security_assert( $result['excerpt'], 'Loop post excerpts are replaced on the Posts page' );
security_assert( array( 119 ) === $GLOBALS['restricted_ids'], 'The Posts page ID reaches the restriction, so the same-page redirect guard works' );

// Blog index, visitor is a member: posts stay visible.
$result = posts_page_run( true, true );
security_assert( 'Secret post body' === $result['loop'], 'A member still sees the posts on the Posts page' );
security_assert( array() === $GLOBALS['restricted_ids'], 'No restriction is applied for a member' );

// Same page shown as a normal page: the page content itself is restricted, as before.
$result = posts_page_run( false, false );
security_assert( 'Members only.' === $result['page']->post_content, 'A normal page keeps its own content restriction' );
security_assert( ! isset( $GLOBALS['filters']['the_content'] ), 'A normal page does not touch loop content' );

// Another page is the Posts page: the rule for page 119 is applied to page 119 only, not as a loop.
$GLOBALS['options'] = array( 'page_for_posts' => '50' );
$result             = posts_page_run( true, false );
security_assert( array( 119 ) === $GLOBALS['restricted_ids'] && ! isset( $GLOBALS['filters']['the_content'] ), 'Only the configured Posts page gets loop restriction' );
