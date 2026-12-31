<?php
/**
 * SubscriptionService.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Services;

use DateTime;
use WPEverest\URM\Mollie\Services\PaymentService as MollieService;
use WPEverest\URMembership\Admin\Repositories\MembershipGroupRepository;
use WPEverest\URMembership\Admin\Repositories\MembershipRepository;
use WPEverest\URMembership\Admin\Repositories\MembersRepository;
use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository;
use WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository;
use WPEverest\URMembership\Admin\Repositories\OrdersRepository;
use WPEverest\URMembership\Admin\Repositories\SubscriptionRepository;
use WPEverest\URMembership\Admin\Services\Paypal\PaypalService;
use WPEverest\URMembership\Admin\Services\Stripe\StripeService;
use WPEverest\URMembership\Admin\Services\MembersService;
use WPEverest\URMembership\Admin\Services\UpgradeMembershipService;
use WPEverest\URMembership\Admin\Services\CouponService;
use WPEverest\URMembership\Admin\Services\Paypal\NewPaypalService;
use WPEverest\URMembership\Local_Currency\Admin\CoreFunctions;

/**
 * SubscriptionService class.
 */
class SubscriptionService {

	/**
	 * Members subscription repository.
	 *
	 * @var mixed
	 */
	protected $members_subscription_repository;

	/**
	 * Members orders repository.
	 *
	 * @var mixed
	 */
	protected $members_orders_repository;

	/**
	 * Membership repository.
	 *
	 * @var mixed
	 */
	protected $membership_repository;

	/**
	 * Orders repository.
	 *
	 * @var mixed
	 */
	protected $orders_repository;

	/**
	 * Subscription repository.
	 *
	 * @var mixed
	 */
	protected $subscription_repository;

	/**
	 * Construct.
	 */
	public function __construct() {
		$this->members_subscription_repository = new MembersSubscriptionRepository();
		$this->subscription_repository         = new SubscriptionRepository();
		$this->members_orders_repository       = new MembersOrderRepository();
		$this->membership_repository           = new MembershipRepository();
		$this->orders_repository               = new OrdersRepository();
	}

	/**
	 * Prepare data for subscriptions
	 *
	 * @param mixed $data Data.
	 * @param mixed $member Member.
	 *
	 * @return array
	 * @throws \Exception Thrown when the request fails.
	 */
	public function prepare_subscription_data( $data, $member ) {

		$current_user    = wp_get_current_user();
		$membership      = get_post( $data['membership_data']['membership'], ARRAY_A );
		$membership_meta = json_decode( wp_unslash( get_post_meta( $membership['ID'], 'ur_membership', true ) ), true );
		$status          = 'pending';

		$is_team_membership   = false;
		$is_team_subscription = false;
		$is_team_one_time     = false;
		$team_duration_value  = null;
		$team_duration_period = null;
		$billing_amount       = $membership_meta['amount'] ?? 0;

		if ( isset( $data['team'] ) && ! empty( $data['team'] ) ) {
			$team_data      = $data['team'];
			$team_plan_type = isset( $team_data['team_plan_type'] ) ? $team_data['team_plan_type'] : null;

			if ( 'subscription' === $team_plan_type || 'one-time' === $team_plan_type ) {
				$is_team_membership      = true;
				$is_team_subscription    = ( 'subscription' === $team_plan_type );
				$is_team_one_time        = ( 'one-time' === $team_plan_type );
				$team_duration_value_raw = isset( $team_data['team_duration_value'] ) ? $team_data['team_duration_value'] : null;
				if ( null !== $team_duration_value_raw && '' !== trim( (string) $team_duration_value_raw ) ) {
					$team_duration_value = absint( $team_duration_value_raw );
					$team_duration_value = ( 0 !== $team_duration_value ) ? $team_duration_value : null;
				} else {
					$team_duration_value = null;
				}
				$team_duration_period = isset( $team_data['team_duration_period'] ) ? sanitize_text_field( $team_data['team_duration_period'] ) : null;

				$seat_model = isset( $team_data['seat_model'] ) ? $team_data['seat_model'] : 'fixed';

				if ( 'fixed' === $seat_model ) {
					$billing_amount = isset( $team_data['team_price'] ) ? floatval( $team_data['team_price'] ) : 0;
				} else {
					$pricing_model = isset( $team_data['pricing_model'] ) ? $team_data['pricing_model'] : 'per_seat';
					$team_seats    = isset( $data['team_seats'] ) ? absint( $data['team_seats'] ) : 0;

					if ( 'per_seat' === $pricing_model ) {
						$per_seat_price = isset( $team_data['per_seat_price'] ) ? floatval( $team_data['per_seat_price'] ) : 0;
						$billing_amount = $team_seats * $per_seat_price;
					} elseif ( 'tier' === $pricing_model ) {
						if ( isset( $data['tier'] ) && isset( $data['tier']['tier_per_seat_price'] ) ) {
							$tier_per_seat_price = floatval( $data['tier']['tier_per_seat_price'] );
							$billing_amount      = $team_seats * $tier_per_seat_price;
						}
					}
				}
			}
		}

		if ( $is_team_subscription && $team_duration_value && $team_duration_period ) {
			$expiry_date = self::get_expiry_date( $data['membership_data']['start_date'], $team_duration_period, $team_duration_value );
			$status      = 'pending';
		} elseif ( $is_team_one_time ) {
			$expiry_date = '';
			$status      = 'pending';
		} elseif ( 'subscription' == $membership_meta['type'] ) { // TODO: calculate with trail date.
			$expiry_date = self::get_expiry_date( $data['membership_data']['start_date'], $membership_meta['subscription']['duration'], $membership_meta['subscription']['value'] );
			$status      = 'pending';
		}

		// UR-4386: a ONE-TIME (paid) plan fully covered by a 100% coupon is a free order (no gateway),
		// so activate it immediately like a free plan. Subscriptions are excluded here — they are
		// activated by their gateway flow (e.g. the Stripe delayed-start schedule).
		$is_full_discount_paid = false;
		if ( 'paid' === $membership_meta['type'] && ! empty( $data['coupon_data'] ) ) {
			$plan_amount           = floatval( $membership_meta['amount'] ?? 0 );
			$discount_type         = $data['coupon_data']['coupon_discount_type'] ?? 'fixed';
			$discount_value        = floatval( $data['coupon_data']['coupon_discount'] ?? 0 );
			$discount              = ( 'percent' === $discount_type ) ? ( $plan_amount * $discount_value / 100 ) : $discount_value;
			$is_full_discount_paid = ( $plan_amount > 0 ) && ( 0.0 === round( max( 0, $plan_amount - $discount ), 2 ) );
		}

		// Only auto-activate for admin Members UI (or free / 100% coupon). A logged-in
		// administrator submitting a frontend/preview form must still start as pending.
		$is_frontend      = isset( $data['context'] ) && 'frontend' === $data['context'];
		$is_admin_created = ! $is_frontend && 0 !== (int) $current_user->ID;

		if ( $is_admin_created || 'free' == $membership_meta['type'] || $is_full_discount_paid ) {
			$status = 'active';
		}

		if ( 0 != $current_user->ID ) {
			$is_purchasing_multiple = isset( $data['is_purchasing_multiple'] ) && ur_string_to_bool( $data['is_purchasing_multiple'] );

			if ( $is_purchasing_multiple && 'free' != $membership_meta['type'] ) {
				$status = 'pending';
			}
		}

		if ( $is_team_subscription && $team_duration_period ) {
			$billing_cycle = $team_duration_period;
		} elseif ( $is_team_one_time ) {
			$billing_cycle = '';
		} else {
			$billing_cycle = ( 'subscription' === $membership_meta['type'] ) ? $membership_meta['subscription']['duration'] : '';
		}

		$subscription_data = array(
			'user_id'           => $member->ID,
			'item_id'           => $membership['ID'],
			'start_date'        => $data['membership_data']['start_date'],
			'expiry_date'       => $expiry_date ?? '',
			'next_billing_date' => $expiry_date ?? '',
			'billing_amount'    => $billing_amount,
			'status'            => $status,
			'cancel_sub'        => $membership_meta['cancel_subscription'] ?? 'immediately',
			'billing_cycle'     => $billing_cycle,
		);

		if ( isset( $data['coupon_data'] ) && ! empty( $data['coupon_data'] ) ) {
			$subscription_data['coupon'] = $data['coupon_data']['coupon_code'];
		}

		if ( isset( $membership_meta['trial_status'] ) && 'on' == $membership_meta['trial_status'] ) {

			$trial_data = array(
				'trial_start_date' => date( 'Y-m-d' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
				'trial_end_date'   => self::get_expiry_date( date( 'Y-m-d' ), $membership_meta['trial_data']['duration'], $membership_meta['trial_data']['value'] ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			);

			$subscription_data               = array_merge( $subscription_data, $trial_data );
			$subscription_data['start_date'] = $trial_data['trial_end_date'];

			if ( $is_team_one_time ) {
				$subscription_data['expiry_date'] = '';
			} elseif ( $is_team_subscription && $team_duration_value && $team_duration_period ) {
				$subscription_data['expiry_date'] = self::get_expiry_date( $trial_data['trial_end_date'], $team_duration_period, $team_duration_value );
			} else {
				$subscription_data['expiry_date'] = self::get_expiry_date( $trial_data['trial_end_date'], $membership_meta['subscription']['duration'], $membership_meta['subscription']['value'] );
			}
			$subscription_data['next_billing_date'] = $subscription_data['expiry_date'];
		}

		return $subscription_data;
	}

	/**
	 * Get Expiry date
	 *
	 * @param mixed $start_date Start date.
	 * @param mixed $period Period.
	 * @param mixed $value Value.
	 *
	 * @return false|string
	 * @throws \Exception Thrown when the request fails.
	 */
	public static function get_expiry_date( $start_date, $period, $value ) {
		$allowed_periods = array( 'day', 'week', 'month', 'year' );
		if ( ! in_array( $period, $allowed_periods ) ) {
			return false;
		}
		$start_date    = new \DateTime( $start_date ?? '' );
		$interval_spec = 'P' . $value . strtoupper( substr( $period, 0, 1 ) );
		$interval      = new \DateInterval( $interval_spec );
		$start_date->add( $interval );

		return $start_date->format( 'Y-m-d' );
	}

	/**
	 * Cancel subscription
	 *
	 * @param mixed $order Order.
	 * @param mixed $subscription Subscription.
	 *
	 * @param mixed $force_cancel Force cancel.
	 *
	 * @return array|bool[]|void
	 */
	public function cancel_subscription( $order, $subscription, $force_cancel = false ) {
		switch ( $order['payment_method'] ?? '' ) {
			case 'paypal':
				$paypal_service = new NewPaypalService();

				return $paypal_service->cancel_subscription( $order, $subscription, $force_cancel );

			case 'stripe':
				$stripe_service = new StripeService();

				return $stripe_service->cancel_subscription( $order, $subscription, $force_cancel );

			case 'mollie':
				$mollie_service = new MollieService();

				return $mollie_service->cancel_subscription( $order, $subscription );
			case 'bank':
			case 'manual':
				// No gateway holds these subscriptions, so there is nothing to stop remotely.
				return array( 'status' => true );
			default:
				// The fourth argument tells a gateway add-on whether the cancel is immediate, so it only ends access right away then.
				return apply_filters( 'user_registration_membership_cancel_subscription', array( 'status' => false ), $order, $subscription, $force_cancel );
		}
	}
	/**
	 * Ask the payment gateway to reactivate a canceled subscription.
	 *
	 * A subscription with no payment method (admin-assigned) or paid by bank transfer has no gateway, so it reactivates locally.
	 *
	 * @param array $order        Order the subscription belongs to.
	 * @param array $subscription Subscription row.
	 *
	 * @return array{status: bool, message?: string} Gateway outcome; `status` is false when the gateway refuses.
	 */
	public function reactivate_subscription( $order, $subscription ) {
		$logger   = ur_get_logger();
		$response = array( 'status' => false );
		switch ( $order['payment_method'] ?? '' ) {
			case 'paypal':
				$paypal_service = new NewPaypalService();
				$logger->notice( 'PayPal reactivation Reached', array( 'source' => 'urm-reactivation-log' ) );
				return $paypal_service->reactivate_subscription( $subscription['subscription_id'] );
			case 'stripe':
				$stripe_service = new StripeService();
				return $stripe_service->reactivate_subscription( $subscription['subscription_id'] );
			case '':
			case 'bank':
				return array( 'status' => true );
			default:
				return apply_filters( 'urm_reactivate_membership_subscription', $response, $order, $subscription );
		}
	}
	/**
	 * Daily membership renewal check.
	 */
	public function daily_membership_renewal_check() {
		$days_before_value = get_option( 'user_registration_membership_renewal_reminder_days_before', 1 );

		if ( $days_before_value <= 0 ) {
			return;
		}
		$period        = get_option( 'user_registration_membership_renewal_reminder_period', 'weeks' );
		$value_in_days = convert_to_days( $days_before_value, $period );

		// Ideal target = today + lead time. Look back so a missed cron day can still catch up;
		// urm_billing_reminder_sent_for_date_{subscription_id} dedupes per billing cycle (same pattern as ended email).
		$lookback_days = (int) apply_filters( 'urm_reminder_email_lookback_days', 7 );
		$lookback_days = max( 0, $lookback_days );

		$window_end   = ( new \DateTime( 'today' ) )->modify( "+{$value_in_days} day" )->format( 'Y-m-d' );
		$window_start = ( new \DateTime( $window_end ) )->modify( "-{$lookback_days} day" )->format( 'Y-m-d' );
		// Never remind for billing dates already in the past.
		$today = ( new \DateTime( 'today' ) )->format( 'Y-m-d' );
		if ( $window_start < $today ) {
			$window_start = $today;
		}

		$subscriptions = $this->members_subscription_repository->get_about_to_expire_subscriptions( $window_start, $window_end );

		if ( empty( $subscriptions ) ) {
			return;
		}
		$email_service = new EmailService();
		foreach ( $subscriptions as $subscription ) {
			$user_id = $subscription['member_id'];

			// Skip memberships already scheduled to cancel; they will not renew, so no renewal reminder.
			if ( get_user_meta( $user_id, 'urm_pending_cancel_' . ( $subscription['subscription_id'] ?? '' ), true ) ) {
				continue;
			}

			// Keyed per subscription so a user with several subscriptions in the window is not re-sent; legacy user-level key still honored.
			$sent_key = 'urm_billing_reminder_sent_for_date_' . $subscription['subscription_id'];
			if ( get_user_meta( $user_id, $sent_key, true ) === $subscription['next_billing_date'] || get_user_meta( $user_id, 'urm_billing_reminder_sent_for_date', true ) === $subscription['next_billing_date'] ) {
				continue;
			}
			// A subscription created under manual renewal gets the expiring soon email instead.
			if ( 'automatic' !== urm_get_renewal_behaviour( $user_id, $subscription['subscription_id'] ) ) {
				continue;
			}

			// An email that was not sent leaves the cycle open, so a later run can still send it.
			if ( false === $email_service->send_email( $subscription, 'membership_renewal' ) ) {
				continue;
			}
			update_user_meta( $user_id, $sent_key, $subscription['next_billing_date'] );
		}
	}

	/**
	 * Send cancel emails.
	 *
	 * @param mixed $subscription_id Subscription id.
	 *
	 * @return void
	 */
	public function send_cancel_emails( $subscription_id ) {
		$email_service             = new EmailService();
		$current_user_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription_id, false );

		$member_id = $current_user_subscription['user_id'];

		// Scoped to this subscription, not the member's most recent order overall.
		$latest_order = $this->orders_repository->get_order_by_subscription( $subscription_id );

		$membership = $this->membership_repository->get_single_membership_by_ID( $current_user_subscription['item_id'] );

		$membership_metas          = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$membership_metas['title'] = $membership['post_title'];

		$subscription = $this->members_subscription_repository->get_member_subscription( $member_id );

		$email_data = array(
			'subscription'     => $subscription,
			'subscription_id'  => $subscription_id,
			'order'            => $latest_order,
			'membership_metas' => $membership_metas,
			'member_id'        => $member_id,
		);
		$email_service->send_email( $email_data, 'membership_cancellation_email_user' );
		$email_service->send_email( $email_data, 'membership_cancellation_email_admin' );
	}

	/**
	 * Get membership plan details.
	 *
	 * @param mixed $data Data.
	 *
	 * @return array
	 */
	public function get_membership_plan_details( $data ) {
		$currencies = ur_payment_integration_get_currencies();
		$currency   = get_option( 'user_registration_payment_currency', 'USD' );
		$symbol     = $currencies[ $currency ]['symbol'];

		$subscription_id = '';
		$member_order    = null;

		if ( ! empty( $data['context'] ) && 'thank_you_page' === $data['context'] && ! empty( $data['transaction_id'] ) ) {
			$order_by_txn = $this->orders_repository->get_order_by_transaction_id( $data['transaction_id'] );

			// Only trust this order if it belongs to the member the page is rendered for,
			// otherwise a submitted transaction_id could surface another member's order.
			if ( ! empty( $order_by_txn ) && ! empty( $order_by_txn['ID'] )
				&& isset( $order_by_txn['user_id'], $data['member_id'] )
				&& (int) $order_by_txn['user_id'] === (int) $data['member_id']
			) {
				$member_order = $order_by_txn;
			}
		}

		if ( isset( $data['subscription']['ID'] ) ) {
			$subscription_id = $data['subscription']['ID'];
		} elseif ( ! empty( $data['subscription_id'] ) ) {
			$subscription_id = $data['subscription_id'];
		}

		// Trust a caller-supplied order only when it matches the resolved subscription, so a caller's own mis-derived order can't bypass the lookup below.
		if ( empty( $member_order ) && ! empty( $data['order'] ) ) {
			$candidate_order = $data['order'];
			if ( empty( $candidate_order['ID'] ) && ! empty( $candidate_order['order_id'] ) ) {
				$candidate_order['ID'] = $candidate_order['order_id'];
			}
			if ( empty( $subscription_id ) || (int) ( $candidate_order['subscription_id'] ?? 0 ) === (int) $subscription_id ) {
				$member_order = $candidate_order;
			}
		}

		if ( empty( $subscription_id ) && ! empty( $member_order['subscription_id'] ) ) {
			$subscription_id = $member_order['subscription_id'];
		}

		// Scope the order lookup to this subscription rather than the member's most recent order.
		if ( empty( $member_order ) && ! empty( $subscription_id ) ) {
			$member_order = $this->orders_repository->get_order_by_subscription( $subscription_id );
		}

		// Only fall back member-wide when no subscription resolved at all - one with no order of its own must not inherit another's data.
		if ( empty( $member_order ) && empty( $subscription_id ) ) {
			$member_order    = $this->members_orders_repository->get_member_orders( $data['member_id'] );
			$subscription_id = ! empty( $member_order ) ? ( $member_order['subscription_id'] ?? '' ) : '';
		}

		$subscription  = $this->members_subscription_repository->get_subscription_by_subscription_id( $subscription_id );
		$membership_id = isset( $data['membership'] ) ? $data['membership'] : ( isset( $subscription['item_id'] ) ? $subscription['item_id'] : 0 );
		$membership    = $this->membership_repository->get_single_membership_by_ID( $membership_id );

		$membership_metas               = ! empty( $membership['meta_value'] ) ? wp_unslash( json_decode( $membership['meta_value'], true ) ) : array();
		$membership_metas['post_title'] = $membership['post_title'] ?? '';
		$order                          = ! empty( $member_order['ID'] ) ? $this->orders_repository->get_order_detail( $member_order['ID'] ) : array();
		$total                          = $order['total_amount'] ?? 0;
		$membership_tab_url             = esc_url( ur_get_my_account_url() . 'ur-membership' );

		$order_repository = new OrdersRepository();
		$local_currency   = ! empty( $order['order_id'] ) ? $order_repository->get_order_meta_by_order_id_and_meta_key( $order['order_id'], 'local_currency' ) : array();

		$currency = ! empty( $local_currency['meta_value'] ) ? $local_currency['meta_value'] : $currency;
		$symbol   = ur_get_currency_symbol( $currency );

		// Convert the plan's base price into $currency so it matches $symbol/$total above.
		$plan_amount = isset( $membership_metas['amount'] ) ? (float) $membership_metas['amount'] : 0;

		if (
			get_option( 'user_registration_payment_currency', 'USD' ) !== $currency &&
			! empty( $membership_metas['local_currency'] ) &&
			ur_string_to_bool( $membership_metas['local_currency']['is_enable'] ) &&
			class_exists( CoreFunctions::class )
		) {
			$plan_zone_id = CoreFunctions::ur_get_zone_id_by_currency( $membership_metas['local_currency'], $currency );

			if ( ! empty( $plan_zone_id ) ) {
				$plan_pricing_data = CoreFunctions::ur_get_pricing_zone_by_id( $plan_zone_id );
				$plan_amount       = CoreFunctions::ur_get_amount_after_conversion( $plan_amount, $currency, $plan_pricing_data, $membership_metas['local_currency'], $plan_zone_id );
			}
		}

		if ( ! empty( $data['context'] ) && 'thank_you_page' == $data['context'] ) {
			$data['payment_method'] = ! empty( $member_order['payment_method'] ) ? $member_order['payment_method'] : '';
			$data['transaction_id'] = ! empty( $member_order['transaction_id'] ) ? $member_order['transaction_id'] : '';
		}

		if ( ! empty( $order['coupon'] ) && isset( $membership_metas ) && ( 'paid' === $membership_metas['type'] || ( 'subscription' === $membership_metas['type'] && 'on' !== ( $order['trial_status'] ?? '' ) ) ) ) {
			$coupon_meta       = ur_get_coupon_meta_by_code( $order['coupon'] );
			$order_coupon_meta = $order_repository->get_order_meta_by_order_id_and_meta_key( $order['order_id'], 'coupon_data' );

			if ( empty( $order_coupon_meta['meta_value'] ) && 'bank' !== $order['payment_method'] ) {
				// Legacy order: total_amount stored pre-discount — recompute discounted total for display.
				if ( ! empty( $coupon_meta ) ) {
					$coupon_discount = isset( $coupon_meta->coupon_discount ) ? (float) $coupon_meta->coupon_discount : 0;
					$discount_amount = ( isset( $coupon_meta->coupon_discount_type ) && 'fixed' === $coupon_meta->coupon_discount_type ) ? $coupon_discount : $order['total_amount'] * $coupon_discount / 100;
					$total           = $order['total_amount'] - $discount_amount;
				} else {
					$coupon_discount = isset( $order['coupon_discount'] ) ? (float) $order['coupon_discount'] : 0;
					$discount_amount = ( isset( $order['coupon_discount_type'] ) && 'fixed' === $order['coupon_discount_type'] ) ? $coupon_discount : $order['total_amount'] * $coupon_discount / 100;
					$total           = $order['total_amount'] - $discount_amount;
				}
			}
			// New orders have coupon_data meta — total_amount already reflects the actual paid amount.
		}
		$billing_cycle = ( 'subscription' === ( $membership_metas['type'] ?? '' ) ) ? ( ( 'day' === $membership_metas['subscription']['duration'] ) ? esc_html( 'Daily', 'user-registration' ) : ( esc_html( ucfirst( $membership_metas['subscription']['duration'] . 'ly' ) ) ) ) : 'N/A'; // phpcs:ignore WordPress.CodeAnalysis.EscapedNotTranslated.Found -- The escaped text is left unchanged because translating it would change the output.
		$trial_period  = ( 'subscription' === ( $membership_metas['type'] ?? '' ) && 'on' === ( $order['trial_status'] ?? '' ) ) ? ( $membership_metas['trial_data']['value'] . ' ' . $membership_metas['trial_data']['duration'] . ( $membership_metas['trial_data']['value'] > 1 ? 's' : '' ) ) : 'N/A';

		$next_billing_date = 'subscription' === ( $membership_metas['type'] ?? '' ) && ! empty( $subscription['next_billing_date'] ) ? date( 'Y, F d', strtotime( $subscription['next_billing_date'] ) ) : 'N/A'; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
		$expiry_date       = 'subscription' === ( $membership_metas['type'] ?? '' ) && ! empty( $subscription['expiry_date'] ) ? date( 'Y, F d', strtotime( $subscription['expiry_date'] ) ) : 'N/A'; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
		$trial_start_date  = 'subscription' === ( $membership_metas['type'] ?? '' ) && 'on' === ( $order['trial_status'] ?? '' ) && ! empty( $subscription['trial_start_date'] ) ? date( 'Y, F d', strtotime( $subscription['trial_start_date'] ) ) : 'N/A'; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
		$trial_end_date    = 'subscription' === ( $membership_metas['type'] ?? '' ) && 'on' === ( $order['trial_status'] ?? '' ) && ! empty( $subscription['trial_end_date'] ) ? date( 'Y, F d', strtotime( $subscription['trial_end_date'] ) ) : 'N/A'; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
		$membership_type   = ucwords( $membership_metas['type'] ?? '' ) == 'Paid' ? __( 'One-Time Payment', 'user-registration' ) : ucwords( $membership_metas['type'] ?? '' );

		$team_data  = null;
		$team_seats = null;
		$tier_info  = null;
		if ( ! empty( $member_order['ID'] ) ) {
			$ordermeta_table = $this->orders_repository->wpdb()->prefix . 'ur_membership_ordermeta';
			$team_id         = $this->orders_repository->wpdb()->get_var(
				$this->orders_repository->wpdb()->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolated query is left unchanged in this standards pass.
					"SELECT meta_value FROM {$ordermeta_table} WHERE meta_key=%s AND order_id=%d LIMIT 1",
					// phpcs:enable
					'urm_team_id',
					$member_order['ID'] // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query preparation is left unchanged in this standards pass.
				)
			);

			if ( ! empty( $team_id ) ) {
				$team_data  = get_post_meta( $team_id, 'urm_team_data', true );
				$team_seats = get_post_meta( $team_id, 'urm_team_seats', true );
				$tier_info  = get_post_meta( $team_id, 'urm_tier_info', true );
			}
		}

		$return_array = array(
			'username'                          => esc_html( ucwords( isset( $data['username'] ) ? $data['username'] : '' ) ),
			'membership_plan_name'              => esc_html( ucwords( $membership_metas['post_title'] ) ),
			'membership_plan_type'              => esc_html( $membership_type ),
			'membership_plan_payment_method'    => esc_html( ucwords( $order['payment_method'] ?? ( $data['payment_method'] ?? '' ) ) ),
			'membership_plan_trial_status'      => esc_html( ucwords( $order['trial_status'] ?? '' ) ),
			'membership_plan_trial_start_date'  => esc_html( $trial_start_date ),
			'membership_plan_trial_end_date'    => esc_html( $trial_end_date ),
			'membership_plan_trial_period'      => esc_html( $trial_period ),
			'membership_plan_next_billing_date' => esc_html( $next_billing_date ),
			'membership_plan_expiry_date'       => esc_html( $expiry_date ),
			'membership_plan_status'            => isset( $subscription['status'] ) ? esc_html( ucwords( $subscription['status'] ) ) : '',
			'membership_plan_payment_date'      => ! empty( $order['created_at'] ) ? esc_html( date( 'Y, F d', strtotime( $order['created_at'] ) ) ) : '', // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			'membership_plan_billing_cycle'     => esc_html( ucwords( $billing_cycle ) ),
			'membership_plan_payment_amount'    => ( ! empty( $currencies[ $currency ]['symbol_pos'] ) && 'left' === $currencies[ $currency ]['symbol_pos'] ) ? $symbol . number_format( $plan_amount, 2 ) : number_format( $plan_amount, 2 ) . $symbol,
			'membership_plan_payment_status'    => esc_html( ucwords( $order['status'] ?? '' ) ),
			'membership_plan_trial_amount'      => ( ! empty( $currencies[ $currency ]['symbol_pos'] ) && 'left' === $currencies[ $currency ]['symbol_pos'] ) ? $symbol . number_format( ( 'on' === ( $order['trial_status'] ?? '' ) ) ? ( $order['total_amount'] ?? 0 ) : 0, 2 ) : number_format( ( 'on' === ( $order['trial_status'] ?? '' ) ) ? ( $order['total_amount'] ?? 0 ) : 0, 2 ) . $symbol,
			'membership_plan_coupon_discount'   => (
				isset( $order['coupon_discount'] )
					? (
						( isset( $order['coupon_discount_type'] ) && 'percent' == $order['coupon_discount_type'] )
							? $order['coupon_discount'] . '%'
							: $symbol . $order['coupon_discount']
					)
					: (
						isset( $coupon_meta->coupon_discount )
							? (
								( isset( $coupon_meta->coupon_discount_type ) && 'percent' == $coupon_meta->coupon_discount_type )
									? $coupon_meta->coupon_discount . '%'
									: $symbol . $coupon_meta->coupon_discount
							)
							: ''
					)
			),
			'membership_plan_coupon'            => esc_html( $order['coupon'] ?? '' ),
			'membership_plan_total'             => ( ! empty( $currencies[ $currency ]['symbol_pos'] ) && 'left' === $currencies[ $currency ]['symbol_pos'] ) ? $symbol . number_format( $total, 2 ) : number_format( $total, 2 ) . $symbol,
			'membership_renewal_link'           => "<a href=$membership_tab_url>" . __( 'Renew Now', 'user-registration' ) . '</a>',
			'membership_plan_transaction_id'    => ! empty( $data['transaction_id'] ) ? $data['transaction_id'] : '',
			// Raw date for the {{payment_date}} smart tag, so it resolves to this subscription-scoped order instead of falling back to the member's most recent order.
			'payment_date'                      => ! empty( $order['created_at'] ) ? esc_html( $order['created_at'] ) : '',
		);

		if ( ! empty( $team_data ) ) {
			$return_array['team'] = $team_data;
		}
		if ( ! empty( $team_seats ) ) {
			$return_array['team_seats'] = $team_seats;
		}
		if ( ! empty( $tier_info ) ) {
			$return_array['tier'] = $tier_info;
		}

		return $return_array;
	}

	/**
	 * Handles the membership upgrade process.
	 *
	 * This function is called when a user chooses to upgrade their membership. It calculates the upgrade cost, cancels the previous subscription,
	 * creates a new order and redirects the user to the payment gateway.
	 *
	 * @param array $data The data passed from the front end.
	 *
	 * @return array The response from the payment gateway.
	 */
	public function upgrade_membership( $data ) {
		// Serialize checkout writes with scheduled switching and payment webhooks.
		$lock_name = NewPaypalService::SUBSCRIPTION_ROW_LOCK_PREFIX . absint( $data['current_subscription_id'] ?? 0 );
		$lock      = $this->subscription_repository->acquire_lock( $lock_name );
		if ( false === $lock ) {
			return array(
				'response' => array(
					'status'  => false,
					'message' => __( 'A membership update is in progress. Please try again.', 'user-registration' ),
				),
			);
		}
		try {
			wp_cache_delete( get_current_user_id(), 'user_meta' );
			return $this->upgrade_membership_under_lock( $data );
		} finally {
			if ( true === $lock ) {
				$this->subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Execute an upgrade while its subscription row is locked.
	 *
	 * @param array $data Checkout data.
	 * @return array Checkout response.
	 */
	private function upgrade_membership_under_lock( $data ) {
		$order_service = new OrderService();

		$current_subscription_id = $data['current_subscription_id'];
		$subscription            = $this->subscription_repository->retrieve( $data['current_subscription_id'] );

		if ( empty( $subscription ) || get_current_user_id() !== (int) $subscription['user_id'] ) {
			return array(
				'response' => array(
					'status'  => false,
					'message' => __( 'You do not have permission to upgrade this subscription.', 'user-registration' ),
				),
			);
		}

		// Always derive the current membership from the verified subscription, not the client-submitted value.
		$data['current_membership_id'] = (int) $subscription['item_id'];

		// Re-check eligibility under the lock so the path is validated against the same state that is executed.
		$eligibility = $this->can_upgrade( $data );
		if ( empty( $eligibility['status'] ) ) {
			return array(
				'response' => array(
					'status'  => false,
					'message' => $eligibility['message'],
				),
			);
		}

		if ( $this->has_clearing_paypal_payment( $subscription['ID'] ?? 0 ) ) {
			return array(
				'response' => array(
					'status'  => false,
					'message' => self::clearing_payment_message(),
				),
			);
		}

		$user                                      = get_userdata( $subscription['user_id'] );
		$payment_method                            = $data['selected_pg'];
		$membership                                = $this->membership_repository->get_single_membership_by_ID( $subscription['item_id'] );
		$current_membership_details                = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$current_membership_details['post_title']  = $membership['post_title'];
		$membership                                = $this->membership_repository->get_single_membership_by_ID( $data['selected_membership_id'] );
		$selected_membership_details               = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$selected_membership_details['post_title'] = $membership['post_title'];
		$selected_membership_details['membership'] = $data['selected_membership_id'];

		// Validate that the submitted payment method is one the destination membership actually supports.
		if ( ! ( new MembershipService() )->is_valid_payment_method_for_membership( $selected_membership_details, $payment_method, $data ) ) {
			return array(
				'response' => array(
					'status'  => false,
					'message' => __( 'Invalid payment method for this membership.', 'user-registration' ),
				),
			);
		}

		$selected_membership_details['payment_method'] = $payment_method;

		$lock_name = 'urm_upgrade_lock_' . (int) $user->ID;
		$lock      = $this->subscription_repository->acquire_lock( $lock_name );

		$membership_process = urm_get_membership_process( $user->ID );
		$in_progress        = $membership_process['upgrade'][ $data['current_membership_id'] ] ?? array();
		// A stale guard means a previous attempt died or was abandoned before completing; let it be retried.
		$is_upgrading = ! empty( $in_progress ) && ( time() - (int) ( $in_progress['started_at'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS;

		if ( false === $lock || $is_upgrading ) {
			if ( true === $lock ) {
				$this->subscription_repository->release_lock( $lock_name );
			}
			$response['response']['status']  = false;
			$response['response']['message'] = __( 'Membership upgrade process already initiated.', 'user-registration' );

			return $response;
		}

		if ( 'free' !== $payment_method ) {
			$membership_process['upgrade'][ $data['current_membership_id'] ] = array(
				'from'            => $data['current_membership_id'],
				'to'              => $data['selected_membership_id'],
				'subscription_id' => $data['current_subscription_id'],
				'started_at'      => time(),
			);

			update_user_meta( $user->ID, 'urm_membership_process', $membership_process );
		}

		if ( true === $lock ) {
			$this->subscription_repository->release_lock( $lock_name );
		}

		$current_membership_details['ID']  = $data['current_membership_id'];
		$selected_membership_details['ID'] = $data['selected_membership_id'];
		$upgrade_details                   = $this->calculate_membership_upgrade_cost( $current_membership_details, $selected_membership_details, $subscription );

		if ( isset( $upgrade_details['status'] ) && ! $upgrade_details['status'] ) {
			$this->release_upgrade_guard( $user->ID, $data['current_membership_id'] );

			return array(
				'response' => $upgrade_details,
			);
		}

		// A paid upgrade is applied only once the old subscription is stopped, so that has to be possible before the member pays.
		$takes_paypal_payment = 'paypal' === $payment_method
			&& ! empty( $upgrade_details['chargeable_amount'] )
			&& empty( $upgrade_details['delayed_until'] )
			&& 'on' !== ( $upgrade_details['trial_status'] ?? '' );
		if ( $takes_paypal_payment ) {
			$paypal_service = new NewPaypalService();
			if ( $paypal_service->has_rest_credentials() && ! $paypal_service->can_stop_replaced_subscription( $subscription, $this->members_orders_repository->get_member_orders( $user->ID ) ) ) {
				$this->release_upgrade_guard( $user->ID, $data['current_membership_id'] );

				return array(
					'response' => array(
						'status'  => false,
						'message' => __( 'Your current subscription cannot be canceled automatically right now, so you have not been charged. Please try again later or contact the site administrator.', 'user-registration' ),
					),
				);
			}
		}

		$members_data = array(
			'context'         => 'frontend',
			'membership_data' => $selected_membership_details,
		);

		// Forward the local-currency zone so the new order is charged in it (see OrderService::prepare_orders_data()).
		if ( ! empty( $data['switched_currency'] ) && ! empty( $data['urm_zone_id'] ) ) {
			$members_data['local_currency_details'] = array(
				'switched_currency' => $data['switched_currency'],
				'urm_zone_id'       => $data['urm_zone_id'],
			);
		}

		if ( ! empty( $data['tax_rate'] ) ) {
			$members_data['tax_data'] = array(
				'tax_rate'               => floatval( $data['tax_rate'] ),
				'tax_calculation_method' => ur_string_to_bool( $data['tax_calculation_method'] ?? '1' ),
			);
		}

		$claimed_coupon = '';
		if ( ! empty( $data['coupon'] ) && ur_check_module_activation( 'coupon' ) ) {
			$members_data['coupon'] = $data['coupon'];
			$coupon_service         = new CouponService();
			$coupon_data            = array(
				'coupon'         => $data['coupon'],
				'membership_id'  => $data['selected_membership_id'],
				'upgrade_amount' => $upgrade_details['chargeable_amount'],
			);

			$response = $coupon_service->validate( $coupon_data );

			if ( $response['status'] ) {
				// Claim the use before the order exists, so a capped coupon cannot be redeemed past its limit.
				if ( ! ur_claim_coupon_usage( $data['coupon'] ) ) {
					return $this->reject_used_up_upgrade_coupon( $user->ID, $data['current_membership_id'] );
				}

				$claimed_coupon                       = $data['coupon'];
				$response                             = json_decode( $response['data'], true );
				$upgrade_details['chargeable_amount'] = $response['discounted_amount'];
			} else {
				// A coupon used up since the member applied it is rejected, not silently charged at full price.
				$coupon_details = ur_get_coupon_details( $data['coupon'] );

				if ( ! empty( $coupon_details ) && ! ur_coupon_has_remaining_uses( $coupon_details ) ) {
					return $this->reject_used_up_upgrade_coupon( $user->ID, $data['current_membership_id'] );
				}
			}
		}

		$membership_details = ! empty( $data['selected_membership_id'] ) ? json_decode( get_post_meta( $data['selected_membership_id'], 'ur_membership', true ), true ) : array();

		if ( ! empty( $membership_details ) ) {
			$members_data['role'] = ! empty( $membership_details['role'] ) ? $membership_details['role'] : 'subscriber';
		}

		// UR-4573: Flag the upgrade so the previous membership's role is swapped out (instead of
		// accumulating) while the user's base role is preserved.
		$members_data['is_upgrade']    = true;
		$members_data['previous_role'] = ! empty( $current_membership_details['role'] ) ? sanitize_text_field( $current_membership_details['role'] ) : '';

		$members_data['defer_role'] = 'free' !== $payment_method;
		$member_service             = new MembersService();
		$member_service->update_user_meta( $members_data, $user->ID );

		// Stripe/bank cancellation is deferred until payment is confirmed; other gateways cancel now, so a later order failure leaves the old one cancelled.
		if ( isset( $data['upgrade'] ) && $data['upgrade'] && 'subscription' === $current_membership_details['type'] && 'bank' !== $payment_method && 'stripe' !== $payment_method && 'off' === $selected_membership_details['trial_status'] && ! isset( $upgrade_details['delayed_until'] ) ) {

			$cancel_subscription = $this->subscription_repository->cancel_subscription_by_id( $current_subscription_id, false, true );

			if ( ! $cancel_subscription['status'] ) {
				$response['status'] = false;

				if ( '' !== $claimed_coupon ) {
					ur_release_coupon_usage( $claimed_coupon );
				}

				$this->release_upgrade_guard( $user->ID, $data['current_membership_id'] );

				return $response;
			}
		}

		// save previous order.
		$latest_order = $this->members_orders_repository->get_member_orders( $user->ID );
		update_user_meta( $user->ID, 'urm_previous_order_data', json_encode( $latest_order ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- json_encode() is left unchanged because wp_json_encode() can change a Stripe or PayPal payload.

		$orders_data = $order_service->prepare_orders_data( $members_data, $user->ID, $subscription, $upgrade_details ); // prepare data for orders table.
		$order       = $this->orders_repository->create( $orders_data );

		// Without the order, or the marker that lets a failed order give the use back, abort rather than strand the claim.
		$claim_kept = ! empty( $order ) && ( '' === $claimed_coupon || $this->orders_repository->keep_coupon_claim( $claimed_coupon, $order ) );

		if ( ! $claim_kept ) {
			if ( ! empty( $order['ID'] ) ) {
				$this->orders_repository->delete( $order['ID'] );
			}

			if ( '' !== $claimed_coupon && empty( $order ) ) {
				ur_release_coupon_usage( $claimed_coupon );
			}

			$this->release_upgrade_guard( $user->ID, $data['current_membership_id'] );

			return array(
				'response' => array(
					'status'  => false,
					'message' => __( 'Could not create the upgrade order. Please try again.', 'user-registration' ),
				),
			);
		}

		$payment_service       = new PaymentService( $payment_method, $data['selected_membership_id'], $user->data->user_email );
		$ur_authorize_net_data = isset( $data['ur_authorize_net'] ) ? $data['ur_authorize_net'] : array();
		$coupon                = isset( $data['coupon'] ) ? $data['coupon'] : '';

		$data = array(
			'membership'             => $data['selected_membership_id'],
			'subscription_id'        => $subscription['ID'],
			'member_id'              => $user->ID,
			'email'                  => $user->user_email,
			'transaction_id'         => $orders_data['orders_data']['transaction_id'],
			'upgrade'                => true,
			'subscription_data'      => $subscription,
			'ur_authorize_net'       => $ur_authorize_net_data,
			'selected_membership_id' => $data['selected_membership_id'],
			'current_membership_id'  => $data['current_membership_id'],
			'order_id'               => $order['ID'],
			'tax_rate'               => ! empty( $data['tax_rate'] ) ? $data['tax_rate'] : '',
			'tax_calculation_method' => ! empty( $data['tax_calculation_method'] ) ? $data['tax_calculation_method'] : '',
			'switched_currency'      => ! empty( $data['switched_currency'] ) ? $data['switched_currency'] : '',
			'urm_zone_id'            => ! empty( $data['urm_zone_id'] ) ? $data['urm_zone_id'] : '',
		);

		if ( ! empty( $coupon ) ) {
			$data['coupon'] = $coupon;
		}

		$data               = $data + $upgrade_details;
		$response           = $payment_service->build_response( $data );
		$response['status'] = false;

		if ( isset( $response['payment_url'] ) || isset( $response['data'] ) || 'stripe' === $payment_method || 'free' === $payment_method ) {
			$response['status'] = true;

		} else {
			$this->release_upgrade_guard( $user->ID, $data['current_membership_id'] );
			$this->orders_repository->delete( $order['ID'] );
			$this->clear_failed_upgrade_promotion( $user->ID, $subscription['ID'] );
		}

		return array(
			'extra'    => array(
				'member_id'                => $user->ID,
				'username'                 => $user->user_login,
				'transaction_id'           => $orders_data['orders_data']['transaction_id'],
				'order_id'                 => $order['ID'],
				'updated_membership_title' => $selected_membership_details['post_title'],
				'current_membership_id'    => $data['current_membership_id'],
			),
			'response' => $response,
		);
	}

	/**
	 * Abort an upgrade whose coupon has no uses left.
	 *
	 * @param int $member_id             Member user ID.
	 * @param int $current_membership_id Membership being upgraded from.
	 * @return array Checkout error response.
	 */
	private function reject_used_up_upgrade_coupon( $member_id, $current_membership_id ) {
		$this->release_upgrade_guard( $member_id, $current_membership_id );

		return array(
			'response' => array(
				'status'  => false,
				'message' => __( 'This coupon has reached its usage limit.', 'user-registration' ),
			),
		);
	}

	/**
	 * Release upgrade guard.
	 *
	 * @param mixed $member_id Member id.
	 * @param mixed $current_membership_id Current membership id.
	 */
	private function release_upgrade_guard( $member_id, $current_membership_id ) {
		$membership_process = urm_get_membership_process( $member_id );
		if ( ! empty( $membership_process['upgrade'][ $current_membership_id ] ) ) {
			unset( $membership_process['upgrade'][ $current_membership_id ] );
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}
	}

	/**
	 * Undo a premature subscription/role promotion after an upgrade payment response fails.
	 *
	 * Restores the previous subscription columns when present, and always clears the upgrade
	 * promotion usermeta bags so a deferred gateway snapshot cannot outlive a deleted order.
	 *
	 * @param int $user_id         Member user ID.
	 * @param int $subscription_id Local subscription row ID.
	 * @return void
	 */
	private function clear_failed_upgrade_promotion( $user_id, $subscription_id ) {
		$previous = json_decode( (string) get_user_meta( $user_id, 'urm_previous_subscription_data', true ), true );
		if ( ! empty( $previous ) && is_array( $previous ) ) {
			$restore_keys = array( 'item_id', 'status', 'billing_amount', 'billing_cycle', 'start_date', 'expiry_date', 'next_billing_date', 'trial_start_date', 'trial_end_date', 'coupon' );
			$restore      = array_intersect_key( $previous, array_flip( $restore_keys ) );
			if ( ! empty( $restore ) ) {
				$this->subscription_repository->update( $subscription_id, $restore );
			}
		}

		delete_user_meta( $user_id, 'urm_previous_subscription_data' );
		delete_user_meta( $user_id, 'urm_pending_role' );
		delete_user_meta( $user_id, 'urm_next_subscription_data' );
		delete_user_meta( $user_id, 'urm_previous_order_data' );
	}

	/**
	 * Calculate upgrade cost and details between memberships.
	 *
	 * Determines the chargeable amount for upgrading from a current to a selected membership.
	 * Considers subscription duration, trial periods, and subscription status.
	 *
	 * @param array $current_membership_details Current membership details.
	 * @param array $selected_membership_details Selected membership details.
	 * @param array $subscription Subscription details.
	 *
	 * @return array Upgrade calculation results.
	 */
	public function calculate_membership_upgrade_cost( $current_membership_details, $selected_membership_details, $subscription ) {
		$upgrade_type               = $current_membership_details['type'] . '->' . $selected_membership_details['type'];
		$upgrade_membership_service = new UpgradeMembershipService();

		$result['status'] = true;

		// Does the NEW plan have a trial? Drives the order's trial_status field.
		$new_plan_has_trial = isset( $selected_membership_details['trial_status'] ) && 'on' === $selected_membership_details['trial_status'];

		// Is the CURRENT subscription still actively in its trial period?
		// Proration is only skipped when the current sub hasn't been billed yet.
		$current_sub_in_trial = ! empty( $subscription['trial_end_date'] ) && $subscription['trial_end_date'] > date( 'Y-m-d H:i:s' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.

		// Passed to the upgrade handler: controls whether proration is bypassed.
		$is_trial = $current_sub_in_trial;

		switch ( $upgrade_type ) {
			case 'free->free':
			case 'paid->free':
				$result['chargeable_amount'] = 0;
				break;
			case 'subscription->free':
				$result['chargeable_amount'] = 0;
				$result['delayed_until']     = $subscription['expiry_date'];
				break;
			case 'free->paid':
				$result['chargeable_amount'] = $selected_membership_details['amount'];
				break;
			case 'free->subscription':
				$result['chargeable_amount']            = $selected_membership_details['amount'];
				$result['remaining_subscription_value'] = $selected_membership_details['subscription']['value'];
				break;
			case 'paid->paid':
				$result = $upgrade_membership_service->handle_paid_to_paid_membership_upgrade( $current_membership_details, $selected_membership_details, $subscription );
				break;
			case 'paid->subscription':
				$result = $upgrade_membership_service->handle_paid_to_subscription_membership_upgrade( $current_membership_details, $selected_membership_details, $subscription );
				break;
			case 'subscription->subscription':
			case 'subscription->paid':
				$result = $upgrade_membership_service->handle_subscription_to_paid_or_subscription_membership_upgrade( $current_membership_details, $selected_membership_details, $subscription, $is_trial );
				break;
		}

		if ( ! $result['status'] ) {
			return $result;
		}

		return array(
			'trial_status'                 => $new_plan_has_trial ? 'on' : 'off',
			'chargeable_amount'            => isset( $result['chargeable_amount'] ) ? $result['chargeable_amount'] : 0,
			'remaining_subscription_value' => ! empty( $result['remaining_subscription_value'] ) ? $result['remaining_subscription_value'] : 0,
			'delayed_until'                => ! empty( $result['delayed_until'] ) ? $result['delayed_until'] : '',
		);
	}

	/**
	 * Validate that the current user may upgrade their own subscription to the selected membership.
	 *
	 * The current plan is read from the owned subscription; any submitted current_membership_id is ignored.
	 *
	 * @param array $data Request data; needs current_subscription_id and selected_membership_id.
	 *
	 * @return array Array with a boolean `status` and, on failure, a `message`.
	 */
	public function can_upgrade( $data ) {
		$subscription = $this->subscription_repository->retrieve( $data['current_subscription_id'] ?? 0 );

		if ( empty( $subscription ) || get_current_user_id() !== (int) $subscription['user_id'] ) {
			return array(
				'status'  => false,
				'message' => __( 'You do not have permission to upgrade this subscription.', 'user-registration' ),
			);
		}

		// The upgrade path must come from the verified subscription, never the client-submitted membership ID.
		$data['current_membership_id'] = (int) $subscription['item_id'];

		$membership_service       = new MembershipService();
		$upgrade_service          = new UpgradeMembershipService();
		$membership_details       = $membership_service->get_membership_details( $data['current_membership_id'] );
		$membership_details['ID'] = $data['current_membership_id'];

		$upgrade_details = $upgrade_service->get_upgrade_details( $membership_details );
		$status          = true;
		if ( empty( $upgrade_details['upgrade_path'] ) ) {
			return array(
				'status'  => false,
				'message' => __( 'Sorry, you cannot upgrade to the selected plan.', 'user-registration' ),
			);
		}

		if ( is_array( $upgrade_details['upgrade_path'] ) && isset( $upgrade_details['upgrade_path'][ $data['current_membership_id'] ] ) ) {
			$current_upgrade_path   = $upgrade_details['upgrade_path'][ $data['current_membership_id'] ];
			$selected_membership_id = $data['selected_membership_id'];
			$status                 = array_filter(
				$current_upgrade_path,
				function ( $item ) use ( $selected_membership_id ) {
					return $item['membership_id'] === $selected_membership_id;
				}
			);

		} else {
			$upgradable_memberships = is_array( $upgrade_details['upgrade_path'] )
				? $upgrade_details['upgrade_path']
				: explode( ',', (string) $upgrade_details['upgrade_path'] );
			$status                 = in_array( (string) $data['selected_membership_id'], array_map( 'strval', $upgradable_memberships ), true );
		}

		if ( ! $status ) {
			return array(
				'status'  => false,
				'message' => __( 'Sorry, you cannot upgrade to the selected plan.', 'user-registration' ),
			);
		}

		// An unpaid plan can't be the starting point of an upgrade.
		if ( empty( $this->orders_repository->get_latest_completed_order_by_subscription_and_item( $subscription['ID'], $subscription['item_id'] ) ) ) {
			return array(
				'status'  => false,
				'message' => __( 'Sorry, you cannot upgrade a membership that has not been paid for.', 'user-registration' ),
			);
		}

		$membership                  = $this->membership_repository->get_single_membership_by_ID( $data['selected_membership_id'] );
		$selected_membership_details = wp_unslash( json_decode( $membership['meta_value'], true ) );

		if ( isset( $selected_membership_details['trial_status'] ) && 'on' === $selected_membership_details['trial_status'] && ! empty( $subscription['trial_end_date'] ) && $subscription['trial_end_date'] < date( 'Y-m-d H:i:s' ) ) { // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			return array(
				'status'  => false,
				'message' => __( 'Sorry, You’re not eligible for another trial. Please choose a regular membership plan.', 'user-registration' ),
			);
		}

		return array(
			'status' => true,
		);
	}

	/**
	 * Validate if a user with a membership can purchase another.
	 *
	 * @param mixed $data Data.
	 *
	 * @return array
	 */
	public function can_purchase_multiple( $data ) {
		$membership_service                = new MembershipService();
		$membership_group_repository       = new MembershipGroupRepository();
		$members_repository                = new MembersRepository();
		$membership_group_service          = new MembershipGroupService();
		$multiple_purchasable_with_current = array();
		$multiple_allowed                  = false;

		if ( UR_PRO_ACTIVE && urm_check_if_plus_and_above_plan() && ur_check_module_activation( 'membership-groups' ) ) {

			if ( isset( $data['selected_membership_id'] ) && ! empty( $data['selected_membership_id'] ) ) {
				$membership_id    = absint( $data['selected_membership_id'] );
				$membership_group = $membership_group_repository->get_membership_group_by_membership_id( $membership_id );

				if ( ! empty( $membership_group ) && isset( $membership_group['ID'] ) ) {
					$multiple_allowed = $membership_group_service->check_if_multiple_memberships_allowed( $membership_group['ID'] );
				}

				$user_membership_group_ids = array();
				$current_user_id           = get_current_user_id();

				if ( $current_user_id ) {
					$user_memberships          = $members_repository->get_member_membership_by_id( $current_user_id );
					$user_membership_group_ids = array_filter(
						array_map(
							function ( $user_memberships ) use ( $membership_group_repository ) {
								$group = $membership_group_repository->get_membership_group_by_membership_id( $user_memberships['post_id'] );
								if ( isset( $group['ID'] ) ) {
									return $group['ID'];
								}
							},
							$user_memberships
						)
					);

					$user_membership_group_ids = array_values( array_unique( $user_membership_group_ids ) );

					// A plan in a group the member holds nothing in is not an extra plan of that group, so the group's setting does not apply.
					// A plan outside every group is never allowed on top of an existing membership.
					if ( ! empty( $membership_group['ID'] ) && ! in_array( absint( $membership_group['ID'] ), array_map( 'absint', $user_membership_group_ids ), true ) ) {
						$multiple_allowed = true;
					}
				}
			}
		}

		if ( $multiple_allowed ) {

			return array(
				'status' => true,
			);

		} else {
			return array(
				'status'  => false,
				'message' => esc_html__( 'Sorry, multiple memberships are not allowed with your selected plan.', 'user-registration' ),
			);
		}
	}

	/**
	 * Run daily delayed membership subscriptions.
	 */
	public function run_daily_delayed_membership_subscriptions() {
		$all_delayed_orders = $this->orders_repository->get_all_delayed_orders( current_time( 'mysql', true ) );

		ur_get_logger()->notice(
			sprintf(
				/* translators: %s: date the job runs. */
				__( 'Scheduled Subscriptions job started for the date: (%s)', 'user-registration' ),
				date( 'd F,Y' ) // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			),
			array( 'source' => 'urm-membership-crons' )
		);

		if ( empty( $all_delayed_orders ) ) {
			ur_get_logger()->notice( __( 'No delayed orders found.', 'user-registration' ), array( 'source' => 'urm-membership-crons' ) );

			return;
		}

		ur_get_logger()->debug(
			'Delayed orders:' . "\n" . wp_json_encode(
				$all_delayed_orders,
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-membership-crons' )
		);

		$updated_subscription_for_users = array();

		foreach ( $all_delayed_orders as $data ) {
			$decoded_data = json_decode( $data['sub_data'], true );
			if ( ! isset( $decoded_data['subscription_id'] ) ) {
				continue;
			}

			// `urm_next_subscription_data` gets overwritten by ANY later upgrade, so require it to still name THIS order (not just the same subscription/date, which a second delayed attempt submitted before either took effect could also share).
			if ( empty( $decoded_data['order_id'] ) || (int) $decoded_data['order_id'] !== (int) $data['order_id'] ) {
				// This order can never own the newer checkout's data. Retire only its schedule.
				$this->orders_repository->delete_order_meta(
					array(
						'order_id' => absint( $data['order_id'] ),
						'meta_key' => 'delayed_until',
					)
				);
				ur_get_logger()->notice(
					sprintf( 'Delayed order #%d skipped: urm_next_subscription_data no longer matches this order (superseded by a later change).', $data['order_id'] ),
					array( 'source' => 'urm-membership-crons' )
				);
				continue;
			}

			$subscription_id = $decoded_data['subscription_id'];
			$user            = get_userdata( $decoded_data['member_id'] );
			if ( $user ) {
				$lock_name = NewPaypalService::SUBSCRIPTION_ROW_LOCK_PREFIX . $subscription_id;
				$lock      = $this->subscription_repository->acquire_lock( $lock_name );
				if ( false === $lock ) {
					continue;
				}
				try {
					wp_cache_delete( $user->ID, 'user_meta' );
					$schedule_snapshot = get_user_meta( $user->ID, 'urm_next_subscription_data', true );
					if ( $schedule_snapshot !== $data['sub_data'] ) {
						continue;
					}
					$previous_snapshot = get_user_meta( $user->ID, 'urm_previous_subscription_data', true );
					$order_snapshot    = get_user_meta( $user->ID, 'urm_previous_order_data', true );
					$current_row       = $this->subscription_repository->retrieve( $subscription_id );
					// Only for a PayPal scheduled downgrade — the marker is PayPal-specific and must not touch a Stripe/bank switch.
					$is_paypal_delayed_checkout = 'paypal' === ( isset( $decoded_data['payment_method'] ) ? $decoded_data['payment_method'] : '' );
					$scheduled_meta_key         = NewPaypalService::SCHEDULED_SUBSCRIPTION_META_PREFIX . $subscription_id;
					$new_paypal_subscription_id = $is_paypal_delayed_checkout ? get_user_meta( $user->ID, $scheduled_meta_key, true ) : '';

					$paypal_service = new NewPaypalService();
					// A missing marker or failed verification cannot authorize a switch.
					if ( $is_paypal_delayed_checkout && ! $paypal_service->cancel_scheduled_subscription_on_approval( $user->ID, $subscription_id ) ) {
						ur_get_logger()->notice(
							sprintf( 'Scheduled downgrade for user #%d skipped: PayPal subscription %s is not active yet.', $user->ID, $new_paypal_subscription_id ),
							array( 'source' => 'urm-membership-crons' )
						);
						continue;
					}

					$previous_subscription = json_decode( get_user_meta( $user->ID, 'urm_previous_subscription_data', true ), true );
					if ( ! $is_paypal_delayed_checkout ) {
						$cancel_subscription = $this->subscription_repository->cancel_subscription_by_id( $subscription_id, false, true );
						ur_get_logger()->notice( $cancel_subscription['message'], array( 'source' => 'urm-membership-crons' ) );
					}

					$decoded_data['subscription_data'] = $previous_subscription;
					$subscription_data                 = $this->prepare_upgrade_subscription_data( $decoded_data['membership'], $decoded_data['member_id'], $decoded_data );
					$subscription_data['status']       = 'active';
					$payment_service                   = new PaymentService( '', $decoded_data['membership'] ?? 0, $user->user_email );
					$is_paid_to_free                   = ! empty( $decoded_data['current_membership_id'] ) && $payment_service->is_paid_to_free_change( $decoded_data['current_membership_id'], $decoded_data['membership'] ?? 0 );
					// After a failed cancel the ID stays, as the only link to a subscription that may still bill.
					if ( $is_paid_to_free && ! empty( $cancel_subscription['status'] ) ) {
						$subscription_data['subscription_id'] = '';
					}
					if ( ! empty( $new_paypal_subscription_id ) ) {
						$subscription_data['subscription_id'] = $new_paypal_subscription_id;
						$remote                               = $paypal_service->get_scheduled_subscription_details( $new_paypal_subscription_id );
						if ( is_wp_error( $remote ) || 'ACTIVE' !== ( $remote['status'] ?? '' ) ) {
							continue;
						}
						$paid_at = strtotime( $remote['billing_info']['last_payment']['time'] ?? '' );
						$starts  = strtotime( $remote['start_time'] ?? '' );
						$paid    = $paid_at && $starts && $paid_at >= $starts && (float) ( $remote['billing_info']['last_payment']['amount']['value'] ?? 0 ) > 0;
						// ACTIVE at PayPal means approved, even while the first charge is failing.
						// Bind the ID so a later sale can find the row, but grant no unpaid cycle.
						$subscription_data['status'] = $paid ? 'active' : 'pending';
						$payment_key                 = NewPaypalService::AWAITING_PAYMENT_META_PREFIX . $new_paypal_subscription_id;
						if ( ! $paid ) {
							update_user_meta( $user->ID, $payment_key, (int) $data['order_id'] );
							if ( (int) get_user_meta( $user->ID, $payment_key, true ) !== (int) $data['order_id'] ) {
								continue;
							}
							// The wait for the first payment starts now, not when the change was scheduled.
							$started_meta = array(
								'order_id' => (int) $data['order_id'],
								'meta_key' => NewPaypalService::CHECKOUT_STARTED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Single order's meta.
							);
							$this->orders_repository->delete_order_meta( $started_meta );
							$this->orders_repository->update_order_meta( $started_meta + array( 'meta_value' => time() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Insert only.
						}
						$next_billing                           = strtotime( $remote['billing_info']['next_billing_time'] ?? '' );
						$subscription_data['expiry_date']       = $paid && $next_billing ? gmdate( 'Y-m-d H:i:s', $next_billing ) : '';
						$subscription_data['next_billing_date'] = $next_billing ? gmdate( 'Y-m-d H:i:s', $next_billing ) : '';
					}
					// Gateway calls can overlap a newer checkout. Never apply its predecessor's snapshot.
					wp_cache_delete( $user->ID, 'user_meta' );
					if ( get_user_meta( $user->ID, 'urm_next_subscription_data', true ) !== $schedule_snapshot
						|| ( $is_paypal_delayed_checkout && get_user_meta( $user->ID, $scheduled_meta_key, true ) !== $new_paypal_subscription_id ) ) {
						continue;
					}
					$row_updated = $this->members_subscription_repository->update_if_subscription_id_matches( $subscription_id, $subscription_data, $current_row['subscription_id'] ?? '' );

					// Only clean up the scheduled markers once the write took or row is already up-to-date.
					if ( false === $row_updated ) {
						continue;
					}

					if ( 0 === $row_updated ) {
						$fresh_row = $this->subscription_repository->retrieve( $subscription_id );
						if ( empty( $fresh_row ) || (string) ( $fresh_row['subscription_id'] ?? '' ) !== (string) ( $subscription_data['subscription_id'] ?? '' ) ) {
							continue;
						}
					}

					$updated_subscription_for_users[] = $user->user_login;

					if ( $is_paid_to_free ) {
						$email_service = new EmailService();
						$email_service->send_email( $decoded_data, 'membership_downgraded_free_user' );
						$email_service->send_email( $decoded_data, 'membership_downgraded_free_admin' );
					}

					if ( ! empty( $new_paypal_subscription_id ) ) {
						delete_user_meta( $user->ID, $scheduled_meta_key, $new_paypal_subscription_id );
					}
					delete_user_meta( $user->ID, NewPaypalService::EXPECTED_CANCEL_META_PREFIX . ( $previous_subscription['subscription_id'] ?? '' ) );
					delete_user_meta( $user->ID, 'urm_paypal_scheduled_cancel_error_' . $subscription_id );
					// Target the exact order that held delayed_until rather than assuming the newest order overall.
					$delayed_order_id = ! empty( $data['order_id'] ) ? absint( $data['order_id'] ) : 0;
					if ( empty( $delayed_order_id ) ) {
						$last_order       = $this->members_orders_repository->get_member_orders( $user->ID );
						$delayed_order_id = ! empty( $last_order['ID'] ) ? absint( $last_order['ID'] ) : 0;
					}
					if ( ! empty( $delayed_order_id ) ) {
						$this->orders_repository->delete_order_meta(
							array(
								'order_id' => $delayed_order_id,
								'meta_key' => 'delayed_until',
							)
						);
					}
					delete_user_meta( $user->ID, 'urm_next_subscription_data', $schedule_snapshot );
					delete_user_meta( $user->ID, 'urm_previous_subscription_data', $previous_snapshot );
					delete_user_meta( $user->ID, 'urm_previous_order_data', $order_snapshot );
				} finally {
					if ( true === $lock ) {
						$this->subscription_repository->release_lock( $lock_name );
					}
				}
			}
		}

		ur_get_logger()->notice(
			sprintf(
				/* translators: %s: comma-separated users whose subscriptions were updated. */
				__( 'Subscription updated for %s', 'user-registration' ),
				implode( ',', $updated_subscription_for_users )
			),
			array( 'source' => 'urm-membership-crons' )
		);
	}

	/**
	 * Prepares subscription data for upgrading a membership.
	 *
	 * This method retrieves and processes the membership data for a given member,
	 * calculates the expiry and trial dates based on the membership type, and
	 * constructs an array of subscription data including user ID, membership ID,
	 * start date, expiry date, next billing date, billing amount, and status.
	 *
	 * @param int   $membership_id The ID of the membership to be upgraded.
	 * @param int   $member_id The ID of the member for whom the subscription is being upgraded.
	 * @param array $extra_data Additional data required for preparing the subscription, such as
	 *                          remaining subscription days, trial status, and total used trial days.
	 *
	 * @return array The prepared subscription data including trial information if applicable.
	 * @throws \Exception Thrown when the request fails.
	 */
	public function prepare_upgrade_subscription_data( $membership_id, $member_id, $extra_data ) {
		$current_subscription         = $extra_data['subscription_data'];
		$remaining_subscription_value = $extra_data['remaining_subscription_value'];
		$membership                   = get_post( $membership_id, ARRAY_A );
		$membership_meta              = json_decode( wp_unslash( get_post_meta( $membership['ID'], 'ur_membership', true ) ), true );
		$expiry_date                  = '';
		if ( 'subscription' == $membership_meta['type'] ) { // TODO: calculate with trial date.
			$expiry_date = self::get_expiry_date( date( 'Y-m-d' ), $membership_meta['subscription']['duration'], $remaining_subscription_value ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
		}
		$billing_cycle = ( 'subscription' === $membership_meta['type'] ) ? $membership_meta['subscription']['duration'] : '';

		$subscription_data = array(
			'user_id'           => $member_id,
			'item_id'           => $membership['ID'],
			'start_date'        => date( 'Y-m-d 00:00:00' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			'expiry_date'       => $expiry_date,
			'next_billing_date' => $expiry_date,
			'billing_amount'    => $membership_meta['amount'] ?? 0,
			'status'            => 'free' === $membership_meta['type'] ? 'active' : 'pending',
			'billing_cycle'     => $billing_cycle,
		);

		if ( isset( $extra_data['coupon'] ) && ! empty( $extra_data['coupon'] ) ) {
			$subscription_data['coupon'] = $extra_data['coupon'];
		}

		if ( isset( $membership_meta['trial_status'] ) && 'on' === $membership_meta['trial_status'] ) {
			$remaining_trial_days          = $membership_meta['trial_data']['value'];
			$dont_calculate_trial_end_date = ! empty( $current_subscription['trial_end_date'] ) && $current_subscription['trial_end_date'] > date( 'Y-m-d 00:00:00' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			$trial_data                    = array(
				'trial_start_date' => date( 'Y-m-d' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
				'trial_end_date'   => ! $dont_calculate_trial_end_date ? self::get_expiry_date( date( 'Y-m-d' ), $membership_meta['trial_data']['duration'], $remaining_trial_days ) : $current_subscription['trial_end_date'], // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
			);

			$subscription_data                      = array_merge( $subscription_data, $trial_data );
			$subscription_data['start_date']        = $trial_data['trial_end_date'];
			$subscription_data['expiry_date']       = self::get_expiry_date( $trial_data['trial_end_date'], $membership_meta['subscription']['duration'], $remaining_subscription_value );
			$subscription_data['next_billing_date'] = $subscription_data['expiry_date'];
		}

		return $subscription_data;
	}

	/**
	 * Whether the member holds a subscription to the plan that can be renewed by hand now.
	 *
	 * The My Account Renew button, the renew checkout and the renew request all follow this rule.
	 *
	 * @since x.x.x
	 *
	 * @param int $member_id     Member user ID.
	 * @param int $membership_id Membership plan ID.
	 * @param int $team_id       Team the renewal names, or 0 for none.
	 * @return bool
	 */
	public function can_member_renew( $member_id, $membership_id, $team_id = 0 ) {
		$subscription = $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $membership_id );

		if ( empty( $subscription ) || 'canceled' === $subscription['status'] || get_user_meta( $member_id, 'urm_pending_cancel_' . $subscription['ID'], true ) ) {
			return false;
		}

		$led_team_id = $this->get_led_team_id( $member_id, $subscription );

		if ( $team_id && (int) $team_id !== $led_team_id ) {
			return false;
		}

		if ( 'subscription' !== $this->get_renewal_plan_type( $subscription, $led_team_id ) || $this->get_renewal_opening_date( $subscription ) > gmdate( 'Y-m-d 00:00:00' ) ) {
			return false;
		}

		return 'automatic' !== get_option( 'user_registration_renewal_behaviour', 'automatic' ) || $this->has_exhausted_payment_retries( $member_id );
	}

	/**
	 * First day on which a subscription can be renewed by hand.
	 *
	 * @since x.x.x
	 *
	 * @param array $subscription Subscription row with start_date and expiry_date.
	 * @return string Date as Y-m-d 00:00:00.
	 */
	public function get_renewal_opening_date( $subscription ) {
		return urm_get_date_at_percent_interval( (string) $subscription['start_date'], (string) $subscription['expiry_date'], apply_filters( 'urm_show_membership_renewal_btn_in_percent', 80 ) );
	}

	/**
	 * Whether the payment retry engine has used up its attempts for the member.
	 *
	 * @since x.x.x
	 *
	 * @param int $member_id Member user ID.
	 * @return bool
	 */
	public function has_exhausted_payment_retries( $member_id ) {
		return ur_string_to_bool( get_option( 'user_registration_payment_retry_enabled', false ) )
			&& (int) get_user_meta( $member_id, 'urm_is_payment_retrying', true ) >= (int) get_option( 'user_registration_payment_retry_count', 999 );
	}

	/**
	 * Team the member leads on this subscription and its current plan.
	 *
	 * A plan change keeps the subscription row, so a team of the earlier plan no longer counts.
	 *
	 * @param int   $member_id    Member user ID.
	 * @param array $subscription Subscription row with ID and item_id.
	 * @return int Team ID, or 0 when there is none.
	 */
	private function get_led_team_id( $member_id, $subscription ) {
		foreach ( array_filter( (array) get_user_meta( $member_id, 'urm_team_ids', true ) ) as $team_id ) {
			if (
				(int) get_post_meta( $team_id, 'urm_team_leader_id', true ) === (int) $member_id
				&& (int) get_post_meta( $team_id, 'urm_subscription_id', true ) === (int) $subscription['ID']
				&& (int) get_post_meta( $team_id, 'urm_membership_id', true ) === (int) $subscription['item_id']
			) {
				return (int) $team_id;
			}
		}

		return 0;
	}

	/**
	 * Plan type that decides renewal: the team's own type when there is a team, otherwise the plan's.
	 *
	 * @param array $subscription Subscription row with item_id.
	 * @param int   $team_id      Team behind the subscription, or 0.
	 * @return string
	 */
	private function get_renewal_plan_type( $subscription, $team_id ) {
		$team_data = $team_id ? get_post_meta( $team_id, 'urm_team_data', true ) : array();

		if ( ! empty( $team_data['team_plan_type'] ) ) {
			return $team_data['team_plan_type'];
		}

		$membership       = $this->membership_repository->get_single_membership_by_ID( $subscription['item_id'] );
		$membership_metas = json_decode( wp_unslash( $membership['meta_value'] ?? '' ), true );

		return $membership_metas['type'] ?? '';
	}

	/**
	 * Whether the member approved a PayPal checkout for this membership whose payment has not arrived yet, so that a second one would bill them twice.
	 *
	 * @since x.x.x
	 *
	 * @param int    $subscription_id  Local subscription row ID.
	 * @param string $except_paypal_id PayPal subscription ID whose checkout does not count.
	 *
	 * @return bool
	 */
	public function has_clearing_paypal_payment( $subscription_id, $except_paypal_id = '' ) {
		$paypal_service = new NewPaypalService();
		foreach ( $this->orders_repository->get_pending_paypal_orders_by_subscription( absint( $subscription_id ) ) as $order ) {
			if ( $paypal_service->is_checkout_approved( $order, $except_paypal_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cancel every PayPal checkout of a membership that is still clearing.
	 *
	 * @since x.x.x
	 *
	 * @param int    $subscription_id  Local subscription row ID.
	 * @param string $except_paypal_id PayPal subscription ID whose checkout is left alone.
	 *
	 * @return bool False when one of them could not be canceled.
	 */
	public function cancel_clearing_paypal_checkouts( $subscription_id, $except_paypal_id = '' ) {
		$paypal_service = new NewPaypalService();
		$all_canceled   = true;
		foreach ( $this->orders_repository->get_pending_paypal_orders_by_subscription( absint( $subscription_id ) ) as $order ) {
			if ( $paypal_service->is_checkout_approved( $order, $except_paypal_id ) && ! $paypal_service->cancel_checkout( $order ) ) {
				$all_canceled = false;
			}
		}

		return $all_canceled;
	}

	/**
	 * What an admin is told when a clearing PayPal checkout could not be canceled.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function clearing_cancel_failed_message() {
		return __( 'The PayPal payment that is still being processed for this membership could not be canceled. Please try again.', 'user-registration' );
	}

	/**
	 * What a member is told when a change has to wait for their last PayPal payment.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function clearing_payment_message() {
		return __( 'Your last PayPal payment for this membership is still being processed. Please wait until it is confirmed.', 'user-registration' );
	}

	/**
	 * Renew membership.
	 *
	 * @param mixed $user User.
	 * @param mixed $selected_pg Selected pg.
	 * @param mixed $membership_id Membership id.
	 * @param mixed $team_id Team id.
	 */
	public function renew_membership( $user, $selected_pg, $membership_id, $team_id ) {
		$member_id           = $user->ID;
		$username            = $user->user_login;
		$member_subscription = $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $membership_id );
		if ( $this->has_clearing_paypal_payment( $member_subscription['ID'] ?? 0 ) ) {
			return array(
				'extra'    => array(),
				'response' => array(
					'status'  => false,
					'message' => self::clearing_payment_message(),
				),
			);
		}
		$membership                           = $this->membership_repository->get_single_membership_by_ID( $member_subscription['item_id'] );
		$membership_details                   = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$membership_details['payment_method'] = $selected_pg;
		$membership_details['post_title']     = $membership['post_title'];
		$membership_details['membership']     = $membership_id;
		$order_service                        = new OrderService();
		$members_data                         = array(
			'context'         => 'frontend',
			'membership_data' => $membership_details,
		);

		// Re-derive the member's local-currency zone from their most recent order for this renewal.
		$switched_currency = '';
		$switched_zone_id  = null;

		if ( UR_PRO_ACTIVE && ur_check_module_activation( 'local-currency' ) && class_exists( CoreFunctions::class ) ) {
			$previous_order = $this->orders_repository->get_order_by_subscription( $member_subscription['ID'] );

			if ( ! empty( $previous_order['ID'] ) ) {
				$previous_local_currency = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $previous_order['ID'], 'local_currency' );
				$switched_currency       = ! empty( $previous_local_currency['meta_value'] ) ? $previous_local_currency['meta_value'] : '';

				if ( ! empty( $switched_currency ) && ! empty( $membership_details['local_currency'] ) && ur_string_to_bool( $membership_details['local_currency']['is_enable'] ) ) {
					$switched_zone_id = CoreFunctions::ur_get_zone_id_by_currency( $membership_details['local_currency'], $switched_currency );
				}
			}
		}

		if ( ! empty( $switched_currency ) && ! empty( $switched_zone_id ) ) {
			$members_data['local_currency_details'] = array(
				'switched_currency' => $switched_currency,
				'urm_zone_id'       => $switched_zone_id,
			);
		}

		$membership_process = urm_get_membership_process( $member_id );
		// A marker left by an abandoned or declined renewal is reused, otherwise the member could never renew again.
		if ( ! in_array( absint( $membership_id ), array_map( 'absint', $membership_process['renew'] ), true ) ) {
			$membership_process['renew'][] = $membership_id;
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}

		// The gateway renewal below follows the current setting, so reminders for this subscription do too from now on.
		urm_save_renewal_behaviour( $member_id, $member_subscription['ID'] );

		$orders_data     = $order_service->prepare_orders_data( $members_data, $member_id, $member_subscription, array(), true ); // prepare data for orders table.
		$order           = $this->orders_repository->create( $orders_data );
		$payment_service = new PaymentService( $selected_pg, $membership['ID'], $user->data->user_email );
		$data            = array(
			'membership'        => $membership_id,
			'subscription_id'   => $member_subscription['ID'],
			'member_id'         => $member_id,
			'email'             => $user->user_email,
			'transaction_id'    => $orders_data['orders_data']['transaction_id'],
			'upgrade'           => false,
			'subscription_data' => $member_subscription,
			'order_id'          => $order['ID'],
		);

		if ( ! empty( $switched_currency ) && ! empty( $switched_zone_id ) ) {
			$data['switched_currency'] = $switched_currency;
			$data['urm_zone_id']       = $switched_zone_id;
		}

		$renew_response           = $payment_service->build_response( $data );
		$renew_response['status'] = false;

		if ( isset( $renew_response['payment_url'] ) || isset( $renew_response['data'] ) || 'stripe' === $selected_pg ) {
			$renew_response['status'] = true;
			if ( $team_id ) {
				$this->orders_repository->update_order_meta(
					array(
						'order_id'   => $order['ID'],
						'meta_key'   => 'urm_team_id',
						'meta_value' => $team_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The query is left unchanged because rewriting it would change the SQL.
					)
				);
			}
		} else {
			$this->orders_repository->delete( $order['ID'] );

			// No order is left to pay, so the renewal marker must not outlive it.
			$membership_process          = urm_get_membership_process( $member_id );
			$membership_process['renew'] = array_values( array_diff( array_map( 'absint', $membership_process['renew'] ), array( absint( $membership_id ) ) ) );
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}

		return array(
			'extra'    => array(
				'member_id'                => $member_id,
				'username'                 => $username,
				'transaction_id'           => $orders_data['orders_data']['transaction_id'],
				'updated_membership_title' => $membership['post_title'],
				'order_id'                 => $order['ID'],
			),
			'response' => $renew_response,
		);
	}

	/**
	 * Update membership renewal metas.
	 *
	 * @param mixed $member_id Member id.
	 * @param mixed $membership_id Membership id.
	 *
	 * @return void
	 */
	public function update_membership_renewal_metas( $member_id, $membership_id ) {
		update_user_meta( $member_id, 'urm_is_member_renewing', true );
	}

	/**
	 * Roll a subscription's billing dates forward after a successful renewal or retry.
	 *
	 * Also clears the payment-retry counter so a later, unrelated failure starts
	 * counting from zero instead of from where a recovered failure left off.
	 *
	 * @param array $member_subscription Row from MembersSubscriptionRepository.
	 * @param array $membership_metas    The membership's meta, including the subscription duration.
	 * @return void
	 */
	public function update_subscription_data_for_renewal( $member_subscription, $membership_metas ) {

		$subscription_value    = $membership_metas['subscription']['value'];
		$subscription_duration = $membership_metas['subscription']['duration'];
		$next_billing_date     = new \DateTime( $member_subscription['next_billing_date'] );

		$today = new \DateTime( 'today' );
		if ( $next_billing_date < $today ) {
			$next_billing_date = $today;
		}

		$next_billing_date = $next_billing_date->modify( "+ $subscription_value $subscription_duration" )->format( 'Y-m-d 00:00:00' );

		$this->members_subscription_repository->update(
			$member_subscription['ID'],
			array(
				'start_date'        => date( 'Y-m-d 00:00:00' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
				'next_billing_date' => $next_billing_date,
				'expiry_date'       => $next_billing_date,
			)
		);
		update_user_meta( $member_subscription['user_id'], 'urm_last_renewed_on', date( 'Y-m-d 00:00:00' ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.

		// A recovered failure is over - a later, unrelated one must not inherit its count.
		delete_user_meta( $member_subscription['user_id'], 'urm_is_payment_retrying' );

		$membership_process = urm_get_membership_process( $member_subscription['user_id'] );

		if ( ! empty( $membership_process ) && in_array( $member_subscription['item_id'], $membership_process['renew'] ) ) {
			unset( $membership_process['renew'][ array_search( absint( $member_subscription['item_id'] ), array_map( 'absint', $membership_process['renew'] ), true ) ] );
			update_user_meta( $member_subscription['user_id'], 'urm_membership_process', $membership_process );

			do_action( 'user_registration_membership_renewed', $member_subscription['user_id'], $member_subscription['item_id'] );
		}
	}

	/**
	 * Daily membership expiring soon check.
	 *
	 * @return void
	 */
	public function daily_membership_expiring_soon_check() {
		$days_before_value = get_option( 'user_registration_membership_expiring_soon_days_before', 1 );

		if ( $days_before_value <= 0 ) {
			return;
		}
		$period        = get_option( 'user_registration_membership_expiring_soon_period', 'weeks' );
		$value_in_days = convert_to_days( $days_before_value, $period );

		// Same lookback + per-cycle dedup as renewal reminders (see daily_membership_renewal_check).
		$lookback_days = (int) apply_filters( 'urm_reminder_email_lookback_days', 7 );
		$lookback_days = max( 0, $lookback_days );

		$window_end   = ( new \DateTime( 'today' ) )->modify( "+{$value_in_days} day" )->format( 'Y-m-d' );
		$window_start = ( new \DateTime( $window_end ) )->modify( "-{$lookback_days} day" )->format( 'Y-m-d' );
		$today        = ( new \DateTime( 'today' ) )->format( 'Y-m-d' );
		if ( $window_start < $today ) {
			$window_start = $today;
		}

		$subscriptions = $this->members_subscription_repository->get_about_to_expire_subscriptions( $window_start, $window_end );
		if ( empty( $subscriptions ) ) {
			return;
		}
		$email_service = new EmailService();
		foreach ( $subscriptions as $subscription ) {

			$user_id = $subscription['member_id'];

			// Skip memberships already scheduled to cancel; no "expiring soon / renew" reminder for them.
			if ( get_user_meta( $user_id, 'urm_pending_cancel_' . ( $subscription['subscription_id'] ?? '' ), true ) ) {
				continue;
			}

			// Keyed per subscription so a user with several subscriptions in the window is not re-sent; legacy user-level key still honored.
			$sent_key = 'urm_expiring_reminder_sent_for_date_' . $subscription['subscription_id'];
			if ( get_user_meta( $user_id, $sent_key, true ) === $subscription['next_billing_date'] || get_user_meta( $user_id, 'urm_expiring_reminder_sent_for_date', true ) === $subscription['next_billing_date'] ) {
				continue;
			}
			// A subscription created under automatic renewal gets the renewal reminder instead.
			if ( 'manual' !== urm_get_renewal_behaviour( $user_id, $subscription['subscription_id'] ) ) {
				continue;
			}

			// An email that was not sent leaves the cycle open, so a later run can still send it.
			if ( false === $email_service->send_email( $subscription, 'membership_expiring_soon' ) ) {
				continue;
			}
			update_user_meta( $user_id, $sent_key, $subscription['next_billing_date'] );
		}
	}

	/**
	 * Daily membership expiring soon check.
	 *
	 * @return void
	 */
	public function daily_membership_ended_check() {
		// Look back a window (not a single day) and dedupe per subscription, so a late status flip,
		// cron-order drift, or a missed cron day can't permanently skip the ended email.
		$lookback_days = (int) apply_filters( 'urm_ended_email_lookback_days', 7 );
		$check_date    = ( new \DateTime( "-{$lookback_days} days" ) )->format( 'Y-m-d H:i:s' );
		$subscriptions = $this->members_subscription_repository->get_expired_subscriptions( $check_date );

		if ( empty( $subscriptions ) ) {
			return;
		}
		$email_service = new EmailService();
		foreach ( $subscriptions as $subscription ) {
			$sent_key = 'urm_ended_email_sent_' . ( $subscription['subscription_id'] ?? '' );
			if ( get_user_meta( $subscription['member_id'], $sent_key, true ) ) {
				continue;
			}
			$email_service->send_email( $subscription, 'membership_ended' );
			update_user_meta( $subscription['member_id'], $sent_key, $subscription['expiry_date'] );
		}
	}

	/**
	 * Daily membership expiration check.
	 * Check for memberships that have passed their expiry date and mark them as expired
	 *
	 * @return void
	 */
	public function daily_membership_expiration_check() {
		// Resolve due replacements first, even when WP runs expiration before the delayed job.
		$this->run_daily_delayed_membership_subscriptions();
		// Grace period gives the hourly missed-payment backfill time to catch a renewal.
		$grace_hours   = (int) apply_filters( 'urm_expiry_grace_hours', 12 );
		$date          = new \DateTime( "-{$grace_hours} hours" );
		$check_date    = $date->format( 'Y-m-d H:i:s' );
		$subscriptions = $this->members_subscription_repository->get_subscriptions_to_expire( $check_date );
		if ( empty( $subscriptions ) ) {
			ur_get_logger()->notice(
				sprintf(
					/* translators: %s: date checked for expiry. */
					__( 'No memberships found to expire for date: %s', 'user-registration' ),
					$check_date
				),
				array( 'source' => 'urm-membership-expiration' )
			);
			return;
		}

		$expired_count = 0;
		$expired_users = array();

		foreach ( $subscriptions as $subscription ) {
			$subscription_id = $subscription['subscription_id'];
			$user_id         = $subscription['member_id'];
			$membership_id   = isset( $subscription['membership'] ) ? absint( $subscription['membership'] ) : 0;
			$order           = $this->orders_repository->get_order_by_subscription( $subscription_id );

			if ( ( $order['order_type'] ?? '' ) !== 'subscription' ) {
				continue;
			}
			// If this was a pending-cancel PayPal subscription, now truly cancel it on PayPal's end.
			$pending_cancel_meta = get_user_meta( $user_id, 'urm_pending_cancel_' . $subscription_id, true );
			if ( $pending_cancel_meta && 'paypal' === ( $order['payment_method'] ?? '' ) && ! empty( $subscription['gateway_subscription_id'] ) ) {
				( new NewPaypalService() )->cancel_suspended_subscription( $subscription['gateway_subscription_id'] );
			}
			delete_user_meta( $user_id, 'urm_pending_cancel_' . $subscription_id );

			// Don't lock the member out while Stripe is still collecting (past_due) or still
			// considers the subscription live (active/trialing). Mika's case: local expiry ran
			// while Stripe stayed active after a renewal invoice with no payment_intent.
			if ( ! $pending_cancel_meta && 'stripe' === ( $order['payment_method'] ?? '' ) && ! empty( $subscription['gateway_subscription_id'] ) ) {
				$stripe_service      = new StripeService();
				$stripe_subscription = $stripe_service->get_subscription( $subscription['gateway_subscription_id'] );
				$gateway_status      = is_wp_error( $stripe_subscription ) ? $stripe_subscription : (string) ( $stripe_subscription->status ?? '' );

				if ( ! is_wp_error( $gateway_status ) && in_array( $gateway_status, array( 'past_due', 'active', 'trialing' ), true ) ) {
					if ( in_array( $gateway_status, array( 'active', 'trialing' ), true ) ) {
						// Reuse the subscription already retrieved above rather than asking Stripe a second time.
						$stripe_service->apply_stripe_subscription_to_local(
							$stripe_subscription,
							array(
								'sub_id'  => $subscription_id,
								'user_id' => $user_id,
							),
							'active'
						);
					}

					ur_get_logger()->notice(
						sprintf(
							'[Member ID #%d] Expiration held - Stripe subscription %s is still %s',
							$user_id,
							$subscription['gateway_subscription_id'],
							$gateway_status
						),
						array( 'source' => 'urm-membership-expiration' )
					);
					continue;
				}
			}

			// A pending-cancel subscription reaching its date is a cancellation, not a natural expiry.
			$new_status    = $pending_cancel_meta ? 'canceled' : 'expired';
			$update_result = $this->members_subscription_repository->update( $subscription_id, array( 'status' => $new_status ) );

			if ( $update_result ) {
				++$expired_count;
				$expired_users[] = $subscription['username'];

				// Log the expiration.
				ur_get_logger()->notice(
					sprintf(
						'[Member ID #%d] Membership expired for user',
						$user_id
					) . "\n" . wp_json_encode(
						array(
							'id'              => $user_id,
							'username'        => $subscription['username'],
							'subscription_id' => $subscription_id,
						),
						JSON_PRETTY_PRINT
					) . "\n ",
					array( 'source' => 'urm-membership-expiration' )
				);

				// Cancellation email already went out at cancel time; the membership_ended cron only targets 'expired', so a canceled sub gets no expiry email either.
				$payload = array(
					'subscription_id' => $subscription_id,
					'member_id'       => $user_id,
					'event_type'      => $pending_cancel_meta ? 'canceled' : 'expired',
					'meta'            => array(
						'membership_id' => $membership_id,
						'mode'          => 'expiry',
					),
				);

				do_action( 'ur_membership_subscription_event_triggered', $payload );
			} else {
				ur_get_logger()->error(
					sprintf(
						/* translators: %1$s: username, %2$d: user ID, %3$d: subscription ID. */
						__( 'Failed to expire membership for user %1$s (ID: %2$d) - Subscription ID: %3$d', 'user-registration' ),
						$subscription['username'],
						$user_id,
						$subscription_id
					),
					array( 'source' => 'urm-membership-expiration' )
				);
			}
		}

		ur_get_logger()->notice(
			sprintf(
				'Membership expiration check completed. %1$d memberships expired for users:',
				$expired_count
			) . "\n" . wp_json_encode(
				$expired_users,
				JSON_PRETTY_PRINT
			) . "\n ",
			array( 'source' => 'urm-membership-expiration' )
		);
	}


	/**
	 * Callback for payment retry check.
	 */
	public function daily_payment_retry_check() {

		$subscriptions = $this->members_subscription_repository->get_subscriptions_to_retry();
		$expired_count = 0;
		$expired_users = array();
		foreach ( $subscriptions as $subscription ) {
			// only handle the subscription case.
			if ( 'subscription' !== $subscription['order_type'] ) {
				continue;
			}

			// Update subscription status to expired.
			// $update_result = $this->members_subscription_repository->update( $subscription_id, array( 'status' => 'expired' ) );.
			$this->failed_payment_retry_callback( $subscription );
		}
	}

	/**
	 * Payment retry callback for a failed attempt.
	 *
	 * @param mixed $subscription Subscription.
	 */
	public function failed_payment_retry_callback( $subscription ) {
		$retry_count     = (int) get_user_meta( $subscription['member_id'], 'urm_is_payment_retrying', true );
		$max_retry_count = (int) get_option( 'user_registration_payment_retry_count', 3 );

		// Retries already exhausted for this subscription - stop retrying and cancel it instead.
		if ( $retry_count >= $max_retry_count ) {
			$this->cancel_subscription_after_retries_exhausted( $subscription );
			return;
		}

		// update the counter for failed payment retry.
		update_user_meta( $subscription['member_id'], 'urm_is_payment_retrying', $retry_count + 1 );
		switch ( $subscription['payment_method'] ) {
			case 'paypal':
				$paypal_service = new NewPaypalService();
				$paypal_service->retry_subscription( $subscription );
				break;
			case 'stripe':
				$stripe_service = new StripeService();
				$stripe_service->retry_subscription( $subscription );
				break;
			default:
				do_action( 'urm_handle_failed_payment_retry', $subscription );
				break;
		}
	}

	/**
	 * Cancel a subscription once its configured payment retry attempts are
	 * exhausted, and notify the member with the "Payment Retry - Final
	 * Notice" email.
	 *
	 * @param array $subscription Row from MembersSubscriptionRepository::get_subscriptions_to_retry().
	 * @return void
	 */
	private function cancel_subscription_after_retries_exhausted( $subscription ) {
		$subscription_id = $subscription['subscription_id'];
		$member_id       = $subscription['member_id'];

		$cancel_result = $this->subscription_repository->cancel_subscription_by_id( $subscription_id, false );

		if ( empty( $cancel_result['status'] ) ) {
			// Leave the retry counter as-is so the next daily run retries the cancellation itself.
			ur_get_logger()->error(
				sprintf(
					'[Payment Retry] Retries exhausted for subscription #%d, but cancellation failed: %s.',
					$subscription_id,
					$cancel_result['message'] ?? 'unknown error'
				),
				array( 'source' => 'urm-payment-retry' )
			);
			return;
		}

		ur_get_logger()->info(
			sprintf( '[Payment Retry] Retries exhausted for subscription #%d - cancelled.', $subscription_id ),
			array( 'source' => 'urm-payment-retry' )
		);

		delete_user_meta( $member_id, 'urm_is_payment_retrying' );

		$latest_order     = $this->orders_repository->get_order_by_subscription( $subscription_id );
		$membership_id    = $subscription['membership'] ?? ( $latest_order['item_id'] ?? 0 );
		$membership       = $this->membership_repository->get_single_membership_by_ID( $membership_id );
		$membership_metas = ! empty( $membership['meta_value'] ) ? wp_unslash( json_decode( $membership['meta_value'], true ) ) : array();

		$email_data = array(
			'subscription'     => $this->members_subscription_repository->retrieve( $subscription_id ),
			'order'            => $latest_order,
			'membership_metas' => $membership_metas,
			'member_id'        => $member_id,
		);

		( new EmailService() )->send_email( $email_data, 'payment_retry_cancel' );
	}

	/**
	 * Check if user membership expired.
	 *
	 * @param int $user_id User ID.
	 * @param int $subscription_id Subscription ID.
	 * @return boolean
	 */
	public function is_user_membership_expired( $user_id, $subscription_id ) {
		$subscription = $this->members_subscription_repository->retrieve( $subscription_id );

		if ( empty( $subscription ) || $subscription['user_id'] != $user_id ) {
			return false;
		}

		if ( 'expired' === $subscription['status'] ) {
			return true;
		}

		if ( empty( $subscription['expiry_date'] ) ) {
			return false;
		}

		if ( empty( $subscription['billing_cycle'] ) ) {
			return false;
		}

		try {
			$expiry_date = new \DateTime( $subscription['expiry_date'] );
		} catch ( \Exception $e ) {
			return false;
		}

		$today = new \DateTime( 'today' );

		return $expiry_date <= $today;
	}

	/**
	 * Callback for missed payment check.
	 */
	public function membership_missed_payment_check() {

		// Prevent concurrent runs: if another process is still executing, bail out.
		if ( get_transient( 'urm_backfill_running' ) ) {
			ur_get_logger()->info(
				'[Backfill] Skipped — another backfill process is already running.',
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			return;
		}

		// Lock for up to 10 minutes — long enough to cover all API calls.
		set_transient( 'urm_backfill_running', true, 10 * MINUTE_IN_SECONDS );

		try {
			$last_synced = (int) get_option( 'urm_last_missed_payment_events_check_sync_time', 0 );
			$now         = time();

			if ( $last_synced <= 0 ) {
				$last_synced = $now - 3 * MONTH_IN_SECONDS; // fallback to 3 months back if no previous sync time found, to avoid missing old events.
			}

			$this->urm_backfill_missed_payment_events( $last_synced, $now );

			update_option( 'urm_last_missed_payment_events_check_sync_time', $now );
		} finally {
			delete_transient( 'urm_backfill_running' );
		}
	}

	/**
	 * Backfill missed payment events from payment providers.
	 *
	 * This method fetches payment provider events for subscription updates and payment successes that occurred between the last synced time and now. It then processes these events to update the local subscription records and create any missing payment records in the database.
	 *
	 * @param int      $last_synced The timestamp of the last successful sync, used to fetch events that occurred after this time.
	 * @param int|null $now The current timestamp, used to limit the events fetched. If null, it defaults to the current time.
	 * @return void
	 */
	public function urm_backfill_missed_payment_events( $last_synced, $now = null ) {
		if ( null === $now ) {
			$now = time();
		}

		$payment_gateways = get_option( 'ur_membership_payment_gateways', array() );

		if ( ! empty( $payment_gateways ) ) {
			foreach ( $payment_gateways as $gateway_key => $gateway_details ) {
				switch ( $gateway_key ) {
					case 'stripe':
						$stripe_settings = StripeService::get_stripe_settings();
						if ( empty( $stripe_settings['secret_key'] ) ) {
							ur_get_logger()->info(
								'[Backfill][Stripe] Skipped — Stripe secret key not configured.',
								array( 'source' => 'urm-missed-payment-backfill' )
							);
							break;
						}
						// Order backfills (idempotent by PaymentIntent) keep a failed Stripe window for the next run; status and dispute replays would re-apply stale snapshots.
						$stripe_payments_sync_option = 'urm_last_stripe_payment_backfill_sync_time';
						$stripe_payments_synced_from = (int) get_option( $stripe_payments_sync_option, 0 );
						if ( $stripe_payments_synced_from <= 0 ) {
							$stripe_payments_synced_from = $last_synced;
						}
						$stripe_synced = false;
						try {
							$stripe_service = new StripeService();
							$stripe_service->run_missed_subscription_backfill( $last_synced );
							$stripe_service->run_missed_payment_backfill( $stripe_payments_synced_from );
							$stripe_service->run_missed_onetime_payment_backfill( $stripe_payments_synced_from );
							$stripe_service->run_missed_refund_backfill( $last_synced );
							$stripe_service->run_missed_dispute_backfill( $last_synced );
							$stripe_synced = ! $stripe_service->has_backfill_failure();
						} catch ( \Exception $e ) {
							ur_get_logger()->error(
								sprintf(
									/* translators: %s: error message. */
									__( 'Error fetching missed events for Stripe: %s', 'user-registration' ),
									$e->getMessage()
								),
								array( 'source' => 'urm-missed-payment-backfill' )
							);
						}
						if ( ! $stripe_synced ) {
							ur_get_logger()->warning(
								'[Backfill][Stripe] A Stripe request or order write failed; the Stripe payment sync time is kept and this window is searched again next run.',
								array( 'source' => 'urm-missed-payment-backfill' )
							);
						}
						// Storing the window start on failure also covers a first run, which has no stored Stripe payment sync time yet.
						update_option( $stripe_payments_sync_option, $stripe_synced ? $now : $stripe_payments_synced_from );
						break;
					case 'paypal':
						try {
							// PayPal keeps its own sync time, advanced only on full success, so a failed window is retried without blocking other gateways.
							$paypal_last_synced = (int) get_option( 'urm_last_paypal_backfill_sync_time', 0 );
							if ( $paypal_last_synced <= 0 ) {
								// First run seeds from a bookmark, not the ever-advancing $last_synced, so a retry can't silently skip past this window.
								$seed_candidate = (int) get_option( 'urm_paypal_backfill_seed_pending', 0 );
								if ( $seed_candidate <= 0 ) {
									$seed_candidate = $last_synced;
									update_option( 'urm_paypal_backfill_seed_pending', $seed_candidate );
								}
								update_option( 'urm_last_paypal_backfill_sync_time', $seed_candidate );
								// Verify stored option to prevent update_option() from failing when new value equals existing value.
								if ( (int) get_option( 'urm_last_paypal_backfill_sync_time', 0 ) !== $seed_candidate ) {
									ur_get_logger()->warning(
										'[Backfill][PayPal] Could not store the starting sync time; retrying next run.',
										array( 'source' => 'urm-missed-payment-backfill' )
									);
									break;
								}
								delete_option( 'urm_paypal_backfill_seed_pending' );
								$paypal_last_synced = $seed_candidate;
							}
							$paypal_service = new NewPaypalService();
							if ( ! $paypal_service->has_rest_credentials() ) {
								ur_get_logger()->info(
									'[Backfill][PayPal] Skipped — no REST credentials; the PayPal sync time is kept.',
									array( 'source' => 'urm-missed-payment-backfill' )
								);
								break;
							}
							$paypal_service->run_missed_subscription_backfill( $paypal_last_synced, $now );
							$paypal_service->run_missed_payment_backfill( $paypal_last_synced, $now );
							$paypal_service->run_missed_onetime_payment_backfill( $paypal_last_synced, $now );
							$paypal_service->run_missed_refund_backfill( $paypal_last_synced, $now );
							$paypal_service->run_missed_dispute_backfill( $paypal_last_synced, $now );
							if ( $paypal_service->has_backfill_failure() ) {
								ur_get_logger()->warning(
									'[Backfill][PayPal] A fetch or update failed; the PayPal sync time is kept and this window is searched again next run.',
									array( 'source' => 'urm-missed-payment-backfill' )
								);
							} else {
								update_option( 'urm_last_paypal_backfill_sync_time', $now );
							}
						} catch ( \Exception $e ) {
							ur_get_logger()->error(
								sprintf(
									/* translators: %s: error message. */
									__( 'Error fetching missed events for PayPal: %s', 'user-registration' ),
									$e->getMessage()
								),
								array( 'source' => 'urm-missed-payment-backfill' )
							);
						}
						break;
					default:
						do_action( 'urm_fetch_and_process_missed_payment_events_for_gateway', $gateway_key, $last_synced, $now );
						break;
				}
			}
		}
	}

	/**
	 * Add a subscription and its order for a member, the way the Add Subscription screen does.
	 *
	 * Shared by the admin screen and the AI abilities, so both behave the same.
	 *
	 * @since 5.3.4
	 *
	 * @param array $subscription_data Fields of the Add Subscription form: member, plan, start_date, expiry_date,
	 *                                 status, billing_amount, billing_cycle, subscription_id and payment_gateway.
	 * @return array|\WP_Error The new subscription, the new order or false, and whether the plan is recurring.
	 */
	public function create_admin_subscription( $subscription_data ) {
		if ( empty( $subscription_data['member'] ) || empty( $subscription_data['plan'] ) ) {
			return new \WP_Error( 'ur_subscription_missing_fields', __( 'Please fill in all required fields.', 'user-registration' ), array( 'status' => 400 ) );
		}

		$subscription_repository = new SubscriptionRepository();

		$membership_id   = absint( $subscription_data['plan'] );
		$membership      = get_post( $membership_id );
		$membership_meta = json_decode( wp_unslash( get_post_meta( $membership_id, 'ur_membership', true ) ), true );

		if ( ! $membership || empty( $membership_meta ) ) {
			return new \WP_Error( 'ur_subscription_invalid_plan', __( 'Invalid membership plan selected.', 'user-registration' ), array( 'status' => 400 ) );
		}

		$is_recurring = isset( $membership_meta['type'] ) && 'subscription' === $membership_meta['type'];

		if ( $is_recurring && empty( $subscription_data['expiry_date'] ) ) {
			return new \WP_Error( 'ur_subscription_missing_expiry', __( 'Expiry date is required for recurring subscription plans.', 'user-registration' ), array( 'status' => 400 ) );
		}

		$start_date     = ! empty( $subscription_data['start_date'] ) ? sanitize_text_field( $subscription_data['start_date'] ) : current_time( 'Y-m-d' );
		$status         = isset( $subscription_data['status'] ) ? sanitize_text_field( $subscription_data['status'] ) : 'pending';
		$billing_amount = isset( $subscription_data['billing_amount'] ) ? floatval( $subscription_data['billing_amount'] ) : ( $membership_meta['amount'] ?? 0 );

		if ( $is_recurring ) {
			$expiry_date   = ! empty( $subscription_data['expiry_date'] ) ? sanitize_text_field( $subscription_data['expiry_date'] ) : null;
			$billing_cycle = isset( $subscription_data['billing_cycle'] ) && ! empty( $subscription_data['billing_cycle'] ) ? sanitize_text_field( $subscription_data['billing_cycle'] ) : ( $membership_meta['subscription']['duration'] ?? 'month' );
		} else {
			$expiry_date   = null;
			$billing_cycle = '';
		}

		$data = array(
			'user_id'           => absint( $subscription_data['member'] ),
			'item_id'           => $membership_id,
			'start_date'        => $start_date,
			'expiry_date'       => $expiry_date,
			'next_billing_date' => $expiry_date,
			'billing_cycle'     => $billing_cycle,
			'billing_amount'    => $billing_amount,
			'status'            => $status,
			'cancel_sub'        => $membership_meta['cancel_subscription'] ?? 'immediately',
		);

		if ( ! empty( $subscription_data['subscription_id'] ) ) {
			$data['subscription_id'] = sanitize_text_field( $subscription_data['subscription_id'] );
		}

		$subscription = $subscription_repository->create( $data );

		if ( false === $subscription ) {
			return new \WP_Error( 'ur_subscription_create_failed', __( 'Failed to create subscription.', 'user-registration' ), array( 'status' => 500 ) );
		}

		$orders_repository = new OrdersRepository();
		$current_user      = wp_get_current_user();
		$transaction_id    = ! empty( $subscription_data['subscription_id'] ) ? sanitize_text_field( $subscription_data['subscription_id'] ) : 'sub_' . $subscription['ID'] . '_' . time();
		$payment_gateway   = isset( $subscription_data['payment_gateway'] ) && ! empty( $subscription_data['payment_gateway'] ) ? sanitize_text_field( $subscription_data['payment_gateway'] ) : 'manual';

		$order_type = $is_recurring ? 'subscription' : 'one-time';
		$notes_text = $is_recurring
			? sprintf(
				/* translators: %s: Current user display name */
				__( 'Recurring subscription created by %s', 'user-registration' ),
				$current_user->display_name
			)
			: sprintf(
				/* translators: %s: Current user display name */
				__( 'One-time membership created by %s', 'user-registration' ),
				$current_user->display_name
			);

		$order_data = array(
			'orders_data'      => array(
				'user_id'         => absint( $subscription_data['member'] ),
				'item_id'         => $membership_id,
				'subscription_id' => $subscription['ID'],
				'created_by'      => $current_user->ID,
				'transaction_id'  => $transaction_id,
				'payment_method'  => $payment_gateway,
				'total_amount'    => $billing_amount,
				'status'          => 'pending',
				'order_type'      => $order_type,
				'trial_status'    => 'off',
				'notes'           => $notes_text,
			),
			'orders_meta_data' => array(
				array(
					'meta_key'   => 'is_admin_created', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- insert into the order meta table.
					'meta_value' => true, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- insert into the order meta table.
				),
			),
		);

		return array(
			'subscription' => $subscription,
			'order'        => $orders_repository->create( $order_data ),
			'is_recurring' => $is_recurring,
		);
	}

	/**
	 * Change a subscription's dates, status or gateway id, the way the Edit Subscription screen does.
	 *
	 * Shared by the admin screen and the AI abilities, so both behave the same.
	 *
	 * @since 5.3.4
	 *
	 * @param int   $subscription_id   Subscription ID.
	 * @param array $subscription_data Fields of the Edit Subscription form: expiry_date, status, subscription_id,
	 *                                 trial_start_date and trial_end_date. Fields left out are not changed.
	 * @return true|\WP_Error
	 */
	public function update_admin_subscription( $subscription_id, $subscription_data ) {
		if ( empty( $subscription_id ) ) {
			return new \WP_Error( 'ur_subscription_missing_id', __( 'Subscription ID is required.', 'user-registration' ), array( 'status' => 400 ) );
		}

		$subscription_repository = new SubscriptionRepository();
		$existing_subscription   = $subscription_repository->retrieve( $subscription_id );

		if ( ! $existing_subscription ) {
			return new \WP_Error( 'ur_subscription_not_found', __( 'Subscription not found.', 'user-registration' ), array( 'status' => 404 ) );
		}

		$trial_has_ended = false;
		if ( ! empty( $existing_subscription['trial_end_date'] ) ) {
			$trial_end_timestamp = strtotime( $existing_subscription['trial_end_date'] );
			$current_timestamp   = time();
			$trial_has_ended     = $current_timestamp >= $trial_end_timestamp;
		}

		$update_data = array();

		$expiry_date      = isset( $subscription_data['expiry_date'] ) && ! empty( $subscription_data['expiry_date'] ) ? sanitize_text_field( $subscription_data['expiry_date'] ) : $existing_subscription['expiry_date'];
		$trial_start_date = isset( $subscription_data['trial_start_date'] ) && ! empty( $subscription_data['trial_start_date'] ) ? sanitize_text_field( $subscription_data['trial_start_date'] ) : $existing_subscription['trial_start_date'];
		$trial_end_date   = isset( $subscription_data['trial_end_date'] ) && ! empty( $subscription_data['trial_end_date'] ) ? sanitize_text_field( $subscription_data['trial_end_date'] ) : $existing_subscription['trial_end_date'];

		if ( ! empty( $trial_start_date ) && ! empty( $trial_end_date ) && strtotime( $trial_start_date ) > strtotime( $trial_end_date ) ) {
			return new \WP_Error( 'ur_subscription_invalid_dates', __( 'Trial start date cannot be after trial end date.', 'user-registration' ), array( 'status' => 400 ) );
		}

		if ( ! empty( $trial_end_date ) && ! empty( $expiry_date ) && strtotime( $trial_end_date ) > strtotime( $expiry_date ) ) {
			return new \WP_Error( 'ur_subscription_invalid_dates', __( 'Trial end date cannot exceed expiry date.', 'user-registration' ), array( 'status' => 400 ) );
		}

		if ( ! empty( $trial_start_date ) && ! empty( $expiry_date ) && strtotime( $expiry_date ) < strtotime( $trial_start_date ) ) {
			return new \WP_Error( 'ur_subscription_invalid_dates', __( 'Expiry date cannot be less than trial start date.', 'user-registration' ), array( 'status' => 400 ) );
		}

		if ( isset( $subscription_data['expiry_date'] ) ) {
			$update_data['expiry_date'] = ! empty( $subscription_data['expiry_date'] ) ? sanitize_text_field( $subscription_data['expiry_date'] ) : null;
		}

		if ( isset( $subscription_data['status'] ) ) {
			$update_data['status'] = sanitize_text_field( $subscription_data['status'] );
		}

		if ( isset( $subscription_data['subscription_id'] ) ) {
			$update_data['subscription_id'] = sanitize_text_field( $subscription_data['subscription_id'] );
		}

		if ( isset( $subscription_data['trial_start_date'] ) && ! $trial_has_ended ) {
			$update_data['trial_start_date'] = ! empty( $subscription_data['trial_start_date'] ) ? sanitize_text_field( $subscription_data['trial_start_date'] ) : null;
		}

		if ( isset( $subscription_data['trial_end_date'] ) ) {
			$update_data['trial_end_date'] = ! empty( $subscription_data['trial_end_date'] ) ? sanitize_text_field( $subscription_data['trial_end_date'] ) : null;
		}

		$expiry_date_changed = false;
		if ( isset( $update_data['expiry_date'] ) ) {
			$new_expiry_date = $update_data['expiry_date'];
			$old_expiry_date = isset( $existing_subscription['expiry_date'] ) ? $existing_subscription['expiry_date'] : '';

			$new_expiry_normalized = ! empty( $new_expiry_date ) ? gmdate( 'Y-m-d', strtotime( $new_expiry_date ) ) : '';
			$old_expiry_normalized = ! empty( $old_expiry_date ) ? gmdate( 'Y-m-d', strtotime( $old_expiry_date ) ) : '';

			if ( $new_expiry_normalized !== $old_expiry_normalized ) {
				$expiry_date_changed = true;
			}
		}

		// This screen leaves the gateway alone, but a payment still clearing would turn a canceled membership active again.
		if ( 'canceled' === ( $update_data['status'] ?? '' ) && 'canceled' !== ( $existing_subscription['status'] ?? '' ) && ! $this->cancel_clearing_paypal_checkouts( $subscription_id, (string) ( $existing_subscription['subscription_id'] ?? '' ) ) ) {
			return new \WP_Error( 'ur_subscription_update_failed', self::clearing_cancel_failed_message(), array( 'status' => 500 ) );
		}

		if ( false === $subscription_repository->update( $subscription_id, $update_data ) ) {
			return new \WP_Error( 'ur_subscription_update_failed', __( 'Failed to update subscription.', 'user-registration' ), array( 'status' => 500 ) );
		}

		if ( $expiry_date_changed && ! empty( $existing_subscription['user_id'] ) && ! empty( $existing_subscription['item_id'] ) ) {
			$user_id         = absint( $existing_subscription['user_id'] );
			$membership_id   = absint( $existing_subscription['item_id'] );
			$new_expiry_date = isset( $update_data['expiry_date'] ) ? $update_data['expiry_date'] : '';

			if ( ! empty( $new_expiry_date ) ) {
				update_user_meta( $user_id, 'ur_membership_expiry_date', $new_expiry_date );
			}

			do_action( 'ur_membership_expiry_date_manually_updated', $user_id, $membership_id, $new_expiry_date );
		}

		return true;
	}
}
