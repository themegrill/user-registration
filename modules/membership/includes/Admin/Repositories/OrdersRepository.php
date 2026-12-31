<?php
/**
 * OrdersRepository.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Repositories;

use WPEverest\URMembership\Admin\Interfaces\OrdersInterface;
use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService;
use WPEverest\URMembership\TableList;

/**
 * OrdersRepository class.
 */
class OrdersRepository extends BaseRepository implements OrdersInterface {
	/**
	 * Table.
	 *
	 * @var mixed
	 */
	protected $table;

	/**
	 * Posts table.
	 *
	 * @var mixed
	 */
	protected $posts_table;

	/**
	 * Post meta table.
	 *
	 * @var mixed
	 */
	protected $post_meta_table;

	/**
	 * Users table.
	 *
	 * @var mixed
	 */
	protected $users_table;

	/**
	 * Subscriptions table.
	 *
	 * @var mixed
	 */
	protected $subscriptions_table;

	/**
	 * Orders meta table.
	 *
	 * @var mixed
	 */
	protected $orders_meta_table;

	/**
	 * Constructor of this class
	 */
	public function __construct() {
		$this->table               = TableList::orders_table();
		$this->posts_table         = TableList::posts_table();
		$this->post_meta_table     = TableList::posts_meta_table();
		$this->users_table         = TableList::users_table();
		$this->subscriptions_table = TableList::subscriptions_table();
		$this->orders_meta_table   = TableList::order_meta_table();
	}

	/**
	 * Get all Orders
	 *
	 * Optional keys: membership_id, s, payment_method, status, date_from and
	 * date_to (Y-m-d), orderby, order, limit and offset.
	 *
	 * @param mixed $args Args.
	 *
	 * @return array|object|\stdClass[]
	 */
	public function get_all( $args ) {
		global $wpdb;

		$table_exists = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table )
		);

		if ( $table_exists !== $this->table ) {
			return array(
				'items'        => array(),
				'total'        => 0,
				'total_pages'  => 0,
				'current_page' => 1,
				'per_page'     => absint( $args['per_page'] ?? 20 ),
			);
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$sql = "
					SELECT urmo.ID AS order_id,
						wpp.ID as post_id,
						urmo.transaction_id,
						wpu.display_name,
						wpp.post_title,
						wpp.post_content,
						urmo.payment_method,
						wpu.user_email,
						urmo.status,
						urmo.total_amount,
						urmo.created_at,
						urmo.subscription_id,
						urmo.order_type
					FROM $this->table urmo
					JOIN $this->posts_table wpp ON urmo.item_id = wpp.ID
					JOIN $this->users_table wpu ON urmo.user_id = wpu.ID
					WHERE 1 = 1
				";
		// phpcs:enable
		if ( isset( $args['membership_id'] ) ) {
			$sql .= $wpdb->prepare( ' AND wpp.ID = %d', $args['membership_id'] );
		}
		if ( isset( $args['s'] ) ) {
			$search = '%' . $wpdb->esc_like( $args['s'] ) . '%';
			$sql   .= $wpdb->prepare(
				' AND (wpu.display_name LIKE %s OR wpu.user_email LIKE %s OR urmo.transaction_id LIKE %s)',
				$search,
				$search,
				$search
			);
		}
		if ( isset( $args['payment_method'] ) ) {
			$sql .= $wpdb->prepare( ' AND urmo.payment_method = %s', $args['payment_method'] );
		}
		if ( isset( $args['status'] ) ) {
			$sql .= $wpdb->prepare( ' AND urmo.status = %s', $args['status'] );
		}
		if ( isset( $args['date_from'] ) ) {
			$sql .= $wpdb->prepare( ' AND DATE(urmo.created_at) >= %s', $args['date_from'] );
		}
		if ( isset( $args['date_to'] ) ) {
			$sql .= $wpdb->prepare( ' AND DATE(urmo.created_at) <= %s', $args['date_to'] );
		}

		$allowed_orderby = array( 'created_at', 'status', 'ID' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';
		$sql            .= sprintf( ' ORDER BY urmo.%s %s', $orderby, $order );
		if ( isset( $args['limit'] ) ) {
			$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $args['limit'], isset( $args['offset'] ) ? $args['offset'] : 0 );
		}

		$result = $this->wpdb()->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return ! $result ? array() : $result;
	}

	/**
	 * Count orders and add up their amounts by plan and status.
	 *
	 * Optional keys: membership_id, date_from and date_to (Y-m-d).
	 *
	 * @since 5.3.4
	 *
	 * @param array $args Filters.
	 *
	 * @return array Rows with item_id, status, orders and amount. Empty when the table is missing.
	 */
	public function get_summary( $args ) {
		global $wpdb;

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table ) ) !== $this->table ) {
			return array();
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$sql = "SELECT urmo.item_id, urmo.status, COUNT(*) AS orders, SUM(urmo.total_amount) AS amount FROM $this->table urmo WHERE 1 = 1";
		// phpcs:enable

		if ( isset( $args['membership_id'] ) ) {
			$sql .= $wpdb->prepare( ' AND urmo.item_id = %d', $args['membership_id'] );
		}
		if ( isset( $args['date_from'] ) ) {
			$sql .= $wpdb->prepare( ' AND DATE(urmo.created_at) >= %s', $args['date_from'] );
		}
		if ( isset( $args['date_to'] ) ) {
			$sql .= $wpdb->prepare( ' AND DATE(urmo.created_at) <= %s', $args['date_to'] );
		}

		$result = $this->wpdb()->get_results( $sql . ' GROUP BY urmo.item_id, urmo.status', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return ! $result ? array() : $result;
	}

	/**
	 * Create a new order
	 *
	 * @param mixed $data Data.
	 *
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function create( $data ) {
		$result   = $this->wpdb()->insert(
			$this->table,
			$data['orders_data']
		);
		$order_id = $this->wpdb()->insert_id;
		if ( isset( $data['orders_meta_data'] ) && ! empty( $data['orders_meta_data'] ) ) {
			foreach ( $data['orders_meta_data'] as $order_meta ) {
				$order_meta['order_id'] = $order_id;
				$this->wpdb()->insert(
					TableList::order_meta_table(),
					$order_meta
				);
			}
		}

		return $this->retrieve( $order_id );
	}

	/**
	 * Get order details
	 *
	 * @param mixed $order_id Order id.
	 *
	 * @return array|object|\stdClass|void
	 */
	public function get_order_detail( $order_id ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
				SELECT urmo.ID AS order_id,
					wpp.ID as post_id,
					wpu.ID as user_id,
					urmo.subscription_id as subscription_id,
					urmo.transaction_id,
					wpm.meta_value as plan_details,
					wpu.user_nicename,
					wpu.display_name,
					wpu.user_email,
					wpp.post_title,
					wpp.post_content,
					urmo.payment_method,
					urmo.status,
					urmo.notes,
					urmo.trial_status,
					urmo.total_amount,
					urmo.order_type,
					urms.status as subscription_status,
					urms.trial_start_date,
					urms.trial_end_date,
					urms.start_date as subscription_start_date,
					urms.expiry_date,
					urms.next_billing_date,
					urms.billing_cycle,
					urms.billing_amount,
					urms.coupon,
					urmo.created_at
				FROM $this->table urmo
					JOIN $this->posts_table wpp ON urmo.item_id = wpp.ID
					JOIN $this->post_meta_table wpm ON wpp.ID = wpm.post_id
					JOIN $this->users_table wpu ON urmo.user_id = wpu.ID
					JOIN $this->subscriptions_table urms ON urmo.subscription_id = urms.ID
				WHERE wpm.meta_key = 'ur_membership'
				AND urmo.ID = %d
		",
				// phpcs:enable
				$order_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		$orders_meta_table = TableList::order_meta_table();
		$payment_date      = $this->wpdb()->get_var(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT meta_value FROM {$orders_meta_table} WHERE meta_key=%s AND order_id=%d LIMIT 1",
				// phpcs:enable
				'payment_date',
				$order_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			)
		);

		if ( ! empty( $payment_date ) ) {
			$result['order_created_at'] = $result['created_at'];
			$result['created_at']       = $payment_date;
		}

		if ( ! empty( $result ) ) {
			// Deferred Stripe upgrades leave urms.coupon empty until payment; the pending order already
			// holds the claim (and sometimes coupon_data). Prefer those so create_subscription() still
			// applies 100%/partial coupons. Refs themegrill/user-registration-pro#2157.
			$result['coupon'] = $this->resolve_order_coupon( $order_id, $result['coupon'] ?? '' );
		}

		return ! $result ? array() : $result;
	}

	/**
	 * Coupon code for an order: prefer order-scoped markers over the live subscription column.
	 *
	 * @param int    $order_id            Order ID.
	 * @param string $subscription_coupon Fallback from urms.coupon (may be empty on deferred upgrades).
	 * @return string
	 * @since 5.3.4
	 */
	public function resolve_order_coupon( $order_id, $subscription_coupon = '' ) {
		$claim = $this->get_order_meta_by_order_id_and_meta_key( $order_id, 'urm_coupon_usage_claim' );

		if ( ! empty( $claim['meta_value'] ) ) {
			return sanitize_text_field( $claim['meta_value'] );
		}

		$coupon_data_meta = $this->get_order_meta_by_order_id_and_meta_key( $order_id, 'coupon_data' );

		if ( ! empty( $coupon_data_meta['meta_value'] ) ) {
			$decoded = json_decode( $coupon_data_meta['meta_value'], true );

			if ( ! empty( $decoded['coupon_code'] ) ) {
				return sanitize_text_field( $decoded['coupon_code'] );
			}
		}

		return is_string( $subscription_coupon ) ? sanitize_text_field( $subscription_coupon ) : '';
	}

	/**
	 * Get order metas.
	 *
	 * @param mixed $order_id Order id.
	 */
	public function get_order_metas( $order_id ) {
		$ordermeta_table = $this->wpdb()->prefix . 'ur_membership_ordermeta';

		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
				SELECT wpom.*
				FROM $this->table urmo
				JOIN $ordermeta_table wpom ON urmo.ID = wpom.order_id
				WHERE urmo.ID = %d
				AND wpom.meta_key = 'delayed_until'
				AND wpom.meta_value > NOW()
				ORDER BY urmo.ID DESC
				",
				// phpcs:enable
				$order_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? array() : $result;
	}

	/**
	 * Whether a user has at least one completed order.
	 *
	 * A member who has paid before is an existing member, never a failed new registration.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_completed_order_for_user( $user_id ) {
		$count = $this->wpdb()->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT COUNT(*) FROM $this->table WHERE user_id = %d AND status = 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
				// phpcs:enable
				$user_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Get specific order by their subscription ID
	 *
	 * @param int    $subscription_id Local subscription ID.
	 * @param string $status          Optional order status to match; empty matches any.
	 *
	 * @return array|mixed|object|\stdClass|void
	 */
	public function get_order_by_subscription( $subscription_id, $status = '' ) {
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"
				SELECT * from $this->table
				WHERE subscription_id = %d
				AND ( '' = %s OR status = %s )
				ORDER BY ID DESC LIMIT 1
		",
				// phpcs:enable
				$subscription_id, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
				$status, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
				$status // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
			),
			ARRAY_A
		);

		return ! $result ? array() : $result;
	}

	/**
	 * The row's latest completed order for the given item, used to inherit currency/tax config for a renewal.
	 *
	 * The plain "latest order" can be an abandoned pending order for a different plan or currency
	 * (a switch the member started but never paid for) — that must not leak into a real sale's order meta.
	 *
	 * @param int $subscription_id Local subscription row ID.
	 * @param int $item_id         Membership post ID the order must be for.
	 *
	 * @return array Empty when none matches.
	 */
	public function get_latest_completed_order_by_subscription_and_item( $subscription_id, $item_id ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Internal table name; all variable values use placeholders.
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
				SELECT * from $this->table
				WHERE subscription_id = %d
				AND item_id = %d
				AND status = 'completed'
				ORDER BY ID DESC LIMIT 1
		",
				$subscription_id,
				$item_id
			),
			ARRAY_A
		);
		// phpcs:enable

		return ! $result ? array() : $result;
	}

	/**
	 * The row's latest completed order that was paid through a payment gateway.
	 *
	 * @since x.x.x
	 *
	 * @param int $subscription_id Local subscription row ID.
	 *
	 * @return array Empty when none matches.
	 */
	public function get_latest_gateway_order( $subscription_id ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Internal table name; the variable value uses a placeholder.
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare(
				"SELECT * FROM {$this->table}
				 WHERE subscription_id = %d
				 AND status = 'completed'
				 AND payment_method NOT IN ( '', 'free', 'bank', 'manual' )
				 ORDER BY ID DESC LIMIT 1",
				$subscription_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return $result ? $result : array();
	}

	/**
	 * Every pending PayPal order of a membership, also when a newer order on another gateway exists.
	 *
	 * @since x.x.x
	 *
	 * @param int $subscription_id Local subscription row ID.
	 *
	 * @return array
	 */
	public function get_pending_paypal_orders_by_subscription( $subscription_id ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Internal table name; the variable value uses a placeholder.
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare( "SELECT * FROM {$this->table} WHERE subscription_id = %d AND payment_method = 'paypal' AND status = 'pending'", $subscription_id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return $result ? $result : array();
	}

	/**
	 * Latest order for a subscription that belongs to a specific membership plan.
	 *
	 * Prefers the newest order of any status for that plan. When the newest overall order is for a
	 * different plan (e.g. an abandoned upgrade), falls back to the latest completed order for
	 * this plan so a leftover pending upgrade cannot block reactivation of the current membership.
	 *
	 * This matches membership identity only. Callers that grant access still must require
	 * order status `completed` (or an equivalent gateway confirmation).
	 *
	 * @param int $subscription_id Local subscription row ID.
	 * @param int $item_id         Membership post ID the order must be for.
	 * @return array Empty when none matches.
	 */
	public function get_order_for_subscription_membership( $subscription_id, $item_id ) {
		$subscription_id = absint( $subscription_id );
		$item_id         = absint( $item_id );

		if ( ! $subscription_id || ! $item_id ) {
			return array();
		}

		$order = $this->get_order_by_subscription( $subscription_id );
		if ( ! empty( $order['item_id'] ) && absint( $order['item_id'] ) === $item_id ) {
			return $order;
		}

		return $this->get_latest_completed_order_by_subscription_and_item( $subscription_id, $item_id );
	}

	/**
	 * The row's pending, uncharged PayPal order for one specific plan — not just its latest order overall.
	 *
	 * A newer, unrelated pending order for a different plan (an abandoned upgrade/downgrade), or a pending
	 * order on another gateway (bank/Stripe) for the same plan, must not be finalized by a PayPal event.
	 *
	 * @param int $subscription_id Local subscription row ID.
	 * @param int $item_id         Membership post ID the order must be for.
	 *
	 * @return array Empty when none matches.
	 */
	public function get_pending_order_for_item( $subscription_id, $item_id ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $this->table is a fixed internal value, never attacker-influenced; all user-supplied values go through $wpdb->prepare()'s own placeholders.
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
				SELECT * from $this->table
				WHERE subscription_id = %d
				AND item_id = %d
				AND payment_method = 'paypal'
				AND status = 'pending'
				AND transaction_id = ''
				ORDER BY ID DESC LIMIT 1
		",
				$subscription_id,
				$item_id
			),
			ARRAY_A
		);
		// phpcs:enable

		return ! $result ? array() : $result;
	}

	/**
	 * Get order by transaction ID (e.g. Stripe payment intent id).
	 *
	 * @param string $transaction_id Transaction ID.
	 * @return array Order row or empty array if not found.
	 */
	public function get_order_by_transaction_id( $transaction_id ) {
		if ( empty( $transaction_id ) ) {
			return array();
		}
		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
				"SELECT * FROM $this->table WHERE transaction_id = %s LIMIT 1",
				// phpcs:enable
				$transaction_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? array() : $result;
	}

	/**
	 * The one non-trial Stripe order of a subscription that has no transaction ID yet, such as a registration
	 * order saved before its PaymentIntent was known.
	 *
	 * @param int $subscription_id Local subscription ID.
	 * @return array Order row, or an empty array when there is no such order or more than one, so a payment is never linked to a guessed order.
	 */
	public function get_unlinked_order_by_subscription( $subscription_id ) {
		$results = $this->wpdb()->get_results(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT * FROM $this->table WHERE subscription_id = %d AND payment_method = 'stripe' AND transaction_id = '' AND trial_status = 'off' LIMIT 2", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name; the ID is bound by prepare().
				// phpcs:enable
				$subscription_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound by prepare(); the sniff trips on the interpolated internal table name.
			),
			ARRAY_A
		);

		return 1 === count( (array) $results ) ? $results[0] : array();
	}

	/**
	 * Complete a pending or failed order, and only that order.
	 *
	 * The status is part of the WHERE clause, so a concurrent confirmation that already
	 * completed the row changes nothing and returns 0. Callers must send the payment
	 * email only when a row was claimed.
	 *
	 * @param int         $order_id       Order ID.
	 * @param string|null $transaction_id PaymentIntent to store. Null leaves the current value.
	 * @return int|false Rows matched, or false when the write fails.
	 */
	public function complete_open_order( $order_id, $transaction_id = null ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}

		if ( null === $transaction_id ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name; values are bound by prepare().
			$result = $this->wpdb()->query(
				$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
					"UPDATE {$this->table} SET status = %s WHERE ID = %d AND status IN ('pending','failed','')",
					// phpcs:enable
					'completed',
					$order_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				)
			);
			// phpcs:enable
		} else {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name; values are bound by prepare().
			$result = $this->wpdb()->query(
				$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
					"UPDATE {$this->table} SET status = %s, transaction_id = %s WHERE ID = %d AND status IN ('pending','failed','')",
					// phpcs:enable
					'completed',
					sanitize_text_field( $transaction_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					$order_id // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				)
			);
			// phpcs:enable
		}

		if ( false !== $result && $result > 0 ) {
			$this->settle_coupon_claim( $order_id, 'completed' );
		}

		return $result;
	}

	/**
	 * Remember that a completed signup order still owes its payment email.
	 *
	 * Written immediately after the order is claimed, so a crash before the email
	 * leaves a marker the next delivery can finish.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $kind     `upgrade` or `payment`.
	 * @return bool
	 */
	public function mark_stripe_payment_email_due( $order_id, $kind ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}

		if ( '' !== $this->get_stripe_payment_email_due( $order_id ) ) {
			return true;
		}

		$inserted = $this->update_order_meta(
			array(
				'order_id'   => $order_id,
				'meta_key'   => 'urm_stripe_payment_email_due', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- order meta key, not a query filter.
				'meta_value' => 'upgrade' === $kind ? 'upgrade' : 'payment', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- stored marker, not a query filter.
			)
		);

		return false !== $inserted;
	}

	/**
	 * The payment-email marker for an order, or an empty string when none is waiting.
	 *
	 * @param int $order_id Order ID.
	 * @return string `upgrade`, `payment`, or ''.
	 */
	public function get_stripe_payment_email_due( $order_id ) {
		$meta = $this->get_order_meta_by_order_id_and_meta_key( absint( $order_id ), 'urm_stripe_payment_email_due' );

		return (string) ( $meta['meta_value'] ?? '' );
	}

	/**
	 * Drop the payment-email marker once the email has been handed to the mailer.
	 *
	 * @param int $order_id Order ID.
	 * @return bool|int|array
	 */
	public function clear_stripe_payment_email_due( $order_id ) {
		return $this->delete_order_meta(
			array(
				'order_id' => absint( $order_id ),
				'meta_key' => 'urm_stripe_payment_email_due', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- keyed delete on the order meta table.
			)
		);
	}

	/**
	 * Get all delayed orders.
	 *
	 * @param mixed $date Date.
	 */
	public function get_all_delayed_orders( $date ) {
		$users_meta_table = TableList::users_meta_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are fixed internal values, never attacker-influenced; the date value goes through $wpdb->prepare()'s own placeholder.
		// A row due today or earlier, not an exact-date match: one skipped on its own scheduled day (e.g. the new subscription wasn't active yet) must still be picked up by a later run instead of being dropped permanently.
		$sql = $this->wpdb()->prepare(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			"
					SELECT
					       urmo.ID as order_id,
					       wpum.meta_value as sub_data
					FROM {$this->table} urmo
					         JOIN {$this->orders_meta_table} wpom ON urmo.ID = wpom.order_id
					         JOIN {$users_meta_table} wpum ON urmo.user_id = wpum.user_id
					WHERE wpom.meta_key = 'delayed_until'
					  AND wpom.meta_value <= %s
					  AND wpum.meta_key = 'urm_next_subscription_data'
				",
			$date
		);

		$result = $this->wpdb()->get_results( $sql, ARRAY_A );
		// phpcs:enable

		return ! $result ? array() : $result;
	}

	/**
	 * Delete an order, its coupon claim, and its meta.
	 *
	 * The claim is settled first, while the marker row still exists. Meta is removed next, and the
	 * order is kept when that delete fails, because the schema no longer cascades it.
	 *
	 * @param int $id Order ID.
	 * @return bool|int|\mysqli_result|null False when its meta could not be deleted, in which case the order is kept.
	 * @since 5.3.4
	 */
	public function delete( $id ) {
		$this->settle_coupon_claim( $id, 'failed' );

		if ( false === $this->wpdb()->delete( $this->orders_meta_table, array( 'order_id' => absint( $id ) ) ) ) {
			return false;
		}

		return parent::delete( $id );
	}

	/**
	 * Delete several orders and their meta, which the schema no longer cascades.
	 *
	 * @param string $ids Comma separated order IDs.
	 * @return bool|int|\mysqli_result|void|null False when nothing was asked for or the orders' meta could not be deleted, in which case no order is deleted.
	 */
	public function delete_multiple( $ids ) {
		$order_ids = array_filter( array_map( 'absint', explode( ',', $ids ) ) );

		if ( empty( $order_ids ) ) {
			return false;
		}

		$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );

		if ( false === $this->wpdb()->query( $this->wpdb()->prepare( "DELETE FROM $this->orders_meta_table WHERE order_id IN ($placeholders)", $order_ids ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is internal and the IDs are prepared placeholders.
			return false;
		}

		return parent::delete_multiple( $ids );
	}

	/**
	 * Delete every order of a subscription, with their meta.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return bool False when an order could not be deleted.
	 */
	public function delete_by_subscription( $subscription_id ) {
		return $this->delete_matching( 'subscription_id', $subscription_id );
	}

	/**
	 * Delete every order of a user, with their meta.
	 *
	 * @param int $user_id User ID.
	 * @return bool False when an order could not be deleted.
	 */
	public function delete_by_user( $user_id ) {
		return $this->delete_matching( 'user_id', $user_id );
	}

	/**
	 * Delete the orders whose column equals the value; the column is always a literal from the callers above.
	 *
	 * @param string $column Orders table column.
	 * @param int    $value  Value to match.
	 * @return bool False as soon as an order could not be deleted.
	 */
	private function delete_matching( $column, $value ) {
		$order_ids = $this->wpdb()->get_col( $this->wpdb()->prepare( "SELECT ID FROM {$this->table} WHERE {$column} = %d", absint( $value ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table and column are internal literals.

		if ( '' !== $this->wpdb()->last_error ) {
			return false;
		}

		foreach ( $order_ids as $order_id ) {
			if ( false === $this->delete( $order_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete order meta.
	 *
	 * @param mixed $conditions Conditions.
	 */
	public function delete_order_meta( $conditions ) {
		$result = $this->wpdb()->delete( $this->orders_meta_table, $conditions );
		return ! $result ? array() : $result;
	}

	/**
	 * Get order meta by order id and meta key.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $meta_key Meta key.
	 */
	public function get_order_meta_by_order_id_and_meta_key( $order_id, $meta_key ) {
		$ordermeta_table = $this->wpdb()->prefix . 'ur_membership_ordermeta';

		$result = $this->wpdb()->get_row(
			$this->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"
				SELECT *
				FROM {$ordermeta_table}
				WHERE order_id = %d
				AND meta_key = %s
				LIMIT 1
				",
				// phpcs:enable
				$order_id, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				$meta_key // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
			),
			ARRAY_A
		);

		return ! $result ? array() : $result;
	}

	/**
	 * Find the local order that holds a given meta value.
	 *
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 *
	 * @return int Order ID, 0 when none matches.
	 */
	public function get_order_id_by_meta( $meta_key, $meta_value ) {
		$ordermeta_table = $this->wpdb()->prefix . 'ur_membership_ordermeta';

		// phpcs:disable WordPress.DB.PreparedSQL -- Bound by prepare(); the sniff trips on the internal table name.
		$order_id = (int) $this->wpdb()->get_var(
			$this->wpdb()->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
				"SELECT order_id FROM {$ordermeta_table} WHERE meta_key = %s AND meta_value = %s ORDER BY order_id DESC LIMIT 1",
				$meta_key,
				$meta_value
			)
		);
		// phpcs:enable

		return $order_id;
	}

	/**
	 * Insert one order meta row.
	 *
	 * @param array $order_meta Row with order_id, meta_key and meta_value.
	 * @return int|false Rows inserted, or false when the insert failed.
	 */
	public function update_order_meta( $order_meta ) {
		return $this->wpdb()->insert(
			TableList::order_meta_table(),
			$order_meta
		);
	}

	/**
	 * Settle the coupon use an order claimed at checkout.
	 *
	 * A completed order keeps the use; a failed, cancelled or refunded one gives it back. Only the
	 * caller that deletes the claim marker acts on it, so each use settles once.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   The order's new status.
	 * @return void
	 * @since x.x.x
	 */
	public function settle_coupon_claim( $order_id, $status ) {
		if ( ! in_array( $status, array( 'completed', 'failed', 'canceled', 'cancelled', 'refunded' ), true ) ) {
			return;
		}

		$claim = $this->get_order_meta_by_order_id_and_meta_key( $order_id, 'urm_coupon_usage_claim' );

		if ( empty( $claim['meta_value'] ) ) {
			return;
		}

		$deleted = $this->delete_order_meta(
			array(
				'order_id' => absint( $order_id ),
				'meta_key' => 'urm_coupon_usage_claim', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- keyed delete on the order meta table.
			)
		);

		if ( $deleted && 'completed' !== $status && function_exists( 'ur_release_coupon_usage' ) ) {
			ur_release_coupon_usage( $claim['meta_value'] );
		}
	}

	/**
	 * Tie a coupon use claimed at checkout to the order it paid for.
	 *
	 * A completed order (free or fully discounted) keeps the use; any other order stores the claim
	 * marker so settle_coupon_claim() can return the use when it fails. Returns false, with the use
	 * already given back, when there is no order or the marker could not be saved.
	 *
	 * @param string      $coupon_code Claimed coupon code.
	 * @param array|false $order       The created order row, or false when creation failed.
	 * @return bool True when the claim is accounted for by the order.
	 * @since 5.3.4
	 */
	public function keep_coupon_claim( $coupon_code, $order ) {
		$kept = ! empty( $order ) && ( 'completed' === $order['status'] || false !== $this->update_order_meta(
			array(
				'order_id'   => $order['ID'],
				'meta_key'   => 'urm_coupon_usage_claim', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- insert into the order meta table.
				'meta_value' => $coupon_code, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- insert into the order meta table.
			)
		) );

		if ( ! $kept ) {
			ur_release_coupon_usage( $coupon_code );
		}

		return $kept;
	}

	/**
	 * Give back the coupon uses claimed by a member's unfinished orders before they are deleted.
	 *
	 * @param int  $member_id   Member user ID.
	 * @param bool $latest_only Only settle the member's latest order.
	 * @return void
	 * @since x.x.x
	 */
	public function release_member_coupon_claims( $member_id, $latest_only = false ) {
		$wpdb = $this->wpdb();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$order_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$this->table} WHERE user_id = %d ORDER BY ID DESC", absint( $member_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from TableList.
		// phpcs:enable

		if ( $latest_only ) {
			$order_ids = array_slice( $order_ids, 0, 1 );
		}

		foreach ( $order_ids as $order_id ) {
			$this->settle_coupon_claim( $order_id, 'failed' );
		}
	}

	/**
	 * Get pending PayPal one-time payment orders created on or after a given timestamp.
	 *
	 * @return array
	 */
	public function get_pending_paypal_one_time_orders() {
		$result = $this->wpdb()->get_results(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
			"SELECT * FROM {$this->table}
			 WHERE payment_method = 'paypal'
			 AND order_type = 'paid'
			 AND status = 'pending'",
			// phpcs:enable
			ARRAY_A
		);

		return $result ? $result : array();
	}

	/**
	 * Get pending orders that belong to a PayPal subscription checkout, oldest first.
	 *
	 * @since x.x.x
	 *
	 * @param int $since    Oldest order creation or checkout start to include, as a Unix timestamp.
	 * @param int $after_id Only orders with a higher ID.
	 * @param int $limit    Most orders to return.
	 *
	 * @return array
	 */
	public function get_pending_paypal_subscription_orders( $since, $after_id, $limit ) {
		$meta_table = TableList::order_meta_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Internal table names; every variable value uses a placeholder.
		$result = $this->wpdb()->get_results(
			$this->wpdb()->prepare(
				"SELECT o.*
				 FROM {$this->table} o
				 WHERE o.payment_method = 'paypal'
				 AND o.status = 'pending'
				 AND o.ID > %d
				 AND ( o.created_at >= %s OR EXISTS (
				     SELECT 1 FROM {$meta_table} s
				     WHERE s.order_id = o.ID
				     AND s.meta_key = %s
				     AND CAST( s.meta_value AS UNSIGNED ) >= %d
				 ) )
				 AND EXISTS (
				     SELECT 1 FROM {$meta_table} m
				     WHERE m.order_id = o.ID
				     AND m.meta_key = 'urm_paypal_subscription_paypal_id'
				     AND m.meta_value <> ''
				 )
				 ORDER BY o.ID
				 LIMIT %d",
				$after_id,
				gmdate( 'Y-m-d H:i:s', $since ),
				NewPaypalService::CHECKOUT_STARTED_META,
				$since,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return $result ? $result : array();
	}

	/**
	 * Get completed PayPal one-time orders whose linked subscription is still pending.
	 * Used by the backfill to activate subscriptions when the order completed but
	 * the subscription activation step was missed.
	 *
	 * @return array
	 */
	public function get_completed_paypal_onetime_with_pending_subscription() {
		$subs_table = $this->wpdb()->prefix . 'ur_membership_subscriptions';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names cannot be prepared placeholders.
		$result = $this->wpdb()->get_results(
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			"SELECT o.*
			 FROM {$this->table} o
			 JOIN {$subs_table} s ON s.ID = o.subscription_id
			 WHERE o.payment_method = 'paypal'
			 AND o.order_type = 'paid'
			 AND o.status = 'completed'
			 AND s.status = 'pending'
			 AND o.item_id = s.item_id
			 AND o.ID = ( SELECT MAX( o2.ID ) FROM {$this->table} o2 WHERE o2.subscription_id = s.ID )",
			// phpcs:enable
			ARRAY_A
		);
		// phpcs:enable

		return $result ? $result : array();
	}
}
