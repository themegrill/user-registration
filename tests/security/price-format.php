<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: displayed amounts follow the decimals, separators and symbol side of their currency.
 *
 * Runs the real `ur_format_price()` against the real currency table; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

require __DIR__ . '/bootstrap.php';

$GLOBALS['options'] = array();

function apply_filters( $hook, $value ) {
	return $value; }
function esc_html__( $text ) {
	return $text; }
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args ); }
function ur_get_currency_symbol( $currency = '' ) {
	return array(
		'USD' => '&#36;',
		'JPY' => '&yen;',
		'EUR' => '&euro;',
		'KWD' => 'KD',
	)[ $currency ] ?? ''; }

eval( security_function( 'modules/functions-ur-modules.php', 'ur_payment_integration_get_currencies' ) );
eval( security_function( 'modules/functions-ur-modules.php', 'ur_get_currency_format' ) );
eval( security_function( 'modules/functions-ur-modules.php', 'ur_format_price' ) );

security_assert( '&yen;5,000' === ur_format_price( 5000, 'JPY' ), 'JPY is shown without decimals' );
security_assert( '&yen;1,235' === ur_format_price( '1234.56', 'JPY' ), 'JPY rounds to a whole number' );
security_assert( '&#36;1,234.50' === ur_format_price( 1234.5, 'USD' ), 'USD keeps two decimals' );
security_assert( '1.234,50&euro;' === ur_format_price( 1234.5, 'EUR' ), 'EUR uses its separators and trailing symbol' );
security_assert( '5.000KD' === ur_format_price( 5, 'KWD' ), 'KWD keeps three decimals' );
security_assert( 'XYZ1.00' === ur_format_price( 1, 'XYZ' ), 'An unknown currency falls back to two decimals with its code' );

$GLOBALS['options']['user_registration_payment_currency'] = 'JPY';
security_assert( '&yen;300' === ur_format_price( 300 ), 'Without a currency argument the configured currency is used' );
