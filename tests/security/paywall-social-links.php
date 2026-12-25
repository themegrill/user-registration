<?php
/**
 * Regression for user-registration-pro#2194: Social Connect buttons on a restricted post use the login page as the
 * return address, and carry the post to go back to.
 *
 * Run from the plugin root: php tests/security/paywall-social-links.php
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

require __DIR__ . '/bootstrap.php';

$page_urls = array(
	8  => 'https://example.test/login/',
	9  => 'https://example.test/my-account/',
	50 => 'https://example.test/paid-post/',
);

function ur_get_page_id() {
	return $GLOBALS['account_page']; }
function get_permalink( $id ) {
	return $GLOBALS['page_urls'][ $id ] ?? false; }
function is_singular() {
	return $GLOBALS['singular']; }
function get_queried_object_id() {
	return 50; }
function add_query_arg( $args, $url ) {
	$pairs = array();
	foreach ( $args as $key => $value ) {
		$pairs[] = "$key=$value";
	}
	return $url . '?' . implode( '&', $pairs ); }
function esc_url( $url ) {
	return str_replace( '&', '&#038;', $url ); }

eval( security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_send_social_buttons_to_login_page' ) );

$html = '<li><a href="https://example.test/paid-post/?user_registration_social_login=google&#038;ursc_action=login" title="G">G</a></li><li><a href="https://example.test/paid-post/?user_registration_social_login=facebook&#038;ursc_action=login">F</a></li><a href="https://example.test/help/">Help</a>';

function button_links( $login_page, $account_page, $singular = true ) {
	$GLOBALS['options']['user_registration_login_page_id'] = $login_page;
	$GLOBALS['account_page']                               = $account_page;
	$GLOBALS['singular']                                   = $singular;
	return str_replace( '&#038;', '&', urcr_send_social_buttons_to_login_page( $GLOBALS['html'] ) );
}

$back  = '&ursc_action=login&ursc_redirect_to=https%3A%2F%2Fexample.test%2Fpaid-post%2F"';
$links = button_links( '8', 9 );
security_assert( false !== strpos( $links, 'href="https://example.test/login/?user_registration_social_login=google' . $back ), 'Google does not use the login page' );
security_assert( false !== strpos( $links, 'href="https://example.test/login/?user_registration_social_login=facebook' . $back ), 'Facebook does not use the login page' );
security_assert( false !== strpos( $links, 'href="https://example.test/help/"' ), 'another link was changed' );
security_assert( false !== strpos( button_links( '', 9 ), 'href="https://example.test/my-account/?user_registration_social_login=google' . $back ), 'the account page is not used without a login page' );
security_assert( false !== strpos( button_links( '8', 9, false ), $back ), 'the current address is not kept outside single posts' );
security_assert( str_replace( '&#038;', '&', $html ) === button_links( '', -1 ), 'links changed on a site with no login page' );
