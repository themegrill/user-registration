<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: membership registration data is saved without credentials, and data saved by earlier versions is
 * cleaned once per site whatever version number that site has stored.
 *
 * Runs the real save, queue and cleanup code; no live site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.PHP.Eval.Discouraged, Universal.Files.SeparateFunctionsFromOO.Mixed, Squiz.Commenting.ClassComment.WrongStyle, Squiz.Commenting.FunctionComment.WrongStyle, Generic.CodeAnalysis.UnusedFunctionParameter.Found, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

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

// 3. The cleanup of rows saved earlier, run by the real callback over more rows than one batch holds.
function maybe_unserialize( $value ) {
	return 0 === strpos( $value, 'a:' ) ? unserialize( $value ) : $value;
}
function update_metadata_by_mid( $type, $id, $value ) {
	$GLOBALS['wpdb']->rows[ $id ] = serialize( $value );
	$GLOBALS['wpdb']->writes[]    = $id;
}
class SecretsDb {
	public $usermeta = 'wp_usermeta';
	public $rows     = array();
	public $writes   = array();
	public $largest  = 0;
	public $sql      = '';
	public function prepare( $sql, $last_id, $limit ) {
		$this->sql = $sql;
		return array( $last_id, $limit );
	}
	public function get_results( $query ) {
		list( $last_id, $limit ) = $query;
		$found                   = array();
		foreach ( $this->rows as $id => $value ) {
			if ( $id > $last_id && count( $found ) < $limit ) {
				$found[] = (object) array(
					'umeta_id'   => (string) $id,
					'meta_value' => $value,
				);
			}
		}
		$this->largest = max( $this->largest, count( $found ) );
		return $found;
	}
}
const SECRETS_ROWS = 450;
$wpdb              = new SecretsDb();
$GLOBALS['wpdb']   = $wpdb;
for ( $i = 1; $i <= SECRETS_ROWS; $i++ ) {
	$wpdb->rows[ $i ] = serialize( $payload );
}
$form_data['note']              = secrets_field( 'text', 'C:\\temp' );
$wpdb->rows[ SECRETS_ROWS + 1 ] = serialize(
	array(
		'form_data' => $form_data,
		'form_id'   => 5,
	)
);
$wpdb->rows[ SECRETS_ROWS + 2 ] = serialize( array( 'username' => 'already-clean' ) );
$wpdb->rows[ SECRETS_ROWS + 3 ] = 'not-an-array';

eval( security_function( 'includes/functions-ur-update.php', 'ur_update_clear_stored_registration_secrets' ) );
ur_update_clear_stored_registration_secrets();

security_assert( false === strpos( implode( '', $wpdb->rows ), 'example-pass' ) && false === strpos( implode( '', $wpdb->rows ), 'card_number' ), 'No row in any batch keeps a credential' );
security_assert( false !== strpos( $wpdb->sql, "'ur_membership_registration_data', 'ur_deferred_after_register_args'" ), 'The cleanup reads both kinds of saved data' );
security_assert( $wpdb->largest < SECRETS_ROWS, 'Rows are read in batches' );
$row = unserialize( $wpdb->rows[ SECRETS_ROWS + 1 ] );
security_assert( array( 'user_email', 'membership_field_1', 'note' ) === array_keys( $row['form_data'] ) && 5 === $row['form_id'] && 'C:\\temp' === $row['form_data']['note']->value, 'The other saved form fields are kept as they were' );
security_assert( range( 1, SECRETS_ROWS + 1 ) === $wpdb->writes, 'Rows with nothing to remove are not written' );
ur_update_clear_stored_registration_secrets();
security_assert( SECRETS_ROWS + 1 === count( $wpdb->writes ), 'A second run writes nothing' );

// 4. The cleanup is queued once per site by a flag, not by the stored version.
function add_option( $key, $value ) {
	$GLOBALS['options'][ $key ] = $value;
}
class SecretsUpdater {
	private $data = array();
	public function push_to_queue( $callback ) {
		$this->data[] = $callback;
		return $this;
	}
	public function save() {
		$GLOBALS['queued'][] = $this->data;
		return $this;
	}
	public function dispatch() {}
}
eval(
	'class SecretsInstallRunner {
		public static $background_updater;
		public static function init_background_updater() { self::$background_updater = new SecretsUpdater(); }
		public static ' . security_function( 'includes/class-ur-install.php', 'maybe_queue_registration_secrets_cleanup' ) . '
	}'
);
foreach ( array( '5.3.4', '5.3.5', '6.3.5' ) as $stored_version ) {
	$GLOBALS['queued']  = array();
	$GLOBALS['options'] = array( 'user_registration_db_version' => $stored_version );
	SecretsInstallRunner::maybe_queue_registration_secrets_cleanup();
	SecretsInstallRunner::maybe_queue_registration_secrets_cleanup();
	security_assert( array( array( 'ur_update_clear_stored_registration_secrets' ) ) === $GLOBALS['queued'], 'A site on ' . $stored_version . ' queues the cleanup exactly once' );
}
security_assert( false !== strpos( security_function( 'includes/class-ur-install.php', 'maybe_run_migrations' ), 'self::maybe_queue_registration_secrets_cleanup()' ), 'An update queues the cleanup in the migration step it really runs' );
