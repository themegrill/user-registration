<?php
/**
 * Run with wp eval-file on a disposable WordPress install with the membership module on.
 *
 * @package UserRegistration/Tests
 */

if ( '1' !== getenv( 'UR_SECURITY_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Disposable install required.' );
}

$count = 0;
$check = function ( $value, $message ) use ( &$count ) {
	if ( ! $value ) {
		throw new RuntimeException( esc_html( $message ) );
	}
	++$count;
};

$form_id = wp_insert_post(
	array(
		'post_type'    => 'user_registration',
		'post_status'  => 'publish',
		'post_title'   => 'Plan required fixture',
		'post_content' => '[[[{"field_key":"membership","general_setting":{"label":"Membership Field","field_name":"membership_field_1"},"advance_setting":{}}]]]',
	)
);

// Turn the JSON error reply into an exception so the script survives it.
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter(
	'wp_die_ajax_handler',
	function () {
		return function () {
			throw new LogicException( 'rejected' );
		};
	}
);

$rejected = function ( $form_data ) use ( $form_id ) {
	ob_start();
	try {
		do_action( 'user_registration_before_register_user_action', $form_data, $form_id );
		return false;
	} catch ( LogicException $e ) {
		return true;
	} finally {
		ob_end_clean();
	}
};

try {
	$plan = (object) array(
		'value'        => '12',
		'extra_params' => array( 'field_key' => 'membership' ),
	);

	$check( $rejected( array() ), 'A membership signup with no plan must be rejected.' );
	$check( ! $rejected( array( 'membership_field_1' => $plan ) ), 'A signup with a plan must pass.' );

	$no_plan = (object) array(
		'value'        => '0',
		'extra_params' => array( 'field_key' => 'membership' ),
	);

	$check( urm_has_submitted_plan( array( 'membership_field_1' => $plan ) ), 'A submitted plan must defer auto login.' );
	$check( ! urm_has_submitted_plan( array() ), 'A hidden plan field must not defer auto login.' );
	$check( ! urm_has_submitted_plan( array( 'membership_field_1' => $no_plan ) ), 'An empty plan must not defer auto login.' );
} finally {
	wp_delete_post( $form_id, true );
}

echo (int) $count . " assertions passed\n";
