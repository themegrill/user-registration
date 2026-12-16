<?php
/**
 * Ability callbacks for subscriptions, orders and revenue.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks for subscriptions, orders and revenue. */
class UR_Abilities_Subscriptions {
	/**
	 * List a bounded page of membership subscriptions.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function list_subscriptions( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}
		$error = UR_Abilities_Common::date_range_error( $input, 'expiry_from', 'expiry_to' );
		if ( $error ) {
			return $error;
		}
		$page             = UR_Abilities_Common::page( $input );
		$repository       = new \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository();
		$result           = $repository->query(
			array(
				'page'        => $page['page'],
				'per_page'    => $page['per_page'],
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'status'      => isset( $input['status'] ) ? $input['status'] : '',
				'user_id'     => isset( $input['member_id'] ) ? $input['member_id'] : 0,
				'item_id'     => isset( $input['membership_id'] ) ? $input['membership_id'] : 0,
				'expiry_from' => isset( $input['expiry_from'] ) ? $input['expiry_from'] : '',
				'expiry_to'   => isset( $input['expiry_to'] ) ? $input['expiry_to'] : '',
			)
		);
		$page['has_more'] = $page['page'] * $page['per_page'] < $result['total'];
		cache_users( wp_list_pluck( $result['items'], 'user_id' ) );
		foreach ( $result['items'] as $subscription ) {
			$page['items'][] = self::subscription( $subscription );
		}
		return $page;
	}

	/**
	 * List a bounded page of membership payments, newest first.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function list_orders( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}
		$error = UR_Abilities_Common::date_range_error( $input, 'date_from', 'date_to' );
		if ( $error ) {
			return $error;
		}
		$page = UR_Abilities_Common::page( $input );
		$args = array(
			'orderby' => 'ID',
			'order'   => 'DESC',
			'limit'   => $page['per_page'] + 1,
			'offset'  => ( $page['page'] - 1 ) * $page['per_page'],
		);
		foreach ( array( 'membership_id', 'status', 'date_from', 'date_to' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $key ] = $input[ $key ];
			}
		}
		if ( isset( $input['gateway'] ) ) {
			$args['payment_method'] = $input['gateway'];
		}
		$repository = new \WPEverest\URMembership\Admin\Repositories\OrdersRepository();
		$orders     = $repository->get_all( $args );
		// The repository returns an empty page shape, not rows, when the table is missing.
		if ( isset( $orders['items'] ) ) {
			return $page;
		}
		$page['has_more'] = count( $orders ) > $page['per_page'];
		foreach ( array_slice( $orders, 0, $page['per_page'] ) as $order ) {
			$page['items'][] = self::order( $order );
		}
		return $page;
	}

	/**
	 * Read one membership payment.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function get_order( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}
		$repository = new \WPEverest\URMembership\Admin\Repositories\OrdersRepository();
		$order      = $repository->get_order_detail( $input['id'] );
		if ( empty( $order['order_id'] ) ) {
			return UR_Abilities_Common::not_found();
		}
		return self::order( $order ) + array(
			'member_id'           => (int) $order['user_id'],
			'subscription_status' => (string) $order['subscription_status'],
			'expiry_date'         => (string) $order['expiry_date'],
			'next_billing_date'   => (string) $order['next_billing_date'],
			'coupon'              => (string) $order['coupon'],
		);
	}

	/**
	 * Add up membership payments for a date range. Revenue is the completed payments only.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function get_revenue_summary( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}
		$from  = isset( $input['date_from'] ) ? $input['date_from'] : gmdate( 'Y-m-d', strtotime( '-29 days' ) );
		$to    = isset( $input['date_to'] ) ? $input['date_to'] : gmdate( 'Y-m-d' );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, new DateTimeZone( 'UTC' ) );
		$end   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, new DateTimeZone( 'UTC' ) );
		if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $from || $end->format( 'Y-m-d' ) !== $to || $end < $start || $start->diff( $end )->days > 365 ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_date_range', __( 'Use valid dates in ascending order spanning at most 366 days.', 'user-registration' ) );
		}
		$args = array(
			'date_from' => $from,
			'date_to'   => $to,
		);
		if ( isset( $input['membership_id'] ) ) {
			$args['membership_id'] = $input['membership_id'];
		}
		$statuses = array();
		$plans    = array();
		$orders   = 0;
		$revenue  = 0.0;
		foreach ( ( new \WPEverest\URMembership\Admin\Repositories\OrdersRepository() )->get_summary( $args ) as $row ) {
			$status = (string) $row['status'];
			if ( ! isset( $statuses[ $status ] ) ) {
				$statuses[ $status ] = array(
					'status' => $status,
					'orders' => 0,
					'amount' => 0.0,
				);
			}
			$statuses[ $status ]['orders'] += (int) $row['orders'];
			$statuses[ $status ]['amount'] += (float) $row['amount'];
			$plan_id                        = (int) $row['item_id'];
			if ( ! isset( $plans[ $plan_id ] ) ) {
				$plans[ $plan_id ] = array(
					'membership_id'   => $plan_id,
					'membership_name' => wp_strip_all_tags( get_the_title( $plan_id ) ),
					'orders'          => 0,
					'revenue'         => 0.0,
				);
			}
			// Orders count every status, like by_status; revenue counts completed payments only.
			$orders                      += (int) $row['orders'];
			$plans[ $plan_id ]['orders'] += (int) $row['orders'];
			if ( 'completed' === $status ) {
				$revenue                      += (float) $row['amount'];
				$plans[ $plan_id ]['revenue'] += (float) $row['amount'];
			}
		}
		$plans = array_values( $plans );
		usort(
			$plans,
			function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		ksort( $statuses );
		return array(
			'date_from' => $from,
			'date_to'   => $to,
			'currency'  => get_option( 'user_registration_payment_currency', 'USD' ),
			'orders'    => $orders,
			'revenue'   => number_format( $revenue, 2, '.', '' ),
			'by_status' => array_map(
				function ( $item ) {
					return array( 'amount' => number_format( $item['amount'], 2, '.', '' ) ) + $item;
				},
				array_values( $statuses )
			),
			'by_plan'   => array_map(
				function ( $item ) {
					return array( 'revenue' => number_format( $item['revenue'], 2, '.', '' ) ) + $item;
				},
				array_slice( $plans, 0, 100 )
			),
		);
	}

	/**
	 * Serialize the payment fields shown in the admin payment list.
	 *
	 * @param array $order Order row.
	 * @return array
	 */
	
	private static function order( $order ) {
		return array(
			'id'              => (int) $order['order_id'],
			'member_email'    => (string) $order['user_email'],
			'member_name'     => (string) $order['display_name'],
			'membership_id'   => (int) $order['post_id'],
			'membership_name' => wp_strip_all_tags( $order['post_title'] ),
			'subscription_id' => (int) $order['subscription_id'],
			'status'          => (string) $order['status'],
			'type'            => isset( $order['order_type'] ) ? (string) $order['order_type'] : '',
			'gateway'         => (string) $order['payment_method'],
			'transaction_id'  => (string) $order['transaction_id'],
			'amount'          => (string) $order['total_amount'],
			'currency'        => get_option( 'user_registration_payment_currency', 'USD' ),
			'created_at'      => (string) ( isset( $order['order_created_at'] ) ? $order['order_created_at'] : $order['created_at'] ),
		);
	}

	/**
	 * Describe what assigning a plan would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	
	public static function preview_assign_membership( $input ) {
		$request = self::assignment( $input );

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		return sprintf(
			/* translators: 1: plan name, 2: username, 3: email address, 4: end of access. */
			__( 'Give the %1$s plan to %2$s (%3$s), active from today %4$s. No payment is taken and no payment gateway is contacted. It is added like the Add Subscription screen does, with a manual order.', 'user-registration' ),
			$request['plan'],
			$request['user']->user_login,
			$request['user']->user_email,
			$request['form']['expiry_date']
				/* translators: %s: date. */
				? sprintf( __( 'until %s', 'user-registration' ), $request['form']['expiry_date'] )
				: __( 'with no end date', 'user-registration' )
		);
	}

	/**
	 * Assign a plan through the same code as the Add Subscription screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function assign_membership( $input ) {
		$request = self::assignment( $input );

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$result = ( new \WPEverest\URMembership\Admin\Services\SubscriptionService() )->create_admin_subscription( $request['form'] );

		return is_wp_error( $result ) ? $result : self::subscription_by_id( $result['subscription']['ID'] );
	}

	/**
	 * Describe what extending a subscription would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	
	public static function preview_extend_subscription( $input ) {
		$subscription = self::extendable( $input );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		return sprintf(
			/* translators: 1: subscription ID, 2: plan name, 3: email address, 4: current expiry date, 5: new expiry date. */
			__( 'Move the end of subscription #%1$d (%2$s, %3$s) from %4$s to %5$s, like editing the expiry date on the Subscriptions screen. No payment gateway is contacted.', 'user-registration' ),
			$subscription['id'],
			$subscription['membership_name'],
			$subscription['member_email'],
			gmdate( 'Y-m-d', strtotime( $subscription['expiry_date'] ) ),
			$input['expiry_date']
		);
	}

	/**
	 * Extend a subscription through the same code as the Edit Subscription screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function extend_subscription( $input ) {
		$subscription = self::extendable( $input );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$result = ( new \WPEverest\URMembership\Admin\Services\SubscriptionService() )->update_admin_subscription( $input['id'], array( 'expiry_date' => $input['expiry_date'] ) );

		return is_wp_error( $result ) ? $result : self::subscription_by_id( $input['id'] );
	}

	/**
	 * Describe what cancelling a subscription would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	
	public static function preview_cancel_subscription( $input ) {
		$subscription = self::cancellable( $input );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$order   = ( new \WPEverest\URMembership\Admin\Repositories\OrdersRepository() )->get_order_by_subscription( $input['id'] );
		$gateway = (string) ( $order['payment_method'] ?? '' );
		$expiry  = $subscription['expiry_date'] ? strtotime( $subscription['expiry_date'] ) : 0;

		// Matches SubscriptionRepository::cancel_subscription_by_id(): one-time, free and gateway-less orders end at once.
		if ( '' === $gateway || in_array( $order['order_type'] ?? '', array( 'free', 'paid' ), true ) ) {
			$when = __( 'Access ends now.', 'user-registration' );
		} elseif ( $expiry > time() ) {
			/* translators: %s: expiry date. */
			$when = sprintf( __( 'Billing stops and access lasts until %s.', 'user-registration' ), gmdate( 'Y-m-d', $expiry ) );
		} else {
			$when = __( 'Billing stops and access ends now.', 'user-registration' );
		}

		$contact = in_array( $gateway, array( '', 'bank', 'manual', 'free' ), true )
			? __( 'No payment gateway is contacted.', 'user-registration' )
			/* translators: %s: payment gateway, for example stripe. */
			: sprintf( __( 'The subscription is also cancelled at %s.', 'user-registration' ), $gateway );

		return sprintf(
			/* translators: 1: subscription ID, 2: plan name, 3: email address, 4: when access ends, 5: whether a gateway is contacted. */
			__( 'Cancel subscription #%1$d (%2$s, %3$s), the same way members cancel their own. %4$s %5$s The cancellation email is sent if it is turned on.', 'user-registration' ),
			$subscription['id'],
			$subscription['membership_name'],
			$subscription['member_email'],
			$when,
			$contact
		);
	}

	/**
	 * Cancel a subscription through the same code members use to cancel their own.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function cancel_subscription( $input ) {
		$subscription = self::cancellable( $input );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		try {
			$result = ( new \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository() )->cancel_subscription_by_id( $input['id'] );
		} catch ( Exception $e ) {
			$result = array(
				'status'  => false,
				'message' => $e->getMessage(),
			);
		}

		if ( empty( $result['status'] ) ) {
			return UR_Abilities_Error::make( 'ur_abilities_cancel_failed', wp_strip_all_tags( $result['message'] ?? __( 'The subscription could not be cancelled.', 'user-registration' ) ), 502 );
		}

		return self::subscription_by_id( $input['id'] );
	}

	/**
	 * Describe what deleting a subscription would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	
	public static function preview_delete_subscription( $input ) {
		$subscription = self::deletable_subscription( $input );

		return is_wp_error( $subscription ) ? $subscription : sprintf(
			/* translators: 1: subscription ID, 2: plan name, 3: email address. */
			__( 'Permanently delete subscription #%1$d (%2$s, %3$s), like Delete on the Subscriptions screen. If it is still billing, it is cancelled at the payment gateway right away and access ends now. The member is not emailed. This cannot be undone.', 'user-registration' ),
			$subscription['id'],
			$subscription['membership_name'],
			$subscription['member_email']
		);
	}

	/**
	 * Delete a subscription through the same code as the Subscriptions screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	public static function delete_subscription( $input ) {
		$subscription = self::deletable_subscription( $input );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$still_billing = ( new \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository() )->delete_and_cancel_at_gateway( $input['id'] );

		return self::deleted(
			$input['id'],
			$still_billing
				? __( 'Subscription deleted, but it could not be cancelled at its payment gateway. It may still be billing, so cancel it in the gateway dashboard.', 'user-registration' )
				: __( 'Subscription deleted.', 'user-registration' )
		);
	}

	/**
	 * Find a subscription that can be deleted.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	private static function deletable_subscription( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}

		$subscription = self::subscription_by_id( $input['id'] );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$meta = json_decode( wp_unslash( get_post_meta( $subscription['membership_id'], 'ur_membership', true ) ), true );

		return \WPEverest\URMembership\Admin\Services\MembershipService::is_plan_type_available( $meta['type'] ?? '' ) ? $subscription : UR_Abilities_Common::pro_only();
	}

	/**
	 * Answer for a finished delete.
	 *
	 * @param int    $id      ID of what was deleted.
	 * @param string $message Plain sentence about the result.
	 * @return array
	 */
	
	public static function deleted( $id, $message ) {
		return array(
			'id'      => (int) $id,
			'deleted' => true,
			'message' => $message,
		);
	}

	/**
	 * Check an assignment request and build the Add Subscription form fields for it.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error User, plan name and form fields.
	 */
	
	private static function assignment( $input ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}

		$user = get_userdata( $input['member_id'] );
		$plan = get_post( $input['membership_id'] );
		$meta = $plan ? json_decode( wp_unslash( get_post_meta( $plan->ID, 'ur_membership', true ) ), true ) : array();

		if ( ! $user || ! $plan || 'ur_membership' !== $plan->post_type || 'publish' !== $plan->post_status || empty( $meta ) ) {
			return UR_Abilities_Common::not_found();
		}

		if ( ! \WPEverest\URMembership\Admin\Services\MembershipService::is_plan_type_available( $meta['type'] ?? '' ) ) {
			return UR_Abilities_Common::pro_only();
		}

		$existing = ( new \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository() )->query(
			array(
				'user_id'  => $user->ID,
				'item_id'  => $plan->ID,
				'per_page' => 100,
			)
		);

		foreach ( $existing['items'] as $subscription ) {
			if ( in_array( $subscription->status, array( 'active', 'trial', 'pending' ), true ) ) {
				return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'This member already has this plan. Extend the subscription instead.', 'user-registration' ) );
			}
		}

		$expiry = '';

		if ( 'subscription' === ( $meta['type'] ?? '' ) ) {
			$expiry = ! empty( $input['expiry_date'] ) ? $input['expiry_date'] : \WPEverest\URMembership\Admin\Services\SubscriptionService::get_expiry_date( current_time( 'Y-m-d' ), $meta['subscription']['duration'] ?? '', $meta['subscription']['value'] ?? 1 );

			if ( ! $expiry || $expiry <= current_time( 'Y-m-d' ) ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_invalid_date', __( 'Give an expiry date after today for this recurring plan.', 'user-registration' ) );
			}
		}

		return array(
			'user' => $user,
			'plan' => wp_strip_all_tags( $plan->post_title ),
			'form' => array(
				'member'          => $user->ID,
				'plan'            => $plan->ID,
				'status'          => 'active',
				'payment_gateway' => 'manual',
				'expiry_date'     => $expiry,
			),
		);
	}

	/**
	 * Find a subscription whose end date may be moved without a payment gateway billing on the old date.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	private static function extendable( $input ) {
		$subscription = self::changeable_subscription( $input['id'] );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		// Lifetime plans store an empty or all-zero expiry date.
		if ( strtotime( $subscription['expiry_date'] ) <= 0 ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'This subscription has no end date, so it cannot be extended.', 'user-registration' ) );
		}

		$order   = ( new \WPEverest\URMembership\Admin\Repositories\OrdersRepository() )->get_order_by_subscription( $input['id'] );
		$gateway = (string) ( $order['payment_method'] ?? '' );

		if ( ! in_array( $gateway, array( '', 'bank', 'manual', 'free' ), true ) ) {
			/* translators: %s: payment gateway, for example stripe. */
			return UR_Abilities_Error::conflict( 'ur_abilities_gateway_billed', sprintf( __( 'This subscription is billed by %s, which would still charge on the old date. Change it in the payment gateway instead.', 'user-registration' ), $gateway ) );
		}

		if ( $input['expiry_date'] <= gmdate( 'Y-m-d', strtotime( $subscription['expiry_date'] ) ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_date', __( 'The new expiry date must be later than the current one.', 'user-registration' ) );
		}

		return $subscription;
	}

	/**
	 * Find a subscription that may be cancelled.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	
	private static function cancellable( $input ) {
		return self::changeable_subscription( $input['id'] );
	}

	/**
	 * Find a live subscription that is not already set to cancel.
	 *
	 * @param int $id Subscription ID.
	 * @return array|WP_Error
	 */
	
	private static function changeable_subscription( $id ) {
		if ( ! UR_Abilities_Common::membership_ready() ) {
			return UR_Abilities_Common::membership_unavailable();
		}

		$subscription = self::subscription_by_id( $id );

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$meta = json_decode( wp_unslash( get_post_meta( $subscription['membership_id'], 'ur_membership', true ) ), true );

		if ( ! \WPEverest\URMembership\Admin\Services\MembershipService::is_plan_type_available( $meta['type'] ?? '' ) ) {
			return UR_Abilities_Common::pro_only();
		}

		if ( ! in_array( $subscription['status'], array( 'active', 'trial' ), true ) ) {
			/* translators: %s: subscription status. */
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', sprintf( __( 'This subscription is %s, so it cannot be changed.', 'user-registration' ), $subscription['status'] ) );
		}

		if ( get_user_meta( $subscription['member_id'], 'urm_pending_cancel_' . $id, true ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'This subscription is already set to cancel.', 'user-registration' ) );
		}

		return $subscription;
	}

	/**
	 * Read one subscription in the shape the subscription abilities return.
	 *
	 * @param int $id Subscription ID.
	 * @return array|WP_Error
	 */
	
	private static function subscription_by_id( $id ) {
		$row = ( new \WPEverest\URMembership\Admin\Repositories\SubscriptionRepository() )->retrieve( $id );

		return $row ? self::subscription( (object) $row ) : UR_Abilities_Common::not_found();
	}

	/**
	 * Serialize only documented subscription fields.
	 *
	 * @param object $subscription Subscription row.
	 * @return array
	 */
	
	private static function subscription( $subscription ) {
		$user = get_userdata( $subscription->user_id );

		return array(
			'id'                => (int) $subscription->ID,
			'member_id'         => (int) $subscription->user_id,
			'member_email'      => $user ? $user->user_email : '',
			'membership_id'     => (int) $subscription->item_id,
			'membership_name'   => wp_strip_all_tags( get_the_title( $subscription->item_id ) ),
			'status'            => (string) $subscription->status,
			'start_date'        => (string) $subscription->start_date,
			'expiry_date'       => (string) $subscription->expiry_date,
			'next_billing_date' => (string) $subscription->next_billing_date,
			'billing_amount'    => (string) $subscription->billing_amount,
		);
	}
}
