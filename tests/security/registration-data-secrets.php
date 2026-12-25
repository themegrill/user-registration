<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: membership registration data is saved without credentials, and data saved by earlier versions is
 * cleaned once per site, whatever version that site has stored and however often the cleanup is interrupted.
 *
 * Runs the real save, queue and cleanup code; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, Universal.Files.SeparateFunctionsFromOO.Mixed, Squiz.Commenting.ClassComment.WrongStyle, Squiz.Commenting.FunctionComment.WrongStyle, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

require __DIR__ . '/bootstrap.php';
eval( security_function( 'includes/Functions/CoreFunctions.php', 'ur_membership_strip_registration_secrets' ) );

function secrets_field( $key, $value ) {
	return (object) array(
		'field_name'   => $key,
		'value'        => $value,
		'extra_params' => array( 'field_key' => $key ),
	);
}

// 1. The registration payload.
$payload = array(
	'username'         => 'member',
	'email'            => 'member@example.com',
	'membership'       => 12,
	'order_id'         => 34,
	'password'         => 'example-pass',
	'ur_authorize_net' => array( 'card_number' => '0000' ),
);
security_assert( array( 'username', 'email', 'membership', 'order_id' ) === array_keys( ur_membership_strip_registration_secrets( $payload ) ), 'The payload keeps every field the replay needs and no credentials' );

$source = file_get_contents( dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin.php' );
security_assert( false !== strpos( $source, "'ur_membership_registration_data', ur_membership_strip_registration_secrets( \$data )" ), 'Registration saves the stripped payload' );

// 2. The form data held back for a paid plan, saved by the real method.
class MembershipRepository {
	public function get_single_membership_by_ID( $id ) {
		return array( 'meta_value' => '{"type":"paid"}' );
	}
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['saved'][ $key ] = $value;
}
eval( 'class SecretsAdminRunner { public ' . security_function( 'modules/membership/includes/Admin.php', 'set_payment_process_for_membership' ) . ' }' );

$form_data = array(
	'user_email'            => secrets_field( 'user_email', 'member@example.com' ),
	'user_pass'             => secrets_field( 'user_pass', 'example-pass' ),
	'user_confirm_password' => secrets_field( 'user_confirm_password', 'example-pass' ),
	'membership_field_1'    => secrets_field( 'membership', '12' ),
);
$result    = ( new SecretsAdminRunner() )->set_payment_process_for_membership( array(), $form_data, 5, 7 );
$saved     = $GLOBALS['saved']['ur_deferred_after_register_args'];
security_assert( true === $result['payment_process'] && 5 === $saved['form_id'], 'A paid plan still holds back the registration hook and saves its arguments' );
security_assert( array( 'user_email', 'membership_field_1' ) === array_keys( $saved['form_data'] ), 'The saved form data has neither password field and keeps the rest' );
security_assert( 'example-pass' === $form_data['user_pass']->value && 4 === count( $form_data ), 'The form data of the running request is unchanged' );

// 3. The one-time cleanup of rows saved earlier, over more rows than one batch holds.
function maybe_unserialize( $value ) {
	try {
		return 0 === strpos( $value, 'a:' ) ? unserialize( $value ) : $value;
	} catch ( ErrorException $e ) {
		return false; // Core silences this notice.
	}
}
function update_metadata_by_mid( $type, $id, $value ) {
	$db = $GLOBALS['wpdb'];
	security_user_table( $type );
	if ( count( $db->writes ) === $db->stop_after ) {
		throw new RuntimeException( 'Request cut off' );
	}
	if ( $id === $db->vanishing_row ) {
		unset( $db->rows[ $id ] );
	}
	$db->last_error = $id === $db->locked_row ? 'Write failed' : '';
	if ( '' !== $db->last_error || ! isset( $db->rows[ $id ] ) ) {
		return false;
	}
	$db->rows[ $id ] = serialize( $value );
	$db->writes[]    = $id;
	return true;
}
function delete_metadata_by_mid( $type, $id ) {
	security_user_table( $type );
	unset( $GLOBALS['wpdb']->rows[ $id ] );
	return true;
}
function security_user_table( $type ) {
	if ( 'user' !== $type ) {
		throw new LogicException( 'The cleanup changed another meta table' );
	}
}
class SecretsDb {
	public $usermeta      = 'wp_usermeta';
	public $rows          = array();
	public $writes        = array();
	public $reads         = 0;
	public $sql           = '';
	public $last_error    = '';
	public $stop_after    = -1;
	public $locked_row    = 0;
	public $failed_read   = 0;
	public $vanishing_row = 0;
	public function prepare( $sql, $last_id, $limit ) {
		$this->sql = $sql;
		return array( $last_id, $limit );
	}
	public function get_results( $query ) {
		list( $last_id, $limit ) = $query;
		$found                   = array();
		++$this->reads;
		// Like core, a failed query returns an empty array and only last_error tells it from "no rows".
		$this->last_error = $this->reads === $this->failed_read ? 'Read failed' : '';
		if ( '' !== $this->last_error ) {
			return $found;
		}
		foreach ( $this->rows as $id => $value ) {
			if ( $id > $last_id && count( $found ) < $limit ) {
				$found[] = (object) array(
					'umeta_id'   => (string) $id,
					'meta_value' => $value,
				);
			}
		}
		return $found;
	}
}
eval(
	'namespace SecretsRun;
	function microtime() { return $GLOBALS["clock"] += $GLOBALS["seconds_per_batch"]; }
	class UR_Install {
		public static function maybe_run_migrations() { ++$GLOBALS["migrations"]; }
		public static ' . security_function( 'includes/class-ur-install.php', 'maybe_clear_stored_registration_secrets' ) . '
		private static ' . security_function( 'includes/class-ur-install.php', 'clear_stored_registration_row' ) . '
	}
	class SecretsAdminPage { public ' . security_function( 'includes/admin/class-ur-admin.php', 'run_migration_script' ) . ' }'
);

const CLEARED = 'user_registration_stored_secrets_cleared';

/** One wp-admin request through the real entry point; false when the request was cut off. */
function secrets_admin_request() {
	try {
		( new SecretsRun\SecretsAdminPage() )->run_migration_script();
		return true;
	} catch ( RuntimeException $e ) {
		return false;
	} finally {
		$GLOBALS['options'] = array_merge( $GLOBALS['options'], $GLOBALS['writes'] );
	}
}
function secrets_dirty_rows() {
	return count( preg_grep( '/example-pass|card_number/', $GLOBALS['wpdb']->rows ) );
}
function secrets_site( array $rows ) {
	$GLOBALS['wpdb']              = new SecretsDb();
	$GLOBALS['wpdb']->rows        = $rows;
	$GLOBALS['migrations']        = 0;
	$GLOBALS['clock']             = 0;
	$GLOBALS['seconds_per_batch'] = 0;
	$GLOBALS['writes']            = array();
	// The version is already current, as install() leaves it before anything after it can be cut off.
	$GLOBALS['options'] = array( 'user_registration_version' => UR_VERSION );
	return $GLOBALS['wpdb'];
}

// A version higher than any free one, as Pro saves it in the same option.
define( 'UR_VERSION', '6.3.5' );
$form_data['note'] = secrets_field( 'text', 'C:\\temp' );

$total = 1201;
$rows  = array_fill( 1, $total - 1, serialize( $payload ) );
$rows += array(
	$total     => serialize(
		array(
			'form_data' => $form_data,
			'form_id'   => 5,
		)
	),
	$total + 1 => serialize( array( 'username' => 'already-clean' ) ),
	$total + 2 => 'example-pass',
);

$wpdb            = secrets_site( $rows );
$dirty           = secrets_dirty_rows();
$GLOBALS['caps'] = array();
secrets_admin_request();
security_assert( 0 === $wpdb->reads, 'Only an administrator request runs the cleanup' );

$GLOBALS['caps'] = array( 'manage_options' );
secrets_admin_request();
security_assert( 0 === $GLOBALS['migrations'] && UR_VERSION === get_option( CLEARED ), 'The cleanup runs and finishes on a site whose stored version is already current' );
security_assert( false !== strpos( $wpdb->sql, "'ur_membership_registration_data', 'ur_deferred_after_register_args'" ), 'The cleanup reads both kinds of saved data' );
security_assert( false !== strpos( $wpdb->sql, 'umeta_id > %d ORDER BY umeta_id ASC LIMIT %d' ), 'Each batch starts after the last row of the one before' );
security_assert( 0 === secrets_dirty_rows(), 'No row in any batch keeps a credential' );
security_assert( $wpdb->reads > 2, 'Rows are read in batches' );
security_assert( range( 1, $total ) === $wpdb->writes, 'Rows with nothing to remove are not written' );
$row = unserialize( $wpdb->rows[ $total ] );
security_assert( array( 'user_email', 'membership_field_1', 'note' ) === array_keys( $row['form_data'] ) && 5 === $row['form_id'] && 'C:\\temp' === $row['form_data']['note']->value, 'The other saved form fields are kept as they were' );

$reads = $wpdb->reads;
secrets_admin_request();
security_assert( $reads === $wpdb->reads, 'A finished cleanup does not run again on the same version' );

// Rows an older free or Pro copy saved in between, seen by the next version change.
$wpdb->rows[ $total + 3 ]      = serialize( $payload );
$GLOBALS['options'][ CLEARED ] = '6.3.4';
secrets_admin_request();
security_assert( 0 === secrets_dirty_rows() && UR_VERSION === get_option( CLEARED ), 'Another version checks the rows again' );

// 4. A cleanup that did not finish is not recorded as finished, and the next request completes it.
$wpdb             = secrets_site( $rows );
$wpdb->stop_after = 700;
security_assert( false === secrets_admin_request() && secrets_dirty_rows() === $dirty - 700 && false === get_option( CLEARED ), 'A request cut off part way leaves the cleanup open' );
$wpdb->stop_after = -1;
secrets_admin_request();
security_assert( 0 === secrets_dirty_rows() && count( $wpdb->writes ) === $total && UR_VERSION === get_option( CLEARED ), 'The next request cleans only the remaining rows and finishes' );

$wpdb              = secrets_site( $rows );
$wpdb->failed_read = 2;
secrets_admin_request();
security_assert( secrets_dirty_rows() === $dirty - 500 && false === get_option( CLEARED ), 'A failed read is not taken for the end of the rows' );
secrets_admin_request();
security_assert( 0 === secrets_dirty_rows() && UR_VERSION === get_option( CLEARED ), 'The cleanup finishes once the rows can be read' );

$wpdb             = secrets_site( $rows );
$wpdb->locked_row = 3;
secrets_admin_request();
security_assert( 1 === secrets_dirty_rows() && false === get_option( CLEARED ), 'A row that could not be written keeps the cleanup open without holding back the others' );
$wpdb->locked_row = 0;
secrets_admin_request();
security_assert( 0 === secrets_dirty_rows() && UR_VERSION === get_option( CLEARED ), 'The cleanup finishes once that row can be written' );

$wpdb                         = secrets_site( $rows );
$GLOBALS['seconds_per_batch'] = 6;
secrets_admin_request();
security_assert( secrets_dirty_rows() === $dirty - 1000 && false === get_option( CLEARED ), 'A run that takes too long stops between batches and stays open' );
$GLOBALS['seconds_per_batch'] = 0;
secrets_admin_request();
security_assert( 0 === secrets_dirty_rows() && UR_VERSION === get_option( CLEARED ), 'The next request cleans the rows that were left' );

// 5. Rows that cannot be cleaned in place.
$wpdb = secrets_site( array( 1 => str_replace( 's:12:"example-pass"', 's:99:"example-pass"', serialize( $payload ) ) ) );
secrets_admin_request();
security_assert( array() === $wpdb->rows && UR_VERSION === get_option( CLEARED ), 'A row with broken serialized data is removed, because its text still holds the credentials' );

$wpdb                = secrets_site( $rows );
$wpdb->vanishing_row = 3;
secrets_admin_request();
security_assert( ! isset( $wpdb->rows[3] ) && 0 === secrets_dirty_rows() && UR_VERSION === get_option( CLEARED ), 'A row deleted while the cleanup runs does not keep it open or come back' );
