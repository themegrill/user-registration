<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Smart tag values are shown as typed. No live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and CLI output intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment, Squiz.PHP.Eval.Discouraged, Generic.CodeAnalysis.UnusedFunctionParameter, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited

error_reporting( E_ALL );
set_error_handler(
	function ( $severity, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

$wp   = rtrim( $argv[1] ?? '', '/' ) . '/';
$repo = $argv[2] ?? dirname( __DIR__, 2 );
if ( ! is_file( $wp . 'wp-includes/formatting.php' ) ) {
	fwrite( STDERR, "Supply a WordPress core directory; no site/database is loaded.\n" );
	exit( 2 );
}
define( 'ABSPATH', $wp );
define( 'WPINC', 'wp-includes' );
define( 'UR_ABSPATH', $repo . '/' );
require $wp . 'wp-includes/plugin.php';
require $wp . 'wp-includes/compat.php';
if ( is_file( $wp . 'wp-includes/utf8.php' ) ) {
	require $wp . 'wp-includes/utf8.php';
}
require $wp . 'wp-includes/formatting.php';
require $wp . 'wp-includes/kses.php';
require $wp . 'wp-includes/shortcodes.php';

function _canonical_charset( $charset ) {
	return 'UTF-8';
}
function is_utf8_charset( $charset = null ) {
	return true;
}
function get_option( $key, $default_value = false ) {
	return 'blog_charset' === $key ? 'UTF-8' : $default_value;
}
function __( $text, $domain = null ) {
	return $text;
}
function get_the_title() {
	return $GLOBALS['test_title'];
}
function get_the_author_meta( $field ) {
	return $GLOBALS['test_author'];
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}
function get_post_meta() {
	return '[]';
}
function ur_string_to_bool( $value ) {
	return (bool) $value;
}
function ur_get_single_post_meta() {
	return '';
}
function ur_get_form_setting_by_key() {
	return false;
}
function ur_has_flatpickr_field() {
	return false;
}
function ur_get_recaptcha_node() {
	return '';
}
function wp_enqueue_script() {}
function ur_get_template( $template_name, $args ) {
	$GLOBALS['template_args'] = $args;
}
function UR() {
	return (object) array( 'form' => new TestForm() );
}
class TestForm {
	public function get_form() {
		return json_decode( $GLOBALS['test_form'] );
	}
}

function security_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['checks'];
}
/**
 * Read one method's source without loading the rest of its class.
 *
 * @since x.x.x
 */
function method_source( $file, $name ) {
	preg_match( '/^\t(?:private |public )?static function ' . $name . '\(.*?^\t}/ms', str_replace( "\r\n", "\n", file_get_contents( $file ) ), $match );
	security_assert( ! empty( $match ), 'Method found: ' . $name );
	return preg_replace( '/^\t(?:private |public )?/', 'public ', $match[0] );
}

$GLOBALS['checks'] = 0;
require $repo . '/includes/class-ur-smart-tags.php';
$smart = new UR_Smart_Tags();
eval( 'class RenderFormUnderTest { public static $parts = false; ' . method_source( $repo . '/includes/class-ur-shortcodes.php', 'render_form' ) . ' }' );

/**
 * Render a one-field form and return the field settings handed to the template.
 *
 * @since x.x.x
 */
function rendered_field( $settings ) {
	$GLOBALS['template_args'] = array();
	$GLOBALS['test_form']     = json_encode( array( array( array( array( 'general_setting' => $settings ) ) ) ) );
	RenderFormUnderTest::render_form( 1 );
	$rows = $GLOBALS['template_args']['form_data_array'] ?? null;
	security_assert( ! empty( $rows ), 'The form keeps its fields' );
	return $rows[0][0][0]->general_setting;
}

foreach ( array( 'Spring list', 'The "Spring" list', 'Files\\new list', 'Lists/2026 & more' ) as $title ) {
	$GLOBALS['test_title'] = $title;
	$field                 = rendered_field(
		array(
			'description' => 'Join {{post_title}} today',
			'options'     => array( '{{post_title}}', 'Other' ),
			'required'    => true,
			'max_files'   => 3,
			'tooltip'     => null,
			'label'       => 'Name "as shown"',
		)
	);
	security_assert( "Join $title today" === $field->description, 'Text is inserted as typed: ' . $title );
	security_assert( array( $title, 'Other' ) === $field->options, 'Text is inserted into lists as typed: ' . $title );
	security_assert( true === $field->required && 3 === $field->max_files && null === $field->tooltip, 'Other value types are unchanged' );
	security_assert( 'Name "as shown"' === $field->label, 'Text without smart tags is unchanged' );
}

$GLOBALS['test_author'] = "Sam {Lee} O'Brien";
security_assert( 'By Sam &#123;Lee&#125; O&#039;Brien' === $smart->process( 'By {{author_name}}' ), 'Author name is shown as typed' );
$GLOBALS['test_author'] = 'Sam Lee';
security_assert( 'By Sam Lee' === $smart->process( 'By {{author_name}}' ), 'A plain author name is unchanged' );

function is_admin() {
	return false;
}
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args );
}
function esc_attr__( $text, $domain = null ) {
	return esc_attr( $text );
}
require $repo . '/includes/functions-ur-template.php';

/**
 * Render a textarea and return its markup and the text a visitor sees in it.
 *
 * @since x.x.x
 */
function rendered_textarea( $default_value, $value = null ) {
	$html = user_registration_form_field(
		'bio',
		array(
			'type'    => 'textarea',
			'default' => $default_value,
			'return'  => true,
		),
		$value
	);
	preg_match( '#<textarea[^>]*>(.*?)</textarea>#s', $html, $match );
	security_assert( isset( $match[1] ), 'The textarea is rendered' );
	return array( $html, html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

$GLOBALS['test_author'] = "Sam {{Lee}} O'Brien";
list( $html, $shown )   = rendered_textarea( $smart->process( '{{author_name}}' ) );
security_assert( "Sam {{Lee}} O'Brien" === $shown, 'A textarea default shows the author name as stored' );
security_assert( $smart->process( $html ) === $html, 'The rendered name is left alone by a second smart tag pass' );
list( , $shown ) = rendered_textarea( 'Typed &amp; saved', 'Typed &amp; saved' );
security_assert( 'Typed &amp; saved' === $shown, 'A saved textarea value is shown as typed' );

echo $GLOBALS['checks'] . " assertions passed\n";
