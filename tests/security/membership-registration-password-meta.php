<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: paid membership registration must not store the member's plaintext password.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

$admin_file = 'modules/membership/includes/Admin.php';
eval(
	'class MembershipRegistrationSecretStripper {'
	. security_function( $admin_file, 'strip_registration_secrets' )
	. 'public function run( $data ) { return $this->strip_registration_secrets( $data ); } }'
);

$stripper = new MembershipRegistrationSecretStripper();
$stored   = $stripper->run(
	array(
		'username'         => 'member1',
		'email'            => 'member1@example.test',
		'password'         => 'plain-secret',
		'confirm_password' => 'plain-secret',
		'user_pass'        => 'plain-secret',
		'membership'       => '12',
		'payment_method'   => 'stripe',
	)
);

security_assert( ! array_key_exists( 'password', $stored ), 'Stored registration data has no password key' );
security_assert( ! array_key_exists( 'confirm_password', $stored ), 'Stored registration data has no confirm_password key' );
security_assert( ! array_key_exists( 'user_pass', $stored ), 'Stored registration data has no user_pass key' );
security_assert( 'member1' === $stored['username'] && 'stripe' === $stored['payment_method'], 'Unrelated registration keys are kept' );
security_assert( array() === $stripper->run( array() ), 'Empty data stays empty' );

$admin_source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $admin_file );
security_assert(
	false !== strpos( $admin_source, "update_user_meta( \$member_id, 'ur_membership_registration_data', \$this->strip_registration_secrets( \$data ) )" ),
	'Paid registration stores the stripped payload, not the raw members_data'
);

$readers = array(
	'modules/membership/includes/Admin/Services/Stripe/StripeService.php',
	'modules/membership/includes/Admin/Services/Paypal/PaypalService.php',
	'modules/membership/includes/Admin/Services/Paypal/NewPaypalService.php',
	'modules/payment-history/AJAX.php',
);
foreach ( $readers as $reader ) {
	$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $reader );
	security_assert(
		false !== strpos( $source, "get_user_meta( \$member_id, 'ur_membership_registration_data', true )" ),
		$reader . ' still reads the deferred registration payload'
	);
}

$update_source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/functions-ur-update.php' );
security_assert(
	false !== strpos( $update_source, 'function ur_update_535_strip_membership_registration_password' ),
	'Existing rows are cleaned by a versioned migration'
);

$install_source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-install.php' );
security_assert(
	false !== strpos( $install_source, 'ur_update_535_strip_membership_registration_password' ),
	'The password-strip migration is registered for free and Pro'
);
