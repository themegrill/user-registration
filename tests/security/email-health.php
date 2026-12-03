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

function is_plugin_active( $plugin ) {
	return in_array( $plugin, $GLOBALS['active_plugins'] ?? array(), true );
}
function wp_strip_all_tags( $string ) {
	$string = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $string );
	return trim( strip_tags( (string) $string ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
}
function ur_option_checked( $option, $default = false ) {
	if ( ! array_key_exists( $option, $GLOBALS['options'] ?? array() ) ) {
		return (bool) $default;
	}
	$val = $GLOBALS['options'][ $option ];
	return true === $val || 'yes' === $val || '1' === (string) $val;
}
function get_posts() {
	$GLOBALS['get_posts_calls'] = ( $GLOBALS['get_posts_calls'] ?? 0 ) + 1;
	return array();
}

$failure_methods = array(
	'get_recent_failures',
	'get_active_provider_slug',
	'clean_failure_message',
	'get_active_known_smtp_plugins',
	'select_primary_known_smtp',
	'inspect_known_smtp_plugin',
	'inspect_wp_mail_smtp_family',
	'probe_third_party_transport',
	'get_empty_probe_result',
	'get_email_confirmation_info',
);
$code            = 'class EmailHealthFailuresUnderTest {';
$code           .= 'const FAILURE_TRANSIENT = "user_registration_email_health_failures";';
$code           .= 'const LEGACY_FAILURE_TRANSIENT = "user_registration_mail_send_failed_count";';
foreach ( $consts as $const ) {
	$code .= "const {$const[1]} = {$const[2]};";
}
$code .= 'public static $known_smtp_plugins = array();';
$code .= 'public static $probe_cache = null;';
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
$GLOBALS['transients']     = array();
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

// Cached unlisted/MU-plugin transport gets a distinct provider slug and clears stale server-mail failures.
$GLOBALS['active_plugins']                 = array();
$GLOBALS['options']                        = array();
EmailHealthFailuresUnderTest::$probe_cache = null;
$GLOBALS['transients']['user_registration_email_health_probe'] = array(
	'owner'             => 'Acme SMTP',
	'force_from'        => false,
	'probe_error'       => '',
	'probe_error_owner' => '',
);
$store_server_failure();
$custom_smtp_failures = EmailHealthFailuresUnderTest::get_recent_failures();
security_assert( 'other-smtp:acmesmtp' === EmailHealthFailuresUnderTest::get_active_provider_slug(), 'Cached custom transport gets a distinct provider slug' );
security_assert( 0 === (int) $custom_smtp_failures['count'] && '' === $custom_smtp_failures['last_error'], 'Stale server-mail failures clear when a custom transport is active' );

// Brevo requires transactional email activation, not just an API key.
$GLOBALS['options'] = array(
	'sib_main_option' => array( 'api_key' => 'test-key' ),
	'sib_home_option' => array( 'activate_email' => 'no' ),
);
$brevo_inactive     = EmailHealthFailuresUnderTest::inspect_known_smtp_plugin( 'mailin/sendinblue.php' );
security_assert( false === $brevo_inactive['configured'], 'Brevo with API key only is not treated as configured SMTP' );

$GLOBALS['options']['sib_home_option'] = array( 'activate_email' => 'yes' );
$brevo_active                          = EmailHealthFailuresUnderTest::inspect_known_smtp_plugin( 'mailin/sendinblue.php' );
security_assert( true === $brevo_active['configured'], 'Brevo with API key and activate_email=yes is configured SMTP' );

// WP Mail SMTP fallback must not treat a selected mailer with missing config as configured.
$GLOBALS['options'] = array(
	'wp_mail_smtp' => array(
		'mail' => array( 'mailer' => 'sendlayer' ),
	),
);
$wpmailsmtp_empty   = EmailHealthFailuresUnderTest::inspect_known_smtp_plugin( 'wp-mail-smtp/wp_mail_smtp.php' );
security_assert( false === $wpmailsmtp_empty['configured'], 'WP Mail SMTP fallback rejects missing mailer settings' );

// Email confirmation check skips querying forms when confirmation is already enabled.
$GLOBALS['options']         = array( 'user_registration_enable_email_confirmation' => 'yes' );
$GLOBALS['get_posts_calls'] = 0;
$conf_enabled               = EmailHealthFailuresUnderTest::get_email_confirmation_info();
security_assert( false === $conf_enabled['disabled'] && 0 === $GLOBALS['get_posts_calls'], 'Enabled email confirmation skips form query' );
