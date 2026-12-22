<?php
/**
 * The form builder's localized PayPal params must not carry the global client secret.
 *
 * @package UserRegistration/Tests
 */

$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-assets.php' );
preg_match( "/'paypal_settings'\s*=>.*?'no_captcha_set'/s", $source, $block );

assert( ! empty( $block[0] ) );
assert( false !== strpos( $block[0], "'client_secret_set'" ) );
assert( ! preg_match( "/'client_secret'\s*=>/", $block[0] ) );

echo "paypal-client-secret-localized: ok\n";
