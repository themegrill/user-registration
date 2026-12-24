<?php
/**
 * Regression for user-registration-pro#2194: a paywall preview only holds the paragraphs the rule allows.
 *
 * Run from the plugin root: php tests/security/paywall-preview.php /path/to/wordpress
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_read_fwrite, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.Security.EscapeOutput.ExceptionNotEscaped

$wp_includes = rtrim( $argv[1] ?? '', '/' ) . '/wp-includes/';
if ( ! is_file( $wp_includes . 'formatting.php' ) ) {
	fwrite( STDERR, "Supply a WordPress core directory; no site/database is loaded.\n" );
	exit( 2 );
}

// Not bootstrap.php: its doubles clash with the real WordPress formatting functions this test needs.
error_reporting( E_ALL );
define( 'ABSPATH', $wp_includes );
require $wp_includes . 'compat.php';
require $wp_includes . 'formatting.php';

$checks = 0;
function security_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); }
	++$GLOBALS['checks'];
}
function strip_shortcodes( $content ) {
	return $content; }
function has_blocks() {
	return false; }
function wp_kses_post( $html ) {
	return $html; }

$source = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/functions-urcr-core.php' ) );
foreach ( array( 'urcr_get_paywall_preview', 'urcr_split_preview_paragraphs' ) as $name ) {
	if ( preg_match( '/^function ' . $name . '\(.*?^}/ms', $source, $code ) ) {
		eval( $code[0] );
	}
}

function preview( $content, $paragraphs = 1 ) {
	return urcr_get_paywall_preview( (object) array( 'post_content' => $content ), $paragraphs );
}

$cases = array(
	'adjacent paragraphs'     => '<p>Public intro.</p><p>PAID</p>',
	'single line breaks'      => "<p>Public intro.</p>\n<p>PAID</p>",
	'paragraph attributes'    => '<p class="a">Public intro.</p><P style="color:red">PAID</P>',
	'plain text'              => "Public intro.\n\nPAID",
	'windows line endings'    => "Public intro.\r\n\r\nPAID",
	'double br'               => 'Public intro.<br><br />PAID',
	'page wrapper'            => '<div class="wrap"><section><p>Public intro.</p><p>PAID</p></section></div>',
	'one div per paragraph'   => '<div>Public intro.</div><div>PAID</div>',
	'heading then paragraph'  => '<h2>Public intro.</h2><p>PAID</p>',
	'text then heading'       => 'Public intro.<h2>PAID</h2>',
	'text then table'         => '<p>Public intro.</p><table><tr><td>PAID</td></tr></table>',
	'unclosed paragraph'      => '<p>Public intro.<p>PAID</p>',
	'text then unclosed html' => '<p>Public intro.</p><blockquote><p>PAID',
	'more tag'                => '<p>Public intro.</p><!--more--><p>PAID</p>',
);
foreach ( $cases as $name => $content ) {
	$html = preview( $content );
	security_assert( false !== strpos( $html, 'Public intro.' ), "$name: the first paragraph is missing" );
	security_assert( false === strpos( $html, 'PAID' ), "$name: paid text is in the preview" );
}

// Broken or unknown markup shows less, never more.
$unsafe = array(
	'unclosed heading'   => '<h2>Title<p>PAID</p><h2>End</h2>',
	'leading table'      => '<table><tr><td>PAID</td></tr></table><p>PAID</p>',
	'leading blockquote' => '<blockquote><p>PAID</p><p>PAID</p></blockquote>',
	'open comment'       => '<!-- draft <p>PAID</p>',
);
foreach ( $unsafe as $name => $content ) {
	security_assert( false === strpos( preview( $content ), 'PAID' ), "$name: paid text is in the preview" );
}

$three = preview( '<p>One</p><ul><li>Two</li></ul><p>Three</p><p>PAID</p>', 3 );
security_assert( false !== strpos( $three, 'One' ) && false !== strpos( $three, 'Two' ) && false !== strpos( $three, 'Three' ), 'a three paragraph preview is incomplete' );
security_assert( false === strpos( $three, 'PAID' ), 'a three paragraph preview has a fourth paragraph' );

echo (int) $checks . " assertions completed\n";
