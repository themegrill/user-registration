<?php
/**
 * Regression for user-registration-pro#2194: free reads are counted apart for each period.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals

namespace PaywallMeterTest;

require __DIR__ . '/bootstrap.php';

function get_current_user_id() {
	return $GLOBALS['user_id']; }
function get_user_meta() {
	return $GLOBALS['meter'] ?? ''; }
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['meter'] = $value; }
function headers_sent() {
	return false; }
function nocache_headers() {}
function add_filter() {}
function is_ssl() {
	return true; }
function setcookie( $name, $value ) {
	$_COOKIE[ $name ] = $value; }
function urcr_is_main_singular() {
	return true; }
function is_user_logged_in() {
	return $GLOBALS['user_id'] > 0; }
function absint( $value ) {
	return abs( (int) $value ); }
function wp_unslash( $value ) {
	return $value; }
function sanitize_text_field( $value ) {
	return $value; }
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'COOKIEPATH', '/' );
define( 'COOKIE_DOMAIN', '' );

// The function under test calls these without a namespace, so the doubles above are used.
eval( 'namespace PaywallMeterTest; ' . \security_function( 'modules/content-restriction/functions-urcr-core.php', 'urcr_paywall_meter_allows' ) );

function read_post( $period, $post_id ) {
	return urcr_paywall_meter_allows(
		array(
			'meter_limit'    => 2,
			'meter_period'   => $period,
			'meter_audience' => 'everyone',
		),
		$post_id
	);
}

foreach ( array( 0, 7 ) as $user_id ) {
	$who                = $user_id ? 'member' : 'visitor';
	$GLOBALS['user_id'] = $user_id;
	\security_assert( read_post( 'day', 1 ) && read_post( 'week', 2 ) && read_post( 'day', 3 ), "$who: free reads are refused" );
	\security_assert( ! read_post( 'day', 4 ), "$who: a read under a weekly rule reset the daily count" );
	\security_assert( read_post( 'day', 1 ), "$who: a post already read is refused" );
	\security_assert( read_post( 'week', 5 ) && ! read_post( 'week', 6 ), "$who: the weekly count is wrong" );
	\security_assert( read_post( 'month', 7 ), "$who: the monthly count is not separate" );
}

// A count from a past period is dropped.
$GLOBALS['meter'] = array( '2001-01-01' => array( 1, 2 ) );
\security_assert( read_post( 'day', 9 ) && 1 === count( $GLOBALS['meter'] ), 'a past period still counts' );
