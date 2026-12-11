<?php
/**
 * Isolated PHP regression for the setup wizard data sent with usage tracking.
 *
 * Covers:
 * - "Not now" stores registration type "normal", replacing a stale "membership" from an earlier run.
 * - Each wizard step saves the onboarding snapshot that usage tracking reads.
 * - Completing and skipping the wizard are recorded in that snapshot.
 * - Opting in from a stored "off" sends the first report inside the welcome request, which must already find the snapshot.
 * - Finishing the wizard queues a usage report only when tracking is on, and the queued run sends only if it still is.
 * - A rejected welcome request writes neither value.
 *
 * Run from the plugin root: php tests/e2e/support/onboarding-tracking-regression.php
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.WP.AlternativeFunctions, WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting.VariableComment.Missing, WordPress.Security.EscapeOutput.OutputNotEscaped -- Test doubles for a standalone CLI script.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ur_test_options'] = array();

function __( $text, $domain = 'default' ) {
	return $text;
}

function sanitize_text_field( $value ) {
	return trim( (string) $value );
}

function absint( $value ) {
	return abs( (int) $value );
}

function sanitize_email( $value ) {
	return trim( (string) $value );
}

function get_option( $name, $fallback = false ) {
	return array_key_exists( $name, $GLOBALS['ur_test_options'] ) ? $GLOBALS['ur_test_options'][ $name ] : $fallback;
}

$GLOBALS['ur_test_actions'] = array();

function add_action( $hook, $callback ) {
	$GLOBALS['ur_test_actions'][ $hook ][] = $callback;
}

function update_option( $name, $value, $autoload = null ) {
	// Follows WordPress: an unchanged value skips the write, a missing option takes the add path, only an existing one fires update_option_{name}.
	$exists = array_key_exists( $name, $GLOBALS['ur_test_options'] );
	$old    = get_option( $name );

	if ( $old === $value ) {
		return false;
	}

	$GLOBALS['ur_test_options'][ $name ] = $value;

	if ( $exists ) {
		foreach ( $GLOBALS['ur_test_actions'][ 'update_option_' . $name ] ?? array() as $callback ) {
			$callback( $old, $value, $name );
		}
	}

	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['ur_test_options'][ $name ] );
	return true;
}

function ur_string_to_bool( $value ) {
	return in_array( $value, array( true, 1, '1', 'true', 'yes' ), true );
}

function ur_get_default_admin_roles() {
	return array( 'subscriber' => 'Subscriber' );
}

function get_bloginfo( $show ) {
	return 'https://example.test';
}

function current_time( $type ) {
	return '2026-01-01 00:00:00';
}

function do_action( $hook ) {}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}

function get_permalink( $post_id ) {
	return 'https://example.test/?p=' . $post_id;
}

/**
 * Minimal REST request double: array access plus get_param, as the controller uses both.
 */
class WP_REST_Request implements ArrayAccess {
	private $params;

	public function __construct( array $params ) {
		$this->params = $params;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $key ) {
		return isset( $this->params[ $key ] );
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $key ) {
		return $this->params[ $key ] ?? null;
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $key, $value ) {
		$this->params[ $key ] = $value;
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $key ) {
		unset( $this->params[ $key ] );
	}
}

/**
 * Minimal REST response double.
 */
class WP_REST_Response {
	public $data;
	public $status;

	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
}

function is_plugin_active( $plugin ) {
	return false;
}

function add_filter( $hook, $callback ) {}

function ur_option_checked( $name, $fallback = false ) {
	return (bool) get_option( $name, $fallback );
}

function wp_schedule_single_event( $timestamp, $hook ) {
	$GLOBALS['ur_test_scheduled'][] = $hook;
	return true;
}

require dirname( __DIR__, 3 ) . '/includes/RestApi/controllers/version1/class-ur-getting-started.php';

$assertions = 0;

function check( $condition, $message ) {
	global $assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$assertions;
}

function onboarding() {
	$snapshot = get_option( 'urm_onboarding_snapshot', array() );
	return is_array( $snapshot ) && isset( $snapshot['onboarding'] ) ? $snapshot['onboarding'] : array();
}

// "Not now" after an earlier "Yes" run: the stale membership type must be replaced.
$GLOBALS['ur_test_options'] = array(
	'urm_initial_registration_type'                => 'membership',
	'user_registration_first_time_activation_flag' => true,
);
$response                   = UR_Getting_Started::save_welcome_data(
	new WP_REST_Request(
		array(
			'membership_type'      => 'normal',
			'allow_usage_tracking' => true,
			'admin_email'          => 'owner@example.test',
		)
	)
);
check( 200 === $response->status, 'welcome step saves' );
check( 'normal' === get_option( 'urm_initial_registration_type' ), 'Not now stores registration type normal' );
check( array() !== onboarding(), 'welcome step saves the onboarding snapshot' );
check( 'normal' === onboarding()['welcome']['membership_type'], 'snapshot records Not now' );
check( true === onboarding()['welcome']['allow_usage_tracking'], 'snapshot records the tracking consent' );
check( 'owner@example.test' === onboarding()['welcome']['admin_email'], 'snapshot records the updates email' );
check( 4 === onboarding()['current_step'], 'snapshot records the next step (Settings)' );
check( false === onboarding()['is_completed'], 'wizard is not complete yet' );

// Settings step refreshes the snapshot.
$response = UR_Getting_Started::save_settings_data(
	new WP_REST_Request(
		array(
			'login_option' => 'admin_approval',
			'default_role' => 'subscriber',
		)
	)
);
check( 200 === $response->status, 'settings step saves' );
check( 'admin_approval' === onboarding()['settings']['login_option'], 'snapshot records the login option' );
check( 5 === onboarding()['current_step'], 'snapshot records the Finish step' );

// Finishing the wizard is recorded.
$response = UR_Getting_Started::complete_wizard( new WP_REST_Request( array() ) );
check( 200 === $response->status, 'finish step saves' );
check( true === onboarding()['is_completed'], 'snapshot records completion' );
check( '2026-01-01 00:00:00' === onboarding()['completed_at'], 'snapshot records the completion time' );
check( false === onboarding()['is_skipped'], 'a completed wizard is not marked skipped' );
check( 'normal' === get_option( 'urm_initial_registration_type' ), 'registration type survives the later steps' );

// Skipping the last step is recorded, which needs the skip flags written before the snapshot.
$GLOBALS['ur_test_options'] = array( 'urm_onboarding_membership_type' => 'normal' );
$response                   = UR_Getting_Started::skip_step( new WP_REST_Request( array( 'step' => 4 ) ) );
check( 200 === $response->status, 'skip saves' );
check( 5 === onboarding()['current_step'], 'skip moves the snapshot to Finish' );
check( true === onboarding()['is_skipped'], 'snapshot records the skip' );

// Opting in from a stored "off" sends the first report inside the welcome request: the snapshot must already be saved then.
$GLOBALS['ur_test_options'] = array( 'user_registration_allow_usage_tracking' => false );
$sent_snapshot              = null;
add_action(
	'update_option_user_registration_allow_usage_tracking',
	function () use ( &$sent_snapshot ) {
		$sent_snapshot = get_option( 'urm_onboarding_snapshot', array() );
	}
);
$response = UR_Getting_Started::save_welcome_data(
	new WP_REST_Request(
		array(
			'membership_type'      => 'normal',
			'allow_usage_tracking' => true,
		)
	)
);
check( 200 === $response->status, 'welcome step saves when opting in' );
check( is_array( $sent_snapshot ) && isset( $sent_snapshot['onboarding'] ), 'first report finds the onboarding snapshot' );
check( 'normal' === $sent_snapshot['onboarding']['welcome']['membership_type'], 'first report carries the welcome answer' );
check( 4 === $sent_snapshot['onboarding']['current_step'], 'first report carries the next step' );
check( true === onboarding()['welcome']['allow_usage_tracking'], 'stored snapshot records the consent after the opt-in' );

// Finishing the wizard queues the report only when tracking is on; the queued run re-checks consent.
require dirname( __DIR__, 3 ) . '/includes/stats/class-ur-stats.php';
/**
 * UR_Stats with the network call replaced by a counter.
 */
class UR_Stats_Spy extends UR_Stats {
	public $sent = 0;

	public function call_api() {
		++$this->sent;
	}
}

$finish_callbacks = $GLOBALS['ur_test_actions']['user_registration_getting_started_completed'] ?? array();
check( 1 <= count( $finish_callbacks ), 'usage stats listen for the wizard finishing' );
$stats                        = new UR_Stats_Spy();
$GLOBALS['ur_test_scheduled'] = array();
$GLOBALS['ur_test_options']   = array( 'user_registration_allow_usage_tracking' => false );
$stats->schedule_onboarding_report();
check( array() === $GLOBALS['ur_test_scheduled'], 'opted out: finishing queues no report' );
$GLOBALS['ur_test_options'] = array( 'user_registration_allow_usage_tracking' => true );
$stats->schedule_onboarding_report();
check( array( UR_Stats::ONBOARDING_REPORT_EVENT ) === $GLOBALS['ur_test_scheduled'], 'opted in: finishing queues one report' );
$stats->send_onboarding_report();
check( 1 === $stats->sent, 'queued run sends when tracking is on' );
$GLOBALS['ur_test_options'] = array( 'user_registration_allow_usage_tracking' => false );
$stats->send_onboarding_report();
check( 1 === $stats->sent, 'queued run sends nothing after opting out' );

// A rejected welcome request must not write tracking data.
$GLOBALS['ur_test_options'] = array();
$response                   = UR_Getting_Started::save_welcome_data( new WP_REST_Request( array( 'membership_type' => 'bogus' ) ) );
check( 400 === $response->status, 'invalid membership type is rejected' );
check( false === get_option( 'urm_initial_registration_type' ), 'rejected request stores no registration type' );
check( false === get_option( 'urm_onboarding_snapshot' ), 'rejected request stores no snapshot' );

echo "{$assertions} assertions passed\n";
