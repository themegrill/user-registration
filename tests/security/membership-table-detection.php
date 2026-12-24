<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated test with a database double.
/**
 * Missing-table detection: existing membership tables must never read as missing.
 *
 * @package UserRegistration/Tests
 */

// phpcs:disable Squiz.Commenting, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.WP.GlobalVariablesOverride.Prohibited

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__, 2 ) . '/modules/membership/includes/TableList.php';
require dirname( __DIR__, 2 ) . '/modules/membership/includes/Admin/Database/Database.php';

use WPEverest\URMembership\Admin\Database\Database;

define( 'MINUTE_IN_SECONDS', 60 );

function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false;
}
function set_transient( $key, $value ) {
	$GLOBALS['transients'][ $key ] = $value;
}
function delete_transient( $key ) {
	unset( $GLOBALS['transients'][ $key ] );
}

/** Behaves like MySQL with lower_case_table_names=1: LIKE ignores case and names come back lowercase. */
class TableDetectionWpdb {
	public $prefix = 'wp_';
	public $tables = array();

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( $query, $value ) {
		return $value;
	}
	public function query( $sql ) {}
	public function get_var( $pattern ) {
		preg_match_all( '/\\\\(.)|(.)/s', $pattern, $parts, PREG_SET_ORDER );
		$regex = '';
		foreach ( $parts as $part ) {
			if ( isset( $part[2] ) ) {
				$regex .= '_' === $part[2] ? '.' : ( '%' === $part[2] ? '.*' : preg_quote( $part[2], '/' ) );
			} else {
				$regex .= preg_quote( $part[1], '/' );
			}
		}
		foreach ( $this->tables as $table ) {
			if ( preg_match( '/^' . $regex . '$/i', $table ) ) {
				return strtolower( $table );
			}
		}
		return null;
	}
}

$all_tables = static function ( $prefix ) {
	return array(
		$prefix . 'ur_membership_subscription_events',
		$prefix . 'ur_membership_ordermeta',
		$prefix . 'ur_membership_orders',
		$prefix . 'ur_membership_subscriptions',
	);
};
$scenario   = static function ( $prefix, array $tables ) {
	$GLOBALS['wpdb']         = new TableDetectionWpdb();
	$GLOBALS['wpdb']->prefix = $prefix;
	$GLOBALS['wpdb']->tables = $tables;
	$GLOBALS['transients']   = array();
};

$scenario( 'WPx_', $all_tables( 'wpx_' ) );
security_assert( Database::tables_exist(), 'A capitalised prefix must not report existing tables as missing.' );
security_assert( Database::tables_available(), 'A capitalised prefix must not disable membership pages.' );

$scenario( 'wp_', array_merge( array( 'wpXur_membership_orders' ), $all_tables( 'wp_' ) ) );
security_assert( Database::tables_exist(), 'A look-alike table must not hide the real one from the repair check.' );
security_assert( Database::tables_available(), 'A look-alike table must not hide the real one from front-end pages.' );

$scenario( 'wp_', array( 'wpXur_membership_orders' ) );
security_assert( ! Database::tables_exist(), 'A look-alike table must not stand in for a missing one.' );

$scenario( 'wp_', array_diff( $all_tables( 'wp_' ), array( 'wp_ur_membership_orders' ) ) );
security_assert( ! Database::tables_available(), 'A missing orders table must be reported.' );
security_assert( Database::tables_available( array( 'subscriptions_table' ) ), 'Callers only fail for the tables they ask about.' );

$scenario( 'wp_', array_diff( $all_tables( 'wp_' ), array( 'wp_ur_membership_subscription_events' ) ) );
security_assert( Database::tables_available(), 'A missing events table alone must not disable membership pages.' );
security_assert( ! Database::tables_exist(), 'The repair check still covers the events table.' );

$scenario( 'wp_', array() );
security_assert( ! Database::tables_available(), 'Missing tables must be reported.' );
$GLOBALS['wpdb']->tables = $all_tables( 'wp_' );
security_assert( ! Database::tables_available(), 'The result is cached between requests.' );
Database::drop_tables();
security_assert( Database::tables_available(), 'Dropping or creating tables must clear the cached result.' );
