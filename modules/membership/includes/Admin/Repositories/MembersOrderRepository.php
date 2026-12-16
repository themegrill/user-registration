<?php
/**
 * MembersOrderRepository.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Repositories;

use DateTime;
use WPEverest\URMembership\Admin\Interfaces\MembersInterface;
use WPEverest\URMembership\Admin\Interfaces\MembersOrderInterface;
use WPEverest\URMembership\TableList;

/**
 * MembersOrderRepository class.
 */
class MembersOrderRepository extends BaseRepository implements MembersOrderInterface {
	/**
	 * Description.
	 *
	 * @var string
	 */
	/**
	 * Table.
	 *
	 * @var mixed
	 */
	protected $table, $users_table;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->table       = TableList::orders_table();
		$this->users_table = TableList::users_table();
	}

	/**
	 * Get_member_orders
	 *
	 * @param mixed $member_id
	 *
	 * @return array|false|object|\stdClass|void
	 */
	public function get_member_orders( $member_id ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wumo.* FROM $this->users_table wpu
		         JOIN $this->table  wumo ON wpu.ID = wumo.user_id
		         WHERE wpu.ID = %d  ORDER BY wumo.created_at DESC",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Mark a pending order completed, only if nobody else has done so first.
	 *
	 * @param int    $order_id       Order ID.
	 * @param string $transaction_id Gateway transaction ID.
	 *
	 * @return bool True for the one caller that moved the order from pending to completed.
	 */
	public function complete_pending_order( $order_id, $transaction_id ) {
		// phpcs:disable WordPress.DB.PreparedSQL -- Bound by prepare(); the sniff trips on the internal table name.
		$updated = $this->wpdb()->query(
			$this->wpdb()->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"UPDATE $this->table SET status = 'completed', transaction_id = %s WHERE ID = %d AND status = 'pending'",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$transaction_id,
				$order_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return 1 === $updated;
	}

	/**
	 * Get_member_all_orders
	 *
	 * @param mixed $member_id
	 *
	 * @return array|false|object|\stdClass|void
	 */
	public function get_member_all_orders( $member_id ) {
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT wumo.* FROM $this->users_table wpu
		         JOIN $this->table  wumo ON wpu.ID = wumo.user_id
		         WHERE wpu.ID = %d  ORDER BY wumo.created_at DESC",
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? false : $result;
	}

	/**
	 * Delete member order.
	 *
	 * @param mixed $member_id Member id.
	 * @param mixed $delete_all Delete all.
	 */
	public function delete_member_order( $member_id, $delete_all = true ) {
		( new OrdersRepository() )->release_member_coupon_claims( $member_id, ! $delete_all );

		if ( $delete_all ) {
			// Delete all orders for the member.
			$deleted = $this->wpdb()->query(
				$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
					"DELETE FROM $this->table WHERE user_id = %d",
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				)
			);
		} else {
			// Delete only the latest order for the member.

			$deleted = $this->wpdb()->query(
				$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
					"DELETE FROM $this->table
                 WHERE id = (
                     SELECT id FROM (
                         SELECT id FROM $this->table
                         WHERE user_id = %d
                         ORDER BY id DESC
                         LIMIT 1
                     ) AS latest
                 )",
					// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$member_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				)
			);
		}

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Create member order.
	 *
	 * @param mixed $order_data Order data.
	 */
	public function create_member_order( $order_data ) {
		$data = array(
			'user_id'        => absint( $order_data['ur_member_id'] ),
			'item_id'        => absint( $order_data['ur_membership_plan'] ),
			'total_amount'   => floatval( $order_data['ur_membership_amount'] ),
			'status'         => sanitize_text_field( $order_data['ur_transaction_status'] ),
			'payment_method' => 'manual',
			'created_by'     => get_current_user_id(),
			'created_at'     => date( 'Y-m-d H:i:s', strtotime( $order_data['ur_payment_date'] ) ),
		);

		$inserted = $this->wpdb()->insert(
			$this->table,
			$data,
			array( '%d', '%d', '%f', '%s', '%s', '%d', '%s' ),
		);
		if ( $inserted ) {
			$order_id = $this->wpdb()->insert_id;
			return $order_id;
		}
		return false;
	}

	/**
	 * Check whether another order already holds a transaction ID.
	 *
	 * @since 5.3.2
	 *
	 * @param string $transaction_id Transaction ID.
	 * @param int    $order_id       Order ID to leave out, 0 to check every order.
	 * @param string $status         Only match orders with this status, empty for any.
	 * @return bool
	 */
	public function does_transaction_id_exists( $transaction_id, $order_id, $status = '' ) {
		global $wpdb;

		$result = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT id FROM {$this->table} WHERE transaction_id = %s AND id != %d AND ( %s = '' OR status = %s ) LIMIT 1",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$transaction_id,
				$order_id,
				$status,
				$status
			)
		);

		return ! empty( $result );
	}
}
