<?php
/**
 * Settings page notices keep links and basic formatting, but never class or data-* attributes that admin scripts act on.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
$wp = rtrim( $argv[1] ?? '', '/\\' ) . '/';
if ( ! is_file( $wp . 'wp-includes/kses.php' ) ) {
	fwrite( STDERR, "Supply a WordPress core directory; no site/database is loaded.\n" );
	exit( 2 ); }
set_error_handler(
	function ( $severity, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);
define( 'ABSPATH', $wp );
define( 'WPINC', 'wp-includes' );
require $wp . 'wp-includes/plugin.php';
require $wp . 'wp-includes/compat.php';
if ( is_file( $wp . 'wp-includes/utf8.php' ) ) {
	require $wp . 'wp-includes/utf8.php'; }
require $wp . 'wp-includes/formatting.php';
require $wp . 'wp-includes/kses.php';
foreach ( array( '../class-wp-token-map', 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $html_api_file ) {
	require_once $wp . 'wp-includes/html-api/' . $html_api_file . '.php'; }
function _canonical_charset( $charset ) {
	return 'UTF-8'; }
function is_utf8_charset( $s = null ) {
	return true; }
function get_option( $key, $default = false ) {
	return 'blog_charset' === $key ? 'UTF-8' : $default; }
function wp_allowed_protocols() {
	return array( 'http', 'https' ); }

function security_assert( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	} ++$GLOBALS['checks']; }
$GLOBALS['checks'] = 0;

/** Slice one method, braces included, out of the shipped class so the test runs the real code. */
function settings_method( $name ) {
	$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-settings.php' );
	$start  = strpos( $source, 'function ' . $name . '(' );
	$open   = strpos( $source, '{', $start );
	$depth  = 0;
	for ( $i = $open, $len = strlen( $source ); $i < $len; $i++ ) {
		if ( '{' === $source[ $i ] ) {
			++$depth;
		} elseif ( '}' === $source[ $i ] && 0 === --$depth ) {
			break;
		}
	}
	return 'public static ' . substr( $source, $start, $i - $start + 1 );
}
eval( 'class UR_Admin_Settings { public static $errors = array(); public static $messages = array();' . settings_method( 'notice_allowed_html' ) . settings_method( 'add_error' ) . settings_method( 'add_message' ) . settings_method( 'show_messages' ) . '}' );

function render() {
	ob_start();
	UR_Admin_Settings::show_messages();
	return ob_get_clean();
}

$gadget = '<span class="tips" data-tooltip-content="&lt;img src=x onerror=alert(1)&gt;">hover</span>';

UR_Admin_Settings::add_error( $gadget );
$out = render();
security_assert( false === strpos( $out, 'tips' ) && false === strpos( $out, 'data-' ) && false === strpos( $out, '<span' ), 'An error notice drops span, class and data-* so no tooltip gadget remains' );
security_assert( false !== strpos( $out, 'hover' ), 'The text of the notice is kept' );

UR_Admin_Settings::$errors = array();
UR_Admin_Settings::add_error( 'See <a href="https://example.com/doc" class="x" data-a="1" onclick="x()">the docs</a> and <strong>retry</strong>.' );
$out = render();
security_assert( false !== strpos( $out, '<a href="https://example.com/doc">the docs</a>' ) && false !== strpos( $out, '<strong>retry</strong>' ), 'Links and strong text are kept without class, data-* or handlers' );

// A notice that bypassed add_error() is cleaned on output as well.
UR_Admin_Settings::$errors   = array();
UR_Admin_Settings::$messages = array();
UR_Admin_Settings::add_message( $gadget . '<img src=x onerror=alert(1)><script>alert(2)</script>ok' );
$out = render();
security_assert( false === strpos( $out, '<span' ) && false === strpos( $out, '<img' ) && false === strpos( $out, '<script' ) && false === strpos( $out, 'data-' ), 'A success notice is cleaned on output' );
security_assert( false !== strpos( $out, 'ok' ), 'Plain text in a success notice is kept' );

echo "{$GLOBALS['checks']} assertions completed\n";
