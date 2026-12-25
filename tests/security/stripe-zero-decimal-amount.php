<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Multiple WordPress test doubles share this fixture.
/**
 * Regression: Stripe amounts for KRW, VND and CLP must stay in major units, matching JPY. IDR is two-decimal on Stripe.
 * A 15-unit upgrade coupon in KRW must become 15, not 1500.
 *
 * Runs the real `StripeService::calculate_stripe_amount()` and checks the conversion call sites.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

$stripe_service = 'modules/membership/includes/Admin/Services/Stripe/StripeService.php';
eval(
	'class StripeZeroDecimalAmount {'
	. security_function( $stripe_service, 'calculate_stripe_amount' )
	. 'public function convert( $amount, $currency ) { return $this->calculate_stripe_amount( $amount, $currency ); } }'
);

$converter = new StripeZeroDecimalAmount();

foreach ( array( 'JPY', 'KRW', 'VND', 'CLP', 'krw' ) as $currency ) {
	security_assert( 15 === $converter->convert( 15, $currency ), $currency . ' keeps a 15-unit amount as 15' );
}

security_assert( 1500 === $converter->convert( 15, 'USD' ), 'USD converts a 15-unit amount to 1500 cents' );
security_assert( 1500 === $converter->convert( 15, 'EUR' ), 'EUR converts a 15-unit amount to 1500 cents' );
security_assert( 1500 === $converter->convert( 15, 'IDR' ), 'IDR stays a two-decimal Stripe currency, so 15 becomes 1500' );

$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $stripe_service );
security_assert( false !== $source, 'StripeService.php is readable' );

$jpy_only = preg_match_all( '/[\'"]JPY[\'"]\s*===\s*\$currency|\$currency\s*===\s*[\'"]JPY[\'"]/', $source );
security_assert( 0 === $jpy_only, 'StripeService no longer converts amounts with a JPY-only check' );

$wired = array(
	'process_stripe_payment'                   => 'process_stripe_payment converts the charge amount through calculate_stripe_amount',
	'create_subscription'                      => 'create_subscription converts the upgrade coupon through calculate_stripe_amount',
	'sync_coupon'                              => 'sync_coupon converts a fixed discount through calculate_stripe_amount',
	'create_stripe_price_for_existing_product' => 'create_stripe_price_for_existing_product converts the plan amount through calculate_stripe_amount',
);

$subscription_source = security_function( $stripe_service, 'create_subscription' );
$coupon_offset       = strpos( $subscription_source, "'amount_off' => \$amount" );
$coupon_window       = false === $coupon_offset ? '' : substr( $subscription_source, max( 0, $coupon_offset - 600 ), 600 );
security_assert( false !== strpos( $coupon_window, '$amount = $this->calculate_stripe_amount( $amount, $currency );' ), 'the upgrade coupon amount_off is built through calculate_stripe_amount' );
security_assert( false === strpos( $coupon_window, '* 100' ), 'the upgrade coupon block does not multiply by 100 itself' );

foreach ( $wired as $function => $message ) {
	security_assert(
		false !== strpos( security_function( $stripe_service, $function ), 'calculate_stripe_amount' ),
		$message
	);
}
