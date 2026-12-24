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
require $wp_includes . 'plugin.php';
require $wp_includes . 'formatting.php';
// WordPress 6.9 and later parse blocks with a separate class.
if ( is_file( $wp_includes . 'class-wp-block-processor.php' ) ) {
	require $wp_includes . 'html-api/class-wp-html-span.php';
	require $wp_includes . 'class-wp-block-processor.php';
}
require $wp_includes . 'class-wp-block-parser.php';

$checks = 0;
function security_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); }
	++$GLOBALS['checks'];
}
function strip_shortcodes( $content ) {
	return $content; }
function has_blocks( $content ) {
	return false !== strpos( $content, '<!-- wp:' ); }
function parse_blocks( $content ) {
	return ( new WP_Block_Parser() )->parse( $content ); }
function render_block( $block ) {
	$inner = $block['innerBlocks'];
	$html  = '';
	foreach ( $block['innerContent'] as $chunk ) {
		$html .= is_string( $chunk ) ? $chunk : render_block( array_shift( $inner ) );
	}
	return $html;
}
function serialize_blocks( $blocks ) {
	return implode( '', array_map( 'render_block', $blocks ) ); }
function __( $text ) {
	return $text; }
function wp_get_word_count_type() {
	return 'words'; }
function wp_kses_post( $html ) {
	return $html; }

$source = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/modules/content-restriction/functions-urcr-core.php' ) );
foreach ( array( 'urcr_get_paywall_preview', 'urcr_split_preview_paragraphs', 'urcr_preview_part_has_content', 'urcr_shorten_preview_part' ) as $name ) {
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

// phpcs:ignore Squiz.Commenting.FunctionComment
function block_markup( $text, $name = 'paragraph' ) {
	return "<!-- wp:$name -->\n<p>$text</p>\n<!-- /wp:$name -->\n\n"; }

// The preview is never the whole post, even when the post is shorter than the preview.
$words  = 'one two three four five six seven eight nine PAID';
$button = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/x">Buy now</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
$short  = array(
	'as many paragraphs as the preview' => array( '<p>Public intro.</p><p>Second</p><p>PAID</p>', 'Second' ),
	'fewer paragraphs'                  => array( '<p>Public intro.</p><p>PAID</p>', 'Public intro.' ),
	'empty paragraph at the end'        => array( '<p>Public intro.</p><p>PAID</p><p>&nbsp;</p>', 'Public intro.' ),
	'one paragraph'                     => array( "<p>$words</p>", 'four five' ),
	'plain text without breaks'         => array( $words, 'four five' ),
	'one list'                          => array( '<ul><li>one two</li><li>three PAID</li></ul>', 'one two' ),
	'as many blocks as the preview'     => array( block_markup( 'Public intro.' ) . block_markup( 'Second' ) . block_markup( 'PAID' ), 'Second' ),
	'one block'                         => array( block_markup( $words ), 'four five' ),
	'one block and a button'            => array( block_markup( $words ) . $button, 'four five' ),
	'one block and a script'            => array( block_markup( $words ) . "<!-- wp:html -->\n<script>track( 'x' );</script>\n<!-- /wp:html -->", 'four five' ),
	'one paragraph and a button'        => array( "<p>$words</p>" . '<div class="wp-block-buttons"><a href="/x" class="wp-block-button__link">Buy now</a></div>', 'four five' ),
	'one paragraph and a script'        => array( "<p>$words</p><script>track( 'x' );</script>", 'four five' ),
	'one block and a spacer'            => array( block_markup( $words ) . block_markup( '', 'spacer' ), 'four five' ),
);
foreach ( $short as $name => $case ) {
	$html = preview( $case[0], 3 );
	security_assert( false !== strpos( $html, $case[1] ), "$name: the preview is missing text" );
	security_assert( false === strpos( $html, 'PAID' ), "$name: the whole post is in the preview" );
}
security_assert( '' === preview( '<p>PAID</p>' ), 'a one word post is in the preview' );
security_assert( '' === preview( '<p><img src="paid.jpg"></p>' ), 'the only image of a post is in the preview' );
security_assert( 55 === substr_count( preview( '<p>' . str_repeat( 'word ', 500 ) . '</p>' ), 'word' ), 'a long single paragraph is not cut at 55 words' );

// Something else stays hidden, so the text before it does not need cutting.
security_assert( false !== strpos( preview( block_markup( 'Free intro text.' ) . $button . block_markup( 'PAID' ), 3 ), 'Free intro text.' ), 'the intro is cut although text after the button stays hidden' );
security_assert( false === strpos( preview( block_markup( 'Free intro text.' ) . $button . block_markup( 'PAID' ), 3 ), 'PAID' ), 'text after a button is in the preview' );
security_assert( false !== strpos( preview( block_markup( 'Free intro text.' ) . block_markup( 'PAID', 'video' ), 3 ), 'Free intro text.' ), 'the intro of a video post is cut' );
security_assert( false !== strpos( preview( '<p>Free intro text.</p><iframe src="paid"></iframe>', 3 ), 'Free intro text.' ), 'the intro of an embed post is cut' );
security_assert( false === strpos( preview( block_markup( 'One' ) . block_markup( 'Two' ) . block_markup( 'Three' ) . block_markup( 'PAID' ), 3 ), 'PAID' ), 'a fourth block is in the preview' );
security_assert( false !== strpos( preview( block_markup( 'One' ) . block_markup( 'Two' ) . block_markup( 'Three' ) . block_markup( 'PAID' ), 3 ), 'Three' ), 'a longer post lost its third block' );

echo (int) $checks . " assertions completed\n";
