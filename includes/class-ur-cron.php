<?php
/**
 * UR Cron
 * UR
 *
 * @package     UR
 * @subpackage  Classes/Cron
 * @since 2.3.2
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * UR_Cron Class
 *
 * This class handles scheduled events
 *
 * @since 2.3.2
 */
class UR_Cron {


	/**
	 * Init WordPress hook
	 *
	 * @since 2.3.2
	 * @see UR_Cron::weekly_events()
	 */
	public function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- The interval is 15 days; the sniff cannot read it from the callback.
		add_action( 'init', array( $this, 'schedule_events' ) );
	}

	/**
	 * Registers new cron schedules
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 * @since 2.3.2
	 */
	public function add_schedules( $schedules = array() ) {
		/*Adds once in biweekly to the existing schedules*/
		$schedules['biweekly'] = array(
			'interval' => ( DAY_IN_SECONDS * 15 ),
			'display'  => __( 'Every 15 days', 'user-registration' ),
		);

		return $schedules;
	}

	/**
	 * Schedules our events
	 *
	 * @return void
	 * @since 2.3.2
	 */
	public function schedule_events() {
		$this->usage_cron();
	}

	/**
	 * Schedule biweekly events
	 *
	 * @return void
	 * @since 2.3.2
	 */
	private function usage_cron() {
		if ( ! wp_next_scheduled( 'user_registration_usage_stats_scheduled_events' ) && ur_option_checked( 'user_registration_allow_usage_tracking', false ) ) {
			wp_schedule_event( time(), 'biweekly', 'user_registration_usage_stats_scheduled_events' );
		}

		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_daily_membership_renewal_check' ) && ur_check_module_activation( 'membership' ) && ur_option_checked( 'user_registration_membership_enable_renewal_reminder_user_email', true ) ) {
			wp_schedule_event( time(), 'daily', 'urm_daily_membership_renewal_check' );
		}
		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_daily_membership_expiring_soon_check' ) && ur_check_module_activation( 'membership' ) && ur_option_checked( 'user_registration_membership_enable_expiring_soon_user_email', true ) ) {
			wp_schedule_event( time(), 'daily', 'urm_daily_membership_expiring_soon_check' );
		}
		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_daily_membership_ended_check' ) && ur_check_module_activation( 'membership' ) && ur_option_checked( 'user_registration_membership_enable_membership_ended_user_email', true ) ) {
			wp_schedule_event( time(), 'daily', 'urm_daily_membership_ended_check' );
		}
		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_run_delayed_subscription' ) ) {
			wp_schedule_event( time(), 'daily', 'urm_run_delayed_subscription' );
		}
		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_daily_membership_expiration_check' ) ) {
			wp_schedule_event( time(), 'daily', 'urm_daily_membership_expiration_check' );
		}
		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_daily_payment_retry_check' ) ) {
			wp_schedule_event( time(), 'daily', 'urm_daily_payment_retry_check' );
		}

		if ( UR_PRO_ACTIVE && ! wp_next_scheduled( 'urm_missed_payment_events_check' ) ) {
			wp_schedule_event( time(), 'hourly', 'urm_missed_payment_events_check' );
		}

		// Not limited to Pro: a paid PayPal checkout must also finish on a free site that PayPal's webhook does not reach.
		if ( ! wp_next_scheduled( 'urm_paypal_held_checkout_check' ) && ur_check_module_activation( 'membership' ) ) {
			wp_schedule_event( time(), 'hourly', 'urm_paypal_held_checkout_check' );
		}

	}

}

$user_registration_cron = new UR_Cron();
