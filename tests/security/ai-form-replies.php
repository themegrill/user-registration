<?php
/**
 * Generate with AI: the chat reply has to match what the form holds.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName

require __DIR__ . '/bootstrap.php';

$file = 'includes/class-ur-ai-form-builder.php';

eval(
	'class Reply_Harness { public static '
	. security_function( $file, 'wants_existing_form' )
	. 'public static ' . security_function( $file, 'honest_reply' )
	. '}'
);

$form = static function ( $summary, $left_out = array(), $needs = array() ) {
	return array(
		'summary'  => $summary,
		'left_out' => $left_out,
		'needs'    => $needs,
		'fields'   => array(
			array(
				'type'   => 'user_email',
				'label'  => 'User Email',
				'column' => 1,
			),
			array(
				'type'   => 'user_pass',
				'label'  => 'Password',
				'column' => 3,
			),
		),
	);
};

$reply = Reply_Harness::honest_reply( $form( 'Done.', array( 'email', 'password' ) ), 'remove the email and password fields', $form( '' ) );
security_assert( array() === $reply['left_out'] && false !== strpos( $reply['summary'], 'so I kept them' ), 'Removing required fields is explained, not called Pro only' );

$reply = Reply_Harness::honest_reply( $form( 'Added a phone number field.', array( 'Phone Number' ) ), 'where is the phone field?', $form( '' ) );
security_assert( 0 === strpos( $reply['summary'], 'I could not add Phone Number' ), 'A field that was not added is not called added' );

$reply = Reply_Harness::honest_reply( $form( 'A gym form with 6 fields.', array( 'Phone' ) ), 'gym form with phone' );
security_assert( 'Created a form with 2 fields. Not added: Phone.' === $reply['summary'], 'The first reply counts the fields really made' );

$reply = Reply_Harness::honest_reply( $form( 'Done.' ), 'arrange the fields in 4 columns', $form( '' ) );
security_assert( 'A row holds at most 3 columns. The form uses 3.' === $reply['summary'], 'The column limit is said' );

$failed = array(
	array(
		'type'   => 'addon_failed',
		'detail' => 'Advanced Fields: not found.',
	),
);
$reply  = Reply_Harness::honest_reply( $form( 'Done.', array( 'Budget' ), $failed ), 'add a budget field', $form( '' ) );
security_assert( false !== strpos( $reply['summary'], 'Advanced Fields: not found.' ), 'A failed add-on install gives its reason' );

security_assert( Reply_Harness::wants_existing_form( 'Edit my existing registration form with ID 8 and add a date of birth field' ), 'Editing a saved form is recognised' );
security_assert( ! Reply_Harness::wants_existing_form( 'A sign up form that lets people pick an existing membership' ), 'A new form request is not refused' );
