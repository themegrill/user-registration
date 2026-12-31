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
		return $GLOBALS['test_form_object'] ?? json_decode( $GLOBALS['test_form'] );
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

$source = str_replace( "\r\n", "\n", file_get_contents( $repo . '/includes/functions-ur-core.php' ) );
foreach ( array( 'ur_process_template_smart_tags', 'ur_process_template_smart_tags_text', 'ur_process_template_smart_tags_choices', 'ur_process_form_data_smart_tags', 'ur_process_profile_default_smart_tags', 'ur_process_profile_field_smart_tags' ) as $name ) {
	preg_match( '/^if \( ! function_exists\( \'' . $name . '\' \) \).*?^\}/ms', $source, $helper );
	if ( ! empty( $helper ) ) {
		eval( $helper[0] );
	}
}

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
	security_assert( array( $title, 'Other' ) === array_map( 'html_entity_decode', $field->options ), 'Text is inserted into lists as typed: ' . $title );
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
$GLOBALS['test_form']   = wp_json_encode(
	array(
		array(
			array(
				(object) array(
					'field_key'       => 'textarea',
					'general_setting' => (object) array( 'field_name' => 'bio' ),
					'advance_setting' => (object) array( 'default_value' => '{{author_name}}' ),
				),
			),
		),
	)
);
RenderFormUnderTest::render_form( 1 );
$default              = $GLOBALS['template_args']['form_data_array'][0][0][0]->advance_setting->default_value;
list( $html, $shown ) = rendered_textarea( $default );
security_assert( "Sam {{Lee}} O'Brien" === $shown, 'A textarea default shows the author name as stored' );
security_assert( $smart->process( $html ) === $html, 'The rendered name is left alone by a second smart tag pass' );
list( , $shown ) = rendered_textarea( 'Typed &amp; saved', 'Typed &amp; saved' );
security_assert( 'Typed &amp; saved' === $shown, 'A saved textarea value is shown as typed' );

foreach ( array( 'Typed &amp; saved', 'Typed &#039; saved', 'Typed &lt;/textarea&gt; saved', 'Typed []{} saved', '{{author_name}} {{blog_info}} [security_probe]', '</textarea><script>alert(1)</script>' ) as $literal ) {
	list( , $shown ) = rendered_textarea( $literal );
	security_assert( $literal === $shown, 'A literal default entity is shown as typed' );
	list( $html, $shown ) = rendered_textarea( '', $literal );
	security_assert( $literal === $shown, 'Saved textarea text is shown as typed' );
	security_assert( $smart->process( $html ) === $html && do_shortcode( $html ) === $html, 'Saved text remains inert through later processing' );
	security_assert( false === strpos( $html, '<script>' ), 'Textarea output cannot inject markup' );
}

$GLOBALS['test_author']      = "Sam O'Brien";
$GLOBALS['test_form_object'] = json_decode( $GLOBALS['test_form'] );
$GLOBALS['test_form_object'][0][0][0]->advance_setting->default_value = 'Typed &amp; {{author_name}}';
$stored = wp_json_encode( $GLOBALS['test_form_object'] );
RenderFormUnderTest::render_form( 1 );
$default         = $GLOBALS['template_args']['form_data_array'][0][0][0]->advance_setting->default_value;
list( , $shown ) = rendered_textarea( $default );
security_assert( "Typed &amp; Sam O'Brien" === $shown, 'Literal entities around tags remain literal' );
security_assert( wp_json_encode( $GLOBALS['test_form_object'] ) === $stored, 'Rendering does not mutate cached form objects' );

$GLOBALS['filter_calls'] = array();
add_filter(
	'user_registration_process_smart_tags',
	function ( $text, $values, $name_values ) {
		$GLOBALS['filter_calls'][] = array( $text, $values, $name_values );
		return $text;
	},
	1,
	3
);
$GLOBALS['unique_calls'] = 0;
add_filter(
	'ur_modify_unique_id_smart_tag',
	function () {
		++$GLOBALS['unique_calls'];
		return 'id-' . $GLOBALS['unique_calls'];
	}
);
$GLOBALS['test_form_object'][0][0][0]->advance_setting->default_value = '{{unique_id}} {{unique_id}}';
RenderFormUnderTest::render_form( 1 );
$default = $GLOBALS['template_args']['form_data_array'][0][0][0]->advance_setting->default_value;
security_assert( 'id-1 id-1' === $default && 1 === $GLOBALS['unique_calls'], 'Repeated unique tags resolve together once' );
security_assert( array( array( '{{unique_id}}', array( 'form_id' => 1 ), array() ) ) === $GLOBALS['filter_calls'], 'Public filter receives each distinct tag and existing context once' );
unset( $GLOBALS['test_form_object'] );

$GLOBALS['test_author'] = "Sam {{Lee}} O'Brien";
$choice_key             = 'Typed &amp; {{author_name}}';
$resolved_choices       = ur_process_template_smart_tags_choices( array( $choice_key => $choice_key ), array( 'form_id' => 1 ) );
$resolved_default       = ur_process_profile_default_smart_tags( $choice_key, 'select', array( 'form_id' => 1 ) );
security_assert( array_key_exists( $resolved_default, $resolved_choices ), 'Choice keys match decoded profile defaults for braces and literal entities' );

$other_profile_field = ur_process_profile_field_smart_tags(
	array(
		'field_key'     => 'textarea',
		'default_value' => '{{author_name}}',
	),
	array( 'form_id' => 1 ),
	false
);
security_assert( '{{author_name}}' === $other_profile_field['default_value'], 'Profile field helper respects resolve_default=false for another user profile' );

echo $GLOBALS['checks'] . " assertions passed\n";
