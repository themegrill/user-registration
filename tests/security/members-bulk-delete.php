<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Isolated security regression fixtures; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.WP.GlobalVariablesOverride.Prohibited

require __DIR__ . '/bootstrap.php';

const SECURITY_ADMIN_ID = 1;

function esc_html__( $s ) {
	return $s; }
function get_current_user_id() {
	return SECURITY_ADMIN_ID; }
function do_action( $hook, $id ) {
	$GLOBALS['actions'][] = array( $hook, $id ); }
class UR_Admin_User_Manager {
	public static function users_have_content( $ids ) {
		return $GLOBALS['has_content']; }
}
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

/** Records the order lookup so the test can see which creator IDs were checked. */
class SecurityWpdb {
	public $lookups = array();
	public function prepare( $sql, $args ) {
		$this->lookups[] = $args;
		return $sql; }
	public function get_var( $sql ) {
		return $GLOBALS['orders_block'] ? 1 : null; }
}
$GLOBALS['wpdb_double'] = new SecurityWpdb();

// A namespaced current_user_can() lets the real handler's per-user capability check see which ID it was asked about.
eval(
	'namespace SecurityMembers; function current_user_can( $cap, $id = null ) { return "delete_user" === $cap ? in_array( $id, $GLOBALS["can_delete"], true ) : \current_user_can( $cap ); }'
	. ' class MembersRepository { protected $orders_table = "orders"; public function wpdb() { return $GLOBALS["wpdb_double"]; } ' . security_function( 'modules/membership/includes/Admin/Repositories/MembersRepository.php', 'delete_multiple' ) . security_function( 'modules/membership/includes/Admin/Repositories/MembersRepository.php', 'delete' ) . security_function( 'modules/membership/includes/Admin/Repositories/MembersRepository.php', 'has_orders_created_for_others' ) . '}'
	. ' class AjaxUnderTest { public static ' . security_function( 'modules/membership/includes/AJAX.php', 'delete_members' ) . '}'
);

/**
 * Run the real handler with a posted members_ids value.
 *
 * @param mixed  $posted Raw `members_ids` value, or null to omit the field.
 * @param string $nonce  Nonce value sent as `security`.
 */
function security_post_members( $posted, $nonce = 'valid' ) {
	$GLOBALS['deleted'] = array();
	$_POST              = array( 'security' => $nonce );
	if ( null !== $posted ) {
		$_POST['members_ids'] = $posted; }
	return security_response( array( '\SecurityMembers\AjaxUnderTest', 'delete_members' ) );
}

/**
 * Run the real handler with a JSON encoded ID list.
 *
 * @param array  $ids   Member IDs.
 * @param string $nonce Nonce value sent as `security`.
 */
function security_delete_members( $ids, $nonce = 'valid' ) {
	return security_post_members( json_encode( $ids ), $nonce );
}

$GLOBALS['undeletable']  = array();
$GLOBALS['has_content']  = false;
$GLOBALS['orders_block'] = false;
$GLOBALS['actions']      = array();
$GLOBALS['caps']         = array( 'delete_users' );
$GLOBALS['can_delete']   = array( 7, 8 );

$response = security_delete_members( array( 7, 8 ) );
security_assert( $response->success, 'Authorized bulk delete succeeds' );
security_assert( array( 7, 8 ) === $GLOBALS['deleted'], 'Every selected member goes through wp_delete_user' );
security_assert( array( array( 'ur_remove_profile_pictures_and_metadata', 7 ), array( 'ur_remove_profile_pictures_and_metadata', 8 ) ) === $GLOBALS['actions'], 'Profile pictures are cleaned up before each delete' );

$response = security_delete_members( array( '7', 7 ) );
security_assert( $response->success && array( 7 ) === $GLOBALS['deleted'], 'A repeated ID is deleted once and still succeeds' );

$response = security_delete_members( array( 7, 8 ), 'forged' );
security_assert( ! $response->success && array() === $GLOBALS['deleted'], 'Forged nonce deletes nothing' );

$GLOBALS['can_delete'] = array( 7 );
$response              = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 403 === $response->status, 'One member without delete_user rejects the whole selection' );
security_assert( array() === $GLOBALS['deleted'], 'Nothing is deleted when any member fails the per-user capability' );
$GLOBALS['can_delete'] = array( 7, 8 );

$GLOBALS['caps'] = array();
$response        = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 403 === $response->status && array() === $GLOBALS['deleted'], 'Callers without delete_users are rejected' );
$GLOBALS['caps'] = array( 'delete_users' );

$GLOBALS['can_delete'] = array( 7, SECURITY_ADMIN_ID, 8 );
$response              = security_delete_members( array( 7, SECURITY_ADMIN_ID, 8 ) );
security_assert( ! $response->success && 403 === $response->status, 'Selecting your own row is rejected' );
security_assert( array() === $GLOBALS['deleted'], 'No member is deleted when your own row is in the selection' );
$GLOBALS['can_delete'] = array( 7, 8 );

$response = security_delete_members( array( 0, 'abc' ) );
security_assert( ! $response->success && 422 === $response->status && array() === $GLOBALS['deleted'], 'Non-numeric IDs are rejected as missing' );

$response = security_post_members( array( '7' ) );
security_assert( ! $response->success && 422 === $response->status, 'An array posted as members_ids is rejected, not decoded' );

$GLOBALS['has_content'] = true;
$response               = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 409 === $response->status && array() === $GLOBALS['deleted'], 'Members who own content are not deleted here' );
$GLOBALS['has_content'] = false;

$response = security_post_members( null );
security_assert( ! $response->success && 422 === $response->status, 'Missing members_ids is rejected' );

$GLOBALS['undeletable'] = array( 8 );
$response               = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 1 === count( $GLOBALS['deleted'] ), 'A failed delete is not reported as success' );
security_assert( false !== strpos( $response->data['message'], '1 of 2' ), 'A partial delete says how many members were deleted' );
$GLOBALS['undeletable'] = array();

$GLOBALS['actions'] = array();
security_assert( false === ( new \SecurityMembers\MembersRepository() )->delete( 0 ) && array() === $GLOBALS['actions'], 'Deleting ID 0 does nothing' );

// An order created for another member blocks the user row after wp_delete_user() has already wiped their meta, so refuse up front.
$GLOBALS['orders_block']         = true;
$GLOBALS['wpdb_double']->lookups = array();
$response                        = security_delete_members( array( 7, 8 ) );
security_assert( ! $response->success && 409 === $response->status && array() === $GLOBALS['deleted'], 'Members who created orders for others are not deleted' );
security_assert( array( array( 7, 8 ) ) === $GLOBALS['wpdb_double']->lookups, 'The order lookup covers every selected member' );

// Other callers of the repository get the same protection as the AJAX handler.
$GLOBALS['actions'] = array();
$repository         = new \SecurityMembers\MembersRepository();
security_assert( false === $repository->delete( 7 ) && array() === $GLOBALS['deleted'] && array() === $GLOBALS['actions'], 'The repository refuses a member who created orders for others' );
$GLOBALS['orders_block'] = false;
$GLOBALS['has_content']  = true;
security_assert( false === $repository->delete( 7 ) && array() === $GLOBALS['deleted'] && array() === $GLOBALS['actions'], 'The repository refuses a member who owns content' );
$GLOBALS['has_content'] = false;
security_assert( true === $repository->delete( 7 ) && array( 7 ) === $GLOBALS['deleted'], 'The repository still deletes an ordinary member' );
