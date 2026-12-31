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
if ( is_file( $wp . 'wp-includes/class-wp-token-map.php' ) ) {
	require $wp . 'wp-includes/class-wp-token-map.php';
}
if ( is_file( $wp . 'wp-includes/html-api/class-wp-html-tag-processor.php' ) ) {
	foreach ( array( 'class-wp-html-attribute-token.php', 'class-wp-html-span.php', 'class-wp-html-text-replacement.php', 'class-wp-html-decoder.php', 'html5-named-character-references.php', 'class-wp-html-tag-processor.php' ) as $html_api_file ) {
		if ( is_file( $wp . 'wp-includes/html-api/' . $html_api_file ) ) {
			require $wp . 'wp-includes/html-api/' . $html_api_file;
		}
	}
}
require $wp . 'wp-includes/http.php';
require $wp . 'wp-includes/shortcodes.php';
require $wp . 'wp-includes/meta.php';
error_reporting( E_ALL ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- CLI test runner.
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Fail on unexpected PHP warnings.
	function ( $severity, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $severity, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test output.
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
// CLI test doubles and temporary fixture files.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
function get_post_meta( $id, $key, $single ) {
	$GLOBALS['meta_reads'][] = $key;
	return $GLOBALS['post_meta'][ $key ] ?? ''; }
function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', $path ); }
function UR() {
	return new class() {
		public function plugin_path() {
			return $GLOBALS['plugin_root'];
		}
	}; }
$GLOBALS['post_meta']   = array(
	'_internal_setting' => 'internal value',
	'public_note'       => 'Plain "note" <value>',
	'zero'              => 0,
	'items'             => array( 'one', 'two' ),
	'nested'            => '{{author_name}} [security_probe]',
);
$GLOBALS['meta_reads']  = array();
$GLOBALS['plugin_root'] = $repo;
$source                 = str_replace( "\r\n", "\n", file_get_contents( $repo . '/includes/functions-ur-core.php' ) );
preg_match( '/^function ur_get_template\(.*?^\}/ms', $source, $renderer );
preg_match( '/^if \( ! function_exists\( \'ur_process_template_smart_tags\' \) \).*?^\}/ms', $source, $helper );
eval( $helper[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load helper in isolation.
eval( $renderer[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load renderer in isolation.
function ur_locate_template( $name, $path, $default_path ) {
	return $GLOBALS['template_root'] . '/' . $name; }
function get_stylesheet_directory() {
	return $GLOBALS['template_root']; }
function get_template_directory() {
	return $GLOBALS['template_root']; }
function esc_html_e( $s, $domain = null ) {
	echo esc_html( $s ); }
function ur_option_checked( $key, $fallback = false ) {
	return $fallback; }
function ur_get_account_menu_items() {
	return array( 'dashboard' => 'Dashboard' ); }
function ur_string_translation( $id, $key, $fallback ) {
	return $fallback; }
function ur_get_endpoint_url( $endpoint ) {
	return 'https://example.test/' . $endpoint . '/'; }
function ur_logout_url( $url ) {
	return 'https://example.test/logout/'; }
function ur_get_page_permalink( $page ) {
	return 'https://example.test/account/'; }
function get_avatar_url( $id, $args = null ) {
	return 'https://example.test/avatar.png'; }
function get_userdata( $id ) {
	return (object) array( 'display_name' => "Jane O'Brien & Co" ); }
function wp_get_attachment_url( $id ) {
	return ''; }
add_filter(
	'user_registration_process_smart_tags',
	array( $smart, 'process' ),
	10,
	3
);
$fixture = sys_get_temp_dir() . '/ur-template-tags-' . uniqid();
mkdir( $fixture . '/templates/myaccount', 0700, true );
$GLOBALS['template_root'] = $fixture . '/templates';
file_put_contents( $GLOBALS['template_root'] . '/field.php', '<?php echo \'<input type="text" value="\' . esc_attr( $field_value ) . \'">\';' );
file_put_contents( $GLOBALS['template_root'] . '/myaccount/dashboard.php', '<?php echo \'<h2>Welcome, {{display_name}}</h2><p>{{profile_details_link}} {{edit_password_link}} {{sign_out_link}} {{profile_pic_box}} {{full_name}} {{post_meta key=public_note}}</p>\';' );
try {
	foreach ( array( '{{post_meta key=public_note}}', '{{post_meta key=_internal_setting}}', 'user@example.test' ) as $value ) {
		$GLOBALS['meta_reads'] = array();
		ob_start();
		ur_get_template( 'field.php', array( 'field_value' => $value ) );
		$html = ob_get_clean();
		security_assert( '<input type="text" value="' . esc_attr( $value ) . '">' === $html, 'Template output keeps literal field values' );
		security_assert( array() === $GLOBALS['meta_reads'], 'Template rendering does not evaluate post meta tags' );
	}
	$GLOBALS['split_values'] = array(
		'first_name' => 'Jane',
		'last_name'  => "O'Brien",
	);
	$GLOBALS['meta_reads']   = array();
	ob_start();
	ur_get_template( 'myaccount/dashboard.php' );
	$override_html = ob_get_clean();
	security_assert( false !== strpos( $override_html, 'Welcome, Jane O&#039;Brien &amp; Co' ), 'Theme dashboard override resolves display name' );
	security_assert( false !== strpos( $override_html, 'Jane O&#039;Brien' ), 'Theme dashboard override resolves full name' );
	security_assert( false !== strpos( $override_html, '<a href="https://example.test/edit-profile/">' ), 'Theme dashboard override resolves profile link' );
	security_assert( false !== strpos( $override_html, '<a href="https://example.test/edit-password/">' ), 'Theme dashboard override resolves password link' );
	security_assert( false !== strpos( $override_html, '<a href="https://example.test/logout/"' ), 'Theme dashboard override resolves logout link' );
	security_assert( false !== strpos( $override_html, '<img class="profile-preview"' ), 'Theme dashboard override resolves profile picture' );
	security_assert( false !== strpos( $override_html, '{{post_meta key=public_note}}' ), 'Theme dashboard override leaves other tags literal' );
	security_assert( array() === $GLOBALS['meta_reads'], 'Theme dashboard override does not read post meta' );

	$GLOBALS['template_root'] = $repo . '/templates';
	ob_start();
	ur_get_template( 'myaccount/dashboard.php' );
	$default_html = ob_get_clean();
	security_assert( false !== strpos( $default_html, 'Welcome, Jane O&#039;Brien &amp; Co' ), 'Default dashboard renders display name without double escaping' );
	security_assert( false !== strpos( $default_html, 'Jane O&#039;Brien' ), 'Default dashboard renders full name' );
	security_assert( false !== strpos( $default_html, '<a href="https://example.test/logout/"' ), 'Default dashboard renders logout link' );
	security_assert( false === strpos( $default_html, '{{' ) && false === strpos( $default_html, '}}' ), 'Default dashboard leaves no unresolved tags' );
} finally {
	unlink( $fixture . '/templates/field.php' );
	unlink( $fixture . '/templates/myaccount/dashboard.php' );
	rmdir( $fixture . '/templates/myaccount' );
	rmdir( $fixture . '/templates' );
	rmdir( $fixture );
}
$GLOBALS['meta_reads'] = array();
security_assert( '' === $smart->process( '{{post_meta key=_internal_setting}}' ), 'Protected post meta keys return empty text' );
security_assert( '' === $smart->process( '{{post_meta key= _internal_setting}}' ), 'Trimmed protected post meta keys return empty text' );
security_assert( array() === $GLOBALS['meta_reads'], 'Protected post meta keys are skipped' );
add_filter(
	'is_protected_meta',
	function ( $is_protected, $key ) {
		return 'public_note' === $key || $is_protected;
	},
	10,
	2
);
security_assert( '' === $smart->process( '{{post_meta key=public_note}}' ), 'Meta protection filter is respected' );
remove_all_filters( 'is_protected_meta' );
$note = $smart->process( '{{post_meta key=public_note}}' );
security_assert( esc_html( $GLOBALS['post_meta']['public_note'] ) === $note, 'Public post meta is formatted as escaped text' );
security_assert( false === strpos( $note, '"' ) && false === strpos( $note, '<' ), 'Public post meta encodes quotes and angle brackets' );
security_assert( '0' === $smart->process( '{{post_meta key=zero}}' ), 'Zero post meta values are preserved' );
security_assert( '' === $smart->process( '{{post_meta key=items}}' ), 'Non-scalar post meta values return empty text' );
security_assert( '' === $smart->process( '{{post_meta}}' ), 'Missing post meta key returns empty text' );
security_assert( '' === $smart->process( '{{post_meta key=missing}}' ), 'Missing post meta value returns empty text' );
security_assert( '{{author_name}} ' === $smart->process( '{{post_meta key=nested}}' ), 'Post meta values are not re-evaluated' );
echo $GLOBALS['checks'] . " assertions passed\n";
