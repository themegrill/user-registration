<?php
/**
 * Run with wp eval-file on a disposable WordPress install.
 *
 * @package UserRegistration/Tests
 */

// WordPress globals and raw legacy data are deliberate disposable regression fixtures.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.PHP.YodaConditions

if ( '1' !== getenv( 'UR_SECURITY_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Disposable install required.' ); }
$count           = 0;
$check           = function ( $value, $message ) use ( &$count ) {
	if ( ! $value ) {
		throw new RuntimeException( esc_html( $message ) );
	} ++$count;
};
$payload         = 'POC" type="image" src="zzz" onerror="alert(document.domain)" a="';
$html            = user_registration_form_field(
	'check',
	array(
		'type'    => 'checkbox',
		'label'   => 'Check',
		'options' => array(),
		'return'  => true,
	),
	$payload
);
$dom             = new DOMDocument();
$previous_errors = libxml_use_internal_errors( true );
$dom->loadHTML( $html );
libxml_clear_errors();
libxml_use_internal_errors( $previous_errors );
$input = $dom->getElementsByTagName( 'input' )->item( 0 );
$check( $input && 'checkbox' === $input->getAttribute( 'type' ), 'Fallback retains checkbox type' );
$check( $payload === $input->getAttribute( 'data-value' ), 'Payload stays inside data-value' );
$check( ! $input->hasAttribute( 'onerror' ) && ! $input->hasAttribute( 'src' ), 'No injected attributes' );
$user_id = wp_insert_user(
	array(
		'user_login' => 'checkbox-' . wp_generate_password( 12, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
try {
	$data = (object) array(
		'field_name'   => 'check',
		'value'        => wp_json_encode( array( '<script>alert(1)</script>Choice', 'Second' ) ),
		'extra_params' => array( 'field_key' => 'checkbox' ),
	);
	UR_Frontend_Form_Handler::ur_update_user_meta( $user_id, array( $data ), 0 );
	$stored = get_user_meta( $user_id, 'user_registration_check', true );
	$check( array( 'Choice', 'Second' ) === $stored, 'Decoded checkbox values sanitized before storage' );
	foreach ( array( wp_json_encode( array( 'Choice' ) ), wp_json_encode( array( 'Not configured' ) ), wp_json_encode( array( array( 'Choice' ) ) ), 'Choice', '{broken', 'null' ) as $i => $values ) {
		$field = (object) array(
			'general_setting' => (object) array(
				'field_name' => 'check',
				'options'    => array( 'Choice', 'Second' ),
			),
			'advance_setting' => (object) array(),
		);
		UR_Form_Field_Checkbox::get_instance()->validation( $field, (object) array( 'value' => $values ), 'checkbox_test_message', 0 );
		$message = apply_filters( 'checkbox_test_message', '' );
		$check( ( 0 === $i ) === ( '' === $message ), 'Only configured scalar options accepted' );
		remove_all_filters( 'checkbox_test_message' );
	}
	foreach (
		array(
			'Tom & Jerry'           => 'Tom &amp; Jerry',
			'Tom &amp; Jerry'       => 'Tom &amp; Jerry',
			"Don't"                 => "Don't",
			'Don&#039;t'            => "Don't",
			'Say "Hello"'           => 'Say "Hello"',
			'Say &quot;Hello&quot;' => 'Say "Hello"',
		) as $option => $expected
	) {
		$choices         = array( $option => $option );
		$html            = user_registration_form_field(
			'check',
			array(
				'type'    => 'checkbox',
				'label'   => 'Check',
				'options' => $choices,
				'return'  => true,
			)
		);
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$selected = $dom->getElementsByTagName( 'input' )->item( 0 )->getAttribute( 'value' );
		$check( $expected === $selected, 'Browser submits the decoded choice' );
		$field->general_setting->options = array( $option );
		$data->value                     = wp_json_encode( array( $selected ) );
		UR_Form_Field_Checkbox::get_instance()->validation( $field, $data, 'checkbox_test_message', 0 );
		$check( '' === apply_filters( 'checkbox_test_message', '' ), 'Rendered entity-containing choice passes validation' );
		remove_all_filters( 'checkbox_test_message' );
		UR_Frontend_Form_Handler::ur_update_user_meta( $user_id, array( $data ), 0 );
		$check( array( $selected ) === get_user_meta( $user_id, 'user_registration_check', true ), 'Decoded choice is preserved in storage' );
	}
	$field->general_setting->options = array( '<strong>Choice</strong>' );
	UR_Form_Field_Checkbox::get_instance()->validation( $field, (object) array( 'value' => wp_json_encode( array( '<strong>Choice</strong>' ) ) ), 'checkbox_test_message', 0 );
	$check( '' === apply_filters( 'checkbox_test_message', '' ), 'Permitted option markup uses renderer normalization' );
	remove_all_filters( 'checkbox_test_message' );
	// A crafted array value must end in a validation error, not a fatal (themegrill/user-registration-pro#2005).
	$crafted = (object) array(
		'value'        => array( '<strong>Choice</strong>' ),
		'extra_params' => array( 'field_key' => 'checkbox' ),
	);
	UR_Form_Validation::get_sanitize_value( $crafted );
	UR_Form_Field_Checkbox::get_instance()->validation( $field, $crafted, 'checkbox_test_message', 0 );
	$check( '' !== apply_filters( 'checkbox_test_message', '' ), 'Array value is rejected' );
	remove_all_filters( 'checkbox_test_message' );
	$check( '[[]]' === $crafted->value, 'Array value is not cast to a string' );
	$crafted = (object) array(
		'value'        => array( 'a@example.com' ),
		'extra_params' => array( 'field_key' => 'user_email' ),
	);
	UR_Form_Validation::get_sanitize_value( $crafted );
	$check( '' === $crafted->value, 'Array email is emptied without a fatal' );
	$check( is_wp_error( UR_Validation::is_email( array( 'a@example.com' ) ) ), 'Array email is invalid' );

	// The whole registration validator, as the form handler runs it.
	$fields = array();
	$sent   = array();
	foreach ( array( 'user_email', 'user_confirm_email', 'user_pass', 'user_confirm_password' ) as $key ) {
		$fields[] = (object) array(
			'field_key'       => $key,
			'general_setting' => (object) array(
				'field_name' => $key,
				'label'      => $key,
				'required'   => '1',
			),
			'advance_setting' => (object) array(),
		);
		$sent[]   = (object) array(
			'field_name'   => $key,
			'value'        => array( 'a@example.com' ),
			'extra_params' => array(
				'field_key' => $key,
				'label'     => $key,
			),
		);
	}
	$valid    = array();
	$response = array();
	$password = '';
	apply_filters_ref_array( 'user_registration_validate_form_data', array( &$valid, $fields, $sent, 0, &$response, &$password ) );
	$check( in_array( 'Invalid value submitted.', $response, true ), 'List values end in a validation error' );
} finally {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id ); }
echo esc_html( $count . " assertions passed\n" );
