<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated regression fixture.
/**
 * Only a site manager may write content access rules, through WordPress core or through AJAX.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.InlineComment.InvalidEndChar, WordPress.WP.I18n

require __DIR__ . '/bootstrap.php';

function add_action() {}
function do_action() {}
function apply_filters( $hook, $value ) {
	return $value; }
function is_blog_installed() {
	return true; }
function post_type_exists() {
	return false; }
function esc_html__( $text ) {
	return $text; }
function esc_html_x( $text ) {
	return $text; }
function register_post_type( $type, $args ) {
	$GLOBALS['post_types'][ $type ] = $args; }
function get_post() {
	return (object) array(
		'post_type'    => 'urcr_access_rule',
		'post_content' => '{"enabled":true}',
	); }
function wp_json_encode( $data ) {
	return json_encode( $data ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
function wp_insert_post() {
	$GLOBALS['writes']['rule'] = true;
	return 9; }

require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-post-types.php';
require dirname( __DIR__, 2 ) . '/modules/content-restriction/class-urcr-ajax.php';

URCR_Post_Types::register_post_types();
$caps = $GLOBALS['post_types']['urcr_access_rule']['capabilities'] ?? array();
foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts', 'read_private_posts', 'create_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts' ) as $primitive ) {
	security_assert( 'manage_options' === ( $caps[ $primitive ] ?? '' ), "Rule capability {$primitive} is limited to site managers" );
}

$_POST = array(
	'rule_id'  => 9,
	'enabled'  => 0,
	'security' => 'valid',
);

$GLOBALS['caps']   = array( 'edit_posts', 'publish_posts' );
$GLOBALS['writes'] = array();
$response          = security_response( array( 'URCR_AJAX', 'ajax_update_rule_status' ) );
security_assert( ! $response->success && empty( $GLOBALS['writes'] ), 'An author cannot disable a rule over AJAX' );

$GLOBALS['caps'] = array( 'manage_options' );
$response        = security_response( array( 'URCR_AJAX', 'ajax_update_rule_status' ) );
security_assert( $response->success && ! empty( $GLOBALS['writes'] ), 'A site manager can still change a rule' );

eval( 'class SecurityRuleAdmin {' . security_function( 'modules/content-restriction/admin/class-urcr-admin.php', 'ajax_get_membership_rule' ) . '}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
$_POST           = array( 'nonce' => 'valid' );
$GLOBALS['caps'] = array( 'edit_posts' );
$response        = security_response( array( new SecurityRuleAdmin(), 'ajax_get_membership_rule' ) );
security_assert( 'Permission denied' === $response->data['message'], 'A contributor cannot read a membership rule' );
