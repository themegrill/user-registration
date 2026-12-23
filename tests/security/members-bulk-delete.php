<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.WP.GlobalVariablesOverride.Prohibited

require __DIR__ . '/bootstrap.php';

const SECURITY_ADMIN_ID = 1;

function esc_html__( $s ) {
	return $s; }
function get_current_user_id() {
	return SECURITY_ADMIN_ID; }
/**
 * Mirrors core: deleting through WordPress removes the user and its meta and runs the deletion hooks.
 *
 * @param int $id User ID.
 */
function wp_delete_user( $id ) {
	if ( in_array( $id, $GLOBALS['undeletable'], true ) ) {
		return false; }
	$GLOBALS['deleted'][] = $id;
	return true; }

function ur_membership_verify_nonce( $nonce ) {
	check_ajax_referer( $nonce, 'security' ); }
eval( 'class MembersRepository {' . security_function( 'modules/membership/includes/Admin/Repositories/MembersRepository.php', 'delete_multiple' ) . security_function( 'modules/membership/includes/Admin/Repositories/MembersRepository.php', 'delete' ) . '}' );
eval( 'class SecurityMembersAjax { public static ' . security_function( 'modules/membership/includes/AJAX.php', 'delete_members' ) . '}' );

/**
 * Run the real handler with a posted ID list.
 *
 * @param array|null $ids   Member IDs, or null to omit the field.
 * @param string     $nonce Nonce value sent as `security`.
 */
function security_delete_members( $ids, $nonce = 'valid' ) {
	$GLOBALS['deleted'] = array();
	$_POST              = array( 'security' => $nonce );
	if ( null !== $ids ) {
		$_POST['members_ids'] = json_encode( $ids ); }
	return security_response( array( 'SecurityMembersAjax', 'delete_members' ) );
}

$GLOBALS['undeletable'] = array();
$GLOBALS['caps']        = array( 'delete_users', 'delete_user' );

$response = security_delete_members( array( 7, 8 ) );
security_assert( $response->success, 'Authorized bulk delete succeeds' );
security_assert( array( 7, 8 ) === $GLOBALS['deleted'], 'Every selected member goes through wp_delete_user' );

$response = security_delete_members( array( 7, 8 ), 'forged' );
security_assert( ! $response->success && array() === $GLOBALS['deleted'], 'Forged nonce deletes nothing' );

$GLOBALS['caps'] = array( 'delete_users' );
$response        = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 403 === $response->status, 'Missing per-user delete_user capability is rejected' );
security_assert( array() === $GLOBALS['deleted'], 'Nothing is deleted when the per-user capability is missing' );

$GLOBALS['caps'] = array( 'delete_users', 'delete_user' );
$response        = security_delete_members( array( 7, SECURITY_ADMIN_ID, 8 ) );
security_assert( ! $response->success && 403 === $response->status, 'Selecting your own row is rejected' );
security_assert( array() === $GLOBALS['deleted'], 'No member is deleted when your own row is in the selection' );

$response = security_delete_members( array( 0, 'abc' ) );
security_assert( ! $response->success && array() === $GLOBALS['deleted'], 'Non-numeric IDs delete nothing' );

$response = security_delete_members( null );
security_assert( ! $response->success && 422 === $response->status, 'Missing members_ids is rejected' );

$GLOBALS['undeletable'] = array( 8 );
$response               = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success, 'A failed delete is not reported as success' );
