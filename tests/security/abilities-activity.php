<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double shares this file.
/**
 * Regression: every AI action is written to the plugin's own log as one line, and the log never holds member
 * details. Refused calls, failed calls and previews are recorded as well as finished ones, the line names the
 * user and the AI app. The lines follow the global Enable Log switch like every other plugin log.
 *
 * Runs the real `UR_Abilities_Activity` class with WordPress test doubles; no live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/abilities-bootstrap.php';

$actions = array();
$user_id = 3;

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-activity.php';
require __DIR__ . '/abilities-activity-stubs.php';

function ur_option_checked( $name ) {
	return 'yes' === ( $GLOBALS['options'][ $name ] ?? '' );
}

// Usage counting: nothing without consent, then one running total per ability, failures apart, previews left out.
UR_Abilities_Activity::record( array( 'ability' => 'list-forms' ) );
security_assert( ! isset( $GLOBALS['writes'][ UR_Abilities_Activity::USAGE_OPTION ] ), 'Nothing is counted while tracking is not allowed' );
$GLOBALS['options']['user_registration_allow_usage_tracking'] = 'yes';
foreach ( array( 'success', 'success', 'refused', 'error', 'preview' ) as $outcome ) {
	UR_Abilities_Activity::record(
		array(
			'ability' => 'list-forms',
			'outcome' => $outcome,
		)
	);
	$GLOBALS['options'][ UR_Abilities_Activity::USAGE_OPTION ] = $GLOBALS['writes'][ UR_Abilities_Activity::USAGE_OPTION ] ?? false;
}
$usage = $GLOBALS['options'][ UR_Abilities_Activity::USAGE_OPTION ];
security_assert( 2 === $usage['calls']['list-forms'] && 2 === $usage['failed']['list-forms'] && $usage['since'] > 0, 'Finished calls and failed calls are counted apart and previews are not counted' );
$GLOBALS['wpdb']->lock = '0';
UR_Abilities_Activity::record( array( 'ability' => 'list-forms' ) );
security_assert( 2 === $GLOBALS['writes'][ UR_Abilities_Activity::USAGE_OPTION ]['calls']['list-forms'], 'Nothing is counted while another request holds the lock' );
$GLOBALS['wpdb']->lock = '1';
unset( $GLOBALS['options']['user_registration_allow_usage_tracking'] );
ur_get_logger()->lines = array();

function last_line() {
	$lines = ur_get_logger()->lines;
	return end( $lines );
}

function logged_count() {
	return count( ur_get_logger()->lines );
}

// A finished read: one line, with the item count and no content.
$read = UR_Abilities_Activity::wrap_execute(
	'list-memberships',
	'read',
	function () {
		return array( 'items' => array( array( 'name' => 'Paid Membership' ), array( 'name' => 'Free' ), array() ) );
	}
);
$result = $read( array( 'page' => 1 ) );
list( $level, $line, $source ) = last_line();
security_assert( 3 === count( $result['items'] ), 'The ability still returns its result untouched' );
security_assert( 1 === logged_count() && 'info' === $level && 'user-registration-ai' === $source, 'A finished read is one info line under the AI source' );
security_assert( 1 === preg_match( '/^AI \[READ\] list-memberships by user 3: success, 3 items, \d+ ms, request [0-9a-f-]{36}$/', $line ), 'The line names the level as a label, then the ability, user, result, item count and time' );
security_assert( false === strpos( $line, 'Paid Membership' ) && false === strpos( $line, 'Free' ), 'What the ability returned is never written' );

// Ids are written, names and other values are not.
$ask = UR_Abilities_Activity::wrap_execute(
	'get-member',
	'read',
	function () {
		return array( 'id' => 42 );
	}
);
$ask(
	array(
		'id'        => 42,
		'member_id' => 7,
		'form_id'   => '9',
		'email'     => 'ana@example.com',
		'name'      => 'Ana Smith',
		'note'      => 'private note',
		'search_id' => 'abc',
	)
);
list( , $line ) = last_line();
security_assert( false !== strpos( $line, 'id:42,member_id:7' ), 'The record ids the AI asked about are written' );
security_assert( false === strpos( $line, 'ana@example.com' ) && false === strpos( $line, 'Ana' ) && false === strpos( $line, 'private note' ), 'Emails, names and other input values are never written' );
security_assert( false === strpos( $line, 'form_id' ) && false === strpos( $line, 'abc' ), 'Only whole-number ids are written' );

// A refused call is recorded with the reason.
$before  = logged_count();
$refuse  = UR_Abilities_Activity::wrap_permission(
	'update-member',
	'write',
	function () {
		return false;
	}
);
$allowed = UR_Abilities_Activity::wrap_permission(
	'list-forms',
	'read',
	function () {
		return true;
	}
);
security_assert( false === $refuse( array( 'id' => 5 ) ) && true === $allowed(), 'The permission result is passed on untouched' );
list( $level, $line ) = last_line();
security_assert( $before + 1 === logged_count(), 'An allowed permission check writes nothing, the run itself is recorded' );
$refuse( array( 'id' => 5 ) );
security_assert( logged_count() === $before + 1, 'Checking the same refusal again in one request does not write another line' );
security_assert( 'warning' === $level && 1 === preg_match( '/^AI \[WRITE\] update-member by user 3: refused, forbidden, id:5, \d+ ms, request [0-9a-f-]{36}$/', $line ), 'A refused call is a warning with the reason' );

$locked = UR_Abilities_Activity::wrap_permission(
	'list-coupons',
	'read',
	function () {
		return new WP_Error( 'ur_ability_plan_required' );
	}
);
$locked();
list( $level, $line ) = last_line();
security_assert( 'warning' === $level && false !== strpos( $line, 'refused, ur_ability_plan_required' ), 'A refusal because of the plan carries its own reason' );

// A mistake the AI can fix is a warning. A real fault is an error.
$fail = UR_Abilities_Activity::wrap_execute(
	'get-order',
	'read',
	function () {
		return new WP_Error( 'ur_not_found', 'No such order.', array( 'status' => 404 ) );
	}
);
$error = $fail( array( 'id' => 8 ) );
list( $level, $line ) = last_line();
security_assert( is_wp_error( $error ) && 'warning' === $level && false !== strpos( $line, 'error, ur_not_found, id:8' ), 'An unknown id is a warning line with its reason, and the error is passed on' );

$fault = UR_Abilities_Activity::wrap_execute(
	'list-orders',
	'read',
	function () {
		return new WP_Error( 'ur_broken', 'Something broke.', array( 'status' => 500 ) );
	}
);
$fault();
list( $level, $line ) = last_line();
security_assert( 'error' === $level && false !== strpos( $line, 'error, ur_broken' ), 'A server fault is an error line' );

$nostatus = UR_Abilities_Activity::wrap_execute(
	'list-orders',
	'read',
	function () {
		return new WP_Error( 'ur_unknown' );
	}
);
$nostatus();
list( $level ) = last_line();
security_assert( 'error' === $level, 'An error with no status counts as a fault, as WordPress answers it with a server error' );

$preview = UR_Abilities_Activity::wrap_execute(
	'cancel-membership',
	'write',
	function () {
		return array(
			'needs_confirmation' => true,
			'preview'            => 'This would cancel Ana.',
		);
	}
);
$preview( array( 'id' => 12 ) );
list( $level, $line ) = last_line();
security_assert( 'info' === $level && false !== strpos( $line, 'AI [WRITE] cancel-membership by user 3: preview, id:12' ), 'A preview is recorded as waiting, and its text is not' );
security_assert( false === strpos( $line, 'Ana' ), 'The preview text is never written' );

$crash = UR_Abilities_Activity::wrap_execute(
	'list-orders',
	'read',
	function () {
		throw new RuntimeException( 'boom' );
	}
);
$thrown = null;
try {
	$crash( array() );
} catch ( RuntimeException $e ) {
	$thrown = $e;
}
list( $level, $line ) = last_line();
security_assert( $thrown && 'boom' === $thrown->getMessage(), 'A crash is passed on as before' );
security_assert( 'error' === $level && false !== strpos( $line, 'error, exception' ), 'A crash is recorded as an error' );

// The entry is handed to the hook without member details.
$row = end( $GLOBALS['actions']['user_registration_ai_activity_logged'] )[0];
security_assert( 3 === $row['user_id'] && 'list-orders' === $row['ability'] && 'error' === $row['outcome'], 'The hook receives the entry' );
security_assert( array( 'user_id', 'app', 'ability', 'level', 'outcome', 'code', 'targets', 'items', 'duration_ms', 'request_id' ) === array_keys( $row ), 'The entry has only the allowed fields' );

// The label tells a read from a change at a glance.
$remove = UR_Abilities_Activity::wrap_execute(
	'delete-member',
	'delete',
	function () {
		return array( 'ok' => true );
	}
);
$remove( array( 'id' => 4 ) );
list( , $line ) = last_line();
security_assert( 0 === strpos( $line, 'AI [DELETE] delete-member by user 3' ), 'A delete is labelled DELETE, next to READ and WRITE' );

// The last call is remembered for the Connect card, even though the log itself follows Enable Log.
$GLOBALS['writes']  = array();
$GLOBALS['options'] = array(
	'user_registration_ai_last_call' => array(
		'time'    => time(),
		'app'     => '',
		'user_id' => 3,
	),
);
$read( array() );
security_assert( array() === $GLOBALS['writes'], 'A second call within a minute from the same app and user does not write again' );
$GLOBALS['options'] = array(
	'user_registration_ai_last_call' => array(
		'time'    => time(),
		'app'     => '',
		'user_id' => 9,
	),
);
$read( array() );
$switched = $GLOBALS['writes']['user_registration_ai_last_call'] ?? array();
security_assert( 3 === ( $switched['user_id'] ?? 0 ), 'A different user within the minute is recorded, so an administrator is not hidden' );
$GLOBALS['options'] = array(
	'user_registration_ai_last_call' => array(
		'time' => time() - 600,
		'app'  => '',
	),
);
$read( array() );
$noted = $GLOBALS['writes']['user_registration_ai_last_call'] ?? array();
security_assert( isset( $noted['time'] ) && time() - $noted['time'] < 5 && '' === $noted['app'], 'An older record is replaced with the time of the new call' );
security_assert( array( 'time', 'app', 'user_id', 'by_password' ) === array_keys( $noted ) && 3 === $noted['user_id'] && false === $noted['by_password'], 'The record holds the time, the app, the user id and whether an application password was used, and no member details' );

// The AI app is the name of the application password. The doubles are declared only now, so the lines above had none.
$no_app_before = false === strpos( $line, '(' );
if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	class WP_Application_Passwords {
		public static function get_user_application_passwords( $user_id ) {
			return array(
				array(
					'uuid' => 'aaa',
					'name' => 'Cursor',
				),
				array(
					'uuid' => 'bbb',
					'name' => 'Claude',
				),
			);
		}
	}
}
if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
	function rest_get_authenticated_app_password() {
		return 'bbb';
	}
}
$read( array() );
list( , $line ) = last_line();
security_assert( false !== strpos( $line, 'by user 3 via Claude: success' ), 'The AI app is named after its application password' );
security_assert( $no_app_before, 'A call that did not come through an application password names no app' );

// The AI lines follow the global Enable Log switch like every other plugin log, so the logger gets no exception.
$logger = security_function( 'includes/class-ur-logger.php', 'log' );
security_assert( false === strpos( $logger, 'user-registration-ai' ) && false !== strpos( $logger, 'user_registration_enable_log' ), 'The logger holds back the AI source while Enable Log is off' );
security_assert( 'user-registration-ai' === UR_Abilities_Activity::SOURCE, 'Every AI line is written under the AI source' );

// One id follows a request through the log, the preview and an error.
$tagged = UR_Abilities_Activity::tag_error( new WP_Error( 'ur_abilities_forbidden', 'No', array( 'status' => 403 ) ) );
security_assert( 403 === $tagged->get_error_data()['status'] && UR_Abilities_Activity::request_id() === $tagged->get_error_data()['request_id'], 'An error keeps its status and gains the request id' );
security_assert( 'fine' === UR_Abilities_Activity::tag_error( 'fine' ), 'A result that is not an error is left alone' );
security_assert( UR_Abilities_Activity::request_id() === UR_Abilities_Activity::request_id() && 1 === preg_match( '/^[0-9a-f-]{36}$/', UR_Abilities_Activity::request_id() ), 'The id stays the same for the whole request' );
