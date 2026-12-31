<?php
/**
 * MembersSubscriptionRepository.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Repositories;

use WPEverest\URMembership\Admin\Interfaces\MembersSubscriptionInterface;
use WPEverest\URMembership\TableList;

/**
 * MembersSubscriptionRepository class.
 */
class MembersSubscriptionRepository extends BaseRepository implements MembersSubscriptionInterface {
	/**
	 * Table.
	 *
	 * @var mixed
	 */
	protected $table;

	/**
	 * Users table.
	 *
	 * @var mixed
	 */
	protected $users_table;

	/**
	 * Posts table.
	 *
	 * @var mixed
	 */
	protected $posts_table;

	/**
	 * Posts meta table.
	 *
	 * @var mixed
	 */
	protected $posts_meta_table;

	/**
	 * Orders table.
	 *
	 * @var mixed
	 */
	protected $orders_table;

	/**
	 * Constructor of this class
	 */
	public function __construct() {
		$this->table            = TableList::subscriptions_table();
		$this->users_table      = TableList::users_table();
		$this->posts_table      = TableList::posts_table();
		$this->posts_meta_table = TableList::posts_meta_table();
		$this->orders_table     = TableList::orders_table();
	}

	/**
	 * Delete a subscription with its orders and events, which the schema no longer cascades.
	 *
	 * @param int $id Subscription ID.
	 * @return bool|int|\mysqli_result|null False when a dependent row could not be deleted, in which case the subscription is kept.
	 */
	public function delete( $id ) {
		return ( new SubscriptionRepository() )->delete( $id );
	}

	/**
	 * Activate subscriptions that were left 'pending' even though their order is 'completed'.
	 *
	 * The real-time payment confirmation can mark an order completed without flipping the linked
	 * subscription to active, and the event-window backfill skips orders that are already
	 * completed — leaving such subscriptions stranded as 'pending' forever. A completed order is
	 * proof of payment, so this heals them. Gateway-agnostic; runs off local data only.
	 *
	 * @return int Number of subscriptions activated.
	 */
	public function activate_pending_with_completed_orders() {
		// Only activate subscriptions whose start date has already arrived, so a future-dated /
		// scheduled subscription is never activated early. A completed order with a non-future
		// start date that is still pending is an anomaly left by a partial confirmation.
		$updated = $this->wpdb()->query(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
			"UPDATE $this->table s
			 JOIN $this->orders_table o ON o.subscription_id = s.ID AND o.status = 'completed'
			 SET s.status = 'active'
			 WHERE s.status = 'pending'
			   AND s.start_date IS NOT NULL
			   AND s.start_date <= NOW()"
			// phpcs:enable
		);

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Get members subscription by their ID
	 *
	 * @param mixed $member_id Member id.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_member_subscription( $member_id ) {
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wums.* FROM $this->users_table wpu
		         JOIN $this->table wums ON wpu.ID = wums.user_id
		         WHERE wpu.ID = %d",
				// phpcs:enable
				$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	// TODO - Handle Multiple ( Remove after multiple memberships merge ).
	/**
	 * Get members subscription by their ID
	 *
	 * @param mixed $member_id Member id.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_member_subscriptions( $member_id ) {
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wums.* FROM $this->users_table wpu
		         JOIN $this->table wums ON wpu.ID = wums.user_id
		         WHERE wpu.ID = %d",
				// phpcs:enable
				$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Get members subscription by their subscription ID
	 *
	 * @param mixed $subscription_id Subscription id.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_subscription_data_by_subscription_id( $subscription_id ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT * FROM $this->table WHERE ID = %d",
				// phpcs:enable
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Update a row only if it still carries the PayPal subscription ID the caller last read.
	 *
	 * Guards a webhook/backfill write against the row having switched to a different PayPal
	 * subscription (e.g. an upgrade) between the caller's read and this write.
	 *
	 * @param int    $id                       Row ID.
	 * @param array  $data                     Columns to update.
	 * @param string $expected_subscription_id PayPal subscription ID the row must still carry.
	 *
	 * @return int|false Rows affected (0 means the row had already moved on), false on DB error.
	 */
	public function update_if_subscription_id_matches( $id, $data, $expected_subscription_id ) {
		return $this->wpdb()->update(
			$this->table,
			$data,
			array(
				'ID'              => $id,
				'subscription_id' => $expected_subscription_id,
			)
		);
	}

	/**
	 * Update a row only if it still has the status the caller last read.
	 *
	 * @since x.x.x
	 *
	 * @param int    $id              Row ID.
	 * @param array  $data            Columns to update.
	 * @param string $expected_status Status the row must still have.
	 *
	 * @return int|false Rows affected (0 means the status had changed), false on DB error.
	 */
	public function update_if_status_matches( $id, $data, $expected_status ) {
		return $this->wpdb()->update(
			$this->table,
			$data,
			array(
				'ID'     => $id,
				'status' => $expected_status,
			)
		);
	}

	/**
	 * Get members subscription by their ID and Membership ID
	 *
	 * A member can hold more than one row for a plan: the preferred row wins, then the newest one that is
	 * neither canceled nor a never-paid pending one. A paid row left pending by a failed renewal keeps its place.
	 *
	 * @param mixed $member_id       Member id.
	 * @param mixed $membership_id   Membership id.
	 * @param int   $subscription_id Row an order was placed for, or 0 for none.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_subscription_data_by_member_and_membership_id( $member_id, $membership_id, $subscription_id = 0 ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wums.* FROM $this->users_table wpu
		         JOIN $this->table wums ON wpu.ID = wums.user_id
		         WHERE wpu.ID = %d AND wums.item_id = %d
		         ORDER BY ( wums.ID = %d ) DESC, ( wums.status = 'canceled' ) ASC, ( wums.status = 'pending' AND NOT EXISTS ( SELECT 1 FROM $this->orders_table o WHERE o.subscription_id = wums.ID AND o.status = 'completed' ) ) ASC, wums.ID DESC",
				$member_id, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				$membership_id, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Get membership by members subscription ID.
	 *
	 * @param mixed $subscription_id Subscription id.
	 *
	 * @param mixed $secondary Secondary.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_membership_by_subscription_id( $subscription_id, $secondary = false ) {
		$compare_id = ! $secondary ? 'wpus.ID = %d' : 'wpus.subscription_id = %s';

		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT wpp.ID,
                	   wpus.user_id,
                	   wpus.ID as sub_id,
                	   wpus.item_id,
                	   wpus.status,
				       wpp.post_title,
				       wpp.post_content,
				       wpp.post_status,
				       wpp.post_type,
				       wpm.meta_value
				FROM $this->table wpus
				         JOIN $this->posts_table wpp on wpus.item_id = wpp.ID
				         JOIN $this->posts_meta_table wpm on wpm.post_id = wpp.ID
				WHERE wpm.meta_key = 'ur_membership'
				  AND wpp.post_type = 'ur_membership'
				  AND wpp.post_status = 'publish'
				  AND $compare_id", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The query is left unchanged because rewriting the placeholders would change the SQL. Interpolated query is left unchanged in this standards pass.
				// phpcs:enable
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Return subscriptions whose next billing date falls in [ $start_date, $end_date ].
	 *
	 * Used by renewal / expiring-soon reminder crons. A closed range (not a single day)
	 * lets a missed daily cron catch up on later runs; callers must dedupe per billing
	 * cycle so a recovered send is not repeated.
	 *
	 * @param string $start_date Inclusive lower bound (Y-m-d or datetime).
	 * @param string $end_date   Inclusive upper bound (Y-m-d or datetime).
	 *
	 * @return array
	 */
	public function get_about_to_expire_subscriptions( $start_date, $end_date = null ) {
		// Back-compat: single argument used to mean an exact calendar day.
		if ( null === $end_date ) {
			$end_date   = $start_date;
			$start_date = $start_date;
		}

		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT wu.user_email,
				       wu.user_login as username,
				       wu.ID as member_id,
				       wp.post_title as membership_plan_name,
				       wums.item_id as membership,
				       wums.ID as subscription_id,
				       wums.next_billing_date,
				       wums.expiry_date
				FROM {$this->table} wums
				LEFT JOIN {$this->users_table} wu ON wums.user_id = wu.ID
				LEFT JOIN {$this->posts_table} wp ON wums.item_id = wp.ID
				WHERE wums.status != %s
				AND DATE(wums.next_billing_date) >= DATE(%s)
				AND DATE(wums.next_billing_date) <= DATE(%s)",
				// phpcs:enable
				'canceled',
				$start_date, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				$end_date // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		if ( ! $result ) {
			return array();
		}

		// PHP filter, not a SQL join - the per-subscription usermeta key can't be indexed and forces a full table scan.
		return array_values(
			array_filter(
				$result,
				function ( $subscription ) {
					return ! get_user_meta( $subscription['member_id'], 'urm_pending_cancel_' . $subscription['subscription_id'], true );
				}
			)
		);
	}

	/**
	 * Return all subscription which are about to be billed on the specified date
	 *
	 * @param mixed $check_date Check date.
	 *
	 * @return array|object|stdClass[]
	 */
	public function get_expired_subscriptions( $check_date ) {
		$sql = sprintf(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			"
						SELECT wu.user_email,
						       wu.user_login as username,
						       wu.ID as member_id,
						       wp.post_title as membership_plan_name,
						       wums.item_id as membership,
						       wums.ID as subscription_id,
						       wums.next_billing_date,
						       wums.expiry_date
						FROM  $this->table wums
					    LEFT JOIN $this->users_table wu ON wums.user_id = wu.ID
					    LEFT JOIN $this->posts_table wp ON wums.item_id = wp.ID
						WHERE wums.status = 'expired'
						AND wums.expiry_date >= '%s'
						",
			// phpcs:enable
			$check_date
		);

		$result = $this->wpdb()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return ! $result ? array() : $result;
	}

	/**
	 * Return all active subscriptions that have passed their expiry date
	 *
	 * @param mixed $check_date Check date.
	 *
	 * @return array|object|stdClass[]
	 */
	public function get_subscriptions_to_expire( $check_date ) {
		$sql = sprintf(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			"
						SELECT wu.user_email,
						       wu.user_login as username,
						       wu.ID as member_id,
						       wp.post_title as membership_plan_name,
						       wums.item_id as membership,
						       wums.ID as subscription_id,
						       wums.subscription_id as gateway_subscription_id,
						       wums.next_billing_date,
						       wums.expiry_date
						FROM  $this->table wums
					    LEFT JOIN $this->users_table wu ON wums.user_id = wu.ID
					    LEFT JOIN $this->posts_table wp ON wums.item_id = wp.ID
						WHERE wums.status = 'active'
						AND wums.expiry_date <= '%s'
						",
			// phpcs:enable
			$check_date
		);

		$result = $this->wpdb()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return ! $result ? array() : $result;
	}

	/**
	 * Get subscription by subscription ID
	 *
	 * @param int $subscription_id The Subscription ID.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function get_subscription_by_subscription_id( $subscription_id ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wums.* FROM $this->table wums
		         WHERE wums.ID = %d",
				// phpcs:enable
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Fetches the list of subscriptions to retry based on payment retry settings and billing expiry.
	 */
	public function get_subscriptions_to_retry() {
		// Check if payment retry is enabled.
		if ( ! ur_string_to_bool( get_option( 'user_registration_payment_retry_enabled', 'no' ) ) ) {
			return array();
		}

		// Get retry settings.
		$retry_count    = (int) get_option( 'user_registration_payment_retry_count', 3 );
		$retry_interval = (int) get_option( 'user_registration_payment_retry_interval', 3 );

		// Calculate a retry window in days.
		$retry_window_days = $retry_count * $retry_interval;

		// Calculate the date from which we need to fetch subscriptions
		// We want subscriptions updated within the last X days based on the retry window.
		$current_date = current_time( 'mysql' );
		$check_date   = date( 'Y-m-d H:i:s', strtotime( "-{$retry_window_days} days", strtotime( $current_date ) ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.

		$sql = sprintf(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			"
			SELECT wu.user_email,
			       wu.user_login as username,
			       wu.ID as member_id,
				   wo.payment_method,
				   wo.status as order_status,
				   wo.order_type,
			       wp.post_title as membership_plan_name,
			       wums.item_id as membership,
			       wums.ID as subscription_id,
				   wums.subscription_id as sub_id,
			       wums.status,
			       wums.updated_at
			FROM $this->table wums
			LEFT JOIN $this->users_table wu ON wums.user_id = wu.ID
			LEFT JOIN $this->posts_table wp ON wums.item_id = wp.ID
			LEFT JOIN $this->orders_table wo ON wums.ID = wo.subscription_id
			WHERE wums.status = 'expired'
			AND wums.updated_at >= '%s'
			ORDER BY wums.updated_at ASC
			",
			// phpcs:enable
			$check_date
		);

		$result = $this->wpdb()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return ! $result ? array() : $result;
	}

	/**
	 * Get subscription by subscription id meta.
	 *
	 * @param mixed $subscription_id Subscription id.
	 */
	public function get_subscription_by_subscription_id_meta( $subscription_id ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wums.* FROM {$this->table} wums
				WHERE wums.subscription_id = %s",
				// phpcs:enable
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return $result ? $result : false;
	}

	/**
	 * Get all subscriptions paid via PayPal REST that have a PayPal subscription ID stored.
	 *
	 * @return array
	 */
	public function get_paypal_subscriptions_for_backfill() {
		$result = $this->wpdb()->get_results(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
			"SELECT DISTINCT wums.*
			 FROM {$this->table} wums
			 LEFT JOIN {$this->orders_table} wo ON wums.ID = wo.subscription_id
			 WHERE (
			     wo.payment_method = 'paypal'
			     OR wums.subscription_id LIKE 'I-%'
			 )
			 AND wums.subscription_id != ''
			 AND wums.subscription_id IS NOT NULL",
			// phpcs:enable
			ARRAY_A
		);

		return $result ? $result : array();
	}
}
