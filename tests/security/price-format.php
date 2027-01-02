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
$GLOBALS['filters'] = array();

function apply_filters( $hook, $value, ...$args ) {
	return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value; }
function esc_html__( $text ) {
	return $text; }
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args ); }
function has_filter( $hook ) {
	return isset( $GLOBALS['filters'][ $hook ] ); }
function ur_get_currency_symbol( $currency = '' ) {
	$symbols = array(
		'USD' => 'MAP$',
		'NPR' => '&#x20a8;',
	);
	return apply_filters( 'ur_currency_symbol', $symbols[ $currency ] ?? '', $currency ); }
eval( security_function( 'modules/functions-ur-modules.php', 'ur_payment_integration_get_currencies' ) );
eval( security_function( 'modules/functions-ur-modules.php', 'ur_get_currency_format' ) );
eval( security_function( 'modules/functions-ur-modules.php', 'ur_format_price' ) );

security_assert( '&yen;5,000' === ur_format_price( 5000, 'JPY' ), 'JPY is shown without decimals' );
security_assert( '&yen;1,235' === ur_format_price( '1234.56', 'JPY' ), 'JPY rounds to a whole number' );
security_assert( '&#36;1,234.50' === ur_format_price( 1234.5, 'USD' ), 'USD keeps two decimals' );
security_assert( '1.234,50&euro;' === ur_format_price( 1234.5, 'EUR' ), 'EUR uses its separators and trailing symbol' );
security_assert( '5.000د.ك' === ur_format_price( 5, 'KWD' ), 'KWD keeps three decimals' );
security_assert( 'XYZ1.00' === ur_format_price( 1, 'XYZ' ), 'An unknown currency falls back to two decimals with its code' );
security_assert( '&#x20a8;1.00' === ur_format_price( 1, 'NPR' ), 'A currency outside the table uses the symbol map, not the code' );

$GLOBALS['options']['user_registration_payment_currency'] = 'JPY';
security_assert( '&yen;300' === ur_format_price( 300 ), 'Without a currency argument the configured currency is used' );

// The table symbol is the default, and both existing symbol filters still apply.
security_assert( '1,00kr.' === ur_format_price( 1, 'DKK' ), 'The currency table symbol is used by default' );
$GLOBALS['filters']['ur_currency_symbol'] = function ( $symbol, $currency ) {
	return 'USD' === $currency ? 'US$' : $symbol;
};
security_assert( 'US$1.00' === ur_format_price( 1, 'USD' ), 'The ur_currency_symbol filter overrides the symbol' );
$GLOBALS['filters'] = array( 'ur_currency_symbols' => true );
security_assert( 'MAP$1.00' === ur_format_price( 1, 'USD' ), 'With a ur_currency_symbols customisation the symbol map is used' );
