<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: membership renew, upgrade and add-membership save against the form the checkout page shows.
 *
 * Runs the real form selection, membership-field check and plan listing; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

const PLAIN_FORM      = 10;
const PLAIN_FORM_2    = 11;
const ALL_PLANS_FORM  = 20;
const SELECTED_FORM   = 21;
const GROUP_FORM      = 22;
const DRAFT_FORM      = 23;
const NOT_A_FORM      = 24;
const TRASHED_FORM    = 25;
const DELETED_FORM    = 99;
const GOLD_PLAN       = 501;
const SILVER_PLAN     = 502;
const RETIRED_PLAN    = 503;
const GOLD_ONLY_GROUP = 601;

function membership_form_field( $settings ) {
	return (object) array(
		'field_key'       => 'membership',
		'general_setting' => (object) ( array( 'field_name' => 'membership_field' ) + $settings ),
	);
}

$text_field       = (object) array(
	'field_key'       => 'text',
	'general_setting' => (object) array( 'field_name' => 'company' ),
);
$all_plans        = membership_form_field( array( 'membership_listing_option' => 'all' ) );
$GLOBALS['forms'] = array(
	PLAIN_FORM     => array( $text_field ),
	PLAIN_FORM_2   => array( $text_field ),
	ALL_PLANS_FORM => array( $text_field, $all_plans ),
	SELECTED_FORM  => array(
		$text_field,
		membership_form_field(
			array(
				'membership_listing_option'     => 'selected',
				'membership_active_memberships' => array( (string) GOLD_PLAN, (string) RETIRED_PLAN ),
			)
		),
	),
	GROUP_FORM     => array(
		$text_field,
		membership_form_field(
			array(
				'membership_listing_option' => 'group',
				'membership_group'          => (string) GOLD_ONLY_GROUP,
			)
		),
	),
	DRAFT_FORM     => array( $text_field, $all_plans ),
	NOT_A_FORM     => array( $text_field, $all_plans ),
	TRASHED_FORM   => array( $text_field, $all_plans ),
);

function ur_get_form_id_by_userid( $user_id ) {
	return $GLOBALS['stored_form']; }
function ur_get_form_fields( $form_id ) {
	return $GLOBALS['forms'][ $form_id ] ?? array(); }
function get_post_type( $form_id ) {
	return NOT_A_FORM === $form_id ? 'page' : 'user_registration'; }
function get_post_status( $form_id ) {
	$statuses = array(
		DRAFT_FORM   => 'draft',
		TRASHED_FORM => 'trash',
	);
	return $statuses[ $form_id ] ?? ( isset( $GLOBALS['forms'][ $form_id ] ) ? 'publish' : false ); }
function wp_list_pluck( $items, $field ) {
	return array_column( $items, $field ); }
class MembershipService {
	public function list_active_memberships() {
		return array( array( 'ID' => (string) GOLD_PLAN ), array( 'ID' => (string) SILVER_PLAN ) ); }
}
class MembershipGroupService {
	public function get_group_memberships( $group_id ) {
		return GOLD_ONLY_GROUP === (int) $group_id ? array( array( 'ID' => (string) GOLD_PLAN ) ) : array(); }
}

$ajax_file = 'modules/membership/includes/AJAX.php';
eval( security_function( 'modules/functions-ur-modules.php', 'check_membership_field_in_form' ) );
eval(
	'class UR_Form_Field_Membership {
		public static function get_instance() { return new self(); }
		public ' . security_function( 'modules/membership/includes/Admin/Forms/class-ur-form-field-membership.php', 'set_args_for_membership' ) . '
	}'
);
eval(
	'class CheckoutRunner {
		public static ' . security_function( $ajax_file, 'get_checkout_form_id' ) . '
		public static ' . security_function( $ajax_file, 'is_membership_offered_by_form' ) . '
	}'
);

$resolve = function ( $stored, $posted, $plan = GOLD_PLAN ) {
	$GLOBALS['stored_form'] = $stored;
	$_POST                  = null === $posted ? array() : array( 'form_id' => (string) $posted );
	return CheckoutRunner::get_checkout_form_id( 1, $plan );
};

// The page shows the stored form when it has a membership field, so nothing submitted may replace it.
security_assert( SELECTED_FORM === $resolve( (string) SELECTED_FORM, ALL_PLANS_FORM ), 'A stored membership form is never replaced by another form.' );
security_assert( SELECTED_FORM === $resolve( SELECTED_FORM, ALL_PLANS_FORM, SILVER_PLAN ), 'A stored membership form stays even when it does not list the plan.' );
security_assert( ALL_PLANS_FORM === $resolve( ALL_PLANS_FORM, null ), 'No submitted form keeps the stored form.' );
security_assert( TRASHED_FORM === $resolve( TRASHED_FORM, ALL_PLANS_FORM ), 'A trashed stored form is still the one the page shows.' );

// The page shows the form placed on it when the stored form is plain, deleted or missing.
foreach ( array( PLAIN_FORM, DELETED_FORM, 0, '' ) as $stored ) {
	$label = 'Stored form ' . var_export( $stored, true ) . ': '; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
	security_assert( ALL_PLANS_FORM === $resolve( $stored, ALL_PLANS_FORM ), $label . 'the submitted form that offers the plan is used.' );
	security_assert( SELECTED_FORM === $resolve( $stored, SELECTED_FORM ), $label . 'a form that lists the selected plan is used.' );
	security_assert( GROUP_FORM === $resolve( $stored, GROUP_FORM ), $label . 'a form whose group holds the plan is used.' );

	$rejected = array(
		'no membership field'      => array( PLAIN_FORM_2, GOLD_PLAN ),
		'draft form'               => array( DRAFT_FORM, GOLD_PLAN ),
		'trashed form'             => array( TRASHED_FORM, GOLD_PLAN ),
		'not a registration form'  => array( NOT_A_FORM, GOLD_PLAN ),
		'plan not selected'        => array( SELECTED_FORM, SILVER_PLAN ),
		'plan outside the group'   => array( GROUP_FORM, SILVER_PLAN ),
		'retired plan'             => array( SELECTED_FORM, RETIRED_PLAN ),
		'no plan'                  => array( ALL_PLANS_FORM, 0 ),
		'form that does not exist' => array( DELETED_FORM, GOLD_PLAN ),
		'no submitted form'        => array( null, GOLD_PLAN ),
	);
	foreach ( $rejected as $reason => $case ) {
		security_assert( absint( $stored ) === $resolve( $stored, $case[0], $case[1] ), $label . 'the submitted form is refused: ' . $reason );
	}
}

// Every checkout handler goes through the shared rule, with the plan it is about to process.
$plan_arguments = array(
	'upgrade_membership'      => "absint( \$_POST['selected_membership_id'] )",
	'add_multiple_membership' => "absint( \$_POST['selected_membership_id'] )",
	'renew_membership'        => '$membership_id',
);
foreach ( $plan_arguments as $handler => $plan_argument ) {
	$source = security_function( $ajax_file, $handler );
	security_assert( false !== strpos( $source, 'self::get_checkout_form_id( $user_id, ' . $plan_argument . ' )' ), $handler . ' must use the shared form rule.' );
	security_assert( false === strpos( $source, "\$_POST['form_id']" ), $handler . ' must not read the submitted form directly.' );
}
