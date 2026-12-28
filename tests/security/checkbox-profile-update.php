<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- WordPress test doubles share this fixture.
/**
 * Checkbox values saved from the profile page keep only the field's options and never carry markup.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.strip_tags_strip_tags

require __DIR__ . '/bootstrap.php';

function wp_kses( $value, $allowed ) {
	return strip_tags( $value, '<strong><em><br>' ); }
function ur_string_to_bool( $value ) {
	return in_array( $value, array( true, 1, '1', 'true', 'yes', 'on' ), true ); }
eval( security_function( 'includes/functions-ur-core.php', 'ur_sanitize_tooltip' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_sanitize_checkbox_profile_value' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_maybe_unserialize' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_parse_name_values_for_smart_tags' ) );
function apply_filters( $hook, $value ) {
	return $value; }
function is_serialized( $value ) {
	return is_string( $value ) && 1 === preg_match( '/^[aOs]:\d+:/', $value ); }
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args ); }
eval( security_function( 'includes/functions-ur-core.php', 'urm_process_profile_fields' ) );
eval( 'class SecurityAdminProfile { public $fields = array();' . security_function( 'includes/admin/class-ur-admin-profile.php', 'update_user_profile' ) . ' public function get_user_meta_by_form_fields() { return array( array( "fields" => $this->fields ) ); } }' );
function ur_get_form_id_by_userid() {
	return 5; }
function user_registration_form_data() {
	return array(); }
function maybe_unserialize( $value ) {
	throw new RuntimeException( 'maybe_unserialize must not run on user meta' ); }
function get_user_meta( $user_id, $key ) {
	return $GLOBALS['stored'][ $key ] ?? ''; }
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['saved_meta'][ $key ] = $value; }
function do_action() {}
function wp_json_encode( $value ) {
	return json_encode( $value ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
function ur_get_form_field_data( $form_id ) {
	return $GLOBALS['form_fields']; }

$payload = '<span class="user-registration-help-tip" data-tip="&lt;img src=x onerror=alert(1)&gt;">x</span>';
$field   = (object) array(
	'general_setting' => (object) array( 'options' => array( 'Red', 'Blue' ) ),
	'advance_setting' => (object) array(),
);

security_assert( array( 'Red' ) === ur_sanitize_checkbox_profile_value( array( 'Red', $payload ), $field ), 'A payload that is not one of the options is dropped' );
security_assert( array( 'Red', 'Blue' ) === ur_sanitize_checkbox_profile_value( '["Red","Blue"]', $field ), 'A JSON string from the AJAX update is checked the same way' );
security_assert( array() === ur_sanitize_checkbox_profile_value( array( array( 'Red' ), $payload ), $field ), 'Nested arrays and unknown values are dropped' );

$choices_field = (object) array(
	'general_setting' => (object) array(),
	'advance_setting' => (object) array( 'choices' => 'Small, Large' ),
);
security_assert( array( 'Large' ) === ur_sanitize_checkbox_profile_value( array( 'Large', 'Huge' ), $choices_field ), 'Legacy advanced-setting choices are honoured' );

$legacy_field = (object) array(
	'general_setting' => (object) array(),
	'advance_setting' => (object) array(),
);
security_assert( array( 'x' ) === ur_sanitize_checkbox_profile_value( array( $payload ), $legacy_field ), 'A field with no options keeps only plain text' );
security_assert( '1' === ur_sanitize_checkbox_profile_value( '1', $legacy_field ), 'A single on/off value stays usable' );
security_assert( '1' === ur_sanitize_checkbox_profile_value( 'on', $legacy_field ), 'A ticked single box is stored as 1' );
$serialized = 'O:13:"WP_HTML_Token":2:{s:10:"on_destroy";s:6:"system";s:13:"bookmark_name";s:2:"id";}';
security_assert( '' === ur_sanitize_checkbox_profile_value( $serialized, $legacy_field ), 'A serialized object string is never stored for a no-option checkbox' );
security_assert( '' === ur_sanitize_checkbox_profile_value( '0', $legacy_field ), 'An unticked single box is stored empty' );

security_assert( array() === ur_sanitize_checkbox_profile_value( 'Not configured', $field ), 'A single value that is not an option is dropped when the field has options' );
security_assert( 'Red' === ur_sanitize_checkbox_profile_value( 'Red', $field ), 'A single value that is an option is kept' );

$image_field = (object) array(
	'general_setting' => (object) array(
		'image_choice'  => 'true',
		'image_options' => array(
			(object) array(
				'label' => 'Cat',
				'image' => 'cat.png',
			),
			(object) array(
				'label' => 'Dog',
				'image' => 'dog.png',
			),
		),
	),
	'advance_setting' => (object) array(),
);
security_assert( array( 'Cat', 'Dog' ) === ur_sanitize_checkbox_profile_value( array( 'Cat', 'Dog', $payload ), $image_field ), 'Image choices are matched by their label' );

// The AJAX update runs the real caller: a payload sent for a configured checkbox never reaches the saved value.
$GLOBALS['form_fields'] = array(
	(object) array(
		'field_key'       => 'checkbox',
		'general_setting' => (object) array(
			'field_name' => 'colors',
			'options'    => array( 'Red', 'Blue' ),
		),
		'advance_setting' => (object) array(),
	),
);
$profile                = array(
	'user_registration_colors' => array(
		'type'      => 'checkbox',
		'field_key' => 'checkbox',
	),
);
$submitted              = array( 'user_registration_colors' => wp_json_encode( array( 'Red', $payload ) ) );
list( , $saved )        = urm_process_profile_fields( $profile, $submitted, array(), 5, 1 );
security_assert( array( 'Red' ) === $saved['user_registration_colors'], 'The AJAX profile update keeps only the field options' );

// An admin save that leaves out a no-option checkbox must not erase its stored list.
$GLOBALS['stored']     = array( 'user_registration_legacy' => array( 'a', 'b' ) );
$GLOBALS['saved_meta'] = array();
$admin_profile         = new SecurityAdminProfile();
$admin_profile->fields = array(
	'user_registration_legacy' => array(
		'type'    => 'checkbox',
		'choices' => array(),
	),
	'user_registration_colors' => array(
		'type'    => 'checkbox',
		'choices' => array( 'Red', 'Blue' ),
	),
);
$admin_profile->update_user_profile( 3 );
security_assert( ! array_key_exists( 'user_registration_legacy', $GLOBALS['saved_meta'] ), 'A stored list on a no-option checkbox survives an admin save that omits it' );
security_assert( '' === $GLOBALS['saved_meta']['user_registration_colors'], 'A checkbox with options is still cleared when unchecked' );

// A legacy list stored as a serialized string survives; a stored object payload is cleared and never built.
$GLOBALS['stored']     = array(
	'user_registration_legacy'  => 'a:2:{i:0;s:1:"a";i:1;s:1:"b";}',
	'user_registration_hostile' => $serialized,
);
$GLOBALS['saved_meta'] = array();
$admin_profile->fields = array(
	'user_registration_legacy'  => array(
		'type'    => 'checkbox',
		'choices' => array(),
	),
	'user_registration_hostile' => array(
		'type'    => 'checkbox',
		'choices' => array(),
	),
);
$admin_profile->update_user_profile( 3 );
security_assert( ! array_key_exists( 'user_registration_legacy', $GLOBALS['saved_meta'] ), 'A legacy serialized list on a no-option checkbox survives an admin save' );
security_assert( '' === $GLOBALS['saved_meta']['user_registration_hostile'], 'A stored object payload is cleared by an admin save without being built' );

// A stored object payload in a checkbox value is never built, and never crashes the smart-tag output.
/** Test double whose destructor records that a stored object payload was built. */
class SecurityGadget {
	public function __destruct() {
		$GLOBALS['gadget_fired'] = true;
	}
}
function smart_tag_checkbox_value( $stored ) {
	$parsed = ur_parse_name_values_for_smart_tags(
		3,
		5,
		array(
			'user_registration_agree' => array(
				'label'     => 'Agree',
				'field_key' => 'checkbox',
				'default'   => $stored,
			),
		)
	);
	return $parsed[0]['checkbox'];
}
security_assert( '' === smart_tag_checkbox_value( 'O:14:"SecurityGadget":0:{}' ), 'A serialized object in a checkbox value is dropped from smart tags without a fatal' );
security_assert( empty( $GLOBALS['gadget_fired'] ), 'A serialized object in a checkbox value is never instantiated by smart tags' );
security_assert( 'a, b' === smart_tag_checkbox_value( 'a:2:{i:0;s:1:"a";i:1;s:1:"b";}' ), 'A legacy serialized list still prints in smart tags' );

$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-profile.php' );
security_assert( false === strpos( $source, "\$form_fields[ \$key ]['choices'] = \$unserialized_checkbox_value;" ), 'The admin profile no longer builds options from stored values' );
security_assert( false === strpos( $source, 'wp_kses_post( trim( $choice ) )' ), 'The admin profile prints checkbox labels as plain text' );
