<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: an invite code field stays locked until a code is tied to the form. AI assistants can list the raw
 * codes, add one, generate random ones, or link an existing code, the same ways the Invite Codes screen does.
 * Adding the field without a code is refused and names those steps.
 *
 * Runs the real forms ability methods with WordPress test doubles; no live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function get_post( $id ) {
	$id = (int) $id;

	if ( ! in_array( $id, array( 8, 9 ), true ) ) {
		return null;
	}

	return (object) array(
		'ID'           => $id,
		'post_type'    => 'user_registration',
		'post_status'  => 'publish',
		'post_title'   => 'Form',
		'post_content' => '[[{"field_key":"user_login","general_setting":{"field_name":"user_login"}}]]',
	);
}

function get_post_meta() {
	return '';
}

function ur_get_registered_form_fields() {
	return array( 'user_login', 'invite_code', 'text' );
}

function ur_registration_role_is_privileged( $role ) {
	return in_array( $role, array( 'administrator', 'editor' ), true );
}

require __DIR__ . '/abilities-bootstrap.php';
require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-data.php';

$GLOBALS['options'] = array();
$GLOBALS['writes']  = array();

/**
 * The shared test double stores writes apart from reads. Copy a save back so the next call sees it.
 */
function sync_codes() {
	if ( isset( $GLOBALS['writes']['ur_invite_codes'] ) ) {
		$GLOBALS['options']['ur_invite_codes'] = $GLOBALS['writes']['ur_invite_codes'];
	}
}

$off = UR_Abilities_Forms::list_invite_codes( array() );
security_assert( is_wp_error( $off ) && 'ur_abilities_addon_inactive' === $off->get_error_code(), 'list while the addon is off' );
security_assert( false !== strpos( $off->get_error_message(), 'user-registration-invite-codes' ), 'the off message names the addon' );

$blocked = UR_Abilities_Forms::add_form_field(
	array(
		'form_id' => 8,
		'type'    => 'invite_code',
	)
);
security_assert( is_wp_error( $blocked ) && 'ur_abilities_addon_inactive' === $blocked->get_error_code(), 'adding the field while the addon is off' );

require __DIR__ . '/abilities-invite-code-active.php';

$empty = UR_Abilities_Data::list_invite_codes( array( 'form_id' => 8 ) );
security_assert( array() === $empty['items'] && '' === $empty['raw'] && false === $empty['has_more'], 'an empty list is a blank raw list' );

$needed = UR_Abilities_Forms::add_form_field(
	array(
		'form_id' => 8,
		'type'    => 'invite_code',
	)
);
security_assert( is_wp_error( $needed ) && 'ur_abilities_invite_code_required' === $needed->get_error_code(), 'adding the field with no code is refused' );
security_assert( false !== strpos( $needed->get_error_message(), 'create-invite-code' ) && false !== strpos( $needed->get_error_message(), 'generate-invite-codes' ), 'the refusal tells the assistant how to create a code' );

$bad = UR_Abilities_Forms::create_invite_code(
	array(
		'code'    => 'has space',
		'form_id' => 8,
	)
);
security_assert( is_wp_error( $bad ) && 'ur_abilities_invalid_input' === $bad->get_error_code(), 'a code with a space is refused' );

$missing_form = UR_Abilities_Forms::create_invite_code(
	array(
		'code'    => 'WELCOME',
		'form_id' => 4,
	)
);
security_assert( is_wp_error( $missing_form ) && 'ur_abilities_not_found' === $missing_form->get_error_code(), 'a missing form is refused' );

$made = UR_Abilities_Data::create_invite_code(
	array(
		'code'        => 'WELCOME',
		'form_id'     => 8,
		'user_limit'  => 5,
		'expiry_date' => '2026-12-31',
	)
);
security_assert( 'WELCOME' === $made['code'] && 8 === $made['form_id'] && '5' === $made['user_limit'] && '2026-12-31' === $made['expiry_date'] && 'manual' === $made['source'], 'a new code is tied to the form' );
sync_codes();

$stored = $GLOBALS['writes']['ur_invite_codes']['WELCOME'];
security_assert( '8' === $stored['form'] && '' === $stored['user_count'] && '' === $stored['role'] && '' === $stored['override_role'] && gmdate( 'Y-m-d' ) === $stored['created_date'], 'the saved row matches Add New and does not assign a role' );

$again = UR_Abilities_Forms::create_invite_code(
	array(
		'code'    => 'WELCOME',
		'form_id' => 8,
	)
);
security_assert( is_wp_error( $again ) && 'ur_abilities_no_change' === $again->get_error_code(), 'the same code cannot be created twice' );

$bad_date = UR_Abilities_Forms::create_invite_code(
	array(
		'code'        => 'LATER',
		'form_id'     => 8,
		'expiry_date' => '2026-13-40',
	)
);
security_assert( is_wp_error( $bad_date ) && 'ur_abilities_invalid_input' === $bad_date->get_error_code(), 'a date that is not a date is refused' );

$ask = UR_Abilities_Forms::prepare_invite_field( 9, '' );
security_assert( is_wp_error( $ask ) && 'ur_abilities_invite_code_required' === $ask->get_error_code() && false !== strpos( $ask->get_error_message(), 'WELCOME' ) && false !== strpos( $ask->get_error_message(), 'link-invite-code' ), 'existing codes are named when the form has none' );

$open = UR_Abilities_Forms::create_invite_code(
	array(
		'code'    => 'OPEN',
		'form_id' => 9,
	)
);
security_assert( '' === $open['user_limit'] && '' === $open['expiry_date'] && 9 === $open['form_id'], 'an omitted limit and expiry stay empty' );
sync_codes();

$listed = UR_Abilities_Forms::list_invite_codes( array( 'per_page' => 1 ) );
security_assert( 1 === count( $listed['items'] ) && true === $listed['has_more'], 'the item list pages' );
security_assert( "WELCOME\nOPEN" === $listed['raw'], 'the raw list is every code, not only this page' );

$only = UR_Abilities_Forms::list_invite_codes( array( 'form_id' => 8 ) );
security_assert( 1 === count( $only['items'] ) && 'WELCOME' === $only['raw'], 'form_id keeps the codes for that form' );

$generated = UR_Abilities_Data::generate_invite_codes(
	array(
		'form_id' => 8,
		'count'   => 2,
		'prefix'  => 'VIP',
	)
);
security_assert( 2 === count( $generated['items'] ), 'two random codes are made' );
security_assert( $generated['raw'] === $generated['items'][0]['code'] . "\n" . $generated['items'][1]['code'], 'generate returns a raw list of the new codes' );

foreach ( $generated['items'] as $row ) {
	security_assert( 1 === preg_match( '/^VIP[A-Z]{5}$/', $row['code'] ) && 8 === $row['form_id'] && 'random' === $row['source'], 'a random code is the prefix plus five letters' );
}
sync_codes();

$codes                                 = $GLOBALS['writes']['ur_invite_codes'];
$codes['OPEN']['user_count']           = '3';
$GLOBALS['options']['ur_invite_codes'] = $codes;

$linked = UR_Abilities_Data::link_invite_code(
	array(
		'code'    => 'OPEN',
		'form_id' => 8,
	)
);
security_assert( 8 === $linked['form_id'] && '3' === $linked['user_count'], 'linking moves the code and keeps how many people have used it' );
sync_codes();
security_assert( '8' === $GLOBALS['writes']['ur_invite_codes']['OPEN']['form'], 'the form is stored the way the screen stores it' );

$unknown = UR_Abilities_Forms::link_invite_code(
	array(
		'code'    => 'NOPE',
		'form_id' => 8,
	)
);
security_assert( is_wp_error( $unknown ) && 'ur_abilities_not_found' === $unknown->get_error_code(), 'linking a missing code is refused' );

$ready = UR_Abilities_Forms::prepare_invite_field( 8, '' );
security_assert( true === $ready, 'a form that already has a code can take the field' );

$moved = UR_Abilities_Forms::prepare_invite_field( 9, 'WELCOME' );
security_assert( is_array( $moved ) && 9 === $moved['form_id'] && 'WELCOME' === $moved['code'], 'passing a code links it before the field is added' );
sync_codes();

$kept    = $GLOBALS['options']['ur_invite_codes']['OPEN']['user_count'];
$updated = UR_Abilities_Data::update_invite_code(
	array(
		'code'        => 'OPEN',
		'new_code'    => 'OPENER',
		'user_limit'  => 2,
		'expiry_date' => '',
		'role'        => 'subscriber',
	)
);
security_assert( 'OPENER' === $updated['code'] && '2' === $updated['user_limit'] && '' === $updated['expiry_date'] && true === $updated['override_role'] && 'subscriber' === $updated['role'] && $kept === $updated['user_count'], 'editing a code renames it and keeps how many people have used it' );
sync_codes();
security_assert( ! isset( $GLOBALS['options']['ur_invite_codes']['OPEN'] ) && 'yes' === $GLOBALS['options']['ur_invite_codes']['OPENER']['override_role'], 'the old code is gone and the role override is saved like the screen' );

$blocked_role = UR_Abilities_Forms::update_invite_code(
	array(
		'code' => 'OPENER',
		'role' => 'administrator',
	)
);
security_assert( is_wp_error( $blocked_role ) && 'ur_abilities_role_not_allowed' === $blocked_role->get_error_code(), 'an invite code cannot give an administrator role' );

$cleared = UR_Abilities_Forms::update_invite_code(
	array(
		'code'          => 'OPENER',
		'user_limit'    => null,
		'override_role' => false,
	)
);
security_assert( '' === $cleared['user_limit'] && false === $cleared['override_role'] && '' === $cleared['role'], 'clearing the limit and the role override leaves the form role in place' );
sync_codes();

$delete_preview = UR_Abilities_Data::preview_delete_invite_codes( array( 'codes' => array( 'OPENER' ) ) );
security_assert( false !== strpos( $delete_preview, 'OPENER' ) && false !== strpos( $delete_preview, 'no longer be able to register' ), 'deleting a code is previewed first' );
$gone = UR_Abilities_Data::delete_invite_codes( array( 'codes' => array( 'OPENER', 'MISSING' ) ) );
security_assert( 1 === $gone['deleted'] && array( 'OPENER' ) === $gone['codes'], 'delete removes the code that exists and ignores one that does not' );
sync_codes();
security_assert( ! isset( $GLOBALS['options']['ur_invite_codes']['OPENER'] ), 'the deleted code is no longer saved' );

$none = UR_Abilities_Forms::delete_invite_codes( array( 'codes' => array( 'NOPE' ) ) );
security_assert( is_wp_error( $none ) && 'ur_abilities_not_found' === $none->get_error_code(), 'deleting only missing codes is refused' );

$imported = UR_Abilities_Data::import_invite_codes(
	array(
		'form_id' => 8,
		'codes'   => array(
			array( 'code' => 'WELCOME' ),
			array(
				'code'       => 'BATCH',
				'user_limit' => 4,
			),
		),
	)
);
security_assert( array( 'WELCOME' ) === $imported['skipped'] && 'BATCH' === $imported['raw'] && 8 === $imported['items'][0]['form_id'] && '4' === $imported['items'][0]['user_limit'], 'import leaves an existing code alone and adds the new one to the form' );

// A date the addon would compare wrongly as text is refused: only YYYY-MM-DD with two digits for the month and day.
foreach ( array( '2026-1-31', '2026-12-3x', '2026-2-05', '26-12-31' ) as $odd_date ) {
	$odd = UR_Abilities_Forms::create_invite_code(
		array(
			'code'        => 'ODDDATE',
			'form_id'     => 8,
			'expiry_date' => $odd_date,
		)
	);
	security_assert( is_wp_error( $odd ) && 'ur_abilities_invalid_input' === $odd->get_error_code(), $odd_date . ' is refused as an expiry date' );
}

// A code an admin made with a role AI may not give is left alone: it cannot be changed or moved to another form.
$GLOBALS['options']['ur_invite_codes']['BOSS'] = array(
	'user_limit'    => '1',
	'user_count'    => '',
	'created_date'  => '2026-01-01',
	'expiry_date'   => '2026-01-31',
	'form'          => '9',
	'override_role' => 'yes',
	'role'          => 'administrator',
	'source'        => 'manual',
);
$protected = UR_Abilities_Forms::update_invite_code(
	array(
		'code'        => 'BOSS',
		'user_limit'  => null,
		'expiry_date' => '',
		'form_id'     => 8,
	)
);
security_assert( is_wp_error( $protected ) && 'ur_abilities_role_not_allowed' === $protected->get_error_code(), 'a code that gives Administrator cannot be changed' );
$moved_boss = UR_Abilities_Forms::link_invite_code(
	array(
		'code'    => 'BOSS',
		'form_id' => 8,
	)
);
security_assert( is_wp_error( $moved_boss ) && 'ur_abilities_role_not_allowed' === $moved_boss->get_error_code(), 'a code that gives Administrator cannot be moved to another form' );
security_assert( '9' === $GLOBALS['options']['ur_invite_codes']['BOSS']['form'] && '1' === $GLOBALS['options']['ur_invite_codes']['BOSS']['user_limit'], 'the protected code is exactly as it was' );
$check_only = UR_Abilities_Forms::prepare_invite_field( 8, 'BOSS', false );
security_assert( is_wp_error( $check_only ), 'adding the field with a protected code is refused before anything moves' );
unset( $GLOBALS['options']['ur_invite_codes']['BOSS'] );

// Checking a code for a new field moves nothing. The code is moved only after the field is saved.
$before = $GLOBALS['options']['ur_invite_codes']['WELCOME']['form'];
security_assert( true === UR_Abilities_Forms::prepare_invite_field( 9, 'WELCOME', false ) && $before === $GLOBALS['options']['ur_invite_codes']['WELCOME']['form'] && ! isset( $GLOBALS['writes']['ur_invite_codes']['WELCOME']['form'] ) || $before === $GLOBALS['writes']['ur_invite_codes']['WELCOME']['form'], 'checking a code for a new field leaves it on its form' );
$forms_source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-forms.php' );
security_assert( strpos( $forms_source, '$saved = self::save_form_layout( $form );' ) < strpos( $forms_source, 'self::link_code( (string) $input[' . chr( 39 ) . 'code' . chr( 39 ) . '], (int) $input[' . chr( 39 ) . 'form_id' . chr( 39 ) . '] )' ), 'add-form-field moves the code only after the field is saved' );

// Invite codes work like passwords, so reading them needs Allow Changes to be on.
$registry_source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities.php' );
security_assert( 1 === preg_match( "/'list-invite-codes'\s*=>\s*array\((?:(?!'create-invite-code').)*?'level'\s*=>\s*'write'/s", $registry_source ), 'listing invite codes needs Allow Changes, since a code works like a password' );
