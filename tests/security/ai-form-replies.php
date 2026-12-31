<?php
/**
 * Generate with AI: the chat reply has to match what the form holds.
 *
 * @package UserRegistration/Tests
 */

// Test doubles intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName

require __DIR__ . '/bootstrap.php';

$file = 'includes/class-ur-ai-form-builder.php';

eval(
	'class Reply_Harness { public static '
	. security_function( $file, 'wants_existing_form' )
	. 'public static ' . security_function( $file, 'ask_plan_details' )
	. 'public static function ensure_membership( $form ) { return $form; }'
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

// The reply is replaced whatever the AI listed as left out.
foreach ( array( array(), array( 'Passwordless registration' ) ) as $left_out ) {
	$reply = Reply_Harness::honest_reply( $form( 'Removed the password field.', $left_out ), 'remove the password field', $form( '' ) );
	security_assert( false !== strpos( $reply['summary'], 'so I kept them' ), 'A password field that stays is not called removed' );
}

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

// Ordinary requests must keep the AI's own reply.
foreach ( array(
	'A form with a drop down for country, email and password',
	'Sign up form without a phone field, just email and password',
	'remove the confirm email field',
	'remove the confirm password field',
	'remove the password confirmation field',
	'remove the password strength meter',
	'remove the password hint',
	'remove the email verification message',
	'remove the phone field and keep email',
) as $request ) {
	$reply = Reply_Harness::honest_reply( $form( 'Done.' ), $request, $form( '' ) );
	security_assert( 'Done.' === $reply['summary'], $request );
}

$reply = Reply_Harness::honest_reply( $form( 'Removed the phone field.', array( 'Phone' ) ), 'remove the phone field', $form( '' ) );
security_assert( 'Removed the phone field.' === $reply['summary'], 'A removal is not reported as a field that could not be added' );

$reply = Reply_Harness::honest_reply( $form( 'Added a description.', array( 'Phone' ) ), 'add a description to the email field', $form( '' ) );
security_assert( 'Added a description.' === $reply['summary'], 'An older left out field does not replace an unrelated reply' );

foreach ( array(
	'Make a form so we can add new people to our gym membership',
	'Create a sign up form for new members with a membership plan',
	'Add a newsletter checkbox for new plan announcements',
) as $request ) {
	security_assert( array() === Reply_Harness::ask_plan_details( array(), $request ), $request );
}
security_assert( 'details' === Reply_Harness::ask_plan_details( array(), 'create new memberships' )['membership_source'], 'New memberships without details are asked about' );

security_assert( ! Reply_Harness::wants_existing_form( 'Add a phone field to the existing form', true ), 'The preview can be called the existing form' );
security_assert( ! Reply_Harness::wants_existing_form( 'change the existing form to two columns', true ), 'The preview can be changed' );
security_assert( Reply_Harness::wants_existing_form( 'add a field to my existing form', true ), 'A saved form is still recognised in a follow up' );

// "New membership form" describes the form, not a plan to create.
foreach ( array(
	'Create a new membership form',
	'Create a new membership registration form with name and email',
	'make a new membership signup form using my Gold and Silver plans',
	'create a new membership sign-up page',
) as $request ) {
	security_assert( array() === Reply_Harness::ask_plan_details( array(), $request ), $request );
}

$held = array( 'new_memberships' => array( array( 'name' => 'Silver' ) ) );
security_assert( Reply_Harness::ask_plan_details( $held, 'add a new plan called Platinum', $held ) === $held, 'Plans in the preview are kept' );

$create = security_function( $file, 'create' );
security_assert( strpos( $create, 'UR_AJAX::save_form_data(' ) < strpos( $create, 'UR_AI_Content_Access::apply(' ), 'Access is only given once the form is saved' );

/** The second plan fails, so the first plan gets its old rule back and stays turned off. */
function is_wp_error( $thing ) {
	return $thing instanceof Exception; }
function urcr_get_membership_rule_data( $id ) {
	return $GLOBALS['rules'][ $id ]; }
function urcr_create_or_update_membership_rule( $id, $data ) {
	security_assert( false === $data['access_rule_data']['enabled'], 'Putting a rule back does not turn it on' );
	$GLOBALS['rules'][ $id ] = $data['access_rule_data'];
}
class URCR_Abilities {
	public static function add_membership_targets( $id, $list ) {
		if ( 2 === $id ) {
			return new Exception( 'failed' );
		}
		$GLOBALS['rules'][ $id ]['target_contents'] = $list;
		return $id;
	}
}
eval( 'class Access_Harness { public static ' . security_function( 'includes/class-ur-ai-content-access.php', 'apply' ) . '}' );

$old_rule         = array(
	'enabled'         => false,
	'target_contents' => array(),
);
$GLOBALS['rules'] = array(
	1 => $old_rule,
	2 => $old_rule,
);
$applied          = Access_Harness::apply(
	array(
		'gold'   => array( 'page' ),
		'silver' => array( 'page' ),
	),
	array(
		'gold'   => 1,
		'silver' => 2,
	)
);
security_assert( is_wp_error( $applied ) && $old_rule === $GLOBALS['rules'][1], 'A failed apply leaves no access behind' );

security_assert( false !== strpos( file_get_contents( dirname( __DIR__, 2 ) . '/src/form-templates/components/AiGenerate.js' ), '"white !important"' ), 'The field names in the chat bubble stay white' );
security_assert( false !== strpos( file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-form-templates.php' ), 'form_templates.asset.php' ), 'A new build is never hidden by a cached script' );

/** A license key saved from Pro does not unlock Pro fields once Pro is off. */
function ur_get_license_plan() {
	return true; }
class UR_AI_Addons {
	public static function field_types() {
		return array( 'user-registration-advanced-fields' => array( 'phone' ) );
	}
}
eval( 'class License_Harness { public static ' . security_function( $file, 'needs_license' ) . '}' );
security_assert( License_Harness::needs_license( 'phone' ), 'Phone needs Pro while Pro is off' );
define( 'UR_PRO_ACTIVE', true );
security_assert( ! License_Harness::needs_license( 'phone' ), 'A licensed Pro site can use Phone' );
