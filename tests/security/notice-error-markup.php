<?php
/**
 * Error notices keep links and basic formatting, but never class or data-* attributes that front-end scripts act on.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.PHP.Eval.Discouraged, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.WP.AlternativeFunctions.file_system_read_fwrite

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

/** Render the real notice template for the given messages. */
function render_notice( $messages ) {
	ob_start();
	include dirname( __DIR__, 2 ) . '/templates/notices/error.php';
	return ob_get_clean(); }

$kept = render_notice( array( '<a href="https://example.com/login" title="Log in" target="_blank" rel="nofollow">Log in</a> <strong>now</strong>, <em>please</em><br><code>x</code>' ) );
security_assert( false !== strpos( $kept, '<a href="https://example.com/login" title="Log in" target="_blank" rel="nofollow">Log in</a>' ), 'Links keep href, title, target and rel' );
security_assert( false !== strpos( $kept, '<strong>now</strong>' ) && false !== strpos( $kept, '<em>please</em>' ) && false !== strpos( $kept, '<br' ) && false !== strpos( $kept, '<code>x</code>' ), 'Basic formatting survives' );
security_assert( 1 === substr_count( $kept, '<li>' ), 'Each message is one list item' );

$hostile = array(
	'<a class="user-registration-help-tip" data-tip="<img src=x onerror=alert(1)>" href="https://example.com">x</a>',
	'<span class="user-registration-help-tip" data-tip="<img src=x onerror=alert(1)>"></span>',
	'<p class="user-registration-help-tip" data-tip="x">y</p>',
	'<a href="javascript:alert(1)">x</a>',
	'<img src=x onerror=alert(1)>',
	'<script>alert(1)</script>',
	'<strong onmouseover="alert(1)" style="x:y" id="a">z</strong>',
);
foreach ( $hostile as $message ) {
	preg_match( '#<li>(.*)</li>#s', render_notice( array( $message ) ), $inner );
	$out = $inner[1] ?? '';
	security_assert( ! preg_match( '/\sclass\s*=|\sdata-[a-z-]+\s*=|\son\w+\s*=|\sstyle\s*=|\sid\s*=/i', $out ), 'No class, data-*, id, style or event attribute survives for ' . $message );
	security_assert( ! preg_match( '/<\s*(script|img|span)\b|javascript:/i', $out ), 'No script, image, span or javascript: URL survives for ' . $message );
}
security_assert( '' === render_notice( array() ), 'No messages render nothing' );
echo $GLOBALS['checks'] . ' assertions completed' . PHP_EOL;
