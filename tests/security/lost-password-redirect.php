<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test fixture.
/**
 * The lost password success redirect must go through the host-checking redirect.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.FunctionCommentThrowTag.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.parse_url_parse_url

require __DIR__ . '/bootstrap.php';
function apply_filters( $hook, $value ) {
	return $value; }
function ur_string_to_bool( $value ) {
	return (bool) $value; }
function ur_option_checked( $option, $default = false ) {
	return $default; }
function add_query_arg( $key, $value, $url ) {
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value; }
function remove_query_arg( $keys ) {
	return $_SERVER['REQUEST_URI']; }
function wp_redirect( $url ) {
	throw new SecurityResponse( false, $url ); }
/** Stands in for core, which replaces a redirect to another host with a fallback. */
function wp_safe_redirect( $url ) {
	throw new SecurityResponse( true, parse_url( $url, PHP_URL_HOST ) ? '/wp-admin/' : $url ); }
class UR_Shortcode_My_Account {
	public static function retrieve_password() {
		return true; }
}
eval( 'class SecurityLostPassword { public static ' . security_function( 'includes/class-ur-form-handler.php', 'process_lost_password' ) . '}' );

$_POST = array(
	'ur_reset_password' => 'true',
	'user_login'        => 'member',
	'_wpnonce'          => 'valid',
);
foreach ( array(
	'//evil.example/lp' => '/wp-admin/',
	'/lost-password/'   => '/lost-password/?reset-link-sent=true',
) as $request_uri => $expected ) {
	$_SERVER['REQUEST_URI'] = $request_uri;
	$response               = security_response( array( 'SecurityLostPassword', 'process_lost_password' ) );
	security_assert( $response->success, 'The redirect checks the host' );
	security_assert( $expected === $response->data, 'Unexpected target for ' . $request_uri );
}
