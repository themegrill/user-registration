<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: a taxonomy target restricts content in either stored shape.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames.listFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

const SHOP_PAGE_ID                              = 5;
$GLOBALS['options']['woocommerce_shop_page_id'] = SHOP_PAGE_ID;

function apply_filters( $hook, $value ) {
	return $value; }
function is_wp_error( $thing ) {
	return false; }
function is_super_admin() {
	return false; }
function is_singular() {
	return false; }
function is_shop() {
	return true; }
function wc_get_page_id( $page ) {
	return SHOP_PAGE_ID; }
function get_post_taxonomies( $post ) {
	return is_object( $post ) && 'page' === $post->post_type ? array() : array( 'category', 'product_cat' ); }
function get_the_terms( $post, $taxonomy ) {
	return 43 === $post->ID ? array() : array( (object) array( 'term_id' => 17 ) ); }
function wp_list_pluck( $list, $field ) {
	return array_column( $list, $field ); }
function wp_strip_all_tags( $text ) {
	return strip_tags( $text ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags ); }
function wp_slash( $value ) {
	return addslashes( $value ); }
function ur_string_to_bool( $value ) {
	return true === $value || 'yes' === $value; }
function ur_check_module_activation( $module ) {
	return true; }
function get_posts( $args ) {
	return $GLOBALS['drip_rules'] ?? array(); }
function get_post( $id ) {
	return null; }
function get_post_meta( $id, $key, $single = false ) {
	return ''; }
function update_post_meta( $id, $key, $value ) {}
function wp_insert_post( $post ) {
	$GLOBALS['inserted'] = $post;
	return 9; }
function urcr_is_allow_access( $logic_map, $target_post = null ) {
	return $logic_map['allow'] ?? true; }

$core = 'modules/content-restriction/functions-urcr-core.php';
foreach ( array( 'urcr_normalize_taxonomy_target', 'urcr_is_access_rule_enabled', 'urcr_is_action_specified', 'urcr_is_target_post' ) as $function ) {
	eval( security_function( $core, $function ) );
}
eval( security_function( 'includes/Functions/CoreFunctions.php', 'urcr_create_or_update_membership_rule' ) );

eval(
	'class DripRunner { public static '
	. security_function( 'modules/content-drip/includes/Frontend.php', 'is_target_post' )
	. ' }'
);
eval(
	'class ShopQueryRunner { public $rules; private function get_all_access_rules() { return $this->rules; } public '
	. security_function( 'modules/content-restriction/class-urcr-frontend.php', 'urcr_woocommerce_product_query' )
	. ' }'
);
eval(
	'class RuleSerializer { public static '
	. security_function( 'modules/content-restriction/class-urcr-abilities.php', 'rule' )
	. ' }'
);

function nested_target( $taxonomy, $terms ) {
	return array(
		'type'  => 'taxonomy',
		'value' => array(
			'taxonomy' => $taxonomy,
			'value'    => $terms,
		),
	);
}

$flat   = array(
	'type'     => 'taxonomy',
	'taxonomy' => 'category',
	'value'    => array( '17' ),
);
$nested = nested_target( 'category', array( '17' ) );
$post   = (object) array(
	'ID'          => 42,
	'post_type'   => 'post',
	'post_status' => 'publish',
);

foreach ( array( 'urcr_is_target_post', 'DripRunner::is_target_post' ) as $matcher ) {
	security_assert( true === $matcher( array( $flat ), $post ), $matcher . ' must match a flat target.' );
	security_assert( true === $matcher( array( $nested ), $post ), $matcher . ' must match a nested target.' );
	security_assert( false === $matcher( array( nested_target( 'category', array( '18' ) ) ), $post ), $matcher . ' must not match another term.' );
	security_assert( false === $matcher( array( nested_target( 'category', array() ) ), $post ), $matcher . ' must not match an empty term list.' );

	// A rule that does not cover this content must not claim it, or content drip would hold it back.
	$page     = (object) array(
		'ID'          => 44,
		'post_type'   => 'page',
		'post_status' => 'publish',
	);
	$no_terms = (object) array(
		'ID'          => 43,
		'post_type'   => 'post',
		'post_status' => 'publish',
	);
	$by_id    = array(
		'type'  => 'wp_pages',
		'value' => array( '44' ),
	);
	security_assert( false === $matcher( array( $nested ), $page ), $matcher . ' must not match content without the taxonomy.' );
	security_assert( false === $matcher( array( $nested ), $no_terms ), $matcher . ' must not match content without terms.' );
	security_assert( true === $matcher( array( $nested, $by_id ), $page ), $matcher . ' must still check the targets after a taxonomy one.' );
}

// The shop query hides the chosen product categories.
$query           = new class() {
	public $vars = array();
	public function get( $key ) {
		return $this->vars[ $key ] ?? null; }
	public function set( $key, $value ) {
		$this->vars[ $key ] = $value; }
};
$shop            = new ShopQueryRunner();
$shop->rules     = array(
	(object) array(
		'post_content' => json_encode(
			array(
				'enabled'         => true,
				'logic_map'       => array(),
				'target_contents' => array( nested_target( 'product_cat', array( '17' ) ) ),
				'actions'         => array(
					array(
						'type'           => 'message',
						'access_control' => 'restrict',
					),
				),
			)
		),
	),
);
$GLOBALS['post'] = $post;
// A restrict rule applies to a matching visitor, which urcr_is_allow_access() reports here.
$shop->urcr_woocommerce_product_query( $query );
security_assert( array( '17' ) === ( $query->vars['tax_query'][0]['terms'] ?? null ), 'The shop query must read a nested product category target.' );

$serialized = RuleSerializer::rule(
	array(
		'id'      => 9,
		'title'   => 'Rule',
		'enabled' => true,
		'content' => array( 'target_contents' => array( $nested ) ),
	)
);
security_assert(
	array(
		'type'     => 'taxonomy',
		'values'   => array( '17' ),
		'taxonomy' => 'category',
	) === $serialized['targets'][0],
	'The rule serializer must report a nested target as taxonomy and terms.'
);

urcr_create_or_update_membership_rule( 3, array( 'access_rule_data' => array( 'target_contents' => array( $nested ) ) ) );
$stored = json_decode( stripslashes( $GLOBALS['inserted']['post_content'] ), true )['target_contents'][0];
security_assert( 'category' === ( $stored['taxonomy'] ?? '' ) && array( '17' ) === $stored['value'], 'A saved membership rule must store the flat shape.' );

function get_current_user_id() {
	return 7; }
function current_time( $type ) {
	return time(); }
function urcr_get_published_access_rules() {
	return $GLOBALS['drip_rules']; }
function urcr_is_access_rule_evaluable( $rule ) {
	return true; }

// A delay holds back only the content its own target covers, and the message goes on that content.
eval( 'namespace WPEverest\\URMembership\\Admin\\Repositories; class MembersRepository { public function get_member_membership_by_id( $id ) { return array( array( "start_date" => gmdate( "Y-m-d H:i:s" ) ) ); } }' );
define( 'DAY_IN_SECONDS', 86400 );

require dirname( __DIR__, 2 ) . '/modules/content-drip/includes/Frontend.php';

/** Both public delay paths run for real; only the message rendering is recorded instead. */
class DripDelayRunner extends \WPEverest\URM\ContentDrip\Frontend {
	public static $messages = array();
	public static $days     = array();

	public static function show_content_drip_message( $drip, &$target_post = null ) {
		self::$messages[] = $target_post;
		self::$days[]     = $drip['remaining_days'];
		return true;
	}
}

$page_target           = array(
	'type'  => 'wp_pages',
	'value' => array( '44' ),
	'drip'  => array(
		'activeType' => 'days_after',
		'value'      => array( 'days_after' => array( 'days' => 30 ) ),
	),
);
$GLOBALS['drip_rules'] = array(
	(object) array(
		'post_content' => json_encode(
			array(
				'enabled'         => true,
				'logic_map'       => array( 'conditions' => array( array( 'type' => 'membership' ) ) ),
				'target_contents' => array( $page_target, $nested ),
				'actions'         => array( array( 'type' => 'message' ) ),
			)
		),
	),
);
$delayed_page          = (object) array(
	'ID'          => 44,
	'post_type'   => 'page',
	'post_status' => 'publish',
);

security_assert( false === DripDelayRunner::is_drip_pending( $post ), 'A delay on a page must not hold back a category in the same rule.' );
security_assert( true === DripDelayRunner::is_drip_pending( $delayed_page ), 'The delayed page must still be held back.' );

$runner              = new DripDelayRunner();
$GLOBALS['wp_query'] = (object) array( 'posts' => array( $post, $delayed_page ) );
$GLOBALS['post']     = $post;
$runner->apply_content_drip();
security_assert( array( $delayed_page ) === DripDelayRunner::$messages, 'In a list, the delay message must replace the delayed content only.' );

eval( 'function urcr_is_page_excluded( $post_id ) { return 44 === $post_id; }' );
DripDelayRunner::$messages = array();
$runner->apply_content_drip();
security_assert( array() === DripDelayRunner::$messages, 'A page excluded from restriction must not get the delay message.' );

// A delay belongs to its own rule: it must not hold back a member whom another rule lets in without one.

/**
 * A rule covering post 42.
 *
 * @param bool   $lets_in What urcr_is_allow_access() reports for the rule.
 * @param int    $days    Delay in days, null for none.
 * @param string $control Access control of the rule.
 * @param string $type    Target type.
 * @param string $who     Condition type of the rule.
 */
function drip_rule( $lets_in, $days = null, $control = 'access', $type = 'wp_posts', $who = 'membership' ) {
	// Membership rules save a whole site target without a value.
	$target = 'whole_site' === $type ? array( 'type' => $type ) : array(
		'type'  => $type,
		'value' => array( '42' ),
	);
	if ( null !== $days ) {
		$target['drip'] = array(
			'activeType' => 'days_after',
			'value'      => array( 'days_after' => array( 'days' => $days ) ),
		);
	}

	return (object) array(
		'post_content' => json_encode(
			array(
				'enabled'         => true,
				'logic_map'       => array(
					'conditions' => array( array( 'type' => $who ) ),
					'allow'      => $lets_in,
				),
				'target_contents' => array( $target ),
				'actions'         => array(
					array(
						'type'           => 'message',
						'access_control' => $control,
					),
				),
			)
		),
	);
}

/**
 * Days shown on the page for the post, null when the page shows no delay.
 *
 * @param DripDelayRunner $runner Runner.
 * @param object          $post   Post.
 * @param array           $rules  Published rules.
 */
function drip_days( $runner, $post, $rules ) {
	$GLOBALS['drip_rules']     = $rules;
	$GLOBALS['wp_query']       = (object) array( 'posts' => array( $post ) );
	DripDelayRunner::$messages = array();
	DripDelayRunner::$days     = array();
	$runner->apply_content_drip();
	$days = DripDelayRunner::$days ? end( DripDelayRunner::$days ) : null;
	security_assert( ( null !== $days ) === DripDelayRunner::is_drip_pending( $post ), 'The page and REST paths must agree.' );

	return $days;
}

$drip_cases = array(
	'A plan with no delay must open the post despite another plan\'s delay.' => array( null, array( drip_rule( true ), drip_rule( false, 30 ) ) ),
	'A member of both plans gets the post through the one with no delay.' => array( null, array( drip_rule( true, 30 ), drip_rule( true ) ) ),
	'A member of the delaying plan only must still wait.'  => array( 30, array( drip_rule( false ), drip_rule( true, 30 ) ) ),
	'Of two delaying plans, the shorter delay must apply.' => array( 10, array( drip_rule( true, 10 ), drip_rule( true, 30 ) ) ),
	'A restrict rule must never lift a delay.'             => array( 30, array( drip_rule( true, 30 ), drip_rule( true, null, 'restrict' ) ) ),
	'A whole site plan with no delay must open the post.'  => array( null, array( drip_rule( true, 30 ), drip_rule( true, null, 'access', 'whole_site' ) ) ),
	'A whole site rule that is no plan must not lift a plan delay.' => array( 30, array( drip_rule( true, 30 ), drip_rule( true, null, 'access', 'whole_site', 'user_state' ) ) ),
	'A delay still applies when no rule lets the member in.' => array( 30, array( drip_rule( false, 30, 'restrict' ) ) ),
);

foreach ( $drip_cases as $message => $case ) {
	security_assert( drip_days( $runner, $post, $case[1] ) === $case[0], $message );
}
