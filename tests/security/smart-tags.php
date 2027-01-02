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
	return 'blog_charset' === $key ? 'UTF-8' : ( $GLOBALS['options'][ $key ] ?? $default ); }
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
	return (object) array(
		'ID'   => 7,
		'data' => new stdClass(),
	); }
function get_current_user_id() {
	return 7; }
function get_user_meta( $id, $key = '', $single = false ) {
	return '' === $key ? ( $GLOBALS['all_meta'] ?? array() ) : ( $GLOBALS['split_values'][ $key ] ?? '' ); }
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
		/**
		 * Form store double.
		 *
		 * @var object
		 */
		public $form;
		public function __construct() {
			$this->form = new class() {
				public function get_form() {
					return $GLOBALS['form_rows'];
				}
			};
		}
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
foreach ( array( 'ur_process_template_smart_tags_html', 'ur_process_template_smart_tags_text', 'ur_process_template_smart_tags_choices', 'ur_process_form_data_smart_tags', 'ur_process_profile_default_smart_tags', 'ur_process_profile_field_smart_tags' ) as $name ) {
	preg_match( '/^if \( ! function_exists\( \'' . $name . '\' \) \).*?^\}/ms', $source, $helper );
	eval( $helper[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load helper in isolation.
}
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
	return $GLOBALS['checked_options'][ $key ] ?? $fallback; }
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

function get_permalink( $id = 0 ) {
	return 'https://example.test/join/'; }
function wp_registration_url() {
	return 'https://example.test/register/'; }
// Admin-written template strings: link tags stay links and typed values stay as typed.
$GLOBALS['options'] = array(
	'blogname'                                      => 'Test Site',
	'user_registration_member_registration_page_id' => 3,
);
// Loading the class file registers one instance already; keep a single one as on a site.
remove_all_filters( 'user_registration_process_smart_tags' );
add_filter( 'user_registration_process_smart_tags', array( $smart, 'process' ), 10, 3 );
$link = '<a href="https://example.test/join/" class="urcr-signup-link">';
security_assert( ur_process_template_smart_tags_html( 'A <b> {{sign_up text="Join now"}}' ) === 'A &lt;b&gt; ' . $link . 'Join now</a>', 'Link tag renders as a link inside escaped text' );
security_assert( '<name> Sign Up' === ur_process_template_smart_tags_text( '<name> {{sign_up}}' ), 'Plain text keeps what was written and drops tag markup' );
$GLOBALS['split_values'] = array( 'first_name' => '{{site_name}}' );
security_assert( ur_process_template_smart_tags_html( '{{first_name}}' ) === '{{site_name}}', 'A tag inside a resolved value stays as typed' );
$choices = ur_process_template_smart_tags_choices( array( '{{site_name}}' => '{{site_name}}' ) );
security_assert( array( 'Test Site' => 'Test Site' ) === $choices, 'Choice values and labels resolve together' );
$form_data = ur_process_form_data_smart_tags(
	json_decode( '[[{"general_setting":{"label":"{{sign_up}}","placeholder":"{{sign_up}}","options":["{{site_name}}"]}}]]' ),
	array()
);
$setting   = $form_data[0][0]->general_setting;
security_assert( $link . 'Sign Up</a>' === $setting->label, 'Link tag in a form setting keeps the form data readable' );
security_assert( 'Sign Up' === $setting->placeholder && array( 'Test Site' ) === $setting->options, 'Plain form settings have no markup' );
$GLOBALS['split_values'] = array( 'first_name' => "O'Brien & Sons" );
$form_data               = ur_process_form_data_smart_tags(
	json_decode( '[{"field_key":"textarea","advance_setting":{"default_value":"{{first_name}}"}},{"field_key":"text","advance_setting":{"default_value":"{{first_name}}"}}]' ),
	array()
);
security_assert( "O'Brien & Sons" === $form_data[0]->advance_setting->default_value, 'Textarea default is not escaped before it is printed' );
security_assert( 'O&#039;Brien &amp; Sons' === $form_data[1]->advance_setting->default_value, 'Input default is escaped text' );

function ur_add_notice( $message, $type = 'success' ) {}
function ur_print_notices() {}
function ur_is_passwordless_login_enabled() {
	return false; }
function wp_nonce_field( $action, $name ) {}
function checked( $value, $current = true ) {}
function wp_lostpassword_url() {
	return 'https://example.test/lost/'; }
function wp_get_raw_referer() {
	return ''; }
function the_permalink() {}
function ur_get_translated_page_id( $id ) {
	return $id; }
function home_url( $path = '' ) {
	return 'https://example.test/' . $path; }
function esc_attr__( $s, $domain = null ) {
	return esc_attr( $s ); }
$tagged = 'New to {{site_name}}? {{sign_up}}';
foreach ( array( 'general_setting_login_form_title', 'general_setting_login_form_desc', 'label_username_or_email', 'label_password', 'label_remember_me', 'label_login', 'label_lost_your_password', 'general_setting_registration_label', 'placeholder_username_or_email', 'placeholder_password' ) as $option ) {
	$GLOBALS['options'][ 'user_registration_' . $option ] = $tagged;
}
$GLOBALS['options']['user_registration_general_setting_registration_url_options'] = 'https://example.test/register/';
$GLOBALS['checked_options'] = array( 'user_registration_login_title' => true );
$_GET                       = array();
$_POST                      = array();
ob_start();
require $repo . '/templates/myaccount/form-login.php';
$login_html = ob_get_clean();
security_assert( 5 === substr_count( $login_html, 'New to Test Site? ' . $link . 'Sign Up</a>' ), 'Login texts render link tags as links' );
security_assert( false === strpos( $login_html, '&lt;a' ) && false === strpos( $login_html, '{{' ), 'Login form shows no markup or tags as text' );
security_assert( 2 === substr_count( $login_html, 'placeholder="New to Test Site? Sign Up"' ), 'Login placeholders are plain text' );
security_assert( false !== strpos( $login_html, 'value="New to Test Site? Sign Up">New to Test Site? Sign Up</button>' ), 'Login button value and label are plain text' );
security_assert( false !== strpos( $login_html, '<a href="https://example.test/lost/">New to Test Site? Sign Up</a>' ), 'Login link labels are plain text' );

function wp_get_current_user() {
	return (object) array( 'roles' => array() ); }
function current_user_can( $capability ) {
	return false; }
function ur_string_to_bool( $value ) {
	return ! empty( $value ); }
function ur_get_field_type( $field_key ) {
	return $field_key; }
function ur_get_user_profile_field_only() {
	return array( 'html', 'select', 'select2', 'textarea', 'text' ); }
$source = str_replace( "\r\n", "\n", file_get_contents( $repo . '/includes/functions-ur-template.php' ) );
preg_match( '/^if \( ! function_exists\( \'user_registration_form_data\' \) \).*?^\}/ms', $source, $builder );
eval( $builder[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load profile field builder in isolation.
function profile_field( $field_key, $name, $settings ) {
	return (object) array(
		'field_key'       => $field_key,
		'general_setting' => (object) array_merge( array( 'field_name' => $name ), $settings ),
		'advance_setting' => (object) array(),
	);
}
$settings              = array(
	'label'       => 'About {{site_name}}',
	'description' => $tagged,
);
$GLOBALS['form_rows']  = array(
	array(
		array(
			profile_field( 'html', 'intro', $settings + array( 'html' => '<p>{{sign_up}}</p>' ) ),
			profile_field(
				'select2',
				'pick',
				array(
					'label'       => 'Pick',
					'placeholder' => '{{sign_up}}',
					'options'     => array( '{{site_name}}' ),
				)
			),
			profile_field(
				'textarea',
				'bio',
				array(
					'label'         => 'Bio',
					'default_value' => "{{site_name}}'s member",
				)
			),
			profile_field(
				'text',
				'saved',
				array(
					'label'         => 'Saved',
					'default_value' => '{{site_name}}',
				)
			),
		),
	),
);
$GLOBALS['all_meta']   = array( 'user_registration_saved' => array( '{{site_name}}' ) );
$GLOBALS['meta_reads'] = array();
/* Stands in for an add-on that sets the field's own settings again. */
add_filter(
	'user_registration_profile_account_filter_html',
	function ( $data ) {
		$key = 'user_registration_' . $data['field']->general_setting->field_name;
		foreach ( array( 'label', 'description', 'html' ) as $setting ) {
			$data['fields'][ $key ][ $setting ] = $data['field']->general_setting->$setting;
		}
		return $data;
	}
);
add_filter(
	'user_registration_profile_account_filter_select2',
	function ( $data ) {
		$data['fields']['user_registration_pick']['options'] = $data['field']->general_setting->options;
		return $data;
	}
);
$fields = user_registration_form_data( 7, 10 );
$intro  = $fields['user_registration_intro'];
security_assert( 'About Test Site' === $intro['label'], 'Profile label resolves after field filters' );
security_assert( 'New to Test Site? ' . $link . 'Sign Up</a>' === $intro['description'], 'Profile description resolves after field filters' );
security_assert( '<p>' . $link . 'Sign Up</a></p>' === $intro['html'], 'Profile HTML field resolves' );
security_assert( array( 'Test Site' ) === array_values( $fields['user_registration_pick']['options'] ), 'Profile choices resolve' );
security_assert( 'Sign Up' === $fields['user_registration_pick']['placeholder'], 'Profile placeholder is plain text' );
security_assert( "Test Site's member" === $fields['user_registration_bio']['default'], 'Own profile default resolves' );
security_assert( '{{site_name}}' === $fields['user_registration_saved']['default'], 'A saved value stays as typed' );
security_assert( array() === $GLOBALS['meta_reads'], 'A saved value is not resolved' );
$fields = user_registration_form_data( 8, 10 );
security_assert( "{{site_name}}'s member" === $fields['user_registration_bio']['default'], 'Another user\'s defaults are not filled from the signed-in user' );

function ur_get_form_id_by_userid( $user_id ) {
	return 10; }
function ur_parse_name_values_for_smart_tags( $user_id, $form_id, $data ) {
	return array( array(), 'field list' ); }
$GLOBALS['form_rows'] = array( array( array( profile_field( 'text', 'loop', array( 'label' => 'Loop {{all_fields}}' ) ) ) ) );
security_assert( 'field list' === $smart->process( '{{all_fields}}' ), 'All fields tag inside a field label does not repeat itself' );

preg_match( '/public function get_error_message\(.*?^\t\}/ms', str_replace( "\r\n", "\n", file_get_contents( $repo . '/includes/validation/class-ur-form-validation.php' ) ), $message_method );
eval( 'class Test_Validation_Messages { ' . $message_method[0] . ' }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load one method in isolation.
security_assert( '<strong>Test Site name</strong> is a required field.' === ( new Test_Validation_Messages() )->get_error_message( 'empty_field', '{{site_name}} name' ), 'Field label in a notice resolves' );
echo $GLOBALS['checks'] . " assertions passed\n";
