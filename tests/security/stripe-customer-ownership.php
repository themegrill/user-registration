<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple test doubles share this fixture.
/**
 * A Stripe subscription is created only on the customer saved for the member.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Security.NonceVerification.Missing, WordPress.Files.FileName.InvalidClassFileName

require __DIR__ . '/bootstrap.php';
function ur_membership_verify_nonce( $action ) {}
function urm_get_membership_process( $member_id ) {
	return array(); }
function get_current_user_id() {
	return 7; }
function is_user_logged_in() {
	return true; }
function get_user_meta( $user_id, $key, $single = false ) {
	return 'ur_payment_customer' === $key && 7 === $user_id ? 'cus_member' : ''; }
function apply_filters( $hook, $value ) {
	return $value; }
class MembersOrderRepository {
	public function get_member_orders( $member_id ) {
		return array(
			'status'  => 'pending',
			'item_id' => 1,
		); }
}
class StripeService {
	public function create_subscription( $customer_id ) {
		$GLOBALS['customer_id'] = $customer_id;
		return array( 'status' => true ); }
}
eval( 'class SecurityStripe { public static function should_auto_login_after_payment() { return false; } public static ' . security_function( 'modules/membership/includes/AJAX.php', 'create_stripe_subscription' ) . '}' );

$GLOBALS['caps'] = array( 'edit_user' );
foreach ( array( 'cus_victim', 'cus_member', '' ) as $posted ) {
	$_POST                  = array(
		'customer_id'       => $posted,
		'payment_method_id' => 'pm_test',
		'member_id'         => '7',
	);
	$GLOBALS['customer_id'] = null;
	security_assert( security_response( array( 'SecurityStripe', 'create_stripe_subscription' ) )->success, 'The request is processed' );
	security_assert( 'cus_member' === $GLOBALS['customer_id'], 'Only the saved customer is used' );
}
