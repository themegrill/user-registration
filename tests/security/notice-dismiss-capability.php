<?php
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found, Squiz.Commenting.FunctionComment.MissingParamTag, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.WP.AlternativeFunctions.json_encode_json_encode

require __DIR__ . '/bootstrap.php';
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
function esc_html__( $s ) {
	return $s; }
function ur_string_to_bool( $v ) {
	return in_array( $v, array( true, 1, 'true', '1' ), true ); }
function current_time( $type ) {
	return 'timestamp' === $type ? 1767225600 : '2026-01-01'; }
function delete_transient( $key ) {
	return true; }
function get_current_user_id() {
	return 7; }
function get_user_meta() {
	return array( 'non_urm_users_notice' => array( 'dismiss_count' => 0, 'last_dismissed_at' => 0 ) ); }
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['writes'][ 'meta:' . $key ] = $value;
	return true; }
/** Real check_admin_referer: the nonce in the request must match the exact action. */
function check_admin_referer( $action, $key ) {
	if ( ( $GLOBALS['nonces'][ $action ] ?? null ) !== ( $_POST[ $key ] ?? null ) ) {
		wp_send_json_error( 'nonce', 403 ); } }

$handlers = '';
foreach ( array( 'authorize_notice_dismissal', 'dismiss_notice', 'dismiss_notice_per_user', 'php_notice_dismiss' ) as $name ) {
	$handlers .= 'public static ' . str_replace( 'check_ajax_referer(', 'check_admin_referer(', security_function( 'includes/class-ur-ajax.php', $name ) ); // Action-aware double; bootstrap's ignores the action.
}
$consts = preg_match( '/const DISMISSIBLE_NOTICE_TYPES = array\([^;]+;/', file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-ajax.php' ), $m ) ? $m[0] : '';
eval( 'class SecurityAjax { ' . $consts . ' ' . $handlers . '}' );

function run( $method, $caps, $post ) {
	$GLOBALS['caps']   = $caps;
	$GLOBALS['writes'] = array();
	$_POST             = $post;
	return security_response( array( 'SecurityAjax', $method ) );
}

$nonces_ok         = array(
	'info-nonce'                         => 'n-info',
	'heartbeat-nonce'                    => 'n-heartbeat',
	'urm-admin-notice-nonce'             => 'n-urm',
	'user_registration_php_notice_dismiss' => 'n-php',
);
$GLOBALS['nonces'] = $nonces_ok;
$subscriber        = array( 'read' );
$admin             = array( 'read', 'manage_options' );

// Subscriber with the core heartbeat nonce (the reported bypass).
$r = run( 'dismiss_notice', $subscriber, array( 'notice_type' => 'heartbeat', 'security' => 'n-heartbeat', 'notice_id' => 'anything', 'dismissed' => '1', 'dismiss_forever' => 'true' ) );
security_assert( ! $r->success && 403 === $r->status, 'Subscriber with heartbeat nonce is refused' );
security_assert( array() === $GLOBALS['writes'], 'Subscriber writes no option through dismiss_notice' );

// Administrator cannot pick a non-allow-listed nonce action either.
$r = run( 'dismiss_notice', $admin, array( 'notice_type' => 'heartbeat', 'security' => 'n-heartbeat', 'notice_id' => 'anything', 'dismissed' => '1', 'dismiss_forever' => 'true' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'Unknown notice type is refused even for an administrator' );

// Subscriber with a valid allow-listed nonce still lacks the capability.
$r = run( 'dismiss_notice', $subscriber, array( 'notice_type' => 'info', 'security' => 'n-info', 'notice_id' => 'info_x', 'dismissed' => '1', 'dismiss_forever' => 'true' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'Subscriber with a valid info nonce is refused' );

// Administrator: valid nonce works, bad nonce does not.
$r = run( 'dismiss_notice', $admin, array( 'notice_type' => 'info', 'security' => 'bad', 'notice_id' => 'info_x', 'dismissed' => '1', 'dismiss_forever' => 'true' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'Administrator with a bad nonce is refused' );
$GLOBALS['caps']   = $admin;
$GLOBALS['writes'] = array();
$_POST             = array( 'notice_type' => 'info', 'security' => 'n-info', 'notice_id' => 'info_x', 'dismissed' => '1', 'dismiss_forever' => 'true' );
SecurityAjax::dismiss_notice();
security_assert( true === ( $GLOBALS['writes']['user_registration_info_x_notice_dismissed'] ?? null ), 'Administrator can still dismiss a notice' );

// Per-user notice.
$r = run( 'dismiss_notice_per_user', $subscriber, array( 'notice_type' => 'urm-admin-notice', 'security' => 'n-urm', 'notice_id' => 'non_urm_users_notice' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'Subscriber cannot dismiss the per-user notice' );
$r = run( 'dismiss_notice_per_user', $admin, array( 'notice_type' => 'urm-admin-notice', 'security' => 'n-urm', 'notice_id' => 'non_urm_users_notice' ) );
security_assert( $r->success && isset( $GLOBALS['writes']['meta:urm_dismissed_notices'] ), 'Administrator can still dismiss the per-user notice' );

// PHP deprecation notice: capability and nonce.
$r = run( 'php_notice_dismiss', $subscriber, array( 'security' => 'n-php' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'Subscriber cannot touch the PHP notice counter' );
$r = run( 'php_notice_dismiss', $admin, array() );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'PHP notice dismissal without a nonce is refused' );
$r = run( 'php_notice_dismiss', $admin, array( 'security' => 'n-heartbeat' ) );
security_assert( ! $r->success && array() === $GLOBALS['writes'], 'PHP notice dismissal with another action\'s nonce is refused' );
$GLOBALS['caps']   = $admin;
$GLOBALS['writes'] = array();
$_POST             = array( 'security' => 'n-php' );
SecurityAjax::php_notice_dismiss();
security_assert( 1 === ( $GLOBALS['writes']['user_registration_php_deprecated_notice_prompt_count'] ?? 0 ), 'Administrator with a nonce still records the PHP notice prompt' );
