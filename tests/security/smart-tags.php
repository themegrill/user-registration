<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, WordPress.Files.FileName.InvalidClassFileName, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.WP.AlternativeFunctions.file_system_read_fwrite, WordPress.WP.GlobalVariablesOverride.Prohibited

$wp   = rtrim( $argv[1] ?? '', '/' ) . '/';
$repo = $argv[2] ?? dirname( __DIR__, 2 );
if ( ! is_file( $wp . 'wp-includes/shortcodes.php' ) ) {
	fwrite( STDERR, "Supply a WordPress core directory; no site/database is loaded.\n" );
	exit( 2 ); }
define( 'ABSPATH', $wp );
define( 'WPINC', 'wp-includes' );
require $wp . 'wp-includes/plugin.php';
require $wp . 'wp-includes/compat.php';
if ( is_file( $wp . 'wp-includes/utf8.php' ) ) {
	require $wp . 'wp-includes/utf8.php'; }
require $wp . 'wp-includes/formatting.php';
require $wp . 'wp-includes/kses.php';
require $wp . 'wp-includes/http.php';
require $wp . 'wp-includes/shortcodes.php';
// Newer KSES versions use the HTML API to parse attributes.
if ( is_file( $wp . 'wp-includes/class-wp-token-map.php' ) ) {
	require_once $wp . 'wp-includes/class-wp-token-map.php';
}
foreach ( array( 'html5-named-character-references.php', 'class-wp-html-attribute-token.php', 'class-wp-html-span.php', 'class-wp-html-doctype-info.php', 'class-wp-html-text-replacement.php', 'class-wp-html-decoder.php', 'class-wp-html-tag-processor.php' ) as $html_api_file ) {
	if ( is_file( $wp . 'wp-includes/html-api/' . $html_api_file ) ) {
		require_once $wp . 'wp-includes/html-api/' . $html_api_file;
	}
}
function _canonical_charset( $charset ) {
	return 'UTF-8'; }
function is_utf8_charset( $s = null ) {
	return true; }
function get_option( $key, $default = false ) {
	return 'blog_charset' === $key ? 'UTF-8' : $default; }
function wp_allowed_protocols() {
	return array( 'http', 'https' ); }
function get_the_ID() {
	return false; }
function url_to_postid( $url ) {
	return 0; }
function get_the_title( $id ) {
	return $GLOBALS['test_title'] ?? ''; }
function __( $s, $domain = null ) {
	return $s; }
function esc_html__( $s, $domain = null ) {
	return esc_html( $s ); }
function ur_get_ip_address() {
	return $_SERVER['HTTP_X_REAL_IP']; }
function rest_is_ip_address( $ip ) {
	return filter_var( $ip, FILTER_VALIDATE_IP ); }
function security_assert( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	} ++$GLOBALS['checks']; }
$GLOBALS['checks'] = 0;
require $repo . '/includes/class-ur-smart-tags.php';
$smart = new UR_Smart_Tags();
add_shortcode(
	'security_probe',
	function () {
		return 'EXECUTED';
	}
);
foreach ( array( '[security_probe]', '[[security_probe]]', str_repeat( '[', 20 ) . 'security_probe' . str_repeat( ']', 20 ), '[security_probe][security_probe]' ) as $payload ) {
	foreach ( array( 'https://example.test/' . $payload, 'https://' . $payload . '/', $payload ) as $url ) {
		$_SERVER['HTTP_REFERER'] = $url;
		foreach ( array( 'referrer_url', 'page_url' ) as $tag ) {
			$result = $smart->process( '{{' . $tag . '}}' );
			security_assert( false === strpos( do_shortcode( do_shortcode( $result ) ), 'EXECUTED' ), 'Header must remain data: ' . $tag );
		}
	}
	$_SERVER['HTTP_X_REAL_IP'] = $payload;
	security_assert( '' === $smart->process( '{{user_ip_address}}' ), 'Reject invalid IP' );
	$GLOBALS['test_title'] = $payload;
	security_assert( false === strpos( do_shortcode( $smart->process( '{{page_title}}' ) ), 'EXECUTED' ), 'Title must remain data' );
}
foreach ( array( 'https://example.test/a?b=c', 'https://[2001:db8::1]/path' ) as $url ) {
	$_SERVER['HTTP_REFERER'] = $url;
	foreach ( array( 'referrer_url', 'page_url' ) as $tag ) {
		security_assert( html_entity_decode( $smart->process( '{{' . $tag . '}}' ) ) === $url, 'Preserve legitimate URL including IPv6' ); }
}
foreach ( array( '192.0.2.1', '2001:db8::1' ) as $ip ) {
	$_SERVER['HTTP_X_REAL_IP'] = $ip;
	security_assert( $ip === $smart->process( '{{user_ip_address}}' ), 'Preserve valid IP' ); }
security_assert( 'EXECUTED' === do_shortcode( $smart->process( '[security_probe]' ) ), 'Preserve administrator-authored shortcodes' );
function wp_parse_args( $args, $defaults = array() ) {
	return array_merge( $defaults, $args ); }
function ur_format_field_values( $key, $value ) {
	return $value; }
class UR_Emailer {
	public static function user_data_smart_tags( $email ) {
		return $GLOBALS['email_values'] ?? array(
			'username'     => 'tester',
			'display_name' => '[[security_probe]]',
			'first_name'   => '[security_probe]',
		); } }
security_assert( false === strpos( do_shortcode( do_shortcode( $smart->process( '{{display_name}} {{first_name}}', array( 'email' => 'test@example.test' ) ) ) ), 'EXECUTED' ), 'Email-context replacement also keeps user names inert' );
function get_user_by( $field, $value ) {
	return (object) array( 'ID' => 7 ); }
function get_current_user_id() {
	return 7; }
function get_user_meta( $id, $key, $single ) {
	return $GLOBALS['split_values'][ $key ] ?? ''; }
$GLOBALS['split_values'] = array(
	'first_name' => '[security_probe',
	'last_name'  => ']',
);
$GLOBALS['email_values'] = array_merge( array( 'username' => 'tester' ), $GLOBALS['split_values'] );
foreach ( array( array(), array( 'email' => 'test@example.test' ) ) as $context ) {
	foreach ( array( '{{first_name}} {{last_name}}', '{{first_name}} ]', '[security_probe {{last_name}}' ) as $template ) {
		security_assert( false === strpos( do_shortcode( do_shortcode( $smart->process( $template, $context ) ) ), 'EXECUTED' ), 'Fragments cannot combine across values or template boundaries' );
	}
}
function get_post_meta( $id, $key, $single ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	return $GLOBALS['post_values'][ $key ] ?? ''; }
function get_the_author_meta( $key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
	return $GLOBALS['author_value'] ?? ''; }

$GLOBALS['author_value'] = '" onerror="window.smartTagXss=true';
$author_html             = $smart->process( '<img src="x" alt="{{author_name}}">' );
security_assert( false === strpos( $author_html, 'alt="" onerror=' ), 'Author names cannot break out of quoted HTML attributes' );
security_assert( false !== strpos( $author_html, '&quot; onerror=&quot;' ), 'Author name quotes are escaped' );
$GLOBALS['author_value'] = '<img src=x onerror=window.smartTagXss=true>';
security_assert( false === strpos( $smart->process( '{{author_name}}' ), '<img' ), 'Author names cannot insert HTML' );
$GLOBALS['author_value'] = 'Ada & Grace';
security_assert( 'Ada & Grace' === html_entity_decode( $smart->process( '{{author_name}}' ) ), 'Ordinary author names stay readable' );

// Include the parameterized tag through the same extension point integrations use.
add_filter(
	'user_registration_smart_tags',
	function ( $tags ) {
		$tags['{{post_meta key=vhnote}}'] = 'Post meta';
		$tags['{{post_meta}}']            = 'Post meta without key';
		return $tags;
	}
);
$GLOBALS['post_values']  = array( 'vhnote' => '<img src="x" alt="{{author_name}}">[security_probe]' );
$GLOBALS['author_value'] = '" onerror="window.smartTagXss=true';
$meta_html               = $smart->process( '{{post_meta key=vhnote}}' );
security_assert( 0 === strpos( $meta_html, '<img' ) && '>' === substr( $meta_html, -1 ), 'The full post-meta token is consumed without leftover braces' );
security_assert( false === strpos( $meta_html, '{{' ), 'Post-meta replacement cannot inject another smart tag' );
security_assert( $meta_html === $smart->process( $meta_html ), 'Nested template processing leaves post-meta data unchanged' );
security_assert( false === strpos( do_shortcode( $meta_html ), 'EXECUTED' ), 'Post-meta data cannot execute a shortcode' );
security_assert( '' === $smart->process( '{{post_meta}}' ), 'A post-meta tag without a key leaves no braces' );
$GLOBALS['post_values']['vhnote'] = '<strong>Ordinary text</strong>';
security_assert( '<strong>Ordinary text</strong>' === $smart->process( '{{post_meta key=vhnote}}' ), 'Allowed post-meta formatting remains supported' );
$GLOBALS['post_values']['vhnote'] = array( 'nested' => 'value' );
security_assert( '' === $smart->process( '{{post_meta key=vhnote}}' ), 'Non-scalar post-meta resolves to empty string without warnings' );
$GLOBALS['author_value'] = '{{post_title}}';
$author_nested           = $smart->process( '<img src="x" alt="{{author_name}}">' );
security_assert( false === strpos( $author_nested, '{{' ), 'Author names cannot inject another smart tag' );
security_assert( $author_nested === $smart->process( $author_nested ), 'Nested template processing leaves author_name data unchanged' );
$GLOBALS['author_value'] = '{{post_meta key=vhnote}}';
$author_meta_nested      = $smart->process( '{{author_name}}' );
security_assert( false === strpos( $author_meta_nested, '{{' ) && $author_meta_nested === $smart->process( $author_meta_nested ), 'Author names cannot chain into post_meta on a second pass' );

echo $GLOBALS['checks'] . " assertions passed\n";
