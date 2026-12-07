<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test file shares the bootstrap doubles.
/**
 * Regression: form payments are listed by the same code as the Payment History screen, behind the same permission as the
 * membership payments, and only read.
 *
 * Reads the source, so changing one of these fails here. No live site or database is used.
 *
 * @package UserRegistration/Tests
 */

require __DIR__ . '/bootstrap.php';

$root      = dirname( __DIR__, 2 ) . '/modules/payment-history/';
$abilities = file_get_contents( $root . 'Abilities.php' );
$orders    = file_get_contents( $root . 'Orders.php' );
$table     = file_get_contents( $root . 'Admin/OrdersListTable.php' );

// One query for the screen and the abilities.
security_assert( 1 === substr_count( $orders, 'public static function get_form_payments( $args )' ) && false !== strpos( $orders, "'ur_payment_invoices'" ), 'The form payments query lives in one shared method' );
security_assert( false !== strpos( $table, 'Orders::get_form_payments( $args )' ) && false === strpos( $table, "'ur_payment_invoices'" ), 'The Payment History screen reads its form payments through that method' );
security_assert( 2 === preg_match_all( '/\$payments\s*=\s*Orders::get_form_payments\(/', $abilities ), 'Both abilities read through that method and keep no query of their own' );
security_assert( false === strpos( $abilities, 'WP_User_Query' ) && false === strpos( $abilities, 'get_user_meta' ), 'The abilities do not repeat the screen query' );

// Added to the Payments area, behind the same permission as the membership payments, and read only.
security_assert( false !== strpos( $orders, "add_filter( 'user_registration_ability_areas', array( Abilities::class, 'add_abilities' ) )" ), 'The Payment History module adds the abilities to the Payments area' );
security_assert( 2 === substr_count( $abilities, "'permission'  => array( 'UR_Abilities', 'members_permission' )" ), 'Both abilities need the same permission as the membership payments' );
security_assert( false === strpos( $abilities, "'level'" ) && false === strpos( $abilities, "'confirm'" ) && false === strpos( $abilities, 'update_user_meta' ) && false === strpos( $abilities, 'delete_user_meta' ), 'Neither ability can change anything' );
security_assert( false !== strpos( $abilities, "! isset( \$areas['payments']['abilities'] )" ), 'Nothing is added where there is no Payments area' );
