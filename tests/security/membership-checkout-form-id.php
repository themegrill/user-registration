<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated regression: membership renew, upgrade and add-membership ignore a client-supplied form_id for members who already have a form.
 *
 * Runs the real `AJAX::get_checkout_form_id()`; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found

require __DIR__ . '/bootstrap.php';

const OWN_FORM      = 10;
const FOREIGN_FORM  = 20;
const MEMBERSHIP_UI = 30;
const DRAFT_FORM    = 40;

function ur_get_form_id_by_userid( $user_id ) {
	return $GLOBALS['stored_form']; }
function check_membership_field_in_form( $form_id ) {
	return in_array( $form_id, array( MEMBERSHIP_UI, DRAFT_FORM ), true ); }
function get_post_type( $form_id ) {
	return 'user_registration'; }
function get_post_status( $form_id ) {
	return DRAFT_FORM === $form_id ? 'draft' : 'publish'; }

eval( 'class CheckoutRunner { public static ' . security_function( 'modules/membership/includes/AJAX.php', 'get_checkout_form_id' ) . ' }' );

$resolve = function ( $stored, $posted ) {
	$GLOBALS['stored_form'] = $stored;
	$_POST                  = null === $posted ? array() : array( 'form_id' => (string) $posted );
	return CheckoutRunner::get_checkout_form_id( 1 );
};

security_assert( OWN_FORM === $resolve( OWN_FORM, FOREIGN_FORM ), 'A foreign form_id must not replace the stored form.' );
security_assert( OWN_FORM === $resolve( OWN_FORM, MEMBERSHIP_UI ), 'Even a membership form must not replace the stored form.' );
security_assert( OWN_FORM === $resolve( OWN_FORM, null ), 'No form_id keeps the stored form.' );
security_assert( 0 === $resolve( 0, FOREIGN_FORM ), 'Without a stored form, a form lacking a membership field is rejected.' );
security_assert( MEMBERSHIP_UI === $resolve( 0, MEMBERSHIP_UI ), 'Without a stored form, a membership form is accepted.' );
security_assert( 0 === $resolve( 0, null ), 'Nothing stored and nothing posted resolves to no form.' );
security_assert( 0 === $resolve( 0, DRAFT_FORM ), 'Without a stored form, an unpublished membership form is rejected.' );
