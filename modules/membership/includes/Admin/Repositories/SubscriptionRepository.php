<?php
/**
 * SubscriptionRepository.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Repositories;

use WPEverest\URMembership\Admin\Database\Database;
use WPEverest\URMembership\Admin\Interfaces\SubscriptionInterface;
use WPEverest\URMembership\Admin\Services\SubscriptionService;
use WPEverest\URMembership\TableList;

/**
 * SubscriptionRepository class.
 */
class SubscriptionRepository extends BaseRepository implements SubscriptionInterface {

	/**
	 * Table.
	 *
	 * @var string
	 */
	protected $table;

	/**
	 * Orders repository.
	 *
	 * @var mixed
	 */
	protected $orders_repository;

	/**
	 * Constructor of this class.
	 */
	public function __construct() {
		$this->table             = TableList::subscriptions_table();
		$this->orders_repository = new OrdersRepository();
	}

	/**
	 * Create a subscription and remember the renewal behaviour it is created under.
	 *
	 * @param array $data Subscription data.
	 * @return array|false|mixed|object|\stdClass|void
	 */
	public function create( $data ) {
		$subscription = parent::create( $data );

		if ( ! empty( $subscription['ID'] ) && ! empty( $subscription['user_id'] ) ) {
			urm_save_renewal_behaviour( $subscription['user_id'], $subscription['ID'] );
		}

		return $subscription;
	}

	/**
	 * Delete a subscription with its orders and events, which the schema no longer cascades.
	 *
	 * @param int $id Subscription ID.
	 * @return bool|int|\mysqli_result|null False when a dependent row could not be deleted, in which case the subscription is kept.
	 */
	public function delete( $id ) {
		if ( ! $this->orders_repository->delete_by_subscription( $id ) || false === $this->wpdb()->delete( TableList::subscription_events_table(), array( 'subscription_id' => absint( $id ) ) ) ) {
			return false;
		}

		return parent::delete( $id );
	}

	/**
	 * Delete everything membership-related that belongs to a user; run on `deleted_user` and after each user a bulk member delete removes.
	 *
	 * @param int $user_id User ID.
	 * @return bool False when a subscription or order could not be deleted; true when there is nothing to delete, including when the tables do not exist.
	 */
	public function delete_by_user( $user_id ) {
		if ( ! Database::tables_exist() ) {
			return true;
		}

		$subscription_ids = $this->wpdb()->get_col( $this->wpdb()->prepare( "SELECT ID FROM {$this->table} WHERE user_id = %d", absint( $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name comes from TableList.

		if ( '' !== $this->wpdb()->last_error ) {
			return false;
		}

		foreach ( $subscription_ids as $subscription_id ) {
			if ( false === $this->delete( $subscription_id ) ) {
				return false;
			}
		}

		return $this->orders_repository->delete_by_user( $user_id );
	}

	/**
	 * Cancel subscription by ID.
	 *
	 * @param int  $subscription_id Subscription ID.
	 * @param bool $send_email      Whether to send cancellation emails.
	 * @param bool $is_upgrade      Whether this cancel is part of an upgrade.
	 * @param bool $force_cancel    Force immediate gateway cancel (PayPal cancel vs suspend; Stripe cancel now vs period end).
	 *
	 * @return array|bool[]|mixed|null
	 * @throws \Exception Thrown when the request fails.
	 */
	public function cancel_subscription_by_id( $subscription_id, $send_email = true, $is_upgrade = false, $force_cancel = false ) {
		$subscription = $this->retrieve( $subscription_id );

		if ( empty( $subscription ) || ! is_array( $subscription ) ) {
			return array(
				'status'  => false,
				'message' => esc_html__( 'Subscription not found.', 'user-registration' ),
			);
		}

		$subscription_service = new SubscriptionService();
		// An admin's cancel also ends a PayPal checkout that is still clearing, or its payment would undo the cancel.
		$is_admin = current_user_can( 'manage_options' );
		if ( ! $is_upgrade && $is_admin && ! $subscription_service->cancel_clearing_paypal_checkouts( $subscription_id, (string) ( $subscription['subscription_id'] ?? '' ) ) ) {
			return array(
				'status'  => false,
				'message' => esc_html( SubscriptionService::clearing_cancel_failed_message() ),
			);
		}

		// Read only now, because the step above can remove the newest order.
		$order = $this->orders_repository->get_order_by_subscription( $subscription_id );

		if ( 'canceled' === $subscription['status'] ) {
			return array(
				'status'  => false,
				'message' => esc_html__( 'Subscription is already canceled.', 'user-registration' ),
			);
		}

		// A member's own cancel would miss a new PayPal subscription that is not on the membership until its payment arrives.
		if ( ! $is_upgrade && ! $force_cancel && get_current_user_id() === (int) $subscription['user_id'] && $subscription_service->has_clearing_paypal_payment( $subscription_id, (string) ( $subscription['subscription_id'] ?? '' ) ) ) {
			return array(
				'status'  => false,
				'message' => esc_html( SubscriptionService::clearing_payment_message() ),
			);
		}

		if ( get_user_meta( $subscription['user_id'], 'urm_pending_cancel_' . $subscription_id, true ) ) {
			if ( $is_upgrade ) {
				delete_user_meta( $subscription['user_id'], 'urm_pending_cancel_' . $subscription_id );
				return array(
					'status'  => true,
					'message' => esc_html__( 'Subscription is scheduled to cancel; proceeding with upgrade.', 'user-registration' ),
				);
			}

			return array(
				'status'  => false,
				'message' => esc_html__( 'Subscription is already scheduled to cancel.', 'user-registration' ),
			);
		}

		if ( ! $is_upgrade && ( 'free' === ( $order['order_type'] ?? '' ) || 'paid' === ( $order['order_type'] ?? '' ) || empty( $order['payment_method'] ) ) ) {
			$this->update(
				$subscription_id,
				array(
					'status' => 'canceled',
				)
			);
			if ( $send_email ) {
				$subscription_service->send_cancel_emails( $subscription_id );
			}

			return array(
				'status'  => true,
				'message' => esc_html__( 'Subscription Cancelled Successfully', 'user-registration' ),
			);
		} else {
			if ( $is_upgrade ) {
				$get_user_old_subscription = json_decode( get_user_meta( $subscription['user_id'], 'urm_previous_subscription_data', true ), true );

				if ( ! empty( $get_user_old_subscription ) ) {
					$subscription = $get_user_old_subscription;
				}

				if ( empty( $subscription['subscription_id'] ) ) {
					return array(
						'status'  => false,
						'message' => esc_html__( 'Subscription id not present.', 'user-registration' ),
					);
				}
				$get_user_old_order = json_decode( get_user_meta( $subscription['user_id'], 'urm_previous_order_data', true ), true );

				if ( ! empty( $get_user_old_order ) ) {
					$order = $get_user_old_order;
				}
			}

			$orders_to_try = array( $order );

			// A pending renewal on another gateway may not own the stored gateway id yet, so try the last completed order's gateway first.
			if ( ! $is_upgrade && 'pending' === ( $order['status'] ?? '' ) ) {
				$completed_order = $this->orders_repository->get_order_by_subscription( $subscription_id, 'completed' );

				if ( ! empty( $completed_order['payment_method'] ) && 'bank' !== $completed_order['payment_method'] && $completed_order['payment_method'] !== $order['payment_method'] ) {
					// A pending bank renewal never owns a gateway id, and its no-op success must not mask a failed gateway cancel.
					$orders_to_try = 'bank' === ( $order['payment_method'] ?? '' ) ? array( $completed_order ) : array( $completed_order, $order );
				}
			}

			$cancel_sub = array( 'status' => false );
			foreach ( $orders_to_try as $order_to_try ) {
				// A gateway rejects an id it does not own, so the first success is the owning gateway.
				try {
					$cancel_sub = $subscription_service->cancel_subscription( $order_to_try, $subscription, $force_cancel );
				} catch ( \Exception $e ) {
					// Some gateway SDKs (e.g. Mollie) throw on a foreign id instead of failing; only swallow it when another gateway is still to be tried.
					if ( 1 === count( $orders_to_try ) ) {
						throw $e;
					}
					$cancel_sub = array( 'status' => false );
				}

				if ( ! empty( $cancel_sub['status'] ) ) {
					break;
				}
			}

			if ( $cancel_sub['status'] ) {
				$expiry_date = $subscription['expiry_date'] ?? '';

				// Force cancel ends billing now — mark canceled locally even if expiry is still in the future.
				if ( ! $force_cancel && ! empty( $expiry_date ) && strtotime( $expiry_date ) > time() ) {
					update_user_meta( $subscription['user_id'], 'urm_pending_cancel_' . $subscription_id, $expiry_date );
				} else {
					$this->update( $subscription_id, array( 'status' => 'canceled' ) );
					delete_user_meta( $subscription['user_id'], 'urm_pending_cancel_' . $subscription_id );
				}
				if ( $send_email ) {
					$subscription_service->send_cancel_emails( $subscription_id );
				}

				return array(
					'status'  => true,
					'message' => esc_html__( 'Subscription Cancelled Successfully', 'user-registration' ),
				);
			} else {
				return array(
					'status'  => false,
					'message' => esc_html__( 'We could not cancel your subscription automatically. Please try again, or contact support if the problem continues.', 'user-registration' ),
				);
			}
		}
	}

	/**
	 * Reactivates a subscription, only restoring it locally once the payment gateway confirms.
	 *
	 * @since 5.3.4
	 *
	 * @param int  $subscription_id Local subscription ID.
	 * @param bool $send_email      Unused; kept for caller compatibility.
	 *
	 * @return array Result with a `status` flag and, on failure, an optional `message`.
	 */
	public function reactivate_subscription_by_id( $subscription_id, $send_email = true ) {
		$subscription = $this->retrieve( $subscription_id );

		if ( empty( $subscription ) ) {
			return array(
				'status'  => false,
				'message' => esc_html__( 'Subscription not found.', 'user-registration' ),
			);
		}

		$pending_cancel_key = 'urm_pending_cancel_' . $subscription_id;

		if ( 'active' === $subscription['status'] ) {
			if ( ! get_user_meta( $subscription['user_id'], $pending_cancel_key, true ) ) {
				return array(
					'status'  => false,
					'message' => esc_html__( 'Subscription is already active.', 'user-registration' ),
				);
			}

			$membership_id = absint( $subscription['item_id'] ?? 0 );
			$order         = $this->orders_repository->get_order_for_subscription_membership( $subscription_id, $membership_id );

			// The order must belong to this membership. Gateway reactivation still decides success.
			if ( empty( $order['item_id'] ) || absint( $order['item_id'] ) !== $membership_id ) {
				return array(
					'status'  => false,
					'message' => esc_html__( 'No matching order found for this membership.', 'user-registration' ),
				);
			}

			$result = (array) ( new SubscriptionService() )->reactivate_subscription( $order, $subscription );

			if ( empty( $result['status'] ) ) {
				return array(
					'status'  => false,
					'message' => ! empty( $result['message'] ) ? $result['message'] : esc_html__( 'Failed to reactivate subscription with payment gateway.', 'user-registration' ),
				);
			}

			delete_user_meta( $subscription['user_id'], $pending_cancel_key );

			return array( 'status' => true );
		}

		if ( 'expired' !== $subscription['status'] ) {
			$membership_id = absint( $subscription['item_id'] ?? 0 );
			$order         = $this->orders_repository->get_order_for_subscription_membership( $subscription_id, $membership_id );

			// The order must belong to this membership; a completed lower-tier order must not activate an upgraded row.
			if ( empty( $order['item_id'] ) || absint( $order['item_id'] ) !== $membership_id ) {
				return array(
					'status'  => false,
					'message' => esc_html__( 'No matching order found for this membership.', 'user-registration' ),
				);
			}

			$subscription_service = new SubscriptionService();
			$gateway_result       = (array) $subscription_service->reactivate_subscription( $order, $subscription );

			if ( empty( $gateway_result['status'] ) ) {
				return array(
					'status'  => false,
					'message' => ! empty( $gateway_result['message'] ) ? $gateway_result['message'] : esc_html__( 'Failed to reactivate subscription with payment gateway.', 'user-registration' ),
				);
			}

			// Restore to 'active' only when payment is completed; manual/bank orders stay 'pending'.
			$reactivated_status = ( 'completed' === ( $order['status'] ?? '' ) ) ? 'active' : 'pending';

			$result = $this->update(
				$subscription_id,
				array(
					'status' => $reactivated_status,
				)
			);
			if ( ! $result ) {
				return array(
					'status'  => false,
					'message' => __( 'Failed to update subscription.', 'user-registration' ),
				);
			}
			return array(
				'status' => true,
			);
		}
		return array(
			'status' => false,
		);
	}

	/**
	 * Query subscriptions.
	 *
	 * @param array $args {
	 *     Optional. Array of query arguments.
	 *
	 *     @type int    $page           Current page number. Default 1.
	 *     @type int    $per_page       Number of items per page. Default 20.
	 *     @type string $orderby        Column to order by. Default 'ID'.
	 *     @type string $order          Order direction (ASC|DESC). Default 'DESC'.
	 *     @type string $status         Filter by status. Default empty (all).
	 *     @type int    $user_id        Filter by user ID. Default 0 (all).
	 *     @type int    $item_id        Filter by item ID. Default 0 (all).
	 *     @type string $start_date     Filter by start date (from). Format: Y-m-d. Default empty.
	 *     @type string $end_date       Filter by end date (to). Format: Y-m-d. Default empty.
	 *     @type string $expiry_from    Filter by expiry date (from). Format: Y-m-d. Default empty.
	 *     @type string $expiry_to      Filter by expiry date (to). Format: Y-m-d. Default empty.
	 *     @type string $search        Search in subscription_id or email. Default empty.
	 * }
	 * @return array Array containing 'items' and 'total' count
	 */
	public function query( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'page'       => 1,
			'per_page'   => 20,
			'orderby'    => 'ID',
			'order'      => 'DESC',
			'status'     => '',
			'user_id'    => 0,
			'item_id'    => 0,
			'start_date' => '',
			'end_date'   => '',
			'search'     => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$table_exists = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table )
		);

		if ( $table_exists !== $this->table ) {
			return array(
				'items'        => array(),
				'total'        => 0,
				'total_pages'  => 0,
				'current_page' => 1,
				'per_page'     => absint( $args['per_page'] ),
			);
		}

		$args['order'] = strtoupper( $args['order'] );
		$args['order'] = in_array( $args['order'], array( 'ASC', 'DESC' ), true ) ? $args['order'] : 'DESC';

		$allowed_orderby = array(
			'ID',
			'item_id',
			'user_id',
			'start_date',
			'expiry_date',
			'next_billing_date',
			'billing_cycle',
			'trial_start_date',
			'trial_end_date',
			'billing_amount',
			'status',
			'created_at',
			'updated_at',
		);

		if ( ! in_array( $args['orderby'], $allowed_orderby, true ) ) {
			$args['orderby'] = 'ID';
		}

		$where_clauses  = array( '1=1' );
		$prepare_values = array();
		$join_clause    = '';
		$users_table    = TableList::users_table();

		if ( ! empty( $args['status'] ) ) {
			$where_clauses[]  = 'status = %s';
			$prepare_values[] = $args['status'];
		}

		if ( ! empty( $args['user_id'] ) ) {
			$where_clauses[]  = 'user_id = %d';
			$prepare_values[] = absint( $args['user_id'] );
		}

		if ( ! empty( $args['item_id'] ) ) {
			$where_clauses[]  = 'item_id = %d';
			$prepare_values[] = absint( $args['item_id'] );
		}

		if ( ! empty( $args['start_date'] ) ) {
			$where_clauses[]  = 'DATE(start_date) >= %s';
			$prepare_values[] = sanitize_text_field( $args['start_date'] );
		}

		if ( ! empty( $args['end_date'] ) ) {
			$where_clauses[]  = 'DATE(start_date) <= %s';
			$prepare_values[] = sanitize_text_field( $args['end_date'] );
		}

		if ( ! empty( $args['expiry_from'] ) ) {
			$where_clauses[]  = 'DATE(expiry_date) >= %s';
			$prepare_values[] = sanitize_text_field( $args['expiry_from'] );
		}

		if ( ! empty( $args['expiry_to'] ) ) {
			$where_clauses[]  = 'DATE(expiry_date) <= %s';
			$prepare_values[] = sanitize_text_field( $args['expiry_to'] );
		}

		if ( ! empty( $args['search'] ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
			$join_clause = "LEFT JOIN {$users_table} u ON {$this->table}.user_id = u.ID";
			// phpcs:enable
			$where_clauses[]  = '(subscription_id LIKE %s OR u.user_email LIKE %s or u.user_login LIKE %s)';
			$search_term      = '%' . $this->wpdb()->esc_like( $args['search'] ) . '%';
			$prepare_values[] = $search_term;
			$prepare_values[] = $search_term;
			$prepare_values[] = $search_term;
		}

		$where_sql = implode( ' AND ', $where_clauses );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$count_query = "SELECT COUNT(*) FROM {$this->table} {$join_clause} WHERE {$where_sql}";
		// phpcs:enable

		if ( ! empty( $prepare_values ) ) {
			$count_query = $this->wpdb()->prepare( $count_query, $prepare_values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
		}

		$total_items = (int) $this->wpdb()->get_var( $count_query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		$page     = max( 1, absint( $args['page'] ) );
		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = ( $page - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query preparation is left unchanged in this standards pass.
		$query = "SELECT {$this->table}.* FROM {$this->table} {$join_clause}
			WHERE {$where_sql}
			ORDER BY {$this->table}.{$args['orderby']} {$args['order']}
			LIMIT %d OFFSET %d";
		// phpcs:enable

		$prepare_values[] = $per_page;
		$prepare_values[] = $offset;

		$query = $this->wpdb()->prepare( $query, $prepare_values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
		$items = $this->wpdb()->get_results( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.

		return array(
			'items'        => $items,
			'total'        => $total_items,
			'total_pages'  => ceil( $total_items / $per_page ),
			'current_page' => $page,
			'per_page'     => $per_page,
		);
	}

	/**
	 * Delete a subscription the way the Subscriptions screen does, cancelling it at its gateway first.
	 *
	 * Shared by the admin screen and the AI abilities, so both behave the same.
	 *
	 * @since 5.3.4
	 *
	 * @param int $id Subscription ID.
	 * @return bool True when the gateway may still be billing, so the admin must cancel it there.
	 */
	public function delete_and_cancel_at_gateway( $id ) {
		$subscription         = $this->retrieve( $id );
		$needs_gateway_cancel = is_array( $subscription ) && ! empty( $subscription['subscription_id'] ) && 'canceled' !== ( $subscription['status'] ?? '' );

		// Cancel at the gateway first (force for PayPal/Stripe) so delete does not leave live billing.
		// send_email=false: admin cleanup should not email members. A failed cancel does not block the
		// local delete (already-canceled / bank / unconfigured gateway rows must stay removable), but it is
		// reported so the admin is told to cancel it in the gateway dashboard.
		try {
			$result = $this->cancel_subscription_by_id( $id, false, false, true );
		} catch ( \Exception $e ) {
			$result = array( 'status' => false );
		}

		// Asked before the delete, which removes what the answer is read from.
		$has_clearing_payment = ( new SubscriptionService() )->has_clearing_paypal_payment( $id, (string) ( $subscription['subscription_id'] ?? '' ) );

		$this->delete( $id );

		return $has_clearing_payment || ( $needs_gateway_cancel && empty( $result['status'] ) );
	}
}
