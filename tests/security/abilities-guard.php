<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test double shares this file.
/**
 * Regression: roles, payment gateways and protected users are each refused by one central guard that every ability uses.
 *
 * Runs the real `UR_Abilities_Guard` and `UR_Abilities_Error` classes with small stand-ins for WordPress, then reads the
 * ability source to prove that each place that gives a role, changes a module or touches a member goes through the guard.
 * Taking the guard out of one of them fails here. No live site or database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/abilities-bootstrap.php';

class WP_User {
	public $ID;
	public $admin;

	public function __construct( $id, $admin ) {
		$this->ID    = $id;
		$this->admin = $admin;
	}
}

class UR_Admin_User_Manager {
	private $user;

	public function __construct( $user ) {
		$this->user = $user;
	}

	public function can_be_deleted() {
		return 1 !== $this->user->ID;
	}

	public function can_status_be_changed_by( $actor ) {
		return $actor !== $this->user->ID && ! $this->user->admin;
	}
}

class Stub_Role {
	private $manage;

	public function __construct( $manage ) {
		$this->manage = $manage;
	}

	public function has_cap( $cap ) {
		return $this->manage && 'manage_options' === $cap;
	}
}

$filters = array();
function add_filter( $name, $callback ) {
	$GLOBALS['filters'][ $name ][] = $callback;
}
function apply_filters( $name, $value ) {
	foreach ( $GLOBALS['filters'][ $name ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function get_role( $role ) {
	$roles = array(
		'subscriber'    => new Stub_Role( false ),
		'editor'        => new Stub_Role( false ),
		'administrator' => new Stub_Role( true ),
	);
	return $roles[ $role ] ?? null;
}
function ur_registration_role_is_privileged( $role ) {
	$wp_role = get_role( $role );
	return ! $wp_role || $wp_role->has_cap( 'manage_options' );
}
function user_can( $user, $cap ) {
	return $user->admin && 'manage_options' === $cap;
}
function get_current_user_id() {
	return 7;
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

// Roles: a role with admin-level rights, or one that does not exist, is never given.
security_assert( UR_Abilities_Guard::role_allowed( 'subscriber' ) && UR_Abilities_Guard::role_allowed( 'editor' ), 'An ordinary role may be given' );
security_assert( ! UR_Abilities_Guard::role_allowed( 'administrator' ) && ! UR_Abilities_Guard::role_allowed( 'ghost' ), 'An admin role and a role that does not exist are refused' );
security_assert( true === UR_Abilities_Guard::assert_role_allowed( 'subscriber' ), 'The assert passes for an ordinary role' );
$refused = UR_Abilities_Guard::assert_role_allowed( 'administrator' );
security_assert( is_wp_error( $refused ) && 'ur_abilities_role_not_allowed' === $refused->get_error_code() && 403 === $refused->status(), 'The assert refuses an admin role with a 403 and its own code' );
security_assert( UR_Abilities_Guard::role_allowed( 'editor', 'block_login' ) && ! UR_Abilities_Guard::role_allowed( 'administrator', 'block_login' ), 'Keeping a role out of the dashboard is only refused for a role that runs the site' );

// Payment gateways: a list of slugs, not a pattern, and an addon can add its own.
foreach ( array( 'payments', 'user-registration-payments', 'user-registration-stripe', 'user-registration-membership-stripe-v3', 'user-registration-paypal', 'user-registration-paypal-addon', 'user-registration-authorize-net', 'user-registration-mollie' ) as $gateway ) {
	$blocked = UR_Abilities_Guard::assert_module_changeable( $gateway );
	security_assert( is_wp_error( $blocked ) && 'ur_abilities_module_protected' === $blocked->get_error_code() && 403 === $blocked->status(), $gateway . ' is never changed by AI' );
}
security_assert( true === UR_Abilities_Guard::assert_module_changeable( 'user-registration-file-upload' ) && true === UR_Abilities_Guard::assert_module_changeable( 'user-registration-payment-history' ), 'Another module or addon may be changed' );
add_filter(
	'user_registration_ability_protected_modules',
	function ( $slugs ) {
		$slugs[] = 'user-registration-razorpay';
		return $slugs;
	}
);
security_assert( is_wp_error( UR_Abilities_Guard::assert_module_changeable( 'user-registration-razorpay' ) ), 'An addon adds its own gateway to the list' );

// Protected users: not yourself and not an administrator.
$member = new WP_User( 20, false );
$admin  = new WP_User( 21, true );
$self   = new WP_User( 7, false );
security_assert( true === UR_Abilities_Guard::assert_not_protected_user( $member, 'status' ) && true === UR_Abilities_Guard::assert_not_protected_user( $member, 'delete' ), 'An ordinary member can be changed and deleted' );
security_assert( is_wp_error( UR_Abilities_Guard::assert_not_protected_user( $admin, 'status' ) ) && is_wp_error( UR_Abilities_Guard::assert_not_protected_user( $admin, 'delete' ) ), 'An administrator is neither approved, denied nor deleted' );
security_assert( is_wp_error( UR_Abilities_Guard::assert_not_protected_user( $self, 'status' ) ), 'The account the AI works as cannot have its status changed' );
security_assert( 403 === UR_Abilities_Guard::assert_not_protected_user( $admin, 'delete' )->status(), 'A protected member answers 403' );

// Every ability goes through the guard: taking it out of a place fails here.
$data = file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-data.php' );
security_assert( false !== strpos( $data, 'UR_Abilities_Guard::assert_role_allowed( $values[' . chr( 39 ) . 'role' . chr( 39 ) . '] )' ), 'A plan role goes through the guard' );
security_assert( false !== strpos( $data, 'UR_Abilities_Guard::assert_module_changeable( $entry[' . chr( 39 ) . 'slug' . chr( 39 ) . '] )' ), 'Turning a module on or off goes through the guard' );
security_assert( false !== strpos( $data, "assert_not_protected_user( \$users[0], 'status' )" ) && false !== strpos( $data, "assert_not_protected_user( \$users[0], 'delete' )" ), 'Approving, denying and deleting a member go through the guard' );
security_assert( 2 === substr_count( $data, 'UR_Abilities_Guard::role_allowed(' ), 'The roles a setting may list, and the roles it checks, go through the guard' );
security_assert( false === strpos( $data, 'ur_registration_role_is_privileged' ) && false === strpos( $data, 'PROTECTED_MODULES' ) && false === strpos( $data, 'mollie|' ), 'The data class keeps no guard of its own' );
