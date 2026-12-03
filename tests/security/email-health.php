<?php
/**
 * Email Health: From-address domain alignment and third-party probe caching.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and hostile fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.Invalid

require __DIR__ . '/bootstrap.php';

define( 'DAY_IN_SECONDS', 86400 );
function is_email( $email ) {
	return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value ) {
	$GLOBALS['transients'][ $key ] = $value;
	return true; }
function delete_transient( $key ) {
	unset( $GLOBALS['transients'][ $key ] );
	return true; }

$file   = 'includes/class-ur-email-health.php';
$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );

preg_match_all( '/const (PROBE_\w+)\s*=\s*([^;]+);/', $source, $consts, PREG_SET_ORDER );
preg_match( '/private static \$multi_label_public_suffixes = (array\(.*?\));/s', $source, $suffixes );
security_assert( ! empty( $consts ) && ! empty( $suffixes ), 'Source constants located' );

$code = 'class EmailHealthUnderTest {';
foreach ( $consts as $const ) {
	$code .= "const {$const[1]} = {$const[2]};";
}
$code .= 'public static $multi_label_public_suffixes = ' . $suffixes[1] . ';';
$code .= 'public static $probe_cache = null; public static $probe_runs = 0;';
foreach ( array( 'get_from_address_info', 'is_valid_alignable_domain', 'is_local_host', 'ends_with', 'probe_third_party_transport', 'get_empty_probe_result', 'reset_probe_cache' ) as $method ) {
	$code .= 'public static ' . security_function( $file, $method );
}
// Stand-in for the real callback walk so the test can count how often third-party code would run.
$code .= 'public static function run_transport_probe() { ++self::$probe_runs; return array( "owner" => "Acme SMTP", "force_from" => false, "probe_error" => "", "probe_error_owner" => "" ); }';
$code .= '}';
eval( $code );

// From-address alignment.
$aligned = function ( $from, $site, $admin = 'admin@example.org' ) {
	$GLOBALS['options']['user_registration_email_from_address'] = $from;
	return EmailHealthUnderTest::get_from_address_info( $site, $admin )['matches_domain'];
};
security_assert( true === $aligned( 'noreply@example.com', 'example.com' ), 'Same domain aligns' );
security_assert( true === $aligned( 'noreply@mail.example.com', 'example.com' ), 'Subdomain sender aligns with site apex' );
security_assert( true === $aligned( 'noreply@example.com', 'shop.example.com' ), 'Apex sender aligns with site subdomain' );
security_assert( false === $aligned( 'someone@gmail.com', 'example.com' ), 'Free-mail sender does not align' );
security_assert( false === $aligned( 'a@evilexample.com', 'example.com' ), 'Suffix-only lookalike does not align' );
security_assert( false === $aligned( 'a@co.uk', 'shop.co.uk' ), 'Public suffix is never a parent domain' );
security_assert( false === $aligned( 'a@me.uk', 'shop.me.uk' ), 'Listed suffix outside the generic pattern is never a parent domain' );
security_assert( false === $aligned( 'a@com', 'example.com' ), 'Bare TLD never aligns' );
security_assert( true === $aligned( 'noreply@example.com, other@gmail.com', 'example.com' ), 'Only the first address is checked' );
security_assert( false === $aligned( 'not-an-email', 'example.com' ), 'Invalid address does not align' );
security_assert( true === $aligned( 'anyone@gmail.com', 'mysite.local' ), 'Local host only requires a valid address' );
security_assert( false === $aligned( 'invalid', 'mysite.local' ), 'Local host still rejects an invalid address' );

// Probe caching: PROBE_SKIP must never run third-party callbacks.
$reset = function () {
	$GLOBALS['transients']             = array();
	EmailHealthUnderTest::$probe_cache = null;
	EmailHealthUnderTest::$probe_runs  = 0;
};

$reset();
$skipped = EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_SKIP );
security_assert( 0 === EmailHealthUnderTest::$probe_runs && '' === $skipped['owner'], 'SKIP with an empty cache runs nothing' );
security_assert( empty( $GLOBALS['transients'] ) && null === EmailHealthUnderTest::$probe_cache, 'SKIP does not store an empty result' );

$reset();
EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_CACHED );
EmailHealthUnderTest::$probe_cache = null;
$cached                            = EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_CACHED );
security_assert( 1 === EmailHealthUnderTest::$probe_runs && 'Acme SMTP' === $cached['owner'], 'CACHED probes once, then reads the stored result' );

$skipped = EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_SKIP );
security_assert( 1 === EmailHealthUnderTest::$probe_runs && 'Acme SMTP' === $skipped['owner'], 'SKIP reuses a stored result without running' );

EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_REFRESH );
security_assert( 2 === EmailHealthUnderTest::$probe_runs, 'REFRESH always re-runs the probe' );

$GLOBALS['transients']['user_registration_email_health_probe'] = 'corrupt';
EmailHealthUnderTest::$probe_cache                             = null;
EmailHealthUnderTest::probe_third_party_transport( EmailHealthUnderTest::PROBE_CACHED );
security_assert( 3 === EmailHealthUnderTest::$probe_runs, 'A malformed stored value is ignored and re-probed' );

EmailHealthUnderTest::reset_probe_cache();
security_assert( empty( $GLOBALS['transients'] ) && null === EmailHealthUnderTest::$probe_cache, 'reset_probe_cache clears both caches' );

preg_match( '/private static \$mail_transport_option_keys = (array\(.*?\));/s', $source, $transport_keys );
security_assert( ! empty( $transport_keys ), 'Mail-transport option keys located' );
$code = 'class EmailHealthOptionCacheUnderTest {';
$code .= 'const PROBE_TRANSIENT = "user_registration_email_health_probe";';
$code .= 'public static $mail_transport_option_keys = ' . $transport_keys[1] . ';';
$code .= 'public static $probe_cache = null;';
$code .= 'public static ' . security_function( $file, 'reset_probe_cache' );
$code .= 'public static ' . security_function( $file, 'maybe_reset_probe_cache_for_option' );
$code .= '}';
eval( $code );

$GLOBALS['transients']['user_registration_email_health_probe'] = array( 'owner' => 'Acme SMTP' );
EmailHealthOptionCacheUnderTest::$probe_cache                  = array( 'owner' => 'Acme SMTP' );
EmailHealthOptionCacheUnderTest::maybe_reset_probe_cache_for_option( 'blogname' );
security_assert(
	isset( $GLOBALS['transients']['user_registration_email_health_probe'] ) && null !== EmailHealthOptionCacheUnderTest::$probe_cache,
	'Unrelated option updates leave the probe cache alone'
);

EmailHealthOptionCacheUnderTest::maybe_reset_probe_cache_for_option( 'smart_smtp_provider_type' );
security_assert(
	empty( $GLOBALS['transients'] ) && null === EmailHealthOptionCacheUnderTest::$probe_cache,
	'SmartSMTP option updates clear the probe cache'
);

$GLOBALS['transients']['user_registration_email_health_probe'] = array( 'owner' => 'Acme SMTP' );
EmailHealthOptionCacheUnderTest::$probe_cache                  = array( 'owner' => 'Acme SMTP' );
EmailHealthOptionCacheUnderTest::maybe_reset_probe_cache_for_option( 'fluentmail-settings' );
security_assert(
	empty( $GLOBALS['transients'] ) && null === EmailHealthOptionCacheUnderTest::$probe_cache,
	'Known third-party SMTP option updates clear the probe cache'
);

function is_plugin_active( $plugin ) {
	return in_array( $plugin, $GLOBALS['active_plugins'] ?? array(), true );
}
function wp_strip_all_tags( $string ) {
	return trim( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $string ) );
}

$failure_methods = array(
	'get_recent_failures',
	'get_active_provider_slug',
	'clean_failure_message',
	'get_active_known_smtp_plugins',
	'select_primary_known_smtp',
	'inspect_known_smtp_plugin',
);
$code            = 'class EmailHealthFailuresUnderTest {';
$code           .= 'const FAILURE_TRANSIENT = "user_registration_email_health_failures";';
$code           .= 'const LEGACY_FAILURE_TRANSIENT = "user_registration_mail_send_failed_count";';
$code           .= 'public static $known_smtp_plugins = array();';
foreach ( $failure_methods as $method ) {
	$code .= 'public static ' . security_function( $file, $method );
}
$code .= '}';
eval( $code );

$store_server_failure = function () {
	$GLOBALS['transients']['user_registration_email_health_failures'] = array(
		'failed_count'  => 2,
		'error_message' => 'Could not instantiate mail function.',
		'source'        => 'test',
		'provider'      => 'none',
		'recorded_at'   => time(),
	);
};

$GLOBALS['active_plugins'] = array();
$GLOBALS['options']        = array();
$store_server_failure();
$before = EmailHealthFailuresUnderTest::get_recent_failures();
security_assert( 2 === (int) $before['count'] && 'Could not instantiate mail function.' === $before['last_error'], 'Server-mail failures are visible with no SMTP plugin' );

$GLOBALS['active_plugins'] = array( 'smart-smtp/smart-smtp.php' );
$GLOBALS['options']        = array( 'smart_smtp_provider_type' => 'default' );
$store_server_failure();
$after_install = EmailHealthFailuresUnderTest::get_recent_failures();
security_assert(
	2 === (int) $after_install['count'] && 'Could not instantiate mail function.' === $after_install['last_error'],
	'Server-mail failures stay visible after SmartSMTP is active but unconfigured'
);
security_assert( 'none' === EmailHealthFailuresUnderTest::get_active_provider_slug(), 'Unconfigured SmartSMTP is still the server-mail transport' );

$GLOBALS['options'] = array(
	'smart_smtp_provider_type'       => 'gmail',
	'smart_smtp_gmail_configuration' => array(),
);
$store_server_failure();
$incomplete = EmailHealthFailuresUnderTest::get_recent_failures();
security_assert( 0 === (int) $incomplete['count'] && '' === $incomplete['last_error'], 'Server-mail failures clear once SmartSMTP routes to a non-default mailer' );
security_assert( 'smart-smtp:gmail' === EmailHealthFailuresUnderTest::get_active_provider_slug(), 'Incomplete SmartSMTP Gmail is still the Gmail transport' );

$GLOBALS['options'] = array(
	'smart_smtp_provider_type'       => 'gmail',
	'smart_smtp_gmail_configuration' => array( 'access_token' => 'token' ),
);
$store_server_failure();
$after_connect = EmailHealthFailuresUnderTest::get_recent_failures();
security_assert( 0 === (int) $after_connect['count'] && '' === $after_connect['last_error'], 'Server-mail failures clear once SmartSMTP has a connected mailer' );
security_assert( 'smart-smtp:gmail' === EmailHealthFailuresUnderTest::get_active_provider_slug(), 'Connected SmartSMTP is a distinct transport' );
