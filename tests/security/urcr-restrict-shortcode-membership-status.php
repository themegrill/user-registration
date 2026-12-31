<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: [urcr_restrict] must grant membership content only when the required plan itself is active or trial.
 *
 * Runs the real `URCR_Shortcodes::urcr_restrict_shortcode()`; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// WordPress test doubles intentionally use minimal declarations.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment, Squiz.PHP.Eval.Discouraged, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Files.FileName.InvalidClassFileName, Universal.Namespaces, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Formatting, Generic.CodeAnalysis.UnusedFunctionParameter

namespace WPEverest\URMembership\Admin\Repositories {
	class MembersSubscriptionRepository {
		public function get_member_subscription( $user_id ) {
			return $GLOBALS['subscriptions'];
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	function ur_string_to_bool( $value ) {
		return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true ); }
	function is_super_admin() {
		return false; }
	function is_user_logged_in() {
		return true; }
	function wp_get_current_user() {
		return (object) array(
			'ID'    => 7,
			'roles' => array( 'subscriber' ),
		); }
	function urcr_migrated_global_rule() {
		return array(); }
	function get_post_meta() {
		return ''; }
	function ur_check_module_activation() {
		return $GLOBALS['membership_module']; }
	function apply_filters( $tag, $value ) {
		return $value; }
	function do_shortcode( $content ) {
		return $content; }
	function wp_kses_post( $value ) {
		return $value; }
	function wp_login_url() {
		return '/login'; }
	function wp_registration_url() {
		return '/register'; }
	function get_permalink() {
		return '/'; }
	function urcr_get_template() {
		echo 'RESTRICTED'; }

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
	$source = security_function( 'modules/content-restriction/class-urcr-shortcodes.php', 'urcr_restrict_shortcode' );
	eval( 'class URCR_Shortcodes_Under_Test { ' . $source . ' }' );

	$post                 = (object) array( 'ID' => 1 );
	$GLOBALS['post']      = $post;
	$GLOBALS['options']   = array(
		'user_registration_content_restriction_enable' => true,
		'user_registration_login_page_id'              => 0,
	);
	$GLOBALS['membership_module'] = true;
	$shortcode                    = new URCR_Shortcodes_Under_Test();
	$atts                         = array(
		'access_all_roles'           => 'memberships',
		'access_membership_role'     => '4688',
		'enable_content_restriction' => 'true',
		'access_control'             => 'access',
	);
	$show                         = function ( $rows, $overrides = array() ) use ( $shortcode, $atts ) {
		$GLOBALS['subscriptions'] = $rows;
		return 'SECRET' === $shortcode->urcr_restrict_shortcode( array_merge( $atts, $overrides ), 'SECRET' );
	};
	$row                          = function ( $item, $status ) {
		return array(
			'item_id' => $item,
			'status'  => $status,
		); };

	foreach ( array( 'pending', 'expired', 'canceled' ) as $status ) {
		security_assert( ! $show( array( $row( 4684, 'active' ), $row( 4688, $status ) ) ), "active other plan + required plan $status must not unlock" );
	}
	security_assert( ! $show( array( $row( 4684, 'active' ) ) ), 'active other plan only must not unlock' );
	security_assert( ! $show( array( $row( 4688, 'expired' ), $row( 4684, 'expired' ) ) ), 'all expired must not unlock' );
	security_assert( $show( array( $row( 4684, 'expired' ), $row( 4688, 'active' ) ) ), 'required plan active must unlock' );
	security_assert( $show( array( $row( 4688, 'trial' ) ) ), 'required plan trial must unlock' );

	security_assert( $show( array( $row( 4684, 'active' ), $row( 4688, 'expired' ) ), array( 'access_control' => 'restrict' ) ), 'restrict mode must show content to a user whose required plan is not active' );
	security_assert( ! $show( array( $row( 4688, 'active' ) ), array( 'access_control' => 'restrict' ) ), 'restrict mode must hide content from an active required plan' );
	security_assert( $show( array( $row( 4688, 'active' ) ), array( 'access_membership_role' => '4684, 4688' ) ), 'comma separated required plans must unlock on any active one' );
	security_assert( ! $show( array( $row( 4684, 'expired' ), $row( 4688, 'pending' ) ), array( 'access_membership_role' => '4684, 4688' ) ), 'comma separated required plans must not unlock when none is active' );

	$GLOBALS['membership_module'] = false;
	security_assert( ! $show( array( $row( 4688, 'active' ) ) ), 'membership module off must not unlock and must not warn' );
}
