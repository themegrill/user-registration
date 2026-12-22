<?php
/**
 * The form builder's localized PayPal params must not carry the global client secret.
 *
 * @package UserRegistration/Tests
 */

// The fixture reads the plugin source from disk; no WordPress is loaded.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

require __DIR__ . '/bootstrap.php';

$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ur-admin-assets.php' );

security_assert( false !== $source, 'The admin assets source is readable.' );
security_assert( false !== strpos( $source, "'client_secret_set'" ), 'The builder only learns whether a secret is set.' );
security_assert( ! preg_match( "/'client_secret'\s*=>/", $source ), 'The raw client secret is never localized.' );
