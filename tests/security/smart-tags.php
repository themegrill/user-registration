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
require $wp . 'wp-includes/meta.php';
error_reporting( E_ALL ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- CLI regression.
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Warnings fail the regression.
	function ( $severity, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $severity, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI failures must show the original warning.
	}
);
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
// CLI-only doubles and disposable fixtures do not use WordPress filesystem APIs.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
function get_post_meta( $id, $key, $single ) {
	$GLOBALS['meta_reads'][] = $key;
	return $GLOBALS['post_meta'][ $key ] ?? ''; }
function get_the_author_meta( $key ) {
	return $GLOBALS['author_value'] ?? ''; }
$GLOBALS['post_meta']  = array(
	'_elementor_data' => 'private builder data',
	'public_note'     => '" data-note="1" <b>text</b>',
	'zero'            => 0,
	'array'           => array( 'private' ),
	'nested'          => '{{author_name}} [security_probe]',
);
$GLOBALS['meta_reads'] = array();
// Load the actual template renderer without booting the plugin or a database.
$source = str_replace( "\r\n", "\n", file_get_contents( $repo . '/includes/functions-ur-core.php' ) );
preg_match( '/^function ur_get_template\(.*?^\}/ms', $source, $renderer );
eval( $renderer[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Exercise the real renderer in isolation.
function ur_locate_template( $name, $path, $default_path ) {
	return $GLOBALS['template_root'] . '/' . $name; }
function get_stylesheet_directory() {
	return $GLOBALS['template_root']; }
function get_template_directory() {
	return $GLOBALS['template_root']; }
$fixture = sys_get_temp_dir() . '/ur-smart-tags-' . uniqid();
mkdir( $fixture . '/templates', 0700, true );
$GLOBALS['template_root'] = $fixture . '/templates';
file_put_contents( $GLOBALS['template_root'] . '/input.php', '<?php echo \'<input name="username" value="\' . esc_attr( sanitize_text_field( wp_unslash( $_POST["username"] ) ) ) . \'">\';' );
file_put_contents( $GLOBALS['template_root'] . '/notice.php', '<?php echo \'<p>\' . esc_html( $message ) . \'</p>\';' );
file_put_contents( $GLOBALS['template_root'] . '/outer.php', '<?php ur_get_template( "notice.php", array( "message" => $message ) );' );
try {
	foreach ( array( '{{post_meta key=_elementor_data}}', '{{post_meta key=public_note}}', 'normal+user@example.test', 'Müller "<&' ) as $username ) {
		$_POST['username']     = addslashes( $username );
		$GLOBALS['meta_reads'] = array();
		ob_start();
		ur_get_template( 'input.php' );
		$html = ob_get_clean();
		security_assert( '<input name="username" value="' . esc_attr( sanitize_text_field( $username ) ) . '">' === $html, 'Reflected username stays escaped literal data' );
		security_assert( array() === $GLOBALS['meta_reads'], 'A reflected username does not trigger meta reads' );
	}
	$message = '{{post_meta key=public_note}} {{author_name}}';
	ob_start();
	ur_get_template( 'outer.php', array( 'message' => $message ) );
	$html = ob_get_clean();
	security_assert( '<p>' . $message . '</p>' === $html, 'Nested notices never expand request-derived smart tags' );
} finally {
	foreach ( array( 'input.php', 'notice.php', 'outer.php' ) as $name ) {
		unlink( $GLOBALS['template_root'] . '/' . $name );
	}
	rmdir( $GLOBALS['template_root'] );
	rmdir( $fixture );
}

security_assert( '' === $smart->process( '{{post_meta key=_elementor_data}}' ), 'Protected post meta is not exposed' );
security_assert( array() === $GLOBALS['meta_reads'], 'Protected post meta is not read' );
add_filter(
	'is_protected_meta',
	function ( $is_protected, $key ) {
		return 'public_note' === $key || $is_protected;
	},
	10,
	2
);
security_assert( '' === $smart->process( '{{post_meta key=public_note}}' ), 'WordPress protection filters are respected' );
remove_all_filters( 'is_protected_meta' );
$note = $smart->process( '{{post_meta key=public_note}}' );
security_assert( esc_html( $GLOBALS['post_meta']['public_note'] ) === $note, 'Public meta is escaped as text' );
security_assert( false === strpos( $note, '"' ) && false === strpos( $note, '<' ), 'Meta cannot break out of an attribute or create markup' );
security_assert( '0' === $smart->process( '{{post_meta key=zero}}' ), 'Zero meta values are preserved' );
security_assert( '' === $smart->process( '{{post_meta key=array}}' ), 'Non-scalar meta is not rendered' );
security_assert( '' === $smart->process( '{{post_meta}}' ), 'A missing key leaves no braces' );
security_assert( '' === $smart->process( '{{post_meta key=missing}}' ), 'A missing value leaves no braces' );
security_assert( '{{author_name}} ' === $smart->process( '{{post_meta key=nested}}' ), 'Inserted meta is not recursively expanded and cannot run shortcodes' );

$GLOBALS['author_value'] = '" data-label="1';
$author_html             = $smart->process( '<span title="{{author_name}}">' );
security_assert( false !== strpos( $author_html, '&quot; data-label=&quot;1' ), 'Author name quotes are escaped' );
$GLOBALS['author_value'] = '<em>Name</em>';
security_assert( false === strpos( $smart->process( '{{author_name}}' ), '<em>' ), 'Author names cannot insert markup' );
$GLOBALS['author_value'] = 'Ada & Grace';
security_assert( 'Ada & Grace' === html_entity_decode( $smart->process( '{{author_name}}' ) ), 'Ordinary author names stay readable' );
$GLOBALS['author_value'] = '{{post_title}}';
$author_nested           = $smart->process( '<span title="{{author_name}}">' );
security_assert( false === strpos( $author_nested, '{{' ), 'Author names cannot inject another smart tag' );
security_assert( $author_nested === $smart->process( $author_nested ), 'Second pass leaves author_name data unchanged' );
$GLOBALS['author_value'] = '{{post_meta key=public_note}}';
$author_meta_nested      = $smart->process( '{{author_name}}' );
security_assert( false === strpos( $author_meta_nested, '{{' ) && $author_meta_nested === $smart->process( $author_meta_nested ), 'Author names cannot chain into post_meta on a second pass' );

echo $GLOBALS['checks'] . " assertions passed\n";
