<?php
/**
 * Regression: admin AJAX handlers require a capability, only touch access rules, and escape output.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.PHP.Eval.Discouraged, Generic.CodeAnalysis.UnusedFunctionParameter, Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName, WordPress.PHP.DiscouragedPHPFunctions.serialize_json_encode, WordPress.WP.AlternativeFunctions, WordPress.Arrays.MultipleStatementAlignment, Universal.Files.SeparateFunctionsFromOO, Universal.Operators.DisallowShortTernary, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited, Squiz.PHP.CommentedOutCode, WordPress.WhiteSpace.OperatorSpacing, Generic.Formatting.MultipleStatementAlignment, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions

require __DIR__ . '/bootstrap.php';

define( 'WP_PLUGIN_DIR', __DIR__ . '/missing-plugins' );
function esc_html__( $s ) {
	return $s; }
function get_pages( $args ) {
	$GLOBALS['pages_args'] = $args;
	return array(
		(object) array(
			'ID'           => 7,
			'post_title'   => 'Contact <b>',
			'post_content' => 'private body',
		),
	); }
function ur_file_get_contents( $path ) {
	return wp_json_encode( array( 'US' => array( '"><script>' => 'Texas' ) ) ); }
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags ); }
function is_plugin_active( $plugin ) {
	return false; }
function wp_slash( $v ) {
	return addslashes( $v ); }
function apply_filters( $tag, $value ) {
	return $value; }
function get_post_type( $id ) {
	return $GLOBALS['posts'][ $id ]->post_type ?? false; }
function get_post( $id ) {
	return $GLOBALS['posts'][ $id ] ?? null; }
class UR_Admin_Form_Templates {
	public static function get_template_data() {
		return array(
			(object) array(
				'slug'   => 'tpl',
				'plan'   => array( 'pro' ),
				'addons' => array( '"><img src=x onerror=alert(1)>' => '<script>alert(2)</script>' ),
			),
		); }
}

eval( security_function( 'includes/class-ur-ajax.php', 'embed_page_list' ) );
eval( security_function( 'includes/class-ur-ajax.php', 'update_state_field' ) );
eval( security_function( 'includes/class-ur-ajax.php', 'template_licence_check' ) );

$source = file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-ajax.php' );
eval( str_replace( array( 'class URCR_AJAX', 'URCR_AJAX::init();' ), array( 'class URCR_AJAX_Real', '' ), preg_replace( '/^<\?php.*?(?=class URCR_AJAX)/s', '', $source ) ) );

$_POST['security'] = 'valid';

// embed_page_list: capability gate, and only ID and title leave the server.
$GLOBALS['caps'] = array( 'edit_posts', 'edit_pages' );
$denied          = security_response( 'embed_page_list' );
security_assert( false === $denied->success, 'embed_page_list rejects a user without a plugin capability' );
$GLOBALS['caps'] = array( 'manage_options' );
$allowed         = security_response( 'embed_page_list' );
security_assert( array( array( 'ID' => 7, 'post_title' => 'Contact &lt;b&gt;' ) ) === $allowed->data, 'embed_page_list returns only ID and an escaped title' ); // phpcs:ignore
security_assert( false === $GLOBALS['pages_args']['has_password'], 'embed_page_list skips password-protected pages' );

// update_state_field escapes the state key.
$_POST['country'] = 'US';
$states           = security_response( 'update_state_field' );
security_assert( false === strpos( $states->data['state'], '"><script>' ), 'State option value is attribute-escaped' );

// template_licence_check: capability gate and escaped addon markup.
$_POST['plan'] = 'pro';
$_POST['slug'] = 'tpl';
$GLOBALS['caps'] = array( 'edit_posts' );
security_assert( false === security_response( 'template_licence_check' )->success, 'template_licence_check rejects a user without a plugin capability' );
$GLOBALS['caps'] = array( 'manage_options' );
$html            = security_response( 'template_licence_check' )->data['html'];
security_assert( false === strpos( $html, '<script>' ) && false === strpos( $html, '<img' ), 'Addon name and slug are escaped' );

// Content rule handlers: contributor denied, only access rules can be overwritten.
$GLOBALS['posts'] = array(
	5 => (object) array( 'post_type' => 'page' ),
	9 => (object) array( 'post_type' => 'urcr_access_rule' ),
);
$_POST['access_rule_data'] = '{}';
$_POST['title']            = 'Rule';
$_POST['rule_id']          = '5';
security_assert( 0 === URCR_AJAX_Real::prepare_access_rule_as_wp_post()['ID'], 'A non-rule post ID is never passed to wp_insert_post' );
$_POST['rule_id'] = '9';
security_assert( 9 === URCR_AJAX_Real::prepare_access_rule_as_wp_post()['ID'], 'An existing access rule ID is kept' );

$_POST['enabled'] = 'true';
$_POST['rule_id'] = '5';
$GLOBALS['caps']  = array( 'edit_posts', 'publish_posts' );
security_assert( false === security_response( array( 'URCR_AJAX_Real', 'ajax_enable_disable_access_rule_handler' ) )->success, 'Contributor cannot toggle an access rule' );
$GLOBALS['caps'] = array( 'manage_options' );
security_assert( false === security_response( array( 'URCR_AJAX_Real', 'ajax_enable_disable_access_rule_handler' ) )->success, 'Toggling a non-rule post is rejected' );
$_POST['rule_id'] = '404';
security_assert( false === security_response( array( 'URCR_AJAX_Real', 'ajax_enable_disable_access_rule_handler' ) )->success, 'Toggling a missing post is rejected, not a fatal' );
foreach ( array( 'ajax_create_content_access_rule_handler', 'ajax_save_access_rule_handler', 'ajax_save_access_rule_as_draft_handler' ) as $handler ) {
	$GLOBALS['caps'] = array( 'edit_posts', 'publish_posts' );
	security_assert( false === security_response( array( 'URCR_AJAX_Real', $handler ) )->success, "Contributor cannot reach {$handler}" );
}
