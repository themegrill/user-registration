<?php
/**
 * New PayPal REST service.
 *
 * This class keeps the old PaypalService untouched and provides a REST-based implementation
 * with safe fallback to the legacy service for parity-critical scenarios.
 *
 * Recommended file name:
 * /WPEverest/URMembership/Admin/Services/Paypal/NewPaypalService.php
 */

namespace WPEverest\URMembership\Admin\Services\Paypal;

use DateTime;
use DateTimeZone;
use Exception;
use WP_Error;
use WPEverest\URM\Mollie\Services\PaymentService as MollieService;
use WPEverest\URMembership\Admin\Repositories\MembershipRepository;
use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository;
use WPEverest\URMembership\Admin\Repositories\MembersRepository;
use WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository;
use WPEverest\URMembership\Admin\Repositories\OrdersRepository;
use WPEverest\URMembership\Admin\Repositories\SubscriptionRepository;
use WPEverest\URMembership\Admin\Services\CouponService;
use WPEverest\URMembership\Admin\Services\EmailService;
use WPEverest\URMembership\Admin\Services\MembersService;
use WPEverest\URMembership\Admin\Services\OrderService;
use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging;
use WPEverest\URMembership\Admin\Services\Stripe\StripeService;
use WPEverest\URMembership\Admin\Services\SubscriptionService;
use WPEverest\URMembership\Local_Currency\Admin\CoreFunctions;
use WPEverest\URMembership\TableList;

defined( 'ABSPATH' ) || exit;

class NewPaypalService {

	/**
	 * Seconds to wait for another request recording the same PayPal sale before giving up.
	 */
	const SALE_LOCK_TIMEOUT = 10;

	/**
	 * Seconds to wait for another subscription-status webhook for the same row before giving up.
	 */
	const SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT = 10;

	/**
	 * Billing cycles PayPal must have completed before a sale counts as a renewal; the first belongs to the checkout.
	 */
	const RENEWAL_MIN_COMPLETED_CYCLES = 2;

	/**
	 * Seconds between a PayPal subscription's creation and its billing start beyond which checkout charged nothing (100% coupon).
	 */
	const DEFERRED_START_THRESHOLD = HOUR_IN_SECONDS;

	/**
	 * Local subscription statuses that mean access has ended.
	 */
	const TERMINAL_STATUSES = array( 'canceled', 'expired' );

	/**
	 * Version of the event list sent to PayPal in register_or_update_webhook().
	 */
	const WEBHOOK_EVENTS_VERSION = 2;

	/**
	 * User-meta key prefix (plus the local subscription row ID) holding the PayPal subscription created for a scheduled downgrade.
	 */
	const SCHEDULED_SUBSCRIPTION_META_PREFIX = 'urm_scheduled_paypal_subscription_';

	/** Expected outgoing cancellation, scoped to a scheduled order and PayPal ID. */
	const EXPECTED_CANCEL_META_PREFIX = 'urm_paypal_expected_cancel_';

	/** Largest difference still treated as the same amount. */
	const AMOUNT_TOLERANCE = 0.01;

	/** Currencies PayPal charges in whole units, so tax rounding can differ by up to one unit. */
	const WHOLE_UNIT_CURRENCIES = array( 'HUF', 'JPY', 'TWD' );

	/** Seconds a started checkout is waited for before it counts as abandoned. */
	const PENDING_CHECKOUT_WINDOW = DAY_IN_SECONDS;

	/** Seconds a checkout the buyer approved is waited for, since a payment can take days to clear. */
	const APPROVED_CHECKOUT_WINDOW = 10 * DAY_IN_SECONDS;

	/** Cron hook that looks up the first payment of waiting checkouts, for sites PayPal's webhook does not reach. */
	const HELD_CHECKOUT_HOOK = 'urm_paypal_held_checkout_check';

	/** Seconds after a buyer returns unpaid before PayPal is asked again; billing starts a minute after checkout. */
	const HELD_CHECKOUT_RECHECK_DELAY = 5 * MINUTE_IN_SECONDS;

	/** Waiting checkouts read in one run of the scheduled check; the rest follow in runs a minute apart. */
	const HELD_CHECKOUT_BATCH = 25;

	/** Order meta key holding when the buyer was last given a PayPal link for the order, as a Unix timestamp. */
	const CHECKOUT_STARTED_META = 'urm_paypal_checkout_started_at';

	/** Live sale states that count as paid. */
	const SETTLED_SALE_STATES = array( 'completed', 'partially_refunded' );

	/** Live sale states that are final and unpaid; any other state is unknown and retried. */
	const UNSETTLED_SALE_STATES = array( 'pending', 'refunded', 'denied', 'reversed', 'canceled' );

	/** User meta prefix for a PayPal subscription that was approved but still awaits its first successful charge. */
	const AWAITING_PAYMENT_META_PREFIX = 'urm_paypal_awaiting_payment_';

	/** Lock name prefix for serializing subscription row writes across webhook, checkout, and cron. */
	const SUBSCRIPTION_ROW_LOCK_PREFIX = 'urm_paypal_subscription_webhook_';

	/**
	 * How far each backfill re-reads before the last sync time: PayPal lists a new event only some time after
	 * delivering it, so a window ending "now" can miss a sale that it never looks at again.
	 */
	const BACKFILL_WINDOW_OVERLAP = 2 * HOUR_IN_SECONDS;

	/**
	 * Order meta set when a one-time capture was refused, so no later read fulfills it.
	 */
	const CAPTURE_REVIEW_META = 'urm_paypal_capture_review';

	/**
	 * Order meta set once a one-time upgrade has switched the plan, so a retry only records the order.
	 */
	const PLAN_SWITCHED_META = 'urm_paypal_plan_switched';

	/**
	 * Order meta holding the capture that paid a one-time change before its switch date.
	 */
	const SCHEDULED_CAPTURE_META = 'urm_paypal_scheduled_capture_id';

	/**
	 * PayPal's issue code for a capture that was already made.
	 */
	const ALREADY_CAPTURED_ISSUE = 'ORDER_ALREADY_CAPTURED';

	/**
	 * Set when a missed-payment backfill could not fetch events from PayPal during this request.
	 *
	 * @var bool
	 */
	private $backfill_failed = false;

	/**
	 * Access tokens already fetched by this instance, keyed by a hash of the mode and credentials.
	 *
	 * @var string[]
	 */
	private $access_tokens = array();

	/**
	 * @var MembersOrderRepository
	 */
	protected $members_orders_repository;

	/**
	 * @var MembersSubscriptionRepository
	 */
	protected $members_subscription_repository;

	/**
	 * @var MembershipRepository
	 */
	protected $membership_repository;

	/**
	 * @var OrdersRepository
	 */
	protected $orders_repository;

	/**
	 * @var SubscriptionRepository
	 */
	protected $subscription_repository;

	/**
	 * @var PaypalService
	 */
	protected $legacy_service;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->members_orders_repository       = new MembersOrderRepository();
		$this->members_subscription_repository = new MembersSubscriptionRepository();
		$this->membership_repository           = new MembershipRepository();
		$this->orders_repository               = new OrdersRepository();
		$this->subscription_repository         = new SubscriptionRepository();
		$this->legacy_service                  = new PaypalService(); // keep old service as-is.
	}

	/**
	 * Build approval URL using PayPal REST APIs.
	 *
	 * Falls back to legacy flow when:
	 * - REST credentials are missing
	 * - subscription plan id is missing
	 * - upgrade/trial/proration case cannot be mapped safely to REST
	 *
	 * @param array      $data
	 * @param int        $membership
	 * @param string     $member_email
	 * @param int|string $subscription_id
	 * @param int        $member_id
	 * @param array      $response_data
	 *
	 * @return string|WP_Error
	 */
	public function build_url( $data, $membership, $member_email, $subscription_id, $member_id, $response_data = array() ) {
		$context = $this->prepare_paypal_context( $data, $membership, $member_email, $subscription_id, $member_id, $response_data );

		if ( is_wp_error( $context ) ) {
			return $context;
		}

		PaymentGatewayLogging::log_transaction_start(
			'paypal',
			sprintf(
				'[Member ID #%s] Building PayPal REST payment URL.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'transaction_start',
					'member_id'       => $member_id,
					'membership_id'   => $membership,
					'member_email'    => $member_email,
					'subscription_id' => $subscription_id,
					'membership_type' => $context['membership_type'],
					'mode'            => $context['paypal_options']['mode'],
					'is_upgrading'    => $context['is_upgrading'],
					'is_renewing'     => $context['is_renewing'],
					'has_team'        => $context['has_team'],
				),
				JSON_PRETTY_PRINT
			)
		);

		$use_legacy = $this->should_fallback_to_legacy_paypal( $context );
		$logger     = ur_get_logger();
		$logger->info(
			sprintf( '[Member #%d] Deciding PayPal flow.', $member_id ) . "\n" .
			wp_json_encode(
				array(
					'use_legacy'        => $use_legacy,
					'is_new_install'    => ! ur_is_paypal_old_installation(),
					'is_subscription'   => $context['is_subscription'],
					'has_client_id'     => ! empty( $context['paypal_options']['client_id'] ),
					'has_client_secret' => ! empty( $context['paypal_options']['secret_key'] ),
				),
				JSON_PRETTY_PRINT
			),
			array(
				'source'    => 'urm-pg-paypal',
				'member_id' => $member_id,
				'function'  => __FUNCTION__,
			)
		);

		if ( $use_legacy ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				'Falling back to legacy PayPal Standard flow',
				'notice',
				array(
					'member_id'        => $member_id,
					'membership_id'    => $membership,
					'fallback_reasons' => $context['fallback_reasons'],
				)
			);

			return $this->legacy_service->build_url( $data, $membership, $member_email, $subscription_id, $member_id, $response_data );
		}

		if ( $context['is_subscription_upgrade_revise'] ) {
			return $this->revise_paypal_subscription_for_upgrade( $context );
		}

		// A scheduled downgrade is paid on delayed_until, never today, so it needs a subscription even under Renew Manually.
		$bills_by_subscription = ! empty( $context['is_automatic'] ) || ! empty( $context['response_data']['delayed_until'] );

		// Upgrade to a subscription plan: prorated first cycle, then full price (scheduled downgrades bill at delayed_until instead).
		if ( $context['is_upgrading'] && ! empty( $context['response_data']['chargeable_amount'] ) && $context['is_subscription'] && $bills_by_subscription ) {
			return $this->create_paypal_subscription_order( $context );
		}

		// Proration upgrade to a non-subscription (one-time) plan: charge only the prorated difference.
		if ( $context['is_upgrading'] && ! empty( $context['response_data']['chargeable_amount'] ) ) {
			return $this->create_paypal_one_time_order( $context );
		}

		// Only automatic renewal uses the Billing Subscriptions API. Renew Manually pays with one-time orders, like legacy `_xclick`.
		// A free first signup has nothing to capture, so it keeps the subscription.
		if ( $context['is_subscription'] && ( $bills_by_subscription || ( empty( $context['is_renewing'] ) && (float) $context['final_amount'] <= 0 ) ) ) {
			return $this->create_paypal_subscription_order( $context );
		}

		return $this->create_paypal_one_time_order( $context );
	}

	/**
	 * Prepare a normalized context for all payment cases.
	 *
	 * @param array      $data
	 * @param int        $membership
	 * @param string     $member_email
	 * @param int|string $subscription_id
	 * @param int        $member_id
	 * @param array      $response_data
	 *
	 * @return array|WP_Error
	 */
	private function prepare_paypal_context( $data, $membership, $member_email, $subscription_id, $member_id, $response_data = array() ) {
		$is_upgrading           = ! empty( $data['upgrade'] );
		$paypal_options         = is_array( isset( $data['payment_gateways']['paypal'] ) ? $data['payment_gateways']['paypal'] : null ) ? $data['payment_gateways']['paypal'] : array();
		$mode                   = $this->get_paypal_mode();
		$paypal_options['mode'] = $mode;

		$cancel_url                   = get_option( 'user_registration_global_paypal_cancel_url', home_url() );
		$return_url                   = get_option(
			'user_registration_global_paypal_return_url',
			wp_login_url()
		);
		$paypal_options['cancel_url'] = apply_filters( 'urm_paypal_override_cancel_url', '' === $cancel_url ? home_url() : $cancel_url );
		$paypal_options['return_url'] = apply_filters( 'urm_paypal_override_return_url', '' === $return_url ? wp_login_url() : $return_url );

		// REST credentials.
		$mode_key                     = $this->get_paypal_mode_key();
		$paypal_options['client_id']  = get_option(
			sprintf( 'user_registration_global_paypal_%s_client_id', $mode_key ),
			isset( $paypal_options['client_id'] ) ? $paypal_options['client_id'] : get_option( 'user_registration_global_paypal_client_id', '' )
		);
		$paypal_options['secret_key'] = get_option(
			sprintf( 'user_registration_global_paypal_%s_client_secret', $mode_key ),
			isset( $paypal_options['secret_key'] ) ? $paypal_options['secret_key'] : get_option( 'user_registration_global_paypal_client_secret', '' )
		);

		// Optional fallback email for compatibility and validation.
		$paypal_options['email'] = get_option(
			sprintf( 'user_registration_global_paypal_%s_email_address', $mode_key ),
			get_option( 'user_registration_global_paypal_email_address', '' )
		);

		$membership_data = $this->membership_repository->get_single_membership_by_ID( $membership );
		if ( empty( $membership_data ) ) {
			return new WP_Error(
				'paypal_membership_not_found',
				__( 'Membership not found.', 'user-registration' )
			);
		}

		$membership_metas = wp_unslash( json_decode( $membership_data['meta_value'], true ) );
		if ( ! is_array( $membership_metas ) ) {
			$membership_metas = array();
		}

		$has_team = ! empty( $data['team_id'] ) && ! empty( $data['team_data'] );

		if ( $has_team ) {
			$membership_type = isset( $data['team_data']['team_plan_type'] ) ? $data['team_data']['team_plan_type'] : 'unknown';
			if ( 'one-time' === $membership_type ) {
				$membership_type = 'paid';
			}
		} else {
			$membership_type = isset( $membership_metas['type'] ) ? $membership_metas['type'] : 'unknown';
		}

		$membership_amount = $this->resolve_membership_amount_or_fail( $data, $membership_metas, $member_id );
		if ( is_wp_error( $membership_amount ) ) {
			return $membership_amount;
		}

		$is_automatic       = 'automatic' === get_option( 'user_registration_renewal_behaviour', 'automatic' );
		$membership_process = urm_get_membership_process( $member_id );
		$is_renewing        = ! empty( $membership_process['renew'] ) && in_array( absint( $membership ), array_map( 'absint', $membership_process['renew'] ), true );

		$base_membership_amount = $membership_amount;

		$currency               = get_option( 'user_registration_payment_currency', 'USD' );
		$local_currency         = isset( $response_data['switched_currency'] ) ? $response_data['switched_currency'] : '';
		$ur_zone_id             = isset( $response_data['urm_zone_id'] ) ? $response_data['urm_zone_id'] : '';
		$pricing_data           = null;
		$local_currency_data    = array();
		$local_currency_applies = false;

		if ( ! empty( $local_currency ) && ! empty( $ur_zone_id ) && ur_check_module_activation( 'local-currency' ) ) {
			$pricing_data        = CoreFunctions::ur_get_pricing_zone_by_id( $ur_zone_id );
			$local_currency_data = ! empty( $data['local_currency'] ) ? $data['local_currency'] : array();

			if ( ! empty( $local_currency_data ) && ur_string_to_bool( $local_currency_data['is_enable'] ) ) {
				$currency               = $local_currency;
				$local_currency_applies = true;
				$membership_amount      = CoreFunctions::ur_get_amount_after_conversion(
					$membership_amount,
					$currency,
					$pricing_data,
					$local_currency_data,
					$ur_zone_id
				);
			}
		}

		$final_amount   = (float) $membership_amount;
		$regular_amount = $final_amount; // Pre-discount, pre-tax — used as plan base price for recurring cycles.
		$coupon_details = array();
		$discount_value = 0.0;

		if ( $is_upgrading ) {
			// $data['amount'] is the prorated delta in the base currency — scale it by the plan's local/base ratio.
			$chargeable_amount_base = (float) ( isset( $data['amount'] ) ? $data['amount'] : $final_amount );
			$final_amount           = ( $local_currency_applies && $base_membership_amount > 0 )
				? $membership_amount * ( $chargeable_amount_base / $base_membership_amount )
				: $chargeable_amount_base;
		} elseif ( ! empty( $data['coupon'] ) && ur_check_module_activation( 'coupon' ) ) {
			$coupon_service    = new CouponService();
			$coupon_validation = $coupon_service->validate(
				array(
					'coupon'        => $data['coupon'],
					'membership_id' => absint( $membership ),
				)
			);

			if ( $coupon_validation['status'] ) {
				$coupon_details       = ur_get_coupon_details( $data['coupon'] );
				$coupon_discount_type = isset( $coupon_details['coupon_discount_type'] ) ? $coupon_details['coupon_discount_type'] : '';
				$discount_value       = ( 'fixed' === $coupon_discount_type )
					? (float) ( isset( $coupon_details['coupon_discount'] ) ? $coupon_details['coupon_discount'] : 0 )
					: ( $final_amount * (float) ( isset( $coupon_details['coupon_discount'] ) ? $coupon_details['coupon_discount'] : 0 ) / 100 );

				// Fixed discounts are configured in the base currency — convert before subtracting.
				if ( $local_currency_applies && 'fixed' === $coupon_discount_type ) {
					$discounted_base  = max( 0.0, $base_membership_amount - $discount_value );
					$discounted_local = CoreFunctions::ur_get_amount_after_conversion(
						$discounted_base,
						$currency,
						$pricing_data,
						$local_currency_data,
						$ur_zone_id,
						$base_membership_amount
					);
					$discount_value   = max( 0.0, $final_amount - $discounted_local );
				}

				$final_amount = max( 0.0, (float) user_registration_sanitize_amount( $final_amount - $discount_value ) );
			}
		}

		$pre_tax_final_amount = $final_amount; // Saved before tax — used as base price in subscription plans.
		$tax_rate             = 0.0;
		$tax_amount           = 0.0;
		if (
			! empty( $response_data['tax_rate'] ) &&
			! empty( $response_data['tax_calculation_method'] ) &&
			ur_string_to_bool( $response_data['tax_calculation_method'] )
		) {
			$tax_rate     = (float) $response_data['tax_rate'];
			$tax_amount   = round( $final_amount * $tax_rate / 100, 2 );
			$final_amount = $final_amount + $tax_amount;
		}

		$paypal_verification_token = wp_generate_uuid4();
		update_user_meta( $member_id, 'urm_paypal_verification_token', $paypal_verification_token );

		$local_order_id = absint( isset( $response_data['order_id'] ) ? $response_data['order_id'] : 0 );
		$query_args     = 'membership=' . absint( $membership ) .
			'&member_id=' . absint( $member_id ) .
			'&order_id=' . $local_order_id .
			'&current_membership_id=' . absint( $data['current_membership_id'] ) .
			'&hash=' . wp_hash( $membership . ',' . $member_id . ',' . $local_order_id . ',' . $paypal_verification_token );

		$return_url = esc_url_raw(
			add_query_arg(
				array(
					'urm_paypal_return' => base64_encode( $query_args ),
				),
				apply_filters( 'user_registration_paypal_return_url', home_url( '/' ), array() )
			)
		);

		$item_name = isset( $membership_data['post_title'] ) ? $membership_data['post_title'] : __( 'Membership Purchase', 'user-registration' );

		if ( 'subscription' === $membership_type ) {
			$duration_data = $has_team
				? array(
					'value'    => isset( $data['team_data']['team_duration_value'] ) ? $data['team_data']['team_duration_value'] : 1,
					'duration' => isset( $data['team_data']['team_duration_period'] ) ? $data['team_data']['team_duration_period'] : '',
				)
				: ( isset( $data['subscription'] ) ? $data['subscription'] : array() );

			if ( ! empty( $duration_data['duration'] ) ) {
				$currency_symbol = 'USD' === $currency ? '$' : $currency;
				$item_name      .= ' - ' . $currency_symbol . number_format( (float) $final_amount, 2, '.', '' ) . ' for ' . $duration_data['value'] . ' ' . $duration_data['duration'];
			}
		}

		$paypal_subscription_id = get_user_meta( $member_id, 'urm_paypal_subscription_paypal_id', true );
		if ( empty( $paypal_subscription_id ) ) {
			$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $subscription_id );
			if ( ! empty( $member_subscription['subscription_id'] ) ) {
				$paypal_subscription_id = $member_subscription['subscription_id'];
			}
		}

		$context = array(
			'data'                            => $data,
			'membership'                      => $membership,
			'membership_data'                 => $membership_data,
			'membership_metas'                => $membership_metas,
			'member_email'                    => $member_email,
			'member_id'                       => $member_id,
			'subscription_id'                 => $subscription_id,
			'response_data'                   => $response_data,
			'membership_type'                 => $membership_type,
			'is_subscription'                 => 'subscription' === $membership_type,
			'is_upgrading'                    => $is_upgrading,
			'is_renewing'                     => $is_renewing,
			'is_automatic'                    => $is_automatic,
			'currency'                        => $currency,
			'final_amount'                    => number_format( (float) $final_amount, 2, '.', '' ),
			'raw_final_amount'                => (float) $final_amount,
			'return_url'                      => $return_url,
			'cancel_url'                      => $paypal_options['cancel_url'],
			'paypal_options'                  => $paypal_options,
			'item_name'                       => $item_name,
			'coupon_details'                  => $coupon_details,
			'discount_value'                  => $discount_value,
			'tax_rate'                        => $tax_rate,
			'tax_amount'                      => number_format( $tax_amount, 2, '.', '' ),
			'pre_tax_amount'                  => number_format( $pre_tax_final_amount, 2, '.', '' ),
			'regular_amount'                  => number_format( $regular_amount, 2, '.', '' ),
			'has_team'                        => $has_team,
			'team_quantity'                   => $this->resolve_team_quantity( $data ),
			'fallback_reasons'                => array(),
			'existing_paypal_subscription_id' => $paypal_subscription_id,
			'is_subscription_upgrade_revise'  => false,
		);

		// Bill nothing now and defer first cycle by one period to prevent invalid zero-dollar trial cycles.
		$context['is_full_discount_sub'] = $context['is_subscription']
			&& ! empty( $coupon_details )
			&& 0.0 === (float) $final_amount;

		// Prorated upgrade: priced first cycle then plan price, excluding scheduled downgrades and plans with their own trial.
		$context['is_proration_upgrade'] = $context['is_subscription']
			&& $is_upgrading
			&& ! empty( $response_data['chargeable_amount'] )
			&& empty( $response_data['delayed_until'] )
			&& ( empty( $data['trial_status'] ) || 'on' !== $data['trial_status'] );

		if (
			$context['is_subscription'] &&
			$context['is_upgrading'] &&
			! empty( $context['existing_paypal_subscription_id'] ) &&
			empty( $response_data['chargeable_amount'] ) &&
			empty( $data['trial_status'] )
		) {
			$context['is_subscription_upgrade_revise'] = true;
		}

		return $context;
	}

	/**
	 * Decide whether to fall back to legacy flow.
	 *
	 * @param array $context
	 *
	 * @return bool
	 */
	private function should_fallback_to_legacy_paypal( &$context ) {
		$paypal_options = $context['paypal_options'];

		if ( ! ur_is_paypal_old_installation() ) {
			return false;
		}

		if ( empty( $paypal_options['client_id'] ) || empty( $paypal_options['secret_key'] ) ) {
			$context['fallback_reasons'][] = 'missing_rest_credentials';

			$mode_key = $this->get_paypal_mode_key();

			// The settings screen saves *_email_address; *_admin_email only exists on sites set up by an older wizard.
			$has_merchant_email = get_option( sprintf( 'user_registration_global_paypal_%s_email_address', $mode_key ) )
				|| get_option( 'user_registration_global_paypal_email_address' )
				|| get_option( sprintf( 'user_registration_global_paypal_%s_admin_email', $mode_key ) );

			if ( $has_merchant_email ) {
				$context['fallback_reasons'][] = 'Old flow due to missing client id and secrete key';

				return true;
			}

			return false;
		}

		// Legacy trial/proration/delayed upgrade flows are not a clean 1:1 REST map.
		// if (
		// $context['is_subscription'] &&
		// $context['is_upgrading'] &&
		// (
		// ! empty( $context['data']['trial_status'] ) ||
		// ! empty( $context['data']['chargeable_amount'] )
		// )
		// ) {
		// $context['fallback_reasons'][] = 'subscription_upgrade_with_trial_or_proration';
		// return true;
		// }

		// Team subscription must have quantity when plan is quantity based.
		// if (
		// $context['is_subscription'] &&
		// $context['has_team'] &&
		// ! empty( $context['data']['team_data']['seat_model'] ) &&
		// 'fixed' !== $context['data']['team_data']['seat_model'] &&
		// empty( $context['team_quantity'] )
		// ) {
		// $context['fallback_reasons'][] = 'team_subscription_missing_quantity';
		// return true;
		// }

		return false;
	}

	/**
	 * Resolve membership amount for normal/team pricing.
	 *
	 * @param array $data
	 * @param array $membership_metas
	 * @param int   $member_id
	 *
	 * @return float|WP_Error
	 */
	private function resolve_membership_amount_or_fail( $data, $membership_metas, $member_id ) {
		$membership_amount = 0.0;

		if ( ! empty( $data['team_id'] ) && ! empty( $data['team_data'] ) ) {
			$team_data  = $data['team_data'];
			$seat_model = isset( $team_data['seat_model'] ) ? $team_data['seat_model'] : '';

			if ( 'fixed' === $seat_model ) {
				$membership_amount = (float) ( isset( $team_data['team_price'] ) ? $team_data['team_price'] : 0 );
			} else {
				$team_seats = absint( isset( $team_data['team_seats'] ) ? $team_data['team_seats'] : 0 );

				if ( $team_seats <= 0 ) {
					PaymentGatewayLogging::log_error(
						'paypal',
						sprintf(
							'[Member ID #%s] Invalid team seats for payment.',
							$member_id
						) . "\n" . wp_json_encode(
							array(
								'event_type' => 'error',
								'error_code' => 'INVALID_TEAM_SEATS',
								'member_id'  => $member_id,
							),
							JSON_PRETTY_PRINT
						)
					);

					if ( empty( $data['upgrade'] ) ) {
						wp_delete_user( absint( $member_id ) );
					}

					return new WP_Error(
						'paypal_invalid_team_seats',
						__( 'PayPal payment stopped. Invalid team seats.', 'user-registration' )
					);
				}

				$pricing_model = isset( $team_data['pricing_model'] ) ? $team_data['pricing_model'] : '';

				if ( 'per_seat' === $pricing_model ) {
					$membership_amount = $team_seats * (float) ( isset( $team_data['per_seat_price'] ) ? $team_data['per_seat_price'] : 0 );
				} else {
					$tier = isset( $data['team_tier_info'] ) ? $data['team_tier_info'] : '';

					if ( empty( $tier ) ) {
						PaymentGatewayLogging::log_error(
							'paypal',
							sprintf(
								'[Member ID #%s] Invalid team pricing tier.',
								$member_id
							) . "\n" . wp_json_encode(
								array(
									'event_type' => 'error',
									'error_code' => 'INVALID_TIER',
									'member_id'  => $member_id,
								),
								JSON_PRETTY_PRINT
							)
						);

						if ( empty( $data['upgrade'] ) ) {
							wp_delete_user( absint( $member_id ) );
						}

						return new WP_Error(
							'paypal_invalid_pricing_tier',
							__( 'PayPal payment stopped. Invalid pricing tier.', 'user-registration' )
						);
					}

					$membership_amount = $team_seats * (float) ( isset( $data['team_tier_info']['tier_per_seat_price'] ) ? $data['team_tier_info']['tier_per_seat_price'] : 0 );
				}
			}
		} else {
			$membership_amount = (float) ( isset( $membership_metas['amount'] ) ? $membership_metas['amount'] : 0 );
		}

		return (float) $membership_amount;
	}

	/**
	 * Resolve quantity for team subscriptions.
	 *
	 * @param array $data
	 *
	 * @return string
	 */
	private function resolve_team_quantity( $data ) {
		if ( empty( $data['team_id'] ) || empty( $data['team_data'] ) ) {
			return '';
		}

		$team_data     = $data['team_data'];
		$seat_model    = isset( $team_data['seat_model'] ) ? $team_data['seat_model'] : '';
		$pricing_model = isset( $team_data['pricing_model'] ) ? $team_data['pricing_model'] : '';

		if ( 'fixed' === $seat_model ) {
			return '';
		}

		$team_seats = absint( isset( $team_data['team_seats'] ) ? $team_data['team_seats'] : 0 );
		if ( $team_seats <= 0 ) {
			return '';
		}

		if ( in_array( $pricing_model, array( 'per_seat', 'tier' ), true ) ) {
			return (string) $team_seats;
		}

		return '';
	}

	/**
	 * Create a one-time PayPal order.
	 *
	 * @param array $context
	 *
	 * @return string|WP_Error
	 */
	private function create_paypal_one_time_order( $context ) {
		$custom_id = $this->build_custom_id( $context );

		$amount_data = array(
			'currency_code' => $context['currency'],
			'value'         => $context['final_amount'],
		);

		if ( ! empty( $context['tax_rate'] ) && (float) $context['tax_amount'] > 0 ) {
			$pre_tax_value            = number_format( (float) $context['final_amount'] - (float) $context['tax_amount'], 2, '.', '' );
			$amount_data['breakdown'] = array(
				'item_total' => array(
					'currency_code' => $context['currency'],
					'value'         => $pre_tax_value,
				),
				'tax_total'  => array(
					'currency_code' => $context['currency'],
					'value'         => $context['tax_amount'],
				),
			);
		}

		$payload = array(
			'intent'              => 'CAPTURE',
			'purchase_units'      => array(
				array(
					'reference_id' => (string) $custom_id,
					'custom_id'    => (string) $custom_id,
					'description'  => sanitize_text_field( $context['item_name'] ),
					'amount'       => $amount_data,
				),
			),
			'application_context' => array(
				'return_url'          => $context['return_url'],
				'cancel_url'          => $context['cancel_url'],
				'user_action'         => 'PAY_NOW',
				'shipping_preference' => 'NO_SHIPPING',
				'brand_name'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			),
			'payer'               => array(
				'email_address' => sanitize_email( $context['member_email'] ),
			),
		);

		$response = $this->create_paypal_rest_order( $payload, $context['paypal_options'] );

		if ( is_wp_error( $response ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal REST order creation failed.',
					$context['member_id']
				) . "\n" . wp_json_encode(
					array(
						'event_type' => 'error',
						'error_code' => $response->get_error_code(),
						'message'    => $response->get_error_message(),
						'member_id'  => $context['member_id'],
					),
					JSON_PRETTY_PRINT
				)
			);
			return $response;
		}

		if ( ! empty( $response['id'] ) ) {
			$local_order_id = absint( isset( $context['response_data']['order_id'] ) ? $context['response_data']['order_id'] : 0 );
			$this->set_order_checkout_meta( $local_order_id, 'urm_paypal_order_id', sanitize_text_field( $response['id'] ) );
			$this->set_order_checkout_meta( $local_order_id, 'urm_paypal_order_amount', (float) $context['final_amount'] );
			$this->set_order_checkout_meta( $local_order_id, 'urm_paypal_order_currency', sanitize_text_field( $context['currency'] ) );
			$this->set_order_checkout_meta( $local_order_id, self::CHECKOUT_STARTED_META, time() );
		}

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] PayPal REST one-time order created successfully.',
				$context['member_id']
			) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'order_created',
					'member_id'       => $context['member_id'],
					'membership_id'   => $context['membership'],
					'subscription_id' => $context['subscription_id'],
					'paypal_order_id' => isset( $response['id'] ) ? $response['id'] : '',
					'amount'          => $context['final_amount'],
					'currency'        => $context['currency'],
				),
				JSON_PRETTY_PRINT
			)
		);

		return $this->extract_paypal_approval_url( $response );
	}

	/**
	 * Create a subscription with PayPal REST subscriptions API.
	 *
	 * @param array $context
	 *
	 * @return string|WP_Error
	 */
	private function create_paypal_subscription_order( $context ) {
		$plan_id = isset( $context['data']['paypal_plan_id'] ) ? $context['data']['paypal_plan_id'] : '';

		$plan_id = $this->get_or_create_paypal_plan_id( $context );
		if ( is_wp_error( $plan_id ) ) {
			return $plan_id;
		}

		$custom_id = $this->build_custom_id( $context );

		$payload = array(
			'plan_id'             => sanitize_text_field( $plan_id ),
			'custom_id'           => (string) $custom_id,
			'subscriber'          => array(
				'email_address' => sanitize_email( $context['member_email'] ),
			),
			'application_context' => array(
				'brand_name'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'user_action'         => 'SUBSCRIBE_NOW',
				'shipping_preference' => 'NO_SHIPPING',
				'return_url'          => $context['return_url'],
				'cancel_url'          => $context['cancel_url'],
			),
		);

		if ( ! empty( $context['team_quantity'] ) ) {
			$payload['quantity'] = (string) $context['team_quantity'];
		}

		// $plan_override = $this->build_subscription_plan_override( $context );
		// if ( ! empty( $plan_override ) ) {
		// $payload['plan'] = $plan_override;
		// }
		$has_trial = ! empty( $context['data']['trial_status'] ) && 'on' === $context['data']['trial_status'];

		// UR-4386: full-discount subs use a plain REGULAR plan + future start_time (below), not a
		// discounted/$0 TRIAL override cycle.
		$plan_override = array();
		if ( ! $has_trial && empty( $context['is_full_discount_sub'] ) ) {
			$plan_override = $this->build_subscription_plan_override( $context );
		}

		if ( ! empty( $plan_override ) ) {
			$payload['plan'] = $plan_override;
		}

		// Start time. UR-4386: for a 100% coupon the first period is free, so start billing one full
		// billing period out (nothing charged now); otherwise start almost immediately.
		if ( ! empty( $context['is_full_discount_sub'] ) ) {
			$sub_data              = ! empty( $context['has_team'] )
				? array(
					'duration' => $context['data']['team_data']['team_duration_period'] ?? 'month',
					'value'    => $context['data']['team_data']['team_duration_value'] ?? 1,
				)
				: ( $context['data']['subscription'] ?? array() );
			$value                 = max( 1, (int) ( $sub_data['value'] ?? 1 ) );
			$duration              = strtolower( (string) ( $sub_data['duration'] ?? 'month' ) );
			$payload['start_time'] = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( "+{$value} {$duration}" ) );
		} elseif ( $context['is_upgrading'] && ! empty( $context['response_data']['delayed_until'] ) ) {
			// Scheduled downgrade: the current plan is paid through delayed_until, so billing starts then.
			$payload['start_time'] = gmdate( 'Y-m-d\TH:i:s\Z', max( time() + 60, (int) strtotime( $context['response_data']['delayed_until'] ) ) );
		} else {
			$payload['start_time'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 );
		}

		$response = $this->create_paypal_subscription( $payload, $context['paypal_options'] );

		if ( is_wp_error( $response ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal subscription creation failed.',
					$context['member_id']
				) . "\n" . wp_json_encode(
					array(
						'error_code' => $response->get_error_code(),
						'message'    => $response->get_error_message(),
						'member_id'  => $context['member_id'],
					),
					JSON_PRETTY_PRINT
				)
			);
			return $response;
		}

		if ( ! empty( $response['id'] ) ) {
			update_user_meta( $context['member_id'], 'urm_paypal_subscription_paypal_id', sanitize_text_field( $response['id'] ) );
			if ( ! $this->set_order_checkout_meta( isset( $context['response_data']['order_id'] ) ? $context['response_data']['order_id'] : 0, 'urm_paypal_subscription_paypal_id', sanitize_text_field( $response['id'] ) ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%s] PayPal subscription %s could not be tied to its order, so the checkout was not started.', $context['member_id'], $response['id'] ) );
				return new WP_Error( 'paypal_checkout_not_recorded', __( 'The PayPal checkout could not be recorded. Please try again.', 'user-registration' ) );
			}
			$this->store_first_charge( $context );
			$this->set_order_checkout_meta( $context['response_data']['order_id'], self::CHECKOUT_STARTED_META, time() );

			if ( $context['is_upgrading'] && ! empty( $context['response_data']['delayed_until'] ) ) {
				// The PayPal side is already committed by this point, so a write failure here can only be logged, not retried.
				if ( false === update_user_meta( $context['member_id'], self::SCHEDULED_SUBSCRIPTION_META_PREFIX . $context['subscription_id'], sanitize_text_field( $response['id'] ) ) ) {
					PaymentGatewayLogging::log_error(
						'paypal',
						sprintf(
							'[Member ID #%s] Could not store the scheduled-downgrade marker for subscription %s; its billing dates may be applied without the new PayPal ID.',
							$context['member_id'],
							$context['subscription_id']
						)
					);
				}
			}
		}

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] PayPal REST subscription created successfully.',
				$context['member_id']
			) . "\n" . wp_json_encode(
				array(
					'member_id'              => $context['member_id'],
					'membership_id'          => $context['membership'],
					'subscription_id'        => $context['subscription_id'],
					'paypal_subscription_id' => isset( $response['id'] ) ? $response['id'] : '',
					'team_quantity'          => $context['team_quantity'],
				),
				JSON_PRETTY_PRINT
			)
		);

		return $this->extract_paypal_approval_url( $response );
	}

	/**
	 * Revise an existing PayPal subscription for clean upgrade path.
	 *
	 * @param array $context
	 *
	 * @return string|WP_Error
	 */
	private function revise_paypal_subscription_for_upgrade( $context ) {
		$paypal_subscription_id = $context['existing_paypal_subscription_id'];
		$new_plan_id            = isset( $context['data']['paypal_plan_id'] ) ? $context['data']['paypal_plan_id'] : '';

		if ( empty( $paypal_subscription_id ) || empty( $new_plan_id ) ) {
			return new WP_Error(
				'paypal_revise_missing_data',
				__( 'Missing PayPal subscription ID or new plan ID for subscription upgrade.', 'user-registration' )
			);
		}

		$payload = array(
			'plan_id'             => sanitize_text_field( $new_plan_id ),
			'application_context' => array(
				'return_url' => $context['return_url'],
				'cancel_url' => $context['cancel_url'],
			),
		);

		if ( ! empty( $context['team_quantity'] ) ) {
			$payload['quantity'] = (string) $context['team_quantity'];
		}

		$response = $this->revise_paypal_subscription(
			$paypal_subscription_id,
			$payload,
			$context['paypal_options']
		);

		if ( is_wp_error( $response ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal subscription revise failed.',
					$context['member_id']
				) . "\n" . wp_json_encode(
					array(
						'message'                => $response->get_error_message(),
						'member_id'              => $context['member_id'],
						'paypal_subscription_id' => $paypal_subscription_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return $response;
		}

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] PayPal subscription revised successfully.',
				$context['member_id']
			) . "\n" . wp_json_encode(
				array(
					'member_id'              => $context['member_id'],
					'membership_id'          => $context['membership'],
					'subscription_id'        => $context['subscription_id'],
					'paypal_subscription_id' => $paypal_subscription_id,
					'new_plan_id'            => $new_plan_id,
				),
				JSON_PRETTY_PRINT
			)
		);

		return $this->extract_paypal_approval_url( $response );
	}

	/**
	 * Build optional plan override.
	 *
	 * @param array $context
	 *
	 * @return array
	 */
	private function build_subscription_plan_override( $context ) {
		$override = array();

		// Tax override.
		if ( $context['tax_rate'] > 0 ) {
			$override['taxes'] = array(
				'percentage' => number_format( (float) $context['tax_rate'], 2, '.', '' ),
				'inclusive'  => false,
			);
		}

		// Price override when coupon/proration/local currency changes effective amount.
		$has_priced_first_cycle = $this->has_priced_first_cycle( $context );
		$needs_custom_price     = $has_priced_first_cycle || ! empty( $context['response_data']['switched_currency'] );

		if ( $needs_custom_price ) {
			$subscription_data = ! empty( $context['has_team'] ) ? array(
				'duration' => isset( $context['data']['team_data']['team_duration_period'] ) ? $context['data']['team_data']['team_duration_period'] : '',
				'value'    => isset( $context['data']['team_data']['team_duration_value'] ) ? $context['data']['team_data']['team_duration_value'] : 1,
			) : ( isset( $context['data']['subscription'] ) ? $context['data']['subscription'] : array() );

			$duration = strtoupper( substr( (string) ( isset( $subscription_data['duration'] ) ? $subscription_data['duration'] : '' ), 0, 1 ) );
			$value    = max( 1, (int) ( isset( $subscription_data['value'] ) ? $subscription_data['value'] : 1 ) );

			$interval_unit_map = array(
				'D' => 'DAY',
				'W' => 'WEEK',
				'M' => 'MONTH',
				'Y' => 'YEAR',
			);

			if ( isset( $interval_unit_map[ $duration ] ) ) {
				$frequency_spec = array(
					'interval_unit'  => $interval_unit_map[ $duration ],
					'interval_count' => $value,
				);
				$regular_total_cycles = ! empty( $context['is_automatic'] ) ? 0 : 1;
				$discounted_price     = ! empty( $context['tax_rate'] ) ? $context['pre_tax_amount'] : $context['final_amount'];

				if ( $has_priced_first_cycle && ! empty( $context['is_automatic'] ) ) {
					// Coupon or proration: first cycle at the effective price, all subsequent cycles at regular price.
					$override['billing_cycles'] = array(
						array(
							'frequency'      => $frequency_spec,
							'tenure_type'    => 'TRIAL',
							'sequence'       => 1,
							'total_cycles'   => 1,
							'pricing_scheme' => array(
								'fixed_price' => array(
									'currency_code' => $context['currency'],
									'value'         => $discounted_price,
								),
							),
						),
						array(
							'frequency'      => $frequency_spec,
							'tenure_type'    => 'REGULAR',
							'sequence'       => 2,
							'total_cycles'   => $regular_total_cycles,
							'pricing_scheme' => array(
								'fixed_price' => array(
									'currency_code' => $context['currency'],
									'value'         => $context['regular_amount'],
								),
							),
						),
					);
				} else {
					// Currency switch, or Renew Manually: single REGULAR cycle (finite when manual).
					$override['billing_cycles'] = array(
						array(
							'frequency'      => $frequency_spec,
							'tenure_type'    => 'REGULAR',
							'sequence'       => 1,
							'total_cycles'   => $regular_total_cycles,
							'pricing_scheme' => array(
								'fixed_price' => array(
									'currency_code' => $context['currency'],
									'value'         => $has_priced_first_cycle ? $discounted_price : ( ! empty( $context['tax_rate'] ) ? $context['pre_tax_amount'] : $context['final_amount'] ),
								),
							),
						),
					);
				}
			}
		}

		return $override;
	}

	/**
	 * Store a PayPal checkout value on the local order it belongs to.
	 *
	 * @param int    $order_id   Local order ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 *
	 * @return bool Whether the value was stored.
	 */
	private function set_order_checkout_meta( $order_id, $meta_key, $meta_value ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}

		$this->orders_repository->delete_order_meta(
			array(
				'order_id' => $order_id,
				'meta_key' => $meta_key,
			)
		);
		return false !== $this->orders_repository->update_order_meta(
			array(
				'order_id'   => $order_id,
				'meta_key'   => $meta_key,
				'meta_value' => $meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Insert only, not a query.
			)
		);
	}

	/**
	 * Read a PayPal checkout value stored on a local order.
	 *
	 * @param int    $order_id Local order ID.
	 * @param string $meta_key Meta key.
	 *
	 * @return string
	 */
	private function get_order_checkout_meta( $order_id, $meta_key ) {
		$row = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( absint( $order_id ), $meta_key );

		return isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
	}

	/**
	 * Whether a local order is already completed.
	 *
	 * @param int $order_id Local order ID.
	 *
	 * @return bool
	 */
	private function is_local_order_completed( $order_id ) {
		$order = $this->members_orders_repository->retrieve( absint( $order_id ) );

		return ! empty( $order['status'] ) && 'completed' === $order['status'];
	}

	/**
	 * Whether a capture webhook resource is a finished PayPal payment for exactly what the order expects.
	 *
	 * @param array $order    Local order.
	 * @param array $resource Capture resource from the webhook.
	 *
	 * @return bool
	 */
	private function is_capture_valid_for_order( $order, $resource ) {
		$expected_amount   = (float) $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_amount' );
		$expected_currency = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_currency' );
		$captured_amount   = isset( $resource['amount']['value'] ) ? (float) $resource['amount']['value'] : 0.0;
		$captured_currency = isset( $resource['amount']['currency_code'] ) ? $resource['amount']['currency_code'] : '';

		return 'paypal' === ( isset( $order['payment_method'] ) ? $order['payment_method'] : '' )
			&& ! empty( $resource['id'] )
			&& 'COMPLETED' === strtoupper( isset( $resource['status'] ) ? $resource['status'] : '' )
			&& $expected_amount > 0
			&& abs( $captured_amount - $expected_amount ) <= 0.01
			&& ! empty( $expected_currency )
			&& 0 === strcasecmp( $expected_currency, $captured_currency );
	}

	/**
	 * Build custom id.
	 *
	 * @param array $context Checkout context.
	 *
	 * @return string
	 */
	private function build_custom_id( $context ) {
		return $context['membership'] . '-' . $context['member_id'] . '-' . $context['data']['current_membership_id'] . '-' . $context['subscription_id'] . '-' . absint( isset( $context['response_data']['order_id'] ) ? $context['response_data']['order_id'] : 0 );
	}

	/**
	 * Extract PayPal approval URL from response.
	 *
	 * @param array|WP_Error $response PayPal API response.
	 *
	 * @return string|WP_Error
	 */
	private function extract_paypal_approval_url( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['links'] ) || ! is_array( $response['links'] ) ) {
			return new WP_Error(
				'paypal_missing_links',
				__( 'PayPal response does not contain approval links.', 'user-registration' )
			);
		}

		foreach ( $response['links'] as $link ) {
			if ( ! empty( $link['rel'] ) && in_array( $link['rel'], array( 'approve', 'payer-action' ), true ) && ! empty( $link['href'] ) ) {
				return esc_url_raw( $link['href'] );
			}
		}

		return new WP_Error(
			'paypal_missing_approve_url',
			__( 'PayPal approval URL not found.', 'user-registration' )
		);
	}

	/**
	 * Store on the order what PayPal charges at checkout; trials, full discounts and scheduled downgrades charge nothing then.
	 *
	 * @param array $context Normalized PayPal payment context.
	 *
	 * @return void
	 */
	private function store_first_charge( $context ) {
		if (
			'on' === ( $context['data']['trial_status'] ?? '' )
			|| ! empty( $context['is_full_discount_sub'] )
			|| ( $context['is_upgrading'] && ! empty( $context['response_data']['delayed_until'] ) )
		) {
			return;
		}

		// Mirrors build_subscription_plan_override(): coupon, proration and local currency replace the plan price.
		$overrides = $this->has_priced_first_cycle( $context ) || ! empty( $context['response_data']['switched_currency'] );
		$amount    = (float) ( $overrides ? $context['pre_tax_amount'] : $context['regular_amount'] ) * max( 1, (int) $context['team_quantity'] );
		// PayPal is sent the rate with two decimals, so its charge is computed from that rate.
		$amount  += round( $amount * round( (float) $context['tax_rate'], 2 ) / 100, 2 );
		$order_id = $context['response_data']['order_id'] ?? 0;

		$this->set_order_checkout_meta( $order_id, 'urm_paypal_order_amount', number_format( $amount, 2, '.', '' ) );
		$this->set_order_checkout_meta( $order_id, 'urm_paypal_order_currency', $context['currency'] );
	}

	/**
	 * Whether an order still needs a payment at checkout before it may be fulfilled.
	 *
	 * @param array $order Local order.
	 *
	 * @return bool
	 */
	private function is_first_payment_due( $order ) {
		return 'pending' === ( $order['status'] ?? '' )
			&& 'on' !== ( $order['trial_status'] ?? '' )
			&& (float) ( $order['total_amount'] ?? 0 ) > 0
			&& '' === $this->get_order_checkout_meta( $order['ID'], 'delayed_until' );
	}

	/**
	 * Whether a PayPal subscription is the one an order was started with; an order that stored none accepts any.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order                  Local order.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool
	 */
	private function is_checkout_subscription( $order, $paypal_subscription_id ) {
		return in_array( $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' ), array( '', $paypal_subscription_id ), true );
	}

	/**
	 * Whether a membership's unpaid order decides what an event that names no order may do.
	 *
	 * It does not when the event is about the subscription the membership already runs on and the order belongs to another checkout.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order                  Local order.
	 * @param array  $row                    Subscription row the order belongs to.
	 * @param string $paypal_subscription_id PayPal subscription ID the event is about.
	 *
	 * @return bool
	 */
	private function is_order_of_event( $order, $row, $paypal_subscription_id ) {
		if ( empty( $order['ID'] ) ) {
			return false;
		}

		if ( ( $row['subscription_id'] ?? '' ) !== $paypal_subscription_id ) {
			return true;
		}

		$stored_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );

		return $paypal_subscription_id === $stored_id || ( '' === $stored_id && 'pending' === ( $row['status'] ?? '' ) );
	}

	/**
	 * Whether a member's PayPal subscription is approved but its first payment is not recorded yet.
	 *
	 * The marker of an order that is completed by now is only a note for the sync that writes the first dates.
	 *
	 * @since x.x.x
	 *
	 * @param int    $member_id              Member ID.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool
	 */
	private function is_awaiting_first_payment( $member_id, $paypal_subscription_id ) {
		$order_id = absint( get_user_meta( $member_id, self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id, true ) );

		return $order_id && ! $this->is_local_order_completed( $order_id );
	}

	/**
	 * Amount and currency PayPal must collect for an order's first charge.
	 *
	 * Falls back to the order's own server-computed total when the checkout never stored them (started before this check existed, or a failed write).
	 *
	 * @param array $order Local order.
	 *
	 * @return array Amount (float) and currency code.
	 */
	private function get_expected_first_charge( $order ) {
		$amount   = (float) $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_amount' );
		$currency = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_currency' );

		if ( $amount > 0 && '' !== $currency ) {
			return array( $amount, $currency );
		}

		$local_currency = $this->get_order_checkout_meta( $order['ID'], 'local_currency' );

		return array( (float) ( $order['total_amount'] ?? 0 ), '' !== $local_currency ? $local_currency : (string) get_option( 'user_registration_payment_currency', 'USD' ) );
	}

	/**
	 * Whether a PayPal payment covers the order's first charge.
	 *
	 * @param array  $order    Local order.
	 * @param float  $amount   Paid amount.
	 * @param string $currency Paid currency.
	 *
	 * @return bool
	 */
	private function covers_first_charge( $order, $amount, $currency ) {
		list( $expected, $expected_currency ) = $this->get_expected_first_charge( $order );

		if ( $expected <= 0 ) {
			return false;
		}

		$tolerance = in_array( strtoupper( $currency ), self::WHOLE_UNIT_CURRENCIES, true ) ? 1 : self::AMOUNT_TOLERANCE;

		return $amount >= $expected - $tolerance && 0 === strcasecmp( $expected_currency, $currency );
	}

	/**
	 * Leave a checkout unfulfilled until PayPal reports its first payment, under the subscription row lock.
	 *
	 * @param int    $order_id               Local order ID.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool|null True when held, null when the order was settled meanwhile, false when the lock could not be taken.
	 */
	private function hold_checkout( $order_id, $paypal_subscription_id ) {
		$order = $this->members_orders_repository->retrieve( absint( $order_id ) );
		if ( empty( $order ) ) {
			return null;
		}

		$lock_name = self::SUBSCRIPTION_ROW_LOCK_PREFIX . $order['subscription_id'];
		$lock      = $this->members_subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}

		try {
			return $this->hold_checkout_locked( $order['ID'], $paypal_subscription_id );
		} finally {
			if ( true === $lock ) {
				$this->members_subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Body of hold_checkout(), run while the subscription row lock is held.
	 *
	 * @param int    $order_id               Local order ID.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool|null True when held, null when the order is no longer waiting for a payment.
	 */
	private function hold_checkout_locked( $order_id, $paypal_subscription_id ) {
		$order = $this->members_orders_repository->retrieve( absint( $order_id ) );
		if ( empty( $order ) || ! $this->is_first_payment_due( $order ) ) {
			return null;
		}

		$member_id = absint( $order['user_id'] );
		// Without the stored ID nothing could find this checkout again, so the caller has to retry.
		if ( '' === $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' )
			&& ! $this->set_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id', $paypal_subscription_id )
		) {
			return false;
		}
		update_user_meta( $member_id, self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id, $order['ID'] );

		// A new row needs the PayPal ID so it can be canceled while it waits; an upgrade keeps its current row untouched.
		$row = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		if ( ! empty( $row['ID'] ) && empty( $row['subscription_id'] ) && 'pending' === ( $row['status'] ?? '' ) ) {
			$this->members_subscription_repository->update( $row['ID'], array( 'subscription_id' => $paypal_subscription_id ) );
		}

		return true;
	}

	/**
	 * Settle the first payment of a checkout when the buyer returns from PayPal; one that cannot be settled yet waits for the scheduled check.
	 *
	 * @param array  $order                  Local order.
	 * @param array  $first_payment          Completed payment found at PayPal, empty when there is none.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool Whether the checkout is paid and fulfilled.
	 */
	private function settle_first_payment_on_return( $order, $first_payment, $paypal_subscription_id ) {
		$result = false;
		if ( ! empty( $first_payment ) ) {
			$result = $this->fulfill_awaited_checkout(
				$paypal_subscription_id,
				$first_payment['id'],
				array(
					'total'    => $first_payment['total'],
					'currency' => $first_payment['currency'],
				)
			);
		}

		if ( true === $result ) {
			$this->sync_subscription_from_paypal( $paypal_subscription_id );
		} elseif ( false === $result ) {
			$this->hold_checkout( $order['ID'], $paypal_subscription_id );
			// The argument tells it apart from the hourly event, which WordPress would otherwise treat as the same one.
			wp_schedule_single_event( time() + self::HELD_CHECKOUT_RECHECK_DELAY, self::HELD_CHECKOUT_HOOK, array( 0 ) );
		}

		return $this->is_local_order_completed( $order['ID'] );
	}

	/**
	 * Cancel a checkout that is still clearing and remove its unpaid order, so that its payment is no longer applied.
	 *
	 * A subscription checkout is canceled at PayPal first. A one-time checkout has nothing to cancel there.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Pending local order.
	 *
	 * @return bool False when the checkout could not be canceled or its order was paid in the meantime.
	 */
	public function cancel_checkout( $order ) {
		$paypal_subscription_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );
		if ( '' === $paypal_subscription_id ) {
			return $this->cancel_one_time_checkout( $order );
		}

		$result = $this->cancel_subscription( $order, array( 'subscription_id' => $paypal_subscription_id ), true );
		if ( empty( $result['status'] ) && ! $this->is_paypal_subscription_stopped( $paypal_subscription_id ) ) {
			return false;
		}

		return $this->remove_canceled_checkout( $order, $paypal_subscription_id );
	}

	/**
	 * Remove the unpaid order of a one-time checkout under the subscription row lock, so a capture under way finishes first.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Pending local order.
	 *
	 * @return bool False when the lock could not be taken or the order was paid in the meantime.
	 */
	private function cancel_one_time_checkout( $order ) {
		$lock_name = self::SUBSCRIPTION_ROW_LOCK_PREFIX . $order['subscription_id'];
		$lock      = $this->subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}

		try {
			return $this->remove_canceled_checkout( $order, $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_id' ) );
		} finally {
			if ( true === $lock ) {
				$this->subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Delete a canceled checkout's order while it is still pending, and stop waiting for its payment.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order     Pending local order.
	 * @param string $paypal_id PayPal subscription or order ID the checkout was awaited under.
	 *
	 * @return bool False when the order was paid in the meantime or could not be deleted.
	 */
	private function remove_canceled_checkout( $order, $paypal_id ) {
		// Removed rather than marked failed, so that login and later cancels read the last paid order again.
		$current = $this->orders_repository->retrieve( $order['ID'] );
		if ( 'pending' !== ( $current['status'] ?? '' ) || ! $this->orders_repository->delete( $order['ID'] ) ) {
			return false;
		}
		delete_user_meta( absint( $order['user_id'] ), self::AWAITING_PAYMENT_META_PREFIX . $paypal_id );
		PaymentGatewayLogging::log_general( 'paypal', sprintf( '[Member ID #%s] Unpaid order %s was removed because an admin canceled the membership while PayPal checkout %s was clearing. Refund any payment PayPal has collected or still collects for it.', $order['user_id'], $order['ID'], $paypal_id ), 'notice' );

		return true;
	}

	/**
	 * Whether the buyer approved a checkout at PayPal and its first payment is still clearing.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order            Local order.
	 * @param string $except_paypal_id PayPal subscription ID to leave out of the question.
	 *
	 * @return bool
	 */
	public function is_checkout_approved( $order, $except_paypal_id = '' ) {
		if ( 'pending' !== ( $order['status'] ?? '' ) || $this->get_checkout_age( $order ) >= self::APPROVED_CHECKOUT_WINDOW ) {
			return false;
		}

		$paypal_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );
		// A one-time checkout is known to PayPal by its order ID instead.
		$paypal_id = '' !== $paypal_id ? $paypal_id : $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_id' );

		return ! in_array( $paypal_id, array( '', $except_paypal_id ), true ) && (bool) get_user_meta( absint( $order['user_id'] ), self::AWAITING_PAYMENT_META_PREFIX . $paypal_id, true );
	}

	/**
	 * Seconds since the buyer was last given a PayPal link for an order, 0 when unknown.
	 *
	 * A link renewed at login restarts the wait; an order without a stored start falls back to its creation date.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Local order.
	 *
	 * @return int
	 */
	private function get_checkout_age( $order ) {
		$started_at = (int) $this->get_order_checkout_meta( $order['ID'], self::CHECKOUT_STARTED_META );
		$started_at = $started_at ? $started_at : strtotime( ( $order['created_at'] ?? '' ) . ' UTC' );

		return $started_at ? time() - $started_at : 0;
	}

	/**
	 * Whether an unpaid checkout may still be paid, so it is neither abandoned nor given up on.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Local order.
	 *
	 * @return bool
	 */
	private function is_checkout_awaited( $order ) {
		return $this->is_checkout_approved( $order ) || $this->get_checkout_age( $order ) < self::PENDING_CHECKOUT_WINDOW;
	}

	/**
	 * Ask PayPal directly whether the checkouts that still wait for their first payment have been paid.
	 *
	 * Reads each subscription's own transactions and each one-time order's status, so it works on a site without a PayPal webhook.
	 *
	 * @since x.x.x
	 *
	 * @param int $after_order_id Continue after this order, when an earlier run filled its batch.
	 *
	 * @return void
	 */
	public function settle_held_checkouts( $after_order_id = 0 ) {
		if ( ! $this->has_rest_credentials() ) {
			return;
		}

		// One extra day covers a database clock that is not on UTC; is_checkout_awaited() applies the exact window.
		$since  = time() - self::APPROVED_CHECKOUT_WINDOW - DAY_IN_SECONDS;
		$orders = $this->orders_repository->get_pending_paypal_checkout_orders( $since, absint( $after_order_id ), self::HELD_CHECKOUT_BATCH );

		if ( count( $orders ) === self::HELD_CHECKOUT_BATCH ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HELD_CHECKOUT_HOOK, array( absint( end( $orders )['ID'] ) ) );
		}

		foreach ( $orders as $order ) {
			if ( '' === $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' ) ) {
				if ( $this->is_checkout_awaited( $order ) ) {
					$this->settle_one_time_order( $order, true );
				}
			} elseif ( $this->is_first_payment_due( $order ) && $this->is_checkout_awaited( $order ) ) {
				$this->settle_held_checkout( $order );
			}
		}
	}

	/**
	 * Capture an approved one-time PayPal order and fulfill it, for the buyer's return, a login and the scheduled check.
	 *
	 * Runs under the subscription row lock, so whichever of them comes first does the work and the others find it done.
	 *
	 * @since x.x.x
	 *
	 * @param array $order      Local order.
	 * @param bool  $unattended Whether the buyer is not on the return page, so an order nothing waits for any more must not be charged.
	 *
	 * @return string `paid` once the order is completed, `approved` while its payment clears or cannot be saved yet, `review` when PayPal holds a
	 *                payment that cannot be applied, `unknown` when PayPal cannot be asked, `none` when PayPal holds no approved payment to take.
	 */
	private function settle_one_time_order( $order, $unattended ) {
		$paypal_order_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_id' );
		if ( '' === $paypal_order_id ) {
			return 'none';
		}
		if ( ! $this->has_rest_credentials() ) {
			return 'unknown';
		}

		$lock_name = self::SUBSCRIPTION_ROW_LOCK_PREFIX . $order['subscription_id'];
		$lock      = $this->members_subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return 'unknown';
		}

		try {
			return $this->settle_locked_one_time_order( $order['ID'], $paypal_order_id, $unattended );
		} finally {
			if ( true === $lock ) {
				$this->members_subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Body of settle_one_time_order(), run while the subscription row lock is held.
	 *
	 * @since x.x.x
	 *
	 * @param int    $order_id        Local order ID.
	 * @param string $paypal_order_id PayPal order ID stored for it.
	 * @param bool   $unattended      Same as settle_one_time_order().
	 *
	 * @return string Same as settle_one_time_order().
	 */
	private function settle_locked_one_time_order( $order_id, $paypal_order_id, $unattended ) {
		$order = $this->members_orders_repository->retrieve( absint( $order_id ) );
		if ( 'pending' !== ( $order['status'] ?? '' ) ) {
			return 'completed' === ( $order['status'] ?? '' ) ? 'paid' : 'none';
		}
		if ( '' !== $this->get_order_checkout_meta( $order['ID'], self::CAPTURE_REVIEW_META ) ) {
			return 'review';
		}

		$credentials  = $this->get_paypal_rest_credentials();
		$remote       = $this->get_paypal_order_details( $paypal_order_id, $credentials );
		$captured_now = false;
		if ( ! is_wp_error( $remote ) && 'APPROVED' === strtoupper( $remote['status'] ?? '' ) ) {
			if ( $unattended && ! $this->is_one_time_order_awaited( $order ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal order %s is approved but was not captured: the membership no longer waits for order %d.', $paypal_order_id, $order['ID'] ) );
				return 'none';
			}
			$remote       = $this->capture_paypal_order( $paypal_order_id, $credentials );
			$captured_now = true;
		}

		if ( is_wp_error( $remote ) ) {
			$error  = $remote->get_error_data();
			$status = $error['status'] ?? 0;
			// PayPal forgets every abandoned order, which is no error.
			if ( \WP_Http::NOT_FOUND !== $status ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal order %s for order %d could not be read or captured: %s', $paypal_order_id, $order['ID'], $remote->get_error_message() ) );
			}
			$refused = in_array( $status, array( \WP_Http::NOT_FOUND, \WP_Http::UNPROCESSABLE_ENTITY ), true ) && self::ALREADY_CAPTURED_ISSUE !== ( $error['body']['details'][0]['issue'] ?? '' );
			// An expired order, or one PayPal refuses to capture, leaves the buyer free to start again.
			return $refused ? 'none' : 'unknown';
		}

		$unit    = $remote['purchase_units'][0] ?? array();
		$capture = $unit['payments']['captures'][0] ?? array();
		$status  = strtoupper( $capture['status'] ?? '' );
		$marker  = self::AWAITING_PAYMENT_META_PREFIX . $paypal_order_id;
		// A refunded capture was still a payment, so it fails the check below instead of freeing the buyer to pay again.
		if ( ! in_array( $status, array( 'COMPLETED', 'PENDING', 'PARTIALLY_REFUNDED', 'REFUNDED' ), true ) ) {
			delete_user_meta( $order['user_id'], $marker );
			return 'none';
		}

		// Money is moving, so the order is now waited for as long as any approved checkout.
		update_user_meta( $order['user_id'], $marker, $order['ID'] );
		if ( 'PENDING' === $status ) {
			PaymentGatewayLogging::log_general( 'paypal', sprintf( 'PayPal is still processing the capture of order %d.', $order['ID'] ), 'notice' );
			return 'approved';
		}

		$capture['amount'] = $capture['amount'] ?? ( $unit['amount'] ?? array() );
		// A later read names the account that was paid, which need not be the address in the settings.
		$payee      = $captured_now ? ( $unit['payee']['email_address'] ?? '' ) : '';
		$configured = $credentials['email'] ?? '';
		if ( ! $this->is_capture_valid_for_order( $order, $capture ) || ( $payee && $configured && 0 !== strcasecmp( $payee, $configured ) ) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal capture of order %d (PayPal order %s) is refunded or does not match its amount, currency or payee. Reconcile manually.', $order['ID'], $paypal_order_id ) );
			if ( ! $this->set_order_checkout_meta( $order['ID'], self::CAPTURE_REVIEW_META, time() ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Order %d could not be marked for review, so a later run may complete it. Check it now.', $order['ID'] ) );
			}
			return 'review';
		}

		if ( $unattended ) {
			$row      = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
			$switched = '' !== $this->get_order_checkout_meta( $order['ID'], self::PLAN_SWITCHED_META );
			// The money is taken, so a membership that moved on meanwhile is left for an admin instead of being overwritten.
			if ( 'canceled' === ( $row['status'] ?? '' ) || ( ! $switched && ! $this->checkout_owns_row( $order, $row, '', $this->is_upgrade_order( $order, $row, '' ) ) ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal captured order %d (PayPal order %s), but its checkout no longer owns the membership; nothing was changed. Reconcile manually.', $order['ID'], $paypal_order_id ) );
				return 'review';
			}
		}

		update_user_meta( $order['user_id'], 'urm_paypal_order_capture_response', wp_json_encode( $remote ) );
		if ( ! $this->complete_one_time_order( $order, sanitize_text_field( $capture['id'] ) ) ) {
			return 'approved';
		}
		delete_user_meta( $order['user_id'], $marker );

		return 'paid';
	}

	/**
	 * Whether a membership still waits for a one-time order, so it may be charged without the buyer on the page.
	 *
	 * Only the newest order counts: an older one may have been replaced by a payment made another way.
	 * A canceled membership is never charged this way, even while an upgrade of it is open.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Pending local order.
	 *
	 * @return bool
	 */
	private function is_one_time_order_awaited( $order ) {
		$row    = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		$latest = $this->orders_repository->get_order_by_subscription( $order['subscription_id'] );
		if (
			empty( $row['ID'] )
			|| 'canceled' === $row['status']
			|| absint( $row['user_id'] ?? 0 ) !== absint( $order['user_id'] )
			|| (int) ( $latest['ID'] ?? 0 ) !== (int) $order['ID']
			|| empty( $this->membership_repository->get_single_membership_by_ID( $order['item_id'] ) )
		) {
			return false;
		}

		if ( $this->is_upgrade_order( $order, $row, '' ) ) {
			return true;
		}

		// A new signup waits as pending; a renewal keeps the status of the membership it extends.
		return (int) $row['item_id'] === (int) $order['item_id']
			&& ( 'pending' === $row['status'] || $this->is_renewal_order( $order ) );
	}

	/**
	 * Record the captured payment of a one-time order and give the member what it pays for.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order          Local order that was pending.
	 * @param string $transaction_id PayPal capture ID.
	 *
	 * @return bool False when something could not be saved; the order then stays pending for the next run.
	 */
	private function complete_one_time_order( $order, $transaction_id ) {
		$member_id = absint( $order['user_id'] );
		$row       = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		// A switched plan is only recorded, so nothing that happened to the membership since is overwritten.
		$switched     = '' !== $this->get_order_checkout_meta( $order['ID'], self::PLAN_SWITCHED_META );
		$is_upgrade   = ! empty( $row['ID'] ) && $this->is_upgrade_order( $order, $row, '' );
		$is_scheduled = '' !== $this->get_order_checkout_meta( $order['ID'], 'delayed_until' );
		$previous_row = array();

		if ( ! $switched && ! empty( $row['ID'] ) ) {
			// A scheduled change is paid now, but the member keeps the current plan until its date.
			if ( ! $is_scheduled ) {
				$previous_row = array_intersect_key( $row, array_flip( array( 'status', 'start_date' ) ) );
				$activated    = $this->members_subscription_repository->update(
					$row['ID'],
					array(
						'status'     => 'active',
						'start_date' => gmdate( 'Y-m-d 00:00:00' ),
					)
				);
				if ( false === $activated ) {
					PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Order %d is paid but membership %d could not be activated.', $order['ID'], $row['ID'] ) );
					return false;
				}
			}

			// Switched before the order is completed, so a failed switch is tried again.
			if ( $is_upgrade ) {
				if ( $is_scheduled && ! $this->set_order_checkout_meta( $order['ID'], self::SCHEDULED_CAPTURE_META, $transaction_id ) ) {
					return false;
				}
				if ( ! $this->handle_upgrade_for_paypal( $member_id, $row['ID'], true ) ) {
					if ( $previous_row ) {
						$this->restore_row( $row['ID'], $previous_row );
					}
					return false;
				}
				$this->set_order_checkout_meta( $order['ID'], self::PLAN_SWITCHED_META, time() );
			}
		}

		if ( ! $this->members_orders_repository->complete_pending_order( $order['ID'], $transaction_id ) && ! $this->is_local_order_completed( $order['ID'] ) ) {
			if ( $previous_row && ! $is_upgrade ) {
				$this->restore_row( $row['ID'], $previous_row );
			}
			return false;
		}

		$row                 = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		$membership          = $this->membership_repository->get_single_membership_by_ID( $order['item_id'] );
		$metas               = json_decode( wp_unslash( $membership['meta_value'] ?? '' ), true );
		$metas               = is_array( $metas ) ? $metas : array();
		$metas['post_title'] = $membership['post_title'] ?? '';

		if ( ! $switched && ! empty( $row ) && $this->is_renewal_order( $order ) ) {
			( new SubscriptionService() )->update_subscription_data_for_renewal( $row, $metas );
			// Paid as a one-time order: any automatic PayPal subscription left on this row would bill again.
			$this->cancel_replaced_subscription( $member_id, $row );
		}

		$this->send_payment_success_email( $order['ID'], $row, $metas, $member_id, $order['item_id'] );
		( new MembersService() )->maybe_grant_pending_role( $member_id );

		PaymentGatewayLogging::log_transaction_success( 'paypal', sprintf( 'PayPal one-time order %d captured and completed (transaction %s).', $order['ID'], $transaction_id ) );

		return true;
	}

	/**
	 * Record a paid scheduled change whose plan the daily job switched while its order was still pending.
	 *
	 * The caller holds the subscription row lock.
	 *
	 * @since x.x.x
	 *
	 * @param int $order_id Local order ID.
	 *
	 * @return void
	 */
	public function complete_switched_order( $order_id ) {
		$order      = $this->members_orders_repository->retrieve( absint( $order_id ) );
		$capture_id = $this->get_order_checkout_meta( absint( $order_id ), self::SCHEDULED_CAPTURE_META );
		if ( 'pending' !== ( $order['status'] ?? '' ) || '' === $capture_id ) {
			return;
		}

		$this->set_order_checkout_meta( $order['ID'], self::PLAN_SWITCHED_META, time() );
		$this->complete_one_time_order( $order, $capture_id );
	}

	/**
	 * Ask PayPal whether one waiting checkout has been paid, and finish it when it has.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Local order that still waits for its first payment.
	 *
	 * @return string What an order that is still pending waits for: `approved` for its payment, `review` for an admin because PayPal holds a payment
	 *                that cannot finish it, `unknown` for PayPal to answer.
	 */
	private function settle_held_checkout( $order ) {
		$paypal_subscription_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );
		$response               = $this->get_paypal_subscription_transactions( $paypal_subscription_id, $this->get_paypal_rest_credentials(), $this->get_checkout_age( $order ) );
		if ( is_wp_error( $response ) ) {
			// PayPal answers "not found" for a checkout the buyer never approved, which is no error.
			if ( \WP_Http::NOT_FOUND === ( $response->get_error_data()['status'] ?? 0 ) ) {
				return 'approved';
			}
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Payments of PayPal subscription %s could not be read for order %d; asked again next run.', $paypal_subscription_id, $order['ID'] ) );
			return 'unknown';
		}

		$payment = $this->find_first_payment( $response, $order );
		if ( empty( $payment ) ) {
			// A listed payment that is not completed yet means the buyer approved; PayPal retries a declined one.
			if ( ! empty( $response['transactions'] ) ) {
				$this->hold_checkout( $order['ID'], $paypal_subscription_id );
			}
			// A subscription that ended unpaid must not keep the member from starting over.
			if ( $this->is_checkout_approved( $order ) && $this->is_paypal_subscription_stopped( $paypal_subscription_id ) ) {
				delete_user_meta( absint( $order['user_id'] ), self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id );
			}
			// A completed payment that was not accepted above does not cover the order, and never will.
			return in_array( 'COMPLETED', array_map( 'strtoupper', array_column( $response['transactions'] ?? array(), 'status' ) ), true ) ? 'review' : 'approved';
		}

		$amount = array(
			'total'    => $payment['total'],
			'currency' => $payment['currency'],
		);
		$result = $this->fulfill_awaited_checkout( $paypal_subscription_id, $payment['id'], $amount );
		if ( true === $result ) {
			$this->sync_subscription_from_paypal( $paypal_subscription_id );
		}

		return is_wp_error( $result ) ? 'review' : 'approved';
	}

	/**
	 * Finish an approved checkout that charges nothing up front, such as a trial, a full coupon or a scheduled change.
	 *
	 * PayPal's own activation event does the same; this covers a buyer who never returned on a site without a webhook.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order                  Pending local order.
	 * @param string $paypal_subscription_id PayPal subscription ID, active at PayPal.
	 * @param string $custom_id              Checkout reference PayPal keeps for the subscription.
	 *
	 * @return bool Whether nothing is left to pay for now.
	 */
	private function finish_unbilled_checkout( $order, $paypal_subscription_id, $custom_id ) {
		$member_id    = absint( $order['user_id'] );
		$row          = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		$is_delayed   = '' !== $this->get_order_checkout_meta( $order['ID'], 'delayed_until' );
		$is_scheduled = get_user_meta( $member_id, self::SCHEDULED_SUBSCRIPTION_META_PREFIX . $order['subscription_id'], true ) === $paypal_subscription_id;

		// Any page load may release the in-progress flag while the buyer is at PayPal; the stored upgrade data stays.
		if ( ! $is_delayed && $this->is_upgrade_order( $order, $row, $paypal_subscription_id ) ) {
			$membership_process                               = urm_get_membership_process( $member_id );
			$membership_process['upgrade'][ $row['item_id'] ] = array(
				'from'            => $row['item_id'],
				'to'              => $order['item_id'],
				'subscription_id' => $row['ID'],
				'started_at'      => time(),
			);
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}

		// An upgrade replaced by a newer one must not tie its PayPal subscription to the current plan.
		if ( $is_scheduled || (int) ( $row['item_id'] ?? 0 ) === (int) $order['item_id'] || $this->is_pending_upgrade( $member_id, $this->parse_custom_id( $custom_id ), $row ) ) {
			$this->handle_subscription_webhook_event(
				'BILLING.SUBSCRIPTION.ACTIVATED',
				array(
					'id'        => $paypal_subscription_id,
					'custom_id' => $custom_id,
				)
			);
		}
		if ( $this->is_local_order_completed( $order['ID'] ) ) {
			if ( 'on' === ( $order['trial_status'] ?? '' ) ) {
				$this->members_subscription_repository->update( $order['subscription_id'], array( 'status' => 'trial' ) );
			} elseif ( (int) ( $row['item_id'] ?? 0 ) === (int) $order['item_id'] ) {
				// A signup finished late gets its dates from PayPal, like a paid one.
				update_user_meta( $member_id, self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id, $order['ID'] );
				$this->sync_subscription_from_paypal( $paypal_subscription_id );
			}
			return true;
		}

		// A scheduled change stays unpaid until its date, while the member keeps the plan they have.

		return $is_delayed && in_array( $row['status'] ?? '', array( 'active', 'trial' ), true );
	}

	/**
	 * Find out what became of an order's PayPal checkout, so that a second subscription is never started next to a live one.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Pending local order.
	 *
	 * @return array{status: string, url: string} `open` with the link to approve, `approved` while its payment clears, `paid` once
	 *                                            nothing is left to pay, `review` when PayPal reports it active but no payment can finish it, `unknown` when PayPal cannot be asked, `none` when a new checkout may start.
	 */
	public function resume_checkout( $order ) {
		$result                 = array(
			'status' => 'none',
			'url'    => '',
		);
		$paypal_subscription_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );
		if ( '' === $paypal_subscription_id ) {
			$result['status'] = $this->settle_one_time_order( $order, true );
			return $result;
		}
		if ( ! $this->has_rest_credentials() ) {
			$result['status'] = 'unknown';
			return $result;
		}

		$remote = $this->get_paypal_subscription( $paypal_subscription_id, $this->get_paypal_rest_credentials() );
		if ( is_wp_error( $remote ) ) {
			if ( \WP_Http::NOT_FOUND !== ( $remote->get_error_data()['status'] ?? 0 ) ) {
				$result['status'] = 'unknown';
			}
			return $result;
		}

		$remote_status = strtoupper( $remote['status'] ?? '' );
		if ( 'APPROVAL_PENDING' === $remote_status ) {
			$url = $this->extract_paypal_approval_url( $remote );
			if ( is_wp_error( $url ) ) {
				$result['status'] = 'unknown';
				return $result;
			}
			$this->set_order_checkout_meta( $order['ID'], self::CHECKOUT_STARTED_META, time() );
			return array(
				'status' => 'open',
				'url'    => $url,
			);
		}

		if ( 'ACTIVE' === $remote_status && ! $this->is_first_payment_due( $order ) ) {
			$result['status'] = $this->finish_unbilled_checkout( $order, $paypal_subscription_id, (string) ( $remote['custom_id'] ?? '' ) ) ? 'paid' : 'review';
		} elseif ( in_array( $remote_status, array( 'APPROVED', 'ACTIVE' ), true ) ) {
			$this->hold_checkout( $order['ID'], $paypal_subscription_id );
			$result['status'] = $this->settle_held_checkout( $order );
			if ( $this->is_local_order_completed( $order['ID'] ) ) {
				$result['status'] = 'paid';
			} elseif ( 'approved' === $result['status'] && $this->get_checkout_age( $order ) >= self::APPROVED_CHECKOUT_WINDOW ) {
				$result['status'] = 'review';
			}
		}

		return $result;
	}

	/**
	 * The completed PayPal transaction that pays an order's first charge, the oldest one when renewals are listed too.
	 *
	 * @param array|WP_Error $response Subscription transactions response.
	 * @param array          $order    Local order.
	 *
	 * @return array Transaction `id`, `total` and `currency`; empty when PayPal reports no such payment.
	 */
	private function find_first_payment( $response, $order ) {
		$transactions = ! is_wp_error( $response ) && ! empty( $response['transactions'] ) ? $response['transactions'] : array();

		usort(
			$transactions,
			static function ( $a, $b ) {
				return strcmp( $a['time'] ?? '', $b['time'] ?? '' );
			}
		);

		foreach ( $transactions as $transaction ) {
			$gross    = $transaction['amount_with_breakdown']['gross_amount'] ?? array();
			$total    = (float) ( $gross['value'] ?? 0 );
			$currency = (string) ( $gross['currency_code'] ?? '' );

			if (
				! empty( $transaction['id'] )
				&& in_array( strtoupper( $transaction['status'] ?? '' ), array( 'COMPLETED', 'PARTIALLY_REFUNDED' ), true )
				&& $this->covers_first_charge( $order, $total, $currency )
			) {
				return array(
					'id'       => sanitize_text_field( $transaction['id'] ),
					'total'    => $total,
					'currency' => $currency,
				);
			}
		}

		return array();
	}

	/**
	 * Fulfill a checkout that was waiting for its first payment, now that PayPal reports the sale.
	 *
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 * @param string $transaction_id         PayPal sale ID.
	 * @param array  $amount                 Sale amount, with `total` and `currency`.
	 * @param bool   $verify_live            Whether to confirm the sale is still completed at PayPal first, for events replayed from history.
	 *
	 * @return bool|null|WP_Error Null when no checkout waits for this sale, false when a write failed or the live state is unknown and the sale should be retried, WP_Error when the sale is final but cannot fulfill the checkout.
	 */
	private function fulfill_awaited_checkout( $paypal_subscription_id, $transaction_id, $amount, $verify_live = false ) {
		$order_id = $this->orders_repository->get_order_id_by_meta( 'urm_paypal_subscription_paypal_id', $paypal_subscription_id );
		$order    = $order_id ? $this->members_orders_repository->retrieve( $order_id ) : array();
		if ( empty( $order ) || ! $this->is_first_payment_due( $order ) ) {
			return null;
		}

		if ( $verify_live ) {
			$sale = $this->get_paypal_sale_details( $transaction_id, $this->get_paypal_rest_credentials() );
			if ( is_wp_error( $sale ) || ! isset( $sale['state'] ) ) {
				return false;
			}
			$state = strtolower( (string) $sale['state'] );
			if ( ! in_array( $state, self::SETTLED_SALE_STATES, true ) ) {
				return in_array( $state, self::UNSETTLED_SALE_STATES, true ) ? new WP_Error( 'paypal_sale_not_completed' ) : false;
			}
		}

		// Shared with the subscription webhook, so a hold cannot be written over a finished checkout.
		$lock_name = self::SUBSCRIPTION_ROW_LOCK_PREFIX . $order['subscription_id'];
		$lock      = $this->members_subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}

		try {
			return $this->fulfill_locked_checkout( $this->members_orders_repository->retrieve( $order_id ), $paypal_subscription_id, $transaction_id, $amount );
		} finally {
			if ( true === $lock ) {
				$this->members_subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Whether a paid checkout still owns its subscription row, so its payment may change the row.
	 *
	 * @param array  $order                  Local order.
	 * @param array  $row                    Subscription row the order belongs to.
	 * @param string $paypal_subscription_id PayPal subscription ID of the checkout.
	 * @param bool   $is_upgrade             Whether the checkout is the member's pending upgrade.
	 *
	 * @return bool
	 */
	private function checkout_owns_row( $order, $row, $paypal_subscription_id, $is_upgrade ) {
		if ( empty( $row['ID'] ) || absint( $row['user_id'] ?? 0 ) !== absint( $order['user_id'] ) || 'paypal' !== ( $order['payment_method'] ?? '' ) ) {
			return false;
		}

		// A cancel of this checkout stands. One of the subscription it replaces does not: PayPal reports that one as ended while the new one is being paid.
		$row_id      = (string) ( $row['subscription_id'] ?? '' );
		$is_canceled = 'canceled' === ( $row['status'] ?? '' );
		if ( $is_canceled && in_array( $row_id, array( '', $paypal_subscription_id ), true ) ) {
			return false;
		}

		// A newer checkout for another plan supersedes this one; an unpaid retry of the same plan does not.
		$latest    = $this->orders_repository->get_order_by_subscription( $row['ID'] );
		$is_latest = (int) ( $latest['ID'] ?? 0 ) === (int) $order['ID'];
		if ( ! empty( $latest['ID'] ) && ! $is_latest && 'pending' === ( $latest['status'] ?? '' ) && (int) ( $latest['item_id'] ?? 0 ) !== (int) $order['item_id'] ) {
			return false;
		}

		if ( $is_upgrade ) {
			return true;
		}

		if ( (int) $row['item_id'] !== (int) $order['item_id'] ) {
			return false;
		}

		// A membership still waiting for payment, or ended by a failed attempt, may carry the ID of that earlier attempt.
		return 'pending' === ( $row['status'] ?? '' ) || ( $is_canceled && $is_latest ) || $this->is_renewal_order( $order ) || '' === $row_id || $row_id === $paypal_subscription_id;
	}

	/**
	 * Whether an order renews a plan the member already has.
	 *
	 * @since x.x.x
	 *
	 * @param array $order Local order.
	 *
	 * @return bool
	 */
	private function is_renewal_order( $order ) {
		$process = urm_get_membership_process( absint( $order['user_id'] ) );

		return ! empty( $process['renew'] ) && in_array( absint( $order['item_id'] ), array_map( 'absint', (array) $process['renew'] ), true );
	}

	/**
	 * Whether an order is the member's latest upgrade checkout and the membership is still the one it was started from.
	 *
	 * Read from the stored upgrade data, not the in-progress flag, which any later page load may release.
	 *
	 * @since x.x.x
	 *
	 * @param array  $order                  Local order.
	 * @param array  $row                    Subscription row the order belongs to.
	 * @param string $paypal_subscription_id PayPal subscription ID of the checkout.
	 *
	 * @return bool
	 */
	private function is_upgrade_order( $order, $row, $paypal_subscription_id ) {
		$next     = json_decode( (string) get_user_meta( absint( $order['user_id'] ), 'urm_next_subscription_data', true ), true );
		$previous = json_decode( (string) get_user_meta( absint( $order['user_id'] ), 'urm_previous_subscription_data', true ), true );

		return ! empty( $row )
			&& absint( $next['order_id'] ?? 0 ) === absint( $order['ID'] )
			&& absint( $previous['ID'] ?? 0 ) === absint( $row['ID'] )
			&& absint( $previous['item_id'] ?? 0 ) === absint( $row['item_id'] )
			&& absint( $row['item_id'] ) !== absint( $order['item_id'] )
			&& in_array( (string) ( $row['subscription_id'] ?? '' ), array( (string) ( $previous['subscription_id'] ?? '' ), $paypal_subscription_id ), true );
	}

	/**
	 * Body of fulfill_awaited_checkout(), run while the subscription row lock is held.
	 *
	 * @param array  $order                  Local order, read under the lock.
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 * @param string $transaction_id         PayPal sale ID.
	 * @param array  $amount                 Sale amount, with `total` and `currency`.
	 *
	 * @return bool|null|WP_Error Same as fulfill_awaited_checkout().
	 */
	private function fulfill_locked_checkout( $order, $paypal_subscription_id, $transaction_id, $amount ) {
		if ( empty( $order ) || ! $this->is_first_payment_due( $order ) ) {
			return null;
		}

		if ( ! $this->covers_first_charge( $order, (float) ( $amount['total'] ?? 0 ), (string) ( $amount['currency'] ?? '' ) ) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal sale %s ignored: amount or currency does not cover order %d.', $transaction_id, $order['ID'] ) );
			return new WP_Error( 'paypal_first_payment_mismatch' );
		}

		$member_id  = absint( $order['user_id'] );
		$row        = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
		$is_upgrade = $this->is_upgrade_order( $order, $row, $paypal_subscription_id );

		// A paid sale that no longer matches the member's current plan is left for manual reconciliation.
		if ( ! $this->checkout_owns_row( $order, $row, $paypal_subscription_id, $is_upgrade ) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal sale %s paid order %d, but its checkout no longer owns the membership; nothing was changed. Reconcile manually.', $transaction_id, $order['ID'] ) );
			return new WP_Error( 'paypal_stale_checkout' );
		}

		$previous_row = array_intersect_key( $row, array_flip( array( 'status', 'start_date', 'subscription_id' ) ) );
		if ( false === $this->members_subscription_repository->update(
			$row['ID'],
			array(
				'status'          => 'active',
				'start_date'      => gmdate( 'Y-m-d 00:00:00' ),
				'subscription_id' => $paypal_subscription_id,
			)
		) ) {
			return false;
		}

		// Snapshots stay until the switch succeeds, so a failure here is retried by the next delivery of the sale.
		if ( $is_upgrade && ! $this->handle_upgrade_for_paypal( $member_id, $row['ID'], true ) ) {
			$this->restore_row( $row['ID'], $previous_row );
			return false;
		}

		// Completed last, so a failed write leaves the order pending for the retry; an applied upgrade cannot be undone, and the retry finishes it.
		if ( ! $this->members_orders_repository->complete_pending_order( $order['ID'], $transaction_id ) ) {
			if ( ! $is_upgrade ) {
				$this->restore_row( $row['ID'], $previous_row );
			}
			return false;
		}

		$membership = $this->membership_repository->get_single_membership_by_ID( $order['item_id'] );
		$metas      = json_decode( wp_unslash( $membership['meta_value'] ?? '' ), true );
		$metas      = is_array( $metas ) ? $metas : array();

		$metas['post_title'] = $membership['post_title'] ?? '';

		if ( $this->is_renewal_order( $order ) ) {
			( new SubscriptionService() )->update_subscription_data_for_renewal( $this->members_subscription_repository->get_subscription_data_by_subscription_id( $row['ID'] ), $metas );
		} elseif ( ! $is_upgrade ) {
			// A signup paid late would otherwise keep the dates of the day it was started.
			update_user_meta( $member_id, self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id, $order['ID'] );
		}

		$this->send_payment_success_email( $order['ID'], $this->members_subscription_repository->get_subscription_data_by_subscription_id( $row['ID'] ), $metas, $member_id, $order['item_id'] );
		( new MembersService() )->maybe_grant_pending_role( $member_id );

		// The awaiting marker stays: the sync that follows needs it to write the first dates, and then clears it.
		return true;
	}

	/**
	 * Put a membership row back to what it was before a checkout began to settle it.
	 *
	 * @param int   $row_id       Subscription row ID.
	 * @param array $previous_row Row values to restore.
	 *
	 * @return void
	 */
	private function restore_row( $row_id, $previous_row ) {
		if ( false === $this->members_subscription_repository->update( $row_id, $previous_row ) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Subscription %d could not be restored after a failed PayPal settlement; check it by hand.', $row_id ) );
		}
	}

	/**
	 * Whether an order may still be handled by the buyer's return from PayPal.
	 *
	 * @param array  $order                  Local order.
	 * @param string $paypal_subscription_id PayPal subscription ID named by the return.
	 * @param string $paypal_order_id        PayPal order ID named by a one-time return.
	 *
	 * @return bool True for a pending order, or a completed one that belongs to the returned PayPal subscription or order.
	 */
	private function is_returnable_order_status( $order, $paypal_subscription_id, $paypal_order_id ) {
		if ( 'pending' === $order['status'] ) {
			return true;
		}
		if ( 'completed' !== $order['status'] ) {
			return false;
		}

		$expected_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_subscription_paypal_id' );
		$returned_id = $paypal_subscription_id;
		if ( '' === $expected_id ) {
			$expected_id = $this->get_order_checkout_meta( $order['ID'], 'urm_paypal_order_id' );
			$returned_id = $paypal_order_id;
		}

		return '' !== $expected_id && hash_equals( $expected_id, (string) $returned_id );
	}

	/**
	 * Handle redirect response after buyer returns from PayPal.
	 *
	 * For REST one-time orders:
	 * - buyer approves order
	 * - we capture the order here
	 *
	 * For REST subscriptions:
	 * - buyer approves subscription
	 * - PayPal redirects back with subscription_id/token
	 * - we can confirm subscription and then finalize local records
	 *
	 * @param string $params
	 * @param string $payer_id
	 *
	 * @return void
	 */
	public function handle_paypal_redirect_response( $params, $payer_id ) {
		parse_str( $params, $url_params );

		$membership_id  = absint( isset( $url_params['membership'] ) ? $url_params['membership'] : 0 );
		$member_id      = absint( isset( $url_params['member_id'] ) ? $url_params['member_id'] : 0 );
		$local_order_id = absint( isset( $url_params['order_id'] ) ? $url_params['order_id'] : 0 );

		if ( empty( $membership_id ) || empty( $member_id ) || empty( $local_order_id ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'PayPal redirect aborted: missing membership_id or member_id in return params.' . "\n" . wp_json_encode(
					array(
						'membership_id' => $membership_id,
						'member_id'     => $member_id,
						'order_id'      => $local_order_id,
						'raw_params'    => $params,
					),
					JSON_PRETTY_PRINT
				)
			);
			return;
		}

		$paypal_subscription_id    = sanitize_text_field( isset( $_GET['subscription_id'] ) ? wp_unslash( $_GET['subscription_id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_token               = sanitize_text_field( isset( $_GET['token'] ) ? wp_unslash( $_GET['token'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$supplied_hash             = isset( $url_params['hash'] ) ? $url_params['hash'] : '';
		$paypal_verification_token = get_user_meta( $member_id, 'urm_paypal_verification_token', true );
		$expected_hash             = wp_hash( $membership_id . ',' . $member_id . ',' . $local_order_id . ',' . $paypal_verification_token );

		if ( empty( $supplied_hash ) || ! hash_equals( $supplied_hash, $expected_hash ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal redirect hash validation failed.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'membership_id' => $membership_id,
						'member_id'     => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return;
		}

		delete_user_meta( $member_id, 'urm_paypal_verification_token' );

		// The order this checkout was started for, not whatever order the member created last.
		$member_order = $this->members_orders_repository->retrieve( $local_order_id );
		if (
			empty( $member_order )
			|| absint( $member_order['user_id'] ) !== $member_id
			|| absint( $member_order['item_id'] ) !== $membership_id
			|| 'paypal' !== $member_order['payment_method']
			|| ! $this->is_returnable_order_status( $member_order, $paypal_subscription_id, $order_token )
		) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal redirect order not found or does not match this checkout.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'membership_id' => $membership_id,
						'member_id'     => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return;
		}

		// A webhook or the scheduled check can finish the order before the buyer arrives; they still get logged in and sent on.
		if ( 'completed' === $member_order['status'] ) {
			$this->handle_auto_login_after_payment( $member_id );
			ur_membership_redirect_to_thank_you_page( $member_id, $member_order );
			return;
		}

		$membership = $this->membership_repository->get_single_membership_by_ID( $membership_id );
		if ( empty( $membership ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal redirect aborted: membership not found.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'membership_id' => $membership_id,
						'member_id'     => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return;
		}

		$membership_metas               = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$membership_metas               = is_array( $membership_metas ) ? $membership_metas : array();
		$membership_metas['post_title'] = isset( $membership['post_title'] ) ? $membership['post_title'] : '';
		$membership_type                = isset( $membership_metas['type'] ) ? $membership_metas['type'] : 'unknown';
		$membership_process             = urm_get_membership_process( $member_id );

		PaymentGatewayLogging::log_webhook_received(
			'paypal',
			sprintf(
				'[Member ID #%s] PayPal redirect callback received.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'webhook_type'    => 'redirect_callback',
					'payer_id'        => $payer_id,
					'membership_id'   => $membership_id,
					'member_id'       => $member_id,
					'membership_type' => $membership_type,
				),
				JSON_PRETTY_PRINT
			)
		);

		$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $member_order['subscription_id'] );
		$is_renewing            = ! empty( $membership_process['renew'] ) && in_array( absint( $member_order['item_id'] ), array_map( 'absint', $membership_process['renew'] ), true );
		$is_upgrading        = ! empty( $membership_process['upgrade'] ) && isset( $membership_process['upgrade'][ $url_params['current_membership_id'] ?? '' ] );
		// Also treat as one-time if PayPal returned a token with no subscription_id (proration upgrade).
		$is_rest_one_time_payment = ( 'paid' === $member_order['order_type'] || 'one-time' === $membership_type )
			|| ( ! empty( $order_token ) && empty( $paypal_subscription_id ) );

		$payment_verified = false;
		$is_deferred      = false;
		$is_settled       = false;

		// if buyer already returned and internal order is completed, just redirect .
		// if ( 'completed' === ( isset( $member_order['status'] ) ? $member_order['status'] : '' ) ) {
		// ur_membership_redirect_to_thank_you_page( $member_id, $member_order );
		// }

		// REST one-time order capture.
		if ( ! empty( $order_token ) && $is_rest_one_time_payment ) {
			$expected_order_id = $this->get_order_checkout_meta( $member_order['ID'], 'urm_paypal_order_id' );

			if ( empty( $expected_order_id ) || ! hash_equals( (string) $expected_order_id, (string) $order_token ) ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					sprintf(
						'[Member ID #%s] PayPal order token does not match the order created for this member.',
						$member_id
					) . "\n" . wp_json_encode(
						array(
							'paypal_order_id'   => $order_token,
							'expected_order_id' => $expected_order_id,
							'member_id'         => $member_id,
						),
						JSON_PRETTY_PRINT
					)
				);
				return;
			}

			$settlement = $this->settle_one_time_order( $member_order, false );
			if ( 'approved' === $settlement ) {
				// Paid and finished by a later run, so the buyer gets the page a subscription buyer sees meanwhile.
				ur_membership_redirect_to_thank_you_page( $member_id, $member_order );
			}
			if ( 'paid' !== $settlement ) {
				return;
			}
			$is_settled       = true;
			$payment_verified = true;
		}

		// REST subscription return.
		if ( ! empty( $paypal_subscription_id ) && 'subscription' === $membership_type ) {
			$expected_id = $this->get_order_checkout_meta( $member_order['ID'], 'urm_paypal_subscription_paypal_id' );
			if ( empty( $expected_id ) || ! hash_equals( (string) $expected_id, (string) $paypal_subscription_id ) ) {
				return;
			}

			$subscription_details = $this->get_paypal_subscription(
				$paypal_subscription_id,
				$this->get_paypal_rest_credentials()
			);

			if ( is_wp_error( $subscription_details ) ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					sprintf(
						'[Member ID #%s] Failed to confirm PayPal subscription after redirect.',
						$member_id
					) . "\n" . wp_json_encode(
						array(
							'paypal_subscription_id' => $paypal_subscription_id,
							'member_id'              => $member_id,
							'message'                => $subscription_details->get_error_message(),
						),
						JSON_PRETTY_PRINT
					)
				);
				return;
			}

			$paypal_raw_status = strtoupper( isset( $subscription_details['status'] ) ? $subscription_details['status'] : '' );
			if ( ! in_array( $paypal_raw_status, array( 'ACTIVE', 'APPROVED', 'APPROVAL_PENDING' ), true ) ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					sprintf(
						'[Member ID #%s] Unexpected PayPal subscription status on redirect: %s.',
						$member_id,
						$paypal_raw_status
					)
				);
				return;
			}

			$new_status = 'ACTIVE' === $paypal_raw_status ? 'active' : 'pending';

			// Try to get the real transaction ID from PayPal's subscription transactions API.
			$txn_response = $this->get_paypal_subscription_transactions(
				$paypal_subscription_id,
				$this->get_paypal_rest_credentials(),
				$this->get_checkout_age( $member_order )
			);

			$first_payment      = $this->find_first_payment( $txn_response, $member_order );
			$transaction_id     = ! empty( $first_payment ) ? $first_payment['id'] : $paypal_subscription_id;
			$transaction_source = ! empty( $first_payment ) ? 'subscription_transactions_api' : 'subscription_id_placeholder';

			PaymentGatewayLogging::log_general(
				'paypal',
				sprintf(
					'[Member ID #%s] Subscription transaction ID resolution on redirect.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
						'source'                 => $transaction_source,
						'api_error'              => is_wp_error( $txn_response ) ? $txn_response->get_error_message() : null,
						'transactions_found'     => ! is_wp_error( $txn_response ) ? count( isset( $txn_response['transactions'] ) ? $txn_response['transactions'] : array() ) : 0,
					),
					JSON_PRETTY_PRINT
				),
				'subscription_id_placeholder' === $transaction_source ? 'notice' : 'info'
			);

			// Even a late approval must leave switching to cron, after outgoing billing is stopped.
			$scheduled_id = ! empty( $member_subscription['ID'] ) ? get_user_meta( $member_id, self::SCHEDULED_SUBSCRIPTION_META_PREFIX . $member_subscription['ID'], true ) : '';
			$is_downgrade = ! empty( $scheduled_id ) && $scheduled_id === $paypal_subscription_id;
			$is_deferred  = false;

			if ( ! $is_downgrade && $this->is_first_payment_due( $member_order ) ) {
				// ACTIVE at PayPal means approved, not paid: the locked finalizer settles it, or holds it until the sale arrives.
				$resolved_status = $this->settle_first_payment_on_return( $member_order, $first_payment, $paypal_subscription_id ) ? 'active' : 'pending';
				$is_settled      = true;
			} else {
				$is_deferred = $is_downgrade || $this->is_awaiting_first_payment( $member_id, $paypal_subscription_id );

				// Defer status update on scheduled downgrades; resolve trial or active status for immediate subscriptions.
				$resolved_status = $is_deferred
					? ( ! empty( $member_subscription['status'] ) ? $member_subscription['status'] : 'active' )
					: ( 'on' === ( isset( $member_order['trial_status'] ) ? $member_order['trial_status'] : '' ) ? 'trial' : $new_status );

				if ( ! $is_deferred ) {
					if ( ! $this->members_orders_repository->complete_pending_order( $member_order['ID'], $transaction_id ) && ! $this->is_local_order_completed( $member_order['ID'] ) ) {
						return;
					}

					if ( ! empty( $member_subscription ) ) {
						$row_update = array(
							'status'          => $resolved_status,
							'start_date'      => gmdate( 'Y-m-d 00:00:00' ),
							'subscription_id' => sanitize_text_field( $paypal_subscription_id ),
						);

						$this->members_subscription_repository->update( $member_subscription['ID'], $row_update );
					}
				} else {
					// Scheduled downgrade: the order stays pending until PayPal bills.
					$this->members_orders_repository->update(
						$member_order['ID'],
						array(
							'transaction_id' => $paypal_subscription_id,
						)
					);
				}
			}
			PaymentGatewayLogging::log_transaction_success(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal subscription confirmed and status updated after redirect.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
						'transaction_source'     => $transaction_source,
						'paypal_status'          => isset( $subscription_details['status'] ) ? $subscription_details['status'] : '',
						'subscription_status'    => $resolved_status,
						'member_id'              => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			$payment_verified = true;
		}

		if ( ! $payment_verified ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] PayPal redirect aborted: no token or subscription_id present — possible forged return URL.',
					$member_id
				)
			);
			return;
		}

		// Reload local subscription after any update.
		$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $member_order['subscription_id'] );

		if ( $is_renewing && ! $is_settled && empty( $renewed_by_webhook ) && ! empty( $member_subscription ) ) {
			$subscription_service = new SubscriptionService();
			$subscription_service->update_subscription_data_for_renewal( $member_subscription, $membership_metas );

			// Paid as a one-time order: any automatic PayPal subscription left on this row would bill again.
			if ( ! empty( $order_token ) && empty( $paypal_subscription_id ) ) {
				$this->cancel_replaced_subscription( $member_id, $member_subscription );
			}
		}

		// Deferred downgrades are unbilled until the switch-over date; send receipt only on real payment.
		if ( ! $is_deferred && ! $is_settled ) {
			$this->send_payment_success_email( $member_order['ID'], $member_subscription, $membership_metas, $member_id, $membership_id );
		}

		// UR-4710: PayPal is offsite, so role was deferred at registration/upgrade time.
		// Redirect confirms payment here — grant it now instead of waiting for next login.
		( new MembersService() )->maybe_grant_pending_role( $member_id );

		if ( $is_upgrading && ! $is_settled && ! empty( $member_subscription['ID'] ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				sprintf(
					'[Member ID #%s] Processing membership upgrade after PayPal redirect.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'member_id'       => $member_id,
						'subscription_id' => $member_subscription['ID'],
					),
					JSON_PRETTY_PRINT
				),
				'notice'
			);

			$this->handle_upgrade_for_paypal( $member_id, $member_subscription['ID'] );
		}

		$this->handle_auto_login_after_payment( $member_id );

		delete_transient( 'urm_pending_login_' . $member_id );
		ur_clear_pending_member_session( $member_id );
		$member_order = $this->members_orders_repository->retrieve( $member_order['ID'] );

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] PayPal redirect flow completed. Redirecting to thank-you page.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'member_id'     => $member_id,
					'membership_id' => $membership_id,
					'order_status'  => isset( $member_order['status'] ) ? $member_order['status'] : '',
					'is_renewing'   => $is_renewing,
					'is_upgrading'  => $is_upgrading,
				),
				JSON_PRETTY_PRINT
			)
		);

		ur_membership_redirect_to_thank_you_page( $member_id, $member_order );
	}

	/**
	 * Shared helper to send payment success email.
	 *
	 * @param int   $order_id
	 * @param array $member_subscription
	 * @param array $membership_metas
	 * @param int   $member_id
	 * @param int   $membership_id
	 *
	 * @return void
	 */
	private function send_payment_success_email( $order_id, $member_subscription, $membership_metas, $member_id, $membership_id ) {
		$email_service = new EmailService();
		$order_detail  = $this->orders_repository->get_order_detail( $order_id );

		if ( ! empty( $order_detail['coupon'] ) ) {
			$order_detail['coupon_discount']      = get_user_meta( $order_detail['user_id'], 'ur_coupon_discount', true );
			$order_detail['coupon_discount_type'] = get_user_meta( $order_detail['user_id'], 'ur_coupon_discount_type', true );
		}

		$email_data = array(
			'subscription'     => $member_subscription,
			'order'            => $order_detail,
			'membership_metas' => $membership_metas,
			'member_id'        => $member_id,
			'membership'       => $membership_id,
		);

		$mail_send = $email_service->send_email( $email_data, 'payment_successful' );

		if ( ! $mail_send ) {
			PaymentGatewayLogging::log_transaction_failure(
				'paypal',
				sprintf(
					'[Member ID #%s] Payment successful email failed.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'member_id'       => $member_id,
						'subscription_id' => isset( $member_subscription['ID'] ) ? $member_subscription['ID'] : '',
					),
					JSON_PRETTY_PRINT
				)
			);
		} else {
			PaymentGatewayLogging::log_transaction_success(
				'paypal',
				sprintf(
					'[Member ID #%s] Payment successful email sent.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'member_id'       => $member_id,
						'subscription_id' => isset( $member_subscription['ID'] ) ? $member_subscription['ID'] : '',
					),
					JSON_PRETTY_PRINT
				)
			);
		}

		$email_service->send_email( $email_data, 'payment_successful_admin' );

		$reg_data = get_user_meta( $member_id, 'ur_membership_registration_data', true );
		if ( ! empty( $reg_data ) && empty( get_user_meta( $member_id, 'ur_membership_welcome_email_sent', true ) ) ) {
			do_action( 'urm_member_registered', $reg_data, $member_id );
			update_user_meta( $member_id, 'ur_membership_welcome_email_sent', true );
		}
	}

	/**
	 * Handle auto login after payment.
	 *
	 * @param int $member_id
	 *
	 * @return void
	 */
	private function handle_auto_login_after_payment( $member_id ) {
		$login_option = ur_get_user_login_option( $member_id );
		$data         = apply_filters(
			'user_registration_membership_before_register_member',
			isset( $_POST['members_data'] ) ? (array) json_decode( wp_unslash( $_POST['members_data'] ), true ) : array() // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);

		if ( 'auto_login' === $login_option ) {
			$member_service = new MembersService();
			$password       = isset( $data['password'] ) ? $data['password'] : '';
			$member_service->login_member( $member_id, true, $password );
		}
	}

	/**
	 * Handle upgrade flow using existing logic.
	 *
	 * @param int        $member_id
	 * @param int|string $subscription_id
	 * @param bool       $strict          Stop, keeping the stored upgrade data for a retry, when the previous subscription cannot be confirmed stopped.
	 *
	 * @return bool False when the upgrade was not completed; the stored upgrade data is kept so it can be retried.
	 */
	public function handle_upgrade_for_paypal( $member_id, $subscription_id, $strict = false ) {
		$get_user_old_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
		$get_user_old_order        = json_decode( get_user_meta( $member_id, 'urm_previous_order_data', true ), true );
		$new_subscription_data     = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
		$subscription_service      = new SubscriptionService();

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'[Member ID #%s] Handling membership upgrade in new PayPal REST service.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'member_id'           => $member_id,
					'old_subscription_id' => isset( $get_user_old_subscription['ID'] ) ? $get_user_old_subscription['ID'] : 'unknown',
					'new_subscription_id' => $subscription_id,
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);

		// A scheduled downgrade is applied on delayed_until by the daily cron instead, not here.
		if ( ! empty( $new_subscription_data ) && empty( $new_subscription_data['delayed_until'] ) ) {
			if ( ! empty( $get_user_old_subscription['subscription_id'] ) ) {
				$get_user_old_order = $this->get_replaced_order( $get_user_old_subscription, $get_user_old_order );
				$gateway_order      = $this->get_gateway_order( $get_user_old_subscription, $get_user_old_order );

				try {
					$cancel_subscription = $subscription_service->cancel_subscription( $gateway_order, $get_user_old_subscription, true );
				} catch ( \Throwable $e ) {
					// Mollie's SDK throws when a cancel fails; a strict caller has to be able to undo its own writes, and a leftover ID must not end the request.
					if ( ! $strict && $gateway_order === $get_user_old_order ) {
						throw $e;
					}
					$cancel_subscription = array(
						'status'  => false,
						'message' => $e->getMessage(),
					);
				}

				if ( empty( $cancel_subscription['status'] ) ) {
					PaymentGatewayLogging::log_error(
						'paypal',
						sprintf(
							'[Member ID #%s] Failed to cancel previous subscription during upgrade.',
							$member_id
						) . "\n" . wp_json_encode(
							array(
								'member_id'           => $member_id,
								'old_subscription_id' => isset( $get_user_old_subscription['subscription_id'] ) ? $get_user_old_subscription['subscription_id'] : '',
								'message'             => isset( $cancel_subscription['message'] ) ? $cancel_subscription['message'] : '',
							),
							JSON_PRETTY_PRINT
						)
					);

					if ( $strict && ! $this->is_old_subscription_stopped( $get_user_old_order, $get_user_old_subscription ) ) {
						return false;
					}
				}
			}

			$subscription_data = $subscription_service->prepare_upgrade_subscription_data( $new_subscription_data['membership'], $new_subscription_data['member_id'], $new_subscription_data );

			// A trial-plan upgrade is charged nothing, so it stays out of 'active' to preserve the trial state (order carries trial_status 'on', see OrderService).
			$upgrade_order               = $this->orders_repository->get_order_by_subscription( $subscription_id );
			$subscription_data['status'] = 'on' === ( isset( $upgrade_order['trial_status'] ) ? $upgrade_order['trial_status'] : '' ) ? 'trial' : 'active';
			if ( false === $this->subscription_repository->update( $subscription_id, $subscription_data ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%s] Upgrade could not be saved on subscription %s.', $member_id, $subscription_id ) );
				return false;
			}

			if ( ! empty( $get_user_old_subscription['subscription_id'] ) ) {
				delete_user_meta( $member_id, 'urm_previous_order_data' );
				delete_user_meta( $member_id, 'urm_previous_subscription_data' );
				delete_user_meta( $member_id, 'urm_next_subscription_data' );
			}
		} elseif ( ! empty( $new_subscription_data['delayed_until'] ) ) {
			if ( ! $this->cancel_scheduled_subscription_on_approval( $member_id, $subscription_id ) ) {
				return false;
			}
		}

		$membership_process = urm_get_membership_process( $member_id );
		if ( ! empty( $membership_process ) && isset( $membership_process['upgrade'][ $get_user_old_subscription['item_id'] ] ) ) {
			unset( $membership_process['upgrade'][ $get_user_old_subscription['item_id'] ] );
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}

		update_user_meta( $member_id, 'urm_is_user_upgraded', 1 );

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] Membership upgrade completed successfully.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'member_id'           => $member_id,
					'new_subscription_id' => $subscription_id,
				),
				JSON_PRETTY_PRINT
			)
		);

		return true;
	}

	/**
	 * Order that paid for the plan an upgrade replaces, which names the gateway to stop.
	 *
	 * The stored order is the member's newest one, so it can be an abandoned checkout or belong to another membership.
	 *
	 * @since x.x.x
	 *
	 * @param array       $old_subscription Replaced subscription.
	 * @param array|false $stored_order     Order stored when the upgrade started.
	 *
	 * @return array|false
	 */
	private function get_replaced_order( $old_subscription, $stored_order ) {
		$order = $this->orders_repository->get_latest_completed_order_by_subscription_and_item( $old_subscription['ID'] ?? 0, $old_subscription['item_id'] ?? 0 );

		return ! empty( $order ) ? $order : $stored_order;
	}

	/**
	 * Order whose gateway issued the subscription ID that an upgrade has to stop.
	 *
	 * A free plan keeps the ID of the paid plan before it when that subscription could not be canceled at the time.
	 *
	 * @since x.x.x
	 *
	 * @param array       $old_subscription Replaced subscription.
	 * @param array|false $replaced_order   Order of the replaced plan.
	 *
	 * @return array|false
	 */
	private function get_gateway_order( $old_subscription, $replaced_order ) {
		// Only PayPal issues such IDs, however the plan that still carries one was paid.
		if ( 0 === strpos( (string) ( $old_subscription['subscription_id'] ?? '' ), 'I-' ) ) {
			return array_merge( is_array( $replaced_order ) ? $replaced_order : array(), array( 'payment_method' => 'paypal' ) );
		}

		if ( ! in_array( $replaced_order['payment_method'] ?? '', array( '', 'free' ), true ) ) {
			return $replaced_order;
		}

		$order = $this->orders_repository->get_latest_gateway_order( $old_subscription['ID'] ?? 0 );

		return ! empty( $order ) ? $order : $replaced_order;
	}

	/**
	 * Whether nothing is left to stop for a subscription that an upgrade replaces, so the upgrade is not blocked.
	 *
	 * @param array|false|null $old_order        Order of the replaced subscription.
	 * @param array            $old_subscription Replaced subscription, with a gateway subscription ID.
	 *
	 * @return bool
	 */
	private function is_old_subscription_stopped( $old_order, $old_subscription ) {
		// PayPal can always be asked, whichever plan the ID is a leftover of.
		if ( 0 === strpos( $old_subscription['subscription_id'], 'I-' ) ) {
			return $this->is_paypal_subscription_stopped( $old_subscription['subscription_id'] );
		}

		if ( $this->bills_nothing( $old_order ) ) {
			return true;
		}

		return 'stripe' === $old_order['payment_method'] && 'stopped' === ( new StripeService() )->get_subscription_state( $old_subscription['subscription_id'] );
	}

	/**
	 * Whether a replaced plan is free, admin-assigned or one-time, so any gateway ID on its row is a leftover of an earlier plan.
	 *
	 * @since x.x.x
	 *
	 * @param array|false $order Replaced order.
	 *
	 * @return bool
	 */
	private function bills_nothing( $order ) {
		return in_array( $order['payment_method'] ?? '', array( '', 'free' ), true ) || 'subscription' !== ( $order['order_type'] ?? 'subscription' );
	}

	/**
	 * Whether the subscription an upgrade replaces can be stopped once the new plan is paid, so that no payment is taken for a switch that cannot be made.
	 *
	 * @since x.x.x
	 *
	 * @param array       $old_subscription Replaced subscription.
	 * @param array|false $stored_order     The member's newest order.
	 *
	 * @return bool False while the gateway that bills it cannot be asked, or its add-on is not active.
	 */
	public function can_stop_replaced_subscription( $old_subscription, $stored_order ) {
		$old_id = (string) ( $old_subscription['subscription_id'] ?? '' );
		if ( '' === $old_id ) {
			return true;
		}

		$replaced  = $this->get_replaced_order( $old_subscription, $stored_order );
		$is_paypal = 0 === strpos( $old_id, 'I-' );
		if ( ! $is_paypal && $this->bills_nothing( $replaced ) ) {
			return true;
		}

		$order  = $this->get_gateway_order( $old_subscription, $replaced );
		$method = $order['payment_method'] ?? '';

		if ( 'paypal' === $method ) {
			$remote = $this->get_paypal_subscription( $old_id, $this->get_paypal_rest_credentials() );

			// Only for such an ID does "not found" count as stopped after the payment too.
			return ! is_wp_error( $remote ) || ( $is_paypal && \WP_Http::NOT_FOUND === ( $remote->get_error_data()['status'] ?? 0 ) );
		}

		// Nothing bills a free, admin-assigned, bank or one-time plan.
		if ( in_array( $method, array( '', 'free', 'bank', 'manual' ), true ) || 'subscription' !== ( $order['order_type'] ?? 'subscription' ) ) {
			return true;
		}

		if ( 'stripe' === $method ) {
			return 'unknown' !== ( new StripeService() )->get_subscription_state( $old_id );
		}

		if ( 'mollie' === $method ) {
			return class_exists( MollieService::class );
		}

		// Core also hooks the cancel filter, so only the add-on's class shows that something will cancel it.
		return 'authorize' !== $method || class_exists( 'User_Registration_Authorize_Net_Service' );
	}

	/**
	 * Whether PayPal confirms that a subscription bills no more, or that it has no such subscription.
	 *
	 * @since x.x.x
	 *
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 *
	 * @return bool False while PayPal cannot be asked.
	 */
	private function is_paypal_subscription_stopped( $paypal_subscription_id ) {
		$remote = $this->get_paypal_subscription( $paypal_subscription_id, $this->get_paypal_rest_credentials() );
		if ( is_wp_error( $remote ) ) {
			return \WP_Http::NOT_FOUND === ( $remote->get_error_data()['status'] ?? 0 );
		}

		return in_array( strtoupper( $remote['status'] ?? '' ), array( 'CANCELLED', 'EXPIRED', 'SUSPENDED' ), true );
	}

	/**
	 * Whether the member has an upgrade in progress that matches this PayPal checkout and has not switched the plan yet.
	 *
	 * @param int   $member_id           Member ID.
	 * @param array $parsed              Parsed custom_id of the PayPal checkout.
	 * @param array $member_subscription Local subscription row the checkout belongs to.
	 *
	 * @return bool
	 */
	private function is_pending_upgrade( $member_id, $parsed, $member_subscription ) {
		$membership_process = urm_get_membership_process( $member_id );
		$upgrade            = $membership_process['upgrade'][ $parsed['current_membership_id'] ?? '' ] ?? array();

		return ! empty( $upgrade )
			&& absint( $upgrade['to'] ?? 0 ) === absint( $parsed['membership'] ?? 0 )
			&& absint( $upgrade['from'] ?? 0 ) === absint( $member_subscription['item_id'] ?? 0 )
			&& absint( $upgrade['subscription_id'] ?? 0 ) === absint( $member_subscription['ID'] ?? 0 );
	}

	/**
	 * Handle REST webhook event payload.
	 *
	 * This is a best-effort implementation for common REST webhook events.
	 * Wire this to your webhook controller endpoint after signature verification if you add it later.
	 *
	 * @param array $event
	 *
	 * @return bool
	 */
	public function handle_webhook_event( $event ) {
		if ( empty( $event ) || ! is_array( $event ) ) {
			return false;
		}

		$event_type = sanitize_text_field( isset( $event['event_type'] ) ? $event['event_type'] : '' );
		$resource   = isset( $event['resource'] ) ? $event['resource'] : array();

		PaymentGatewayLogging::log_webhook_received(
			'paypal',
			sprintf(
				'PayPal REST webhook processing started for event: %s.',
				$event_type
			) . "\n" . wp_json_encode(
				array(
					'event_type'  => $event_type,
					'resource_id' => isset( $resource['id'] ) ? $resource['id'] : '',
					'event_id'    => isset( $event['id'] ) ? $event['id'] : '',
				),
				JSON_PRETTY_PRINT
			)
		);

		switch ( $event_type ) {
			case 'PAYMENT.CAPTURE.COMPLETED':
				$result = $this->handle_order_webhook_event( $event_type, $resource );
				break;

			case 'PAYMENT.CAPTURE.REFUNDED':
			case 'PAYMENT.SALE.REFUNDED':
				$result = $this->handle_refund_webhook_event( $event_type, $resource );
				break;

			case 'CUSTOMER.DISPUTE.CREATED':
				$result = $this->handle_paypal_dispute_created( $resource );
				break;

			case 'CUSTOMER.DISPUTE.RESOLVED':
				$result = $this->handle_paypal_dispute_resolved( $resource );
				break;

			case 'CUSTOMER.DISPUTE.UPDATED':
				$result = $this->handle_paypal_dispute_updated( $resource );
				break;

			case 'BILLING.SUBSCRIPTION.CREATED':
			case 'BILLING.SUBSCRIPTION.ACTIVATED':
			case 'BILLING.SUBSCRIPTION.UPDATED':
			case 'BILLING.SUBSCRIPTION.SUSPENDED':
			case 'BILLING.SUBSCRIPTION.CANCELLED':
			case 'BILLING.SUBSCRIPTION.EXPIRED':
			case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
				$result = $this->handle_subscription_webhook_event( $event_type, $resource );
				break;

			case 'PAYMENT.SALE.COMPLETED':
				$result = $this->handle_subscription_sale_webhook_event( $resource );
				break;

			default:
				PaymentGatewayLogging::log_general(
					'paypal',
					sprintf(
						'Unhandled PayPal webhook event type: %s.',
						$event_type
					) . "\n" . wp_json_encode(
						array(
							'event_type' => $event_type,
						),
						JSON_PRETTY_PRINT
					),
					'info'
				);
				$result = true;
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'PayPal REST webhook processing completed for event: %s.',
				$event_type
			) . "\n" . wp_json_encode(
				array(
					'event_type' => $event_type,
					'result'     => $result ? 'success' : 'failed',
				),
				JSON_PRETTY_PRINT
			),
			$result ? 'success' : 'warning'
		);

		return $result;
	}

	/**
	 * Handle order-related REST webhook.
	 *
	 * @param string $event_type
	 * @param array  $resource
	 *
	 * @return bool
	 */
	private function handle_order_webhook_event( $event_type, $resource ) {
		$custom_id = isset( $resource['purchase_units'][0]['custom_id'] ) ? $resource['purchase_units'][0]['custom_id'] : ( isset( $resource['custom_id'] ) ? $resource['custom_id'] : '' );

		// A capture names its PayPal order; the order id we stored for it is the safest way back to the local order.
		$paypal_order_id = isset( $resource['supplementary_data']['related_ids']['order_id'] ) ? sanitize_text_field( $resource['supplementary_data']['related_ids']['order_id'] ) : '';
		$linked_order_id = $paypal_order_id ? $this->orders_repository->get_order_id_by_meta( 'urm_paypal_order_id', $paypal_order_id ) : 0;
		$linked_order    = $linked_order_id ? $this->members_orders_repository->retrieve( $linked_order_id ) : array();
		if ( ! empty( $linked_order ) ) {
			$custom_id = $linked_order['item_id'] . '-' . $linked_order['user_id'] . '-0-' . $linked_order['subscription_id'] . '-' . $linked_order['ID'];
		}

		if ( empty( $custom_id ) ) {
			// PAYMENT.CAPTURE.COMPLETED sends a capture resource with no purchase_units,
			// so custom_id is absent. Look up the order by transaction ID instead.
			if ( 'PAYMENT.CAPTURE.COMPLETED' === $event_type && ! empty( $resource['id'] ) ) {
				$transaction_id = sanitize_text_field( $resource['id'] );
				$order          = $this->orders_repository->get_order_by_transaction_id( $transaction_id );

				if ( ! empty( $order ) ) {
					if ( 'completed' === $order['status'] ) {
						PaymentGatewayLogging::log_general(
							'paypal',
							sprintf(
								'PAYMENT.CAPTURE.COMPLETED webhook skipped: order already completed (transaction %s).',
								$transaction_id
							),
							'info'
						);
						return true;
					}

					// Redirect was missed — complete via transaction ID lookup, but only for a finished capture that matches this order.
					if ( ! $this->is_capture_valid_for_order( $order, $resource ) ) {
						PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PAYMENT.CAPTURE.COMPLETED ignored: capture does not match order %d.', $order['ID'] ) );
						return false;
					}

					if ( ! $this->members_orders_repository->complete_pending_order( $order['ID'], $transaction_id ) ) {
						return $this->is_local_order_completed( $order['ID'] );
					}

					$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $order['subscription_id'] );
					if ( ! empty( $member_subscription['ID'] ) ) {
						if ( false === $this->members_subscription_repository->update(
							$member_subscription['ID'],
							array(
								'status'     => 'active',
								'start_date' => gmdate( 'Y-m-d 00:00:00' ),
							)
						) ) {
							PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PAYMENT.CAPTURE.COMPLETED: failed to activate subscription %d.', $member_subscription['ID'] ), array( 'error_code' => 'SUBSCRIPTION_WRITE_FAILED' ) );
							return false;
						}
						$this->apply_webhook_renewal( $member_subscription );
					}

					PaymentGatewayLogging::log_transaction_success(
						'paypal',
						sprintf(
							'PAYMENT.CAPTURE.COMPLETED: completed order %d via transaction ID lookup (transaction %s).',
							$order['ID'],
							$transaction_id
						)
					);
					return true;
				}
			}

			// No custom_id and could not resolve via transaction ID — delegate to non-membership handlers.
			return apply_filters(
				'user_registration_paypal_webhook_event_fallback',
				false,
				array(
					'event_type' => $event_type,
					'resource'   => $resource,
				)
			);
		}

		$parsed = $this->parse_custom_id( $custom_id );
		if ( empty( $parsed['member_id'] ) ) {
			return false;
		}

		$member_id    = absint( $parsed['member_id'] );
		$member_order = ! empty( $parsed['order_id'] ) ? $this->members_orders_repository->retrieve( absint( $parsed['order_id'] ) ) : array();
		// Only the order this checkout was created for, never another order of the same member.
		if ( ! empty( $member_order ) && (
			absint( $member_order['user_id'] ) !== $member_id
			|| (int) ( $member_order['item_id'] ?? 0 ) !== absint( $parsed['membership'] )
			|| 'paypal' !== ( $member_order['payment_method'] ?? '' )
		) ) {
			$member_order = array();
		}

		if ( empty( $member_order ) ) {
			// No membership order for this member_id — may be a normal-registration event.
			// Delegate to non-membership handlers if any are registered.
			return apply_filters(
				'user_registration_paypal_webhook_event_fallback',
				false,
				array(
					'event_type' => $event_type,
					'resource'   => $resource,
				)
			);
		}

		$transaction_id       = '';
		$current_order_status = isset( $member_order['status'] ) ? $member_order['status'] : '';

		if ( ! empty( $resource['id'] ) ) {
			$transaction_id = sanitize_text_field( $resource['id'] );
		}

		if ( 'completed' === $current_order_status ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				sprintf(
					'[Member ID #%s] Order webhook skipped: order already completed by redirect handler.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'event_type'     => $event_type,
						'member_id'      => $member_id,
						'current_status' => $current_order_status,
						'transaction_id' => isset( $member_order['transaction_id'] ) ? $member_order['transaction_id'] : '',
					),
					JSON_PRETTY_PRINT
				),
				'info'
			);
			return true;
		}

		// Settle only a finished capture for the amount and currency this order expects.
		$expected_amount   = (float) $this->get_order_checkout_meta( $member_order['ID'], 'urm_paypal_order_amount' );
		$expected_currency = $this->get_order_checkout_meta( $member_order['ID'], 'urm_paypal_order_currency' );
		$captured_amount   = isset( $resource['amount']['value'] ) ? (float) $resource['amount']['value'] : 0.0;
		$captured_currency = isset( $resource['amount']['currency_code'] ) ? $resource['amount']['currency_code'] : '';

		if ( 'pending' !== $current_order_status || ! $this->is_capture_valid_for_order( $member_order, $resource ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf(
					'[Member ID #%s] Capture webhook ignored: not a completed capture for this order.',
					$member_id
				) . "\n" . wp_json_encode(
					array(
						'order_id'          => $member_order['ID'],
						'order_status'      => $current_order_status,
						'capture_status'    => isset( $resource['status'] ) ? $resource['status'] : '',
						'expected_amount'   => $expected_amount,
						'captured_amount'   => $captured_amount,
						'expected_currency' => $expected_currency,
						'captured_currency' => $captured_currency,
					),
					JSON_PRETTY_PRINT
				)
			);
			return false;
		}

		// A one-time order is finished by the same locked step as the return page, so its renewal or upgrade is not lost.
		if ( ! empty( $linked_order ) ) {
			return 'paid' === $this->settle_one_time_order( $member_order, true );
		}

		// Redirect was missed — webhook acting as fallback to complete the order.
		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'[Member ID #%s] Order not yet completed — webhook acting as fallback.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'event_type'     => $event_type,
					'member_id'      => $member_id,
					'current_status' => $current_order_status,
					'transaction_id' => $transaction_id,
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);

		if ( ! $this->members_orders_repository->complete_pending_order( $member_order['ID'], $transaction_id ) ) {
			// Either the redirect settled it first, or the write failed.
			$settled_order = $this->members_orders_repository->retrieve( $member_order['ID'] );
			if ( ! empty( $settled_order['status'] ) && 'completed' === $settled_order['status'] ) {
				return true;
			}
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Order webhook fallback: failed to complete order %d.', $member_order['ID'] ), array( 'error_code' => 'ORDER_WRITE_FAILED' ) );
			return false;
		}

		$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $member_order['subscription_id'] );
		if ( ! empty( $member_subscription['ID'] ) ) {
			if ( false === $this->members_subscription_repository->update(
				$member_subscription['ID'],
				array(
					'status'     => 'active',
					'start_date' => gmdate( 'Y-m-d 00:00:00' ),
				)
			) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Order webhook fallback: failed to activate subscription %d.', $member_subscription['ID'] ), array( 'error_code' => 'SUBSCRIPTION_WRITE_FAILED' ) );
				return false;
			}

			if ( $this->is_pending_upgrade( $member_id, $parsed, $member_subscription ) ) {
				$this->handle_upgrade_for_paypal( $member_id, $member_subscription['ID'] );
			}

			$this->apply_webhook_renewal( $member_subscription );
		}

		PaymentGatewayLogging::log_transaction_success(
			'paypal',
			sprintf(
				'[Member ID #%s] Order webhook fallback completed successfully.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'event_type'     => $event_type,
					'member_id'      => $member_id,
					'transaction_id' => $transaction_id,
				),
				JSON_PRETTY_PRINT
			)
		);

		return true;
	}

	/**
	 * Handle PAYMENT.SALE.COMPLETED webhook (subscription renewal retry succeeded).
	 *
	 * @param array $resource
	 * @return bool
	 */
	private function handle_subscription_payment_completed( $resource ) {
		$paypal_subscription_id = sanitize_text_field( isset( $resource['billing_agreement_id'] ) ? $resource['billing_agreement_id'] : '' );

		if ( empty( $paypal_subscription_id ) ) {
			return true;
		}

		$current_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $paypal_subscription_id, true );

		if ( empty( $current_subscription ) ) {
			return true;
		}

		// Only recover from pending; already-active needs no change, terminal states must not be resurrected.
		if ( 'pending' !== $current_subscription['status'] ) {
			return true;
		}

		// Don't activate a future-dated subscription early (mirrors activate_pending_with_completed_orders()).
		$sub_data   = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $current_subscription['sub_id'] );
		$start_date = isset( $sub_data['start_date'] ) ? $sub_data['start_date'] : null;

		if ( ! empty( $start_date ) && strtotime( $start_date ) > time() ) {
			return true;
		}

		if ( false === $this->members_subscription_repository->update(
			$current_subscription['sub_id'],
			array( 'status' => 'active' )
		) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PAYMENT.SALE.COMPLETED: failed to restore subscription %d to active.', $current_subscription['sub_id'] ), array( 'error_code' => 'SUBSCRIPTION_WRITE_FAILED' ) );
			return false;
		}

		PaymentGatewayLogging::log_webhook_processed(
			'paypal',
			'PAYMENT.SALE.COMPLETED: subscription restored to active after successful retry',
			array(
				'paypal_subscription_id' => $paypal_subscription_id,
				'sub_id'                 => $current_subscription['sub_id'],
				'member_id'              => $current_subscription['user_id'],
			)
		);

		return true;
	}

	/**
	 * Handle PAYMENT.CAPTURE.REFUNDED and PAYMENT.SALE.REFUNDED webhooks.
	 *
	 * For CAPTURE.REFUNDED the original capture ID is extracted from the 'up'
	 * HATEOAS link in the refund resource and matched against order.transaction_id.
	 * For SALE.REFUNDED the original sale ID is in resource.sale_id.
	 *
	 * @param string $event_type
	 * @param array  $resource
	 * @return bool
	 */
	private function handle_refund_webhook_event( $event_type, $resource ) {
		if ( 'PAYMENT.CAPTURE.REFUNDED' === $event_type ) {
			$transaction_id = null;
			$links          = isset( $resource['links'] ) ? $resource['links'] : array();
			foreach ( $links as $link ) {
				if ( 'up' === ( isset( $link['rel'] ) ? $link['rel'] : '' ) && ! empty( $link['href'] ) ) {
					$transaction_id = basename( rtrim( $link['href'], '/' ) );
					break;
				}
			}
		} else {
			// PAYMENT.SALE.REFUNDED: sale_id is the original sale transaction ID.
			$transaction_id = isset( $resource['sale_id'] ) ? $resource['sale_id'] : null;
		}

		if ( empty( $transaction_id ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf( 'PayPal %s webhook: could not determine original transaction ID.', $event_type ),
				array(
					'error_code' => 'NO_TRANSACTION_ID',
					'event_type' => $event_type,
				)
			);
			return false;
		}

		$order = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
		if ( empty( $order ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf( 'PayPal %s webhook: no local order for transaction %s.', $event_type, $transaction_id ),
				array(
					'error_code'     => 'ORDER_NOT_FOUND',
					'transaction_id' => $transaction_id,
				)
			);
			return false;
		}

		if ( false === $this->orders_repository->update( $order['ID'], array( 'status' => 'refunded' ) ) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'PayPal %s: failed to mark order %d as refunded.', $event_type, $order['ID'] ), array( 'error_code' => 'ORDER_WRITE_FAILED' ) );
			return false;
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf( 'PayPal %s: marked order %d as refunded (transaction %s).', $event_type, $order['ID'], $transaction_id ),
			'success'
		);

		return true;
	}

	/**
	 * Handle CUSTOMER.DISPUTE.CREATED: flag member, notify admin and, past the inquiry stage, revoke access.
	 *
	 * @param array $resource PayPal dispute resource.
	 * @return bool
	 */
	private function handle_paypal_dispute_created( $resource ) {
		$order = $this->resolve_order_from_paypal_dispute( $resource );
		if ( empty( $order['ID'] ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'CUSTOMER.DISPUTE.CREATED: no local order for dispute.',
				array(
					'error_code' => 'ORDER_NOT_FOUND',
					'dispute_id' => $resource['dispute_id'] ?? '',
				)
			);
			return false;
		}

		$user_id        = absint( $order['user_id'] ?? 0 );
		$existing_flag  = get_user_meta( $user_id, 'urm_paypal_dispute', true );
		$same_dispute   = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $resource['dispute_id'] ?? '' ) === (string) $existing_flag['dispute_id'];
		$already_seen   = $same_dispute;
		$is_inquiry     = $this->is_paypal_inquiry( $resource );
		$already_closed = $same_dispute
			&& ! empty( $existing_flag['status'] )
			&& $this->is_final_paypal_dispute_status( $existing_flag['status'] );

		if ( ! $already_closed ) {
			$this->flag_paypal_dispute( $order, $resource, 'open' );
		}

		if ( ! $is_inquiry && ! $already_closed ) {
			$this->revoke_membership_for_paypal_dispute( $order, $resource );
		}

		if ( ! $already_seen ) {
			$this->notify_admin_paypal_dispute( $order, $resource, $is_inquiry ? 'inquiry' : 'created' );
		}

		PaymentGatewayLogging::log_webhook_processed(
			'paypal',
			sprintf( $is_inquiry ? 'PayPal inquiry %s: order %d flagged, membership kept.' : 'PayPal dispute %s: order %d flagged and membership revoked.', $resource['dispute_id'] ?? '', $order['ID'] ),
			array(
				'order_id'   => $order['ID'],
				'dispute_id' => $resource['dispute_id'] ?? '',
				'member_id'  => $user_id,
			)
		);

		return true;
	}

	/**
	 * Handle CUSTOMER.DISPUTE.RESOLVED: update flag and ensure access stays revoked.
	 *
	 * @param array $resource PayPal dispute resource.
	 * @return bool
	 */
	private function handle_paypal_dispute_resolved( $resource ) {
		$order = $this->resolve_order_from_paypal_dispute( $resource );
		if ( empty( $order['ID'] ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'CUSTOMER.DISPUTE.RESOLVED: no local order for dispute.',
				array(
					'error_code' => 'ORDER_NOT_FOUND',
					'dispute_id' => $resource['dispute_id'] ?? '',
				)
			);
			return false;
		}

		$dispute_status = $this->get_paypal_dispute_local_status( $resource );
		$user_id        = absint( $order['user_id'] ?? 0 );
		$existing_flag  = get_user_meta( $user_id, 'urm_paypal_dispute', true );
		$already_closed = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $resource['dispute_id'] ?? '' ) === (string) $existing_flag['dispute_id']
			&& ! empty( $existing_flag['status'] )
			&& (string) $existing_flag['status'] === (string) $dispute_status;

		$this->flag_paypal_dispute( $order, $resource, $dispute_status );
		if ( ! $this->is_paypal_inquiry( $resource ) ) {
			$this->revoke_membership_for_paypal_dispute( $order, $resource );
		}

		if ( ! $already_closed ) {
			$this->notify_admin_paypal_dispute( $order, $resource, 'closed' );
		}

		PaymentGatewayLogging::log_webhook_processed(
			'paypal',
			sprintf( 'PayPal dispute %s resolved as %s for order %d.', $resource['dispute_id'] ?? '', $dispute_status, $order['ID'] ),
			array(
				'order_id'       => $order['ID'],
				'dispute_id'     => $resource['dispute_id'] ?? '',
				'dispute_status' => $dispute_status,
				'member_id'      => $user_id,
			)
		);

		return true;
	}

	/**
	 * Handle CUSTOMER.DISPUTE.UPDATED: refresh the flag until the dispute is resolved, and revoke once an inquiry escalates.
	 *
	 * @param array $resource PayPal dispute resource.
	 * @return bool
	 */
	private function handle_paypal_dispute_updated( $resource ) {
		$order = $this->resolve_order_from_paypal_dispute( $resource );
		if ( empty( $order['ID'] ) ) {
			return false;
		}

		$status        = $this->get_paypal_dispute_local_status( $resource );
		$user_id       = absint( $order['user_id'] ?? 0 );
		$existing_flag = get_user_meta( $user_id, 'urm_paypal_dispute', true );
		$same_dispute  = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $resource['dispute_id'] ?? '' ) === (string) $existing_flag['dispute_id'];
		// Only a final outcome stops updates; anything else keeps the flag current.
		$already_closed = $same_dispute
			&& ! empty( $existing_flag['status'] )
			&& $this->is_final_paypal_dispute_status( $existing_flag['status'] );

		if ( ! $already_closed ) {
			$this->flag_paypal_dispute( $order, $resource, $status );
		}

		// An inquiry that moved on to a chargeback or later stage, or a resolved real dispute, revokes access.
		if ( ! $already_closed && ! $this->is_paypal_inquiry( $resource ) && 'refunded' !== ( $order['status'] ?? '' ) ) {
			$this->revoke_membership_for_paypal_dispute( $order, $resource );
		}

		return true;
	}

	/**
	 * Whether a PayPal dispute is still only an inquiry (no chargeback yet).
	 *
	 * @param array $resource Dispute resource.
	 * @return bool
	 */
	private function is_paypal_inquiry( $resource ) {
		return isset( $resource['dispute_life_cycle_stage'] ) && 'INQUIRY' === strtoupper( (string) $resource['dispute_life_cycle_stage'] );
	}

	/**
	 * Whether a stored PayPal dispute status is a final outcome.
	 *
	 * @param string $status Local flag status.
	 * @return bool
	 */
	private function is_final_paypal_dispute_status( $status ) {
		return in_array( strtolower( (string) $status ), array( 'resolved', 'won', 'lost' ), true );
	}

	/**
	 * Local lowercase status for a PayPal dispute: won or lost once resolved with a known outcome.
	 *
	 * @param array $resource Dispute resource.
	 * @return string
	 */
	private function get_paypal_dispute_local_status( $resource ) {
		$status = isset( $resource['status'] ) ? strtolower( sanitize_text_field( $resource['status'] ) ) : 'open';

		if ( 'resolved' !== $status ) {
			return $status;
		}

		$outcome = isset( $resource['dispute_outcome']['outcome_code'] ) ? strtoupper( (string) $resource['dispute_outcome']['outcome_code'] ) : '';
		$map     = array(
			'RESOLVED_SELLER_FAVOUR' => 'won',
			'RESOLVED_BUYER_FAVOUR'  => 'lost',
		);

		return isset( $map[ $outcome ] ) ? $map[ $outcome ] : 'resolved';
	}

	/**
	 * Resolve local order from a PayPal dispute resource.
	 *
	 * @param array $resource Dispute resource.
	 * @return array
	 */
	private function resolve_order_from_paypal_dispute( $resource ) {
		$transactions = isset( $resource['disputed_transactions'] ) ? $resource['disputed_transactions'] : array();
		if ( empty( $transactions ) || ! is_array( $transactions ) ) {
			return array();
		}

		foreach ( $transactions as $txn ) {
			$transaction_id = isset( $txn['seller_transaction_id'] ) ? $txn['seller_transaction_id'] : '';
			if ( empty( $transaction_id ) ) {
				continue;
			}

			$order = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
			if ( ! empty( $order ) ) {
				return is_array( $order ) ? $order : array();
			}
		}

		return array();
	}

	/**
	 * Store PayPal dispute flag on the member.
	 *
	 * @param array  $order    Local order.
	 * @param array  $resource Dispute resource.
	 * @param string $status   Local status label.
	 * @return void
	 */
	private function flag_paypal_dispute( $order, $resource, $status ) {
		$user_id = absint( $order['user_id'] ?? 0 );
		if ( ! $user_id ) {
			return;
		}

		$amount = isset( $resource['dispute_amount']['value'] ) ? $resource['dispute_amount']['value'] : '';
		$flag   = array(
			'dispute_id'     => sanitize_text_field( $resource['dispute_id'] ?? '' ),
			'status'         => sanitize_text_field( $status ),
			'reason'         => sanitize_text_field( $resource['reason'] ?? '' ),
			'outcome_code'   => sanitize_text_field( $resource['dispute_outcome']['outcome_code'] ?? '' ),
			'amount'         => sanitize_text_field( (string) $amount ),
			'currency'       => sanitize_text_field( $resource['dispute_amount']['currency_code'] ?? '' ),
			'order_id'       => absint( $order['ID'] ),
			'transaction_id' => sanitize_text_field( $order['transaction_id'] ?? '' ),
			'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
		);

		update_user_meta( $user_id, 'urm_paypal_dispute', $flag );
	}

	/**
	 * Mark order refunded and cancel membership for a PayPal dispute.
	 *
	 * @param array $order    Local order.
	 * @param array $resource Dispute resource.
	 * @return void
	 */
	private function revoke_membership_for_paypal_dispute( $order, $resource ) {
		$this->orders_repository->update( $order['ID'], array( 'status' => 'refunded' ) );

		$subscription_id = ! empty( $order['subscription_id'] ) ? absint( $order['subscription_id'] ) : 0;
		if ( ! $subscription_id ) {
			return;
		}

		$subscription = $this->members_subscription_repository->retrieve( $subscription_id );
		if ( empty( $subscription ) ) {
			return;
		}

		if ( 'canceled' !== ( $subscription['status'] ?? '' ) ) {
			$this->members_subscription_repository->update(
				$subscription_id,
				array(
					'status' => 'canceled',
				)
			);
		}

		if ( ! empty( $subscription['subscription_id'] ) ) {
			$this->cancel_subscription( $order, $subscription, true );
		}

		if ( ! empty( $order['user_id'] ) ) {
			delete_transient( 'urm_pending_login_' . absint( $order['user_id'] ) );
			ur_clear_pending_member_session( absint( $order['user_id'] ) );
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf( 'PayPal dispute revoke: order %d refunded; subscription %d canceled.', $order['ID'], $subscription_id ) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'dispute_revoke',
					'order_id'        => $order['ID'],
					'subscription_id' => $subscription_id,
					'dispute_id'      => $resource['dispute_id'] ?? '',
					'member_id'       => $order['user_id'] ?? 0,
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);
	}

	/**
	 * Email payment admins about a PayPal dispute.
	 *
	 * @param array  $order      Local order.
	 * @param array  $resource   Dispute resource.
	 * @param string $event_kind created|closed.
	 * @return void
	 */
	private function notify_admin_paypal_dispute( $order, $resource, $event_kind ) {
		$recipients = get_option( 'user_registration_payments_admin_email_receipents', get_option( 'admin_email' ) );
		$recipients = array_filter( array_map( 'trim', explode( ',', (string) $recipients ) ) );
		if ( empty( $recipients ) ) {
			return;
		}

		$user_id  = absint( $order['user_id'] ?? 0 );
		$user     = $user_id ? get_user_by( 'ID', $user_id ) : false;
		$username = $user ? $user->user_login : (string) $user_id;
		$blogname = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		if ( 'inquiry' === $event_kind ) {
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] PayPal inquiry opened', 'user-registration' ),
				$blogname
			);
			$message = sprintf(
				/* translators: 1: dispute id, 2: reason, 3: username, 4: order id */
				__( "A PayPal inquiry was opened against a membership payment.\n\nDispute ID: %1\$s\nReason: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nNo funds were withdrawn and membership access has not been changed. Respond to the inquiry in your PayPal Dashboard; access is revoked if it becomes a chargeback.", 'user-registration' ),
				$resource['dispute_id'] ?? '',
				$resource['reason'] ?? '',
				$username,
				absint( $order['ID'] )
			);
		} elseif ( 'closed' === $event_kind ) {
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] PayPal dispute resolved', 'user-registration' ),
				$blogname
			);
			$message = sprintf(
				/* translators: 1: dispute id, 2: outcome, 3: username, 4: order id */
				__( "A PayPal dispute has been resolved.\n\nDispute ID: %1\$s\nOutcome: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nReview the member and restore access manually if the dispute was won.", 'user-registration' ),
				$resource['dispute_id'] ?? '',
				$this->get_paypal_dispute_local_status( $resource ),
				$username,
				absint( $order['ID'] )
			);
		} else {
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] PayPal dispute opened — membership revoked', 'user-registration' ),
				$blogname
			);
			$message = sprintf(
				/* translators: 1: dispute id, 2: reason, 3: username, 4: order id */
				__( "A PayPal dispute was opened against a membership payment.\n\nDispute ID: %1\$s\nReason: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nMembership access has been revoked. Respond to the dispute in your PayPal Dashboard.", 'user-registration' ),
				$resource['dispute_id'] ?? '',
				$resource['reason'] ?? '',
				$username,
				absint( $order['ID'] )
			);
		}

		$headers = class_exists( '\UR_Emailer' ) ? \UR_Emailer::ur_get_header() : array();
		// The header sets an HTML content type, so keep the line breaks of the plain-text body.
		$message = wpautop( esc_html( $message ) );
		foreach ( $recipients as $email ) {
			if ( is_email( $email ) ) {
				wp_mail( $email, $subject, $message, $headers );
			}
		}
	}

	/**
	 * Whether a local subscription row is billed on a recurring cycle.
	 *
	 * `billing_cycle` holds the period for subscription plans and team subscription tiers, and is empty for
	 * one-time and free plans — including after an upgrade or downgrade onto one.
	 *
	 * @param array $member_subscription Local subscription row.
	 *
	 * @return bool
	 */
	private function is_recurring_row( $member_subscription ) {
		return '' !== (string) ( $member_subscription['billing_cycle'] ?? '' );
	}

	/**
	 * Whether the row's latest order is a PayPal checkout still waiting for payment.
	 *
	 * The member's "newest created PayPal subscription" meta outlives a later switch to another gateway, so
	 * it only counts while a PayPal checkout for this row is actually in progress.
	 *
	 * @param array $member_subscription Local subscription row.
	 *
	 * @return bool
	 */
	private function has_pending_paypal_checkout( $member_subscription ) {
		$latest_order = $this->orders_repository->get_order_by_subscription( $member_subscription['ID'] ?? 0 );

		// order_type excludes an unrelated pending one-time order on the same row from counting as a subscription checkout.
		return 'paypal' === ( $latest_order['payment_method'] ?? '' )
			&& 'pending' === ( $latest_order['status'] ?? '' )
			&& 'subscription' === ( $latest_order['order_type'] ?? '' );
	}

	/**
	 * Whether a BILLING.SUBSCRIPTION.* event belongs to the PayPal subscription this row now uses.
	 *
	 * An upgrade reuses the local row, so events from the PayPal subscription it replaced (its CANCELLED
	 * above all) still carry this row in `custom_id`. The newest subscription created for the member may
	 * only ACTIVATE the row before the redirect stores its ID: PayPal sends CREATED before approval, so an
	 * abandoned checkout must not touch the row, and after a switch to another gateway the user meta still
	 * names the old PayPal subscription. A row that is no longer recurring (moved to a one-time or free plan)
	 * keeps the old PayPal ID but is billed by no PayPal subscription, so only the ACTIVATED of a new
	 * subscription (a free-to-paid upgrade) may change it, never an event of the subscription it replaced.
	 *
	 * @param array  $member_subscription    Local subscription row named by the event's custom_id.
	 * @param int    $member_id              Member the row belongs to.
	 * @param string $paypal_subscription_id PayPal subscription ID the event is about.
	 * @param string $event_type             PayPal webhook event type.
	 *
	 * @return bool
	 */
	private function is_current_paypal_subscription( $member_subscription, $member_id, $paypal_subscription_id, $event_type ) {
		// Cancelled by us after a manual renewal: its events must not cancel the renewed membership.
		if ( $this->is_replaced_subscription( $member_id, $paypal_subscription_id ) ) {
			return false;
		}

		$row_paypal_id   = (string) ( $member_subscription['subscription_id'] ?? '' );
		$is_new_and_live = 'BILLING.SUBSCRIPTION.ACTIVATED' === $event_type
			&& $paypal_subscription_id !== $row_paypal_id
			&& get_user_meta( $member_id, 'urm_paypal_subscription_paypal_id', true ) === $paypal_subscription_id
			&& $this->has_pending_paypal_checkout( $member_subscription );

		// The ID still on a one-time/free row is the subscription it replaced, which must never change it again.
		if ( ! $this->is_recurring_row( $member_subscription ) ) {
			return $is_new_and_live;
		}

		return '' === $row_paypal_id || $paypal_subscription_id === $row_paypal_id || $is_new_and_live;
	}

	/**
	 * Handle subscription-related REST webhook.
	 *
	 * @param string $event_type
	 * @param array  $resource
	 *
	 * @return bool
	 */
	private function handle_subscription_webhook_event( $event_type, $resource ) {
		$custom_id = isset( $resource['custom_id'] ) ? $resource['custom_id'] : '';
		$parsed    = $this->parse_custom_id( $custom_id );

		$member_id              = absint( isset( $parsed['member_id'] ) ? $parsed['member_id'] : 0 );
		$subscription_row_id    = isset( $parsed['subscription_id'] ) ? $parsed['subscription_id'] : '';
		$paypal_subscription_id = sanitize_text_field( isset( $resource['id'] ) ? $resource['id'] : '' );

		if ( empty( $member_id ) || empty( $subscription_row_id ) ) {
			return false;
		}

		// PayPal doesn't guarantee webhook delivery order, so two events for this row can race here.
		// Null (no GET_LOCK support) means proceed without a lock, same as SubscriptionService::upgrade_membership() — only false blocks.
		$lock_name = self::SUBSCRIPTION_ROW_LOCK_PREFIX . $subscription_row_id;
		$lock      = $this->members_subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}

		try {
			$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $subscription_row_id );
			if ( empty( $member_subscription ) ) {
				return false;
			}

			return $this->process_subscription_webhook_event( $event_type, $member_id, $subscription_row_id, $paypal_subscription_id, $member_subscription, $parsed );
		} finally {
			if ( true === $lock ) {
				$this->members_subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Decide the row's new state for a subscription webhook and write it, holding the caller's per-row lock.
	 *
	 * @param string $event_type             PayPal webhook event type.
	 * @param int    $member_id              Member the row belongs to.
	 * @param string $subscription_row_id    Local subscription row ID.
	 * @param string $paypal_subscription_id PayPal subscription ID the event is about.
	 * @param array  $member_subscription    Row data, freshly read under the lock.
	 * @param array  $parsed                 The event's custom_id, parsed.
	 *
	 * @return bool
	 */
	private function process_subscription_webhook_event( $event_type, $member_id, $subscription_row_id, $paypal_subscription_id, $member_subscription, $parsed = array() ) {
		if ( ! $this->is_current_paypal_subscription( $member_subscription, $member_id, $paypal_subscription_id, $event_type ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				sprintf( '[Member ID #%s] Subscription webhook ignored: event is for a PayPal subscription this member no longer uses.', $member_id ) . "\n" . wp_json_encode(
					array(
						'event_type'                     => $event_type,
						'event_paypal_subscription_id'   => $paypal_subscription_id,
						'current_paypal_subscription_id' => $member_subscription['subscription_id'] ?? '',
						'subscription_id'                => $member_subscription['ID'],
					),
					JSON_PRETTY_PRINT
				),
				'notice'
			);
			return true;
		}

		$status_map = array(
			'BILLING.SUBSCRIPTION.CREATED'        => 'pending',
			'BILLING.SUBSCRIPTION.ACTIVATED'      => 'active',
			'BILLING.SUBSCRIPTION.UPDATED'        => isset( $member_subscription['status'] ) ? $member_subscription['status'] : 'active',
			'BILLING.SUBSCRIPTION.SUSPENDED'      => 'canceled',
			'BILLING.SUBSCRIPTION.CANCELLED'      => 'canceled',
			'BILLING.SUBSCRIPTION.EXPIRED'        => 'expired',
			'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => 'pending',
		);

		$new_status     = isset( $status_map[ $event_type ] ) ? $status_map[ $event_type ] : ( isset( $member_subscription['status'] ) ? $member_subscription['status'] : 'pending' );
		$current_status = isset( $member_subscription['status'] ) ? $member_subscription['status'] : '';

		// A checkout the member has not approved yet must not touch the plan they already have.
		if ( 'BILLING.SUBSCRIPTION.CREATED' === $event_type && in_array( $current_status, array( 'active', 'trial' ), true ) ) {
			return true;
		}

		// A one-cycle subscription expires at PayPal right after its charge. The local expiry date decides when access ends.
		if ( 'BILLING.SUBSCRIPTION.EXPIRED' === $event_type
			&& ( 'manual' === get_option( 'user_registration_renewal_behaviour', 'automatic' ) || strtotime( (string) ( $member_subscription['expiry_date'] ?? '' ) ) > time() ) ) {
			return true;
		}
		$checkout_order = array();
		if ( 'active' === $new_status ) {
			// A checkout started by an older version may name no order; the row's latest one is then the one to pay.
			$checkout_order = ! empty( $parsed['order_id'] ) ? $this->members_orders_repository->retrieve( absint( $parsed['order_id'] ) ) : $this->orders_repository->get_order_by_subscription( $member_subscription['ID'] );
			if ( empty( $parsed['order_id'] ) && ! $this->is_order_of_event( $checkout_order, $member_subscription, $paypal_subscription_id ) ) {
				$checkout_order = array();
			}
		}
		if ( ! empty( $checkout_order ) && $this->is_first_payment_due( $checkout_order ) ) {
			// An unpaid order is only ever settled by the PayPal subscription it waits for.
			if ( absint( $checkout_order['user_id'] ?? 0 ) !== $member_id || 'paypal' !== ( $checkout_order['payment_method'] ?? '' ) || ! $this->is_checkout_subscription( $checkout_order, $paypal_subscription_id ) ) {
				PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%1$s] PayPal subscription %2$s was approved, but order %3$d waits for another one; nothing was activated. Check at PayPal whether %2$s has to be canceled.', $member_id, $paypal_subscription_id, $checkout_order['ID'] ) );
				return true;
			}

			// ACTIVE is approval, not payment; this handler already holds the row lock.
			$payment = $this->find_first_payment( $this->get_paypal_subscription_transactions( $paypal_subscription_id, $this->get_paypal_rest_credentials(), $this->get_checkout_age( $checkout_order ) ), $checkout_order );
			if ( empty( $payment ) ) {
				return false !== $this->hold_checkout_locked( $checkout_order['ID'], $paypal_subscription_id );
			}

			$result = $this->fulfill_locked_checkout(
				$this->members_orders_repository->retrieve( $checkout_order['ID'] ),
				$paypal_subscription_id,
				$payment['id'],
				array(
					'total'    => $payment['total'],
					'currency' => $payment['currency'],
				)
			);

			return true === $result ? $this->sync_subscription_from_paypal( $paypal_subscription_id ) : false !== $result;
		}
		if ( 'active' === $new_status && $this->is_awaiting_first_payment( $member_id, $paypal_subscription_id ) ) {
			return true; // Only a recorded sale can activate this scheduled replacement.
		}

		// A trial subscription is ACTIVE at PayPal too; the first paid sale moves the row on to 'active'.
		if ( 'BILLING.SUBSCRIPTION.ACTIVATED' === $event_type && 'trial' === $current_status ) {
			$new_status = 'trial';
		}

		if ( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED' === $event_type && in_array( $current_status, self::TERMINAL_STATUSES, true ) ) {
			return true; // ignore late failure events for already-terminated subscriptions
		}

		// A scheduled downgrade bills later; the row stays on the old subscription until the daily cron switches it.
		$row_paypal_id       = (string) ( $member_subscription['subscription_id'] ?? '' );
		$is_new_subscription = '' !== $row_paypal_id && $paypal_subscription_id !== $row_paypal_id;
		if ( 'BILLING.SUBSCRIPTION.ACTIVATED' === $event_type && $is_new_subscription ) {
			// Defer only for this row's own scheduled-downgrade marker, not a time guess near delayed_until.
			$scheduled_id = get_user_meta( $member_id, self::SCHEDULED_SUBSCRIPTION_META_PREFIX . $member_subscription['ID'], true );
			if ( ! empty( $scheduled_id ) && $scheduled_id === $paypal_subscription_id ) {
				if ( ! $this->cancel_scheduled_subscription_on_approval( $member_id, $subscription_row_id ) ) {
					return false;
				}
				PaymentGatewayLogging::log_general(
					'paypal',
					sprintf(
						'[Member ID #%s] Subscription webhook deferred: new PayPal subscription is approved but its billing has not started yet (scheduled downgrade).',
						$member_id
					) . "\n" . wp_json_encode(
						array(
							'event_type'             => $event_type,
							'paypal_subscription_id' => $paypal_subscription_id,
							'current_paypal_subscription_id' => $row_paypal_id,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);
				return true;
			}
		}

		// Only our confirmed cancellation is expected. An abandoned checkout or a suspension is not.
		if ( ! $is_new_subscription && 'BILLING.SUBSCRIPTION.CANCELLED' === $event_type ) {
			$expected = $this->is_expected_scheduled_cancellation( $member_id, $member_subscription['ID'], $paypal_subscription_id );
			if ( is_wp_error( $expected ) ) {
				return false;
			}
			if ( $expected ) {
				return true;
			}
		}

		// No conditional-update guard needed: the caller's lock already covers this whole section.
		if ( false === $this->members_subscription_repository->update(
			$member_subscription['ID'],
			array(
				'status'          => $new_status,
				'subscription_id' => $paypal_subscription_id,
			)
		) ) {
			PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%s] Subscription webhook: failed to write status %s.', $member_id, $new_status ), array( 'error_code' => 'SUBSCRIPTION_WRITE_FAILED' ) );
			return false;
		}

		// A buyer who never returns from PayPal leaves the upgrade to this event; only the checkout that created this PayPal subscription may finish it.
		if ( 'BILLING.SUBSCRIPTION.ACTIVATED' === $event_type && $paypal_subscription_id !== $row_paypal_id && $this->is_pending_upgrade( $member_id, $parsed, $member_subscription ) ) {
			$upgrade_order = $this->members_orders_repository->retrieve( absint( $parsed['order_id'] ) );
			if (
				absint( $upgrade_order['user_id'] ?? 0 ) === absint( $member_id )
				&& absint( $upgrade_order['subscription_id'] ?? 0 ) === absint( $member_subscription['ID'] )
				&& 'paypal' === ( $upgrade_order['payment_method'] ?? '' )
				&& (string) $this->get_order_checkout_meta( $upgrade_order['ID'], 'urm_paypal_subscription_paypal_id' ) === $paypal_subscription_id
				&& $this->members_orders_repository->complete_pending_order( $upgrade_order['ID'], $paypal_subscription_id )
			) {
				$this->handle_upgrade_for_paypal( $member_id, $member_subscription['ID'] );
				$member_subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $subscription_row_id );
			}
		}

		if ( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED' === $event_type ) {
			// A member whose payment failed must not be auto-logged in from the signup hash.
			delete_transient( 'urm_pending_login_' . $member_id );
		}

		if ( 'active' === $new_status ) {
			$member_order = $this->members_orders_repository->get_member_orders( $member_id );
			// get_member_orders() is member-wide, not scoped to this subscription — refuse to act on someone else's plan/gateway, or on an order nobody paid.
			if ( ! empty( $member_order ) && ( (int) ( $member_order['item_id'] ?? 0 ) !== (int) ( $member_subscription['item_id'] ?? 0 ) || 'paypal' !== ( $member_order['payment_method'] ?? '' ) || $this->is_first_payment_due( $member_order ) ) ) {
				$member_order = array();
			}
			$current_order_status = isset( $member_order['status'] ) ? $member_order['status'] : '';

			if ( ! empty( $member_order['ID'] ) ) {
				if ( 'completed' === $current_order_status ) {
					$current_transaction_id = isset( $member_order['transaction_id'] ) ? $member_order['transaction_id'] : '';

					if ( empty( $current_transaction_id ) ) {
						// Order completed (by redirect) but transaction_id was never stored — fill it in now.
						if ( false === $this->members_orders_repository->update(
							$member_order['ID'],
							array( 'transaction_id' => $paypal_subscription_id )
						) ) {
							PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%s] Subscription webhook: failed to sync transaction_id on order %d.', $member_id, $member_order['ID'] ), array( 'error_code' => 'ORDER_WRITE_FAILED' ) );
							return false;
						}

						PaymentGatewayLogging::log_general(
							'paypal',
							sprintf(
								'[Member ID #%s] Subscription webhook: order already completed but transaction_id was empty — synced.',
								$member_id
							) . "\n" . wp_json_encode(
								array(
									'event_type' => $event_type,
									'member_id'  => $member_id,
									'paypal_subscription_id' => $paypal_subscription_id,
								),
								JSON_PRETTY_PRINT
							),
							'info'
						);
					} else {
						PaymentGatewayLogging::log_general(
							'paypal',
							sprintf(
								'[Member ID #%s] Subscription webhook order update skipped: order already completed by redirect handler.',
								$member_id
							) . "\n" . wp_json_encode(
								array(
									'event_type'           => $event_type,
									'member_id'            => $member_id,
									'paypal_subscription_id' => $paypal_subscription_id,
									'current_order_status' => $current_order_status,
									'transaction_id'       => $current_transaction_id,
								),
								JSON_PRETTY_PRINT
							),
							'info'
						);
					}
				} else {
					// Redirect was missed — webhook acting as fallback to complete the order.
					PaymentGatewayLogging::log_general(
						'paypal',
						sprintf(
							'[Member ID #%s] Subscription order not yet completed — webhook acting as fallback.',
							$member_id
						) . "\n" . wp_json_encode(
							array(
								'event_type'             => $event_type,
								'member_id'              => $member_id,
								'paypal_subscription_id' => $paypal_subscription_id,
								'current_order_status'   => $current_order_status,
							),
							JSON_PRETTY_PRINT
						),
						'notice'
					);

					if ( false === $this->members_orders_repository->update(
						$member_order['ID'],
						array(
							'status'         => 'completed',
							'transaction_id' => $paypal_subscription_id,
						)
					) ) {
						PaymentGatewayLogging::log_error( 'paypal', sprintf( '[Member ID #%s] Subscription webhook: failed to complete order %d.', $member_id, $member_order['ID'] ), array( 'error_code' => 'ORDER_WRITE_FAILED' ) );
						return false;
					}
				}
			}
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'[Member ID #%s] Subscription webhook processed.',
				$member_id
			) . "\n" . wp_json_encode(
				array(
					'event_type'             => $event_type,
					'member_id'              => $member_id,
					'subscription_row_id'    => $subscription_row_id,
					'paypal_subscription_id' => $paypal_subscription_id,
					'new_status'             => $new_status,
				),
				JSON_PRETTY_PRINT
			),
			'success'
		);

		return true;
	}

	/**
	 * The row's pending PayPal order for a plan that a payment of this PayPal subscription may complete.
	 *
	 * An order that stored another subscription waits for that one's payment.
	 *
	 * @since x.x.x
	 *
	 * @param int|string $row_id                 Local subscription row ID.
	 * @param int|string $item_id                Membership post ID the order must be for.
	 * @param string     $paypal_subscription_id PayPal subscription ID the payment belongs to.
	 *
	 * @return array Empty when none matches.
	 */
	private function get_pending_order_of_subscription( $row_id, $item_id, $paypal_subscription_id ) {
		$order = $this->orders_repository->get_pending_order_for_item( $row_id, $item_id );

		return ! empty( $order ) && $this->is_checkout_subscription( $order, $paypal_subscription_id ) ? $order : array();
	}

	/**
	 * Handle PAYMENT.SALE.COMPLETED webhook for subscription payments.
	 * Stores the real PayPal sale/transaction ID, replacing any subscription-ID placeholder.
	 *
	 * @param array $resource Webhook resource payload.
	 *
	 * @return bool
	 */
	private function handle_subscription_sale_webhook_event( $resource ) {
		$transaction_id         = sanitize_text_field( isset( $resource['id'] ) ? $resource['id'] : '' );
		$paypal_subscription_id = sanitize_text_field( isset( $resource['billing_agreement_id'] ) ? $resource['billing_agreement_id'] : '' );

		if ( empty( $transaction_id ) || empty( $paypal_subscription_id ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] Skipped — missing transaction_id or billing_agreement_id.' . "\n" . wp_json_encode(
					array(
						'transaction_id'         => $transaction_id ?: null,
						'paypal_subscription_id' => $paypal_subscription_id ?: null,
					),
					JSON_PRETTY_PRINT
				),
				'info'
			);
			return false;
		}

		// Already have an order for this exact sale (retry, or the backfill got there first) — only re-sync.
		$existing = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
		if ( ! empty( $existing ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] Order already exists for this transaction — re-syncing subscription.' . "\n" . wp_json_encode(
					array(
						'transaction_id' => $transaction_id,
						'order_id'       => $existing['ID'],
					),
					JSON_PRETTY_PRINT
				),
				'info'
			);
			return $this->sync_subscription_from_paypal( $paypal_subscription_id );
		}

		$fulfilled = $this->fulfill_awaited_checkout( $paypal_subscription_id, $transaction_id, $resource['amount'] ?? array() );
		if ( null !== $fulfilled ) {
			// A short payment is final, so PayPal is not asked to retry it.
			return true === $fulfilled ? $this->sync_subscription_from_paypal( $paypal_subscription_id ) : is_wp_error( $fulfilled );
		}

		// Find local subscription record by PayPal subscription ID.
		$membership_subscription = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $paypal_subscription_id );
		if ( empty( $membership_subscription ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] No local subscription found for PayPal subscription ID.' . "\n" . wp_json_encode(
					array(
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
					),
					JSON_PRETTY_PRINT
				),
				'info'
			);
			return false;
		}

		$local_sub_id = $membership_subscription['ID'];
		$user_id      = $membership_subscription['user_id'];

		// A completed zero-dollar order is the initial checkout; paid renewal sales must create a separate order.
		$placeholder           = $this->orders_repository->get_order_by_transaction_id( $paypal_subscription_id );
		$sale_amount           = (float) ( $resource['amount']['total'] ?? 0 );
		$is_initial_free_order = ! empty( $placeholder ) && 'completed' === ( $placeholder['status'] ?? '' ) && ( (float) ( $placeholder['total_amount'] ?? 0 ) <= 0 );

		if ( ! empty( $placeholder ) && ! empty( $placeholder['ID'] ) && ( ! $is_initial_free_order || $sale_amount <= 0 ) ) {
			$placeholder_updated = $this->orders_repository->update(
				$placeholder['ID'],
				array(
					'status'         => 'completed',
					'transaction_id' => $transaction_id,
				)
			);
			if ( false === $placeholder_updated ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					'[PAYMENT.SALE.COMPLETED] Placeholder order update failed — PayPal will retry.' . "\n" . wp_json_encode(
						array(
							'order_id'               => $placeholder['ID'],
							'paypal_subscription_id' => $paypal_subscription_id,
							'transaction_id'         => $transaction_id,
						),
						JSON_PRETTY_PRINT
					)
				);
				return false;
			}
			PaymentGatewayLogging::log_general(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] Placeholder order updated with real transaction ID.' . "\n" . wp_json_encode(
					array(
						'order_id'               => $placeholder['ID'],
						'member_id'              => $user_id,
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);
			return $this->sync_subscription_from_paypal( $paypal_subscription_id );
		}

		// Query the pending order for the current plan to avoid picking an abandoned order for another plan.
		$pending_order = $this->get_pending_order_of_subscription( $local_sub_id, $membership_subscription['item_id'], $paypal_subscription_id );
		if ( ! empty( $pending_order ) ) {
			$pending_order_updated = $this->orders_repository->update(
				$pending_order['ID'],
				array(
					'status'         => 'completed',
					'transaction_id' => $transaction_id,
				)
			);
			if ( false === $pending_order_updated ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					'[PAYMENT.SALE.COMPLETED] Pending order update failed — PayPal will retry.' . "\n" . wp_json_encode(
						array(
							'order_id'               => $pending_order['ID'],
							'paypal_subscription_id' => $paypal_subscription_id,
							'transaction_id'         => $transaction_id,
						),
						JSON_PRETTY_PRINT
					)
				);
				return false;
			}
			PaymentGatewayLogging::log_general(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] Pending order completed with real transaction ID.' . "\n" . wp_json_encode(
					array(
						'order_id'               => $pending_order['ID'],
						'member_id'              => $user_id,
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);
			// A manual renewal's pending order can meet a recurring sale; a genuine first payment stays a no-op in the sync.
			return $this->sync_subscription_from_paypal( $paypal_subscription_id );
		}

		// No order is waiting for this sale, so it is a renewal: record it, then extend the subscription.
		$time_string = isset( $resource['create_time'] ) ? $resource['create_time'] : '';
		$order       = $this->record_subscription_sale_once(
			$membership_subscription,
			$transaction_id,
			(float) ( $resource['amount']['total'] ?? 0 ),
			! empty( $time_string ) ? gmdate( 'Y-m-d H:i:s', strtotime( $time_string ) ) : gmdate( 'Y-m-d H:i:s' ),
			'PayPal subscription renewal payment'
		);

		if ( false === $order ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'[PAYMENT.SALE.COMPLETED] Renewal order could not be recorded — PayPal will retry.' . "\n" . wp_json_encode(
					array(
						'member_id'              => $user_id,
						'paypal_subscription_id' => $paypal_subscription_id,
						'transaction_id'         => $transaction_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return false;
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			'[PAYMENT.SALE.COMPLETED] Renewal payment recorded.' . "\n" . wp_json_encode(
				array(
					'order_id'               => $order['ID'] ?? null,
					'member_id'              => $user_id,
					'paypal_subscription_id' => $paypal_subscription_id,
					'transaction_id'         => $transaction_id,
				),
				JSON_PRETTY_PRINT
			),
			'success'
		);

		return $this->sync_subscription_from_paypal( $paypal_subscription_id );
	}


	/**
	 * Record a completed PayPal subscription sale as an order, at most once per sale.
	 *
	 * The renewal webhook and the missed-payment backfill can see the same sale at the same time, and
	 * `transaction_id` has no unique index, so a MySQL named lock covers the existence check and insert.
	 *
	 * @param array  $membership_subscription Local subscription row the sale belongs to.
	 * @param string $transaction_id          PayPal sale ID.
	 * @param float  $gross_amount            Amount PayPal charged.
	 * @param string $created_at              Sale time in UTC, `Y-m-d H:i:s`.
	 * @param string $note                    Order note.
	 *
	 * @return array|null|false The new order, null when the sale was already recorded, false on failure.
	 */
	private function record_subscription_sale_once( $membership_subscription, $transaction_id, $gross_amount, $created_at, $note ) {
		$wpdb      = $this->orders_repository->wpdb();
		$lock_name = 'urm_paypal_sale_' . md5( $transaction_id );

		// Null (no GET_LOCK support) means proceed without a lock, same as SubscriptionService::upgrade_membership() — only false blocks.
		$lock = $this->orders_repository->acquire_lock( $lock_name, self::SALE_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}

		try {
			if ( ! empty( $this->orders_repository->get_order_by_transaction_id( $transaction_id ) ) ) {
				return null;
			}

			// A failed lookup also comes back empty; inserting then could record the sale twice.
			if ( '' !== $wpdb->last_error ) {
				return false;
			}

			$order_meta = array(
				array(
					'meta_key'   => 'is_admin_created',
					'meta_value' => false, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				),
			);

			// The latest COMPLETED order, not just the latest order — that could be an abandoned pending one for a different plan/currency.
			$previous_order = $this->orders_repository->get_latest_completed_order_by_subscription_and_item( $membership_subscription['ID'], $membership_subscription['item_id'] );
			if ( ! empty( $previous_order['ID'] ) ) {
				foreach ( array( 'local_currency', 'local_currency_converted_amount', 'tax_data' ) as $meta_key ) {
					$prev_meta = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $previous_order['ID'], $meta_key );
					if ( ! empty( $prev_meta['meta_value'] ) ) {
						$order_meta[] = array(
							'meta_key'   => $meta_key,
							'meta_value' => $prev_meta['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						);
					}
				}
			}

			$order = $this->orders_repository->create(
				array(
					'orders_data'      => array(
						'user_id'         => absint( $membership_subscription['user_id'] ),
						'item_id'         => $membership_subscription['item_id'],
						'subscription_id' => $membership_subscription['ID'],
						'created_by'      => $membership_subscription['user_id'],
						'transaction_id'  => $transaction_id,
						'payment_method'  => 'paypal',
						'total_amount'    => $gross_amount,
						'status'          => 'completed',
						'order_type'      => 'subscription',
						'trial_status'    => 'off',
						'notes'           => $note,
						'created_at'      => $created_at,
					),
					'orders_meta_data' => $order_meta,
				)
			);

			// A failed insert leaves a stale insert_id behind; require the retrieved order to actually be this sale.
			return ( ! empty( $order ) && ( $order['transaction_id'] ?? '' ) === $transaction_id ) ? $order : false;
		} finally {
			if ( true === $lock ) {
				$this->orders_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Bring a local subscription's status and billing dates in line with PayPal after a sale.
	 *
	 * Takes PayPal's own next_billing_time rather than adding an interval locally, so replaying a sale
	 * (webhook retry, backfill re-scan) can never extend access twice. Dates only move forward, and a
	 * locally canceled or non-recurring subscription is left alone. Nothing happens until PayPal has billed a second cycle:
	 * the first payment's dates belong to the checkout, whose redirect adds its own period. A subscription
	 * whose billing started later (100% coupon) was not charged at checkout, so its first sale counts.
	 *
	 * @param string $paypal_subscription_id PayPal subscription ID (billing agreement ID).
	 *
	 * @return bool False only when PayPal or the database could not be reached, so the caller can retry.
	 */
	private function sync_subscription_from_paypal( $paypal_subscription_id ) {
		$wpdb                    = $this->members_subscription_repository->wpdb();
		$membership_subscription = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $paypal_subscription_id );
		if ( empty( $membership_subscription ) ) {
			// A failed query also comes back empty; report it so PayPal retries instead of dropping the sale.
			return '' === $wpdb->last_error;
		}

		// A row moved to a one-time or free plan has no billing dates; an old PayPal subscription must not add some.
		if ( 'canceled' === ( $membership_subscription['status'] ?? '' ) || empty( $membership_subscription['billing_cycle'] ) ) {
			return true;
		}

		$remote = $this->get_paypal_subscription( $paypal_subscription_id, $this->get_paypal_rest_credentials() );
		if ( is_wp_error( $remote ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'[Subscription sync] Could not fetch PayPal subscription.' . "\n" . wp_json_encode(
					array(
						'paypal_subscription_id' => $paypal_subscription_id,
						'error'                  => $remote->get_error_message(),
					),
					JSON_PRETTY_PRINT
				)
			);
			return false;
		}

		$awaiting_payment = get_user_meta( $membership_subscription['user_id'], self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id, true );
		if ( ! $awaiting_payment && $this->count_completed_cycles( $remote ) < $this->renewal_min_completed_cycles( $remote ) ) {
			return true;
		}

		if ( ! empty( $remote['billing_info']['next_billing_time'] ) ) {
			$paypal_next = gmdate( 'Y-m-d H:i:s', strtotime( $remote['billing_info']['next_billing_time'] ) );
		} else {
			// Extend access by plan duration on final fixed cycles or when future recurring billing is cancelled.
			$membership_data  = $this->membership_repository->get_single_membership_by_ID( $membership_subscription['item_id'] );
			$membership_metas = ! empty( $membership_data['meta_value'] ) ? json_decode( $membership_data['meta_value'], true ) : array();
			$duration_val     = absint( $membership_metas['subscription']['value'] ?? 1 );
			$duration_unit    = sanitize_text_field( $membership_metas['subscription']['duration'] ?? 'month' );
			// Anchored to PayPal's own last-payment time, not the mutable local expiry_date this function writes, so a replay computes the same date instead of stacking another period on top.
			$last_payment_time = $remote['billing_info']['last_payment']['time'] ?? '';
			$base_timestamp    = ! empty( $last_payment_time ) ? strtotime( $last_payment_time ) : time();

			$paypal_next = gmdate( 'Y-m-d H:i:s', strtotime( "+{$duration_val} {$duration_unit}", $base_timestamp ) );
		}

		$local_expiry = (string) ( $membership_subscription['expiry_date'] ?? '' );
		$expiry_date  = $this->later_date( $local_expiry, $paypal_next );
		$next_billing = ! empty( $remote['billing_info']['next_billing_time'] )
			? $this->later_date( (string) ( $membership_subscription['next_billing_date'] ?? '' ), $paypal_next )
			: (string) ( $membership_subscription['next_billing_date'] ?? '' );
		$table        = TableList::subscriptions_table();

		// Only flip status to active when PayPal reports a paid-up subscription and the computed expiry is genuinely in the future.
		$should_activate   = $this->is_usable_paypal_subscription( $remote ) && strtotime( $expiry_date ) > time();
		$status_assign_sql = $should_activate ? "status = 'active', " : '';

		// Conditional on status and subscription_id, since either could have changed while PayPal was being asked.
		$update_result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET {$status_assign_sql}expiry_date = %s, next_billing_date = %s WHERE ID = %d AND status <> 'canceled' AND subscription_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$expiry_date,
				$next_billing,
				$membership_subscription['ID'],
				$paypal_subscription_id
			)
		);

		if ( 0 === $update_result ) {
			// Zero also means "already up to date"; only a row that is still active has its payment settled.
			$current = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $membership_subscription['ID'] );
			if ( $awaiting_payment && $should_activate && 'active' === ( $current['status'] ?? '' ) && ( $current['subscription_id'] ?? '' ) === $paypal_subscription_id ) {
				delete_user_meta( $membership_subscription['user_id'], self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id );
			}
			return true;
		}

		if ( false === $update_result ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'[Subscription sync] Local subscription update failed.' . "\n" . wp_json_encode(
					array(
						'subscription_id'        => $membership_subscription['ID'],
						'paypal_subscription_id' => $paypal_subscription_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			return false;
		}
		if ( $awaiting_payment && $should_activate ) {
			delete_user_meta( $membership_subscription['user_id'], self::AWAITING_PAYMENT_META_PREFIX . $paypal_subscription_id );
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			'[Subscription sync] Local subscription synced from PayPal.' . "\n" . wp_json_encode(
				array(
					'subscription_id'        => $membership_subscription['ID'],
					'paypal_subscription_id' => $paypal_subscription_id,
					'status_from'            => $membership_subscription['status'] ?? '',
					'expiry_from'            => $local_expiry,
					'expiry_to'              => $expiry_date,
					'next_billing_date'      => $next_billing,
				),
				JSON_PRETTY_PRINT
			),
			'success'
		);

		return true;
	}

	/**
	 * Return whichever of two `Y-m-d H:i:s` dates is later; an empty or zero local date loses.
	 *
	 * @param string $local_date  Date currently stored on the subscription row.
	 * @param string $remote_date Date derived from PayPal.
	 *
	 * @return string
	 */
	private function later_date( $local_date, $remote_date ) {
		return strtotime( $local_date ) > strtotime( $remote_date ) ? $local_date : $remote_date;
	}

	/**
	 * Completed cycles after which a sale is a renewal: one fewer when checkout charged nothing (billing started later).
	 *
	 * @param array $remote PayPal subscription resource (GET /v1/billing/subscriptions/{id}).
	 *
	 * @return int
	 */
	private function renewal_min_completed_cycles( $remote ) {
		$created             = strtotime( (string) ( $remote['create_time'] ?? '' ) );
		$started             = strtotime( (string) ( $remote['start_time'] ?? '' ) );
		$charged_at_checkout = ! $created || ! $started || $started - $created <= self::DEFERRED_START_THRESHOLD;

		return $charged_at_checkout ? self::RENEWAL_MIN_COMPLETED_CYCLES : self::RENEWAL_MIN_COMPLETED_CYCLES - 1;
	}

	/**
	 * Number of billing cycles PayPal has completed for a subscription, trial cycles included.
	 *
	 * @param array $remote PayPal subscription resource (GET /v1/billing/subscriptions/{id}).
	 *
	 * @return int
	 */
	private function count_completed_cycles( $remote ) {
		$executions = $remote['billing_info']['cycle_executions'] ?? array();

		return (int) array_sum( array_column( is_array( $executions ) ? $executions : array(), 'cycles_completed' ) );
	}

	/**
	 * Start of a missed-payment backfill window: the last sync time minus an overlap, at most 30 days back.
	 *
	 * @param int $last_synced Last successful sync timestamp (0 when never synced).
	 * @param int $now         Current timestamp.
	 *
	 * @return int
	 */
	private function backfill_window_start( $last_synced, $now ) {
		$from = ! empty( $last_synced ) ? (int) $last_synced - self::BACKFILL_WINDOW_OVERLAP : $now - DAY_IN_SECONDS;

		return max( $now - ( 30 * DAY_IN_SECONDS ), $from );
	}

	/**
	 * Whether a missed-payment backfill in this request failed to fetch from PayPal or to save a result.
	 *
	 * The scheduler keeps the last sync time when this is true, so the window is searched again next run.
	 *
	 * @return bool
	 */
	public function has_backfill_failure() {
		return $this->backfill_failed;
	}

	/**
	 * Whether a backfill's repository write succeeded; a failed one marks the run failed so its sync window is kept.
	 *
	 * @param int|false $result Return value of a repository update().
	 *
	 * @return bool
	 */
	private function backfill_write_succeeded( $result ) {
		if ( false === $result ) {
			$this->backfill_failed = true;
		}

		return false !== $result;
	}

	/**
	 * Parse custom id format: membership-member_id-current_membership_id-subscription_id-order_id
	 *
	 * @param string $custom_id
	 *
	 * @return array
	 */
	private function parse_custom_id( $custom_id ) {
		$parts = explode( '-', (string) $custom_id );

		return array(
			'membership'            => isset( $parts[0] ) ? $parts[0] : '',
			'member_id'             => isset( $parts[1] ) ? $parts[1] : '',
			'current_membership_id' => isset( $parts[2] ) ? $parts[2] : '',
			'subscription_id'       => isset( $parts[3] ) ? $parts[3] : '',
			'order_id'              => isset( $parts[4] ) ? $parts[4] : '',
		);
	}

	/**
	 * Validate setup.
	 *
	 * Returns true when setup is incomplete, keeping old behavior.
	 *
	 * @param string $membership_type
	 *
	 * @return bool
	 */
	public function validate_setup( $membership_type ) {
		$paypal_enabled        = get_option( 'user_registration_paypal_enabled', '' );
		$is_old_paypal_install = ur_is_paypal_old_installation();
		$has_user_changed      = ur_string_to_bool( get_option( 'urm_paypal_updated_connection_status', false ) );
		$is_paypal_enabled     = ( $paypal_enabled ) ? $paypal_enabled : ( $has_user_changed ? $paypal_enabled : $is_old_paypal_install );

		if ( ! $is_paypal_enabled ) {
			return true;
		}

		$mode_key = $this->get_paypal_mode_key();

		$required = array(
			'client_id'     => get_option( sprintf( 'user_registration_global_paypal_%s_client_id', $mode_key ), get_option( 'user_registration_global_paypal_client_id', '' ) ),
			'client_secret' => get_option( sprintf( 'user_registration_global_paypal_%s_client_secret', $mode_key ), get_option( 'user_registration_global_paypal_client_secret', '' ) ),
		);

		// Keep compatibility with old one-time standard/email validation if needed by your UI.
		if ( 'subscription' !== $membership_type ) {
			$required['email'] = get_option(
				sprintf( 'user_registration_global_paypal_%s_email_address', $mode_key ),
				get_option( 'user_registration_global_paypal_email_address', '' )
			);
		}

		foreach ( $required as $value ) {
			if ( empty( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cancel subscription using REST API.
	 *
	 * @param array $order
	 * @param array $subscription
	 *
	 * @return array
	 */
	public function cancel_subscription( $order, $subscription, $force_cancel = false ) {
		if ( ! empty( $subscription['user_id'] ) && $this->is_replaced_subscription( $subscription['user_id'], $subscription['subscription_id'] ?? '' ) ) {
			return array( 'status' => true );
		}

		// A member who paid one time has no subscription at PayPal, so there is nothing to cancel there.
		if ( empty( $subscription['subscription_id'] ) ) {
			return array( 'status' => true );
		}

		$paypal_options = $this->get_paypal_rest_credentials();

		if ( $force_cancel ) {
			$response = $this->cancel_paypal_subscription(
				$subscription['subscription_id'],
				array(
					'reason' => 'Membership upgrade',
				),
				$paypal_options
			);
		} else {
			$response = $this->suspend_paypal_subscription(
				$subscription['subscription_id'],
				array(
					'reason' => 'User initiated cancellation',
				),
				$paypal_options
			);
		}

		if ( is_wp_error( $response ) ) {
			PaymentGatewayLogging::log_transaction_failure(
				'paypal',
				sprintf(
					'Subscription cancellation failed from PayPal for subscription %s.',
					$subscription['subscription_id']
				) . "\n" . wp_json_encode(
					array(
						'event_type'      => 'cancellation_failed',
						'message'         => $response->get_error_message(),
						'subscription_id' => $subscription['subscription_id'],
					),
					JSON_PRETTY_PRINT
				)
			);

			return array(
				'status'  => false,
				'message' => $response->get_error_message(),
			);
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'Subscription successfully cancelled from PayPal for subscription ***%s***.',
				$subscription['subscription_id']
			) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'cancellation_success',
					'subscription_id' => $subscription['subscription_id'],
				),
				JSON_PRETTY_PRINT
			),
			'success'
		);

		return array(
			'status' => true,
		);
	}

	/**
	 * Reactivate subscription using REST API.
	 *
	 * @param string $subscription_id
	 *
	 * @return array
	 */
	public function reactivate_subscription( $subscription_id ) {
		if ( 'automatic' !== get_option( 'user_registration_renewal_behaviour', 'automatic' ) ) {
			return array(
				'status'  => false,
				'message' => esc_html__( 'Automatic billing is turned off. Renew the membership from My Account instead.', 'user-registration' ),
			);
		}

		$paypal_options = $this->get_paypal_rest_credentials();

		$response = $this->activate_paypal_subscription(
			$subscription_id,
			array(
				'reason' => 'User initiated reactivation',
			),
			$paypal_options
		);

		if ( is_wp_error( $response ) ) {
			PaymentGatewayLogging::log_transaction_failure(
				'paypal',
				sprintf(
					'Subscription reactivation failed from PayPal for subscription %s.',
					$subscription_id
				) . "\n" . wp_json_encode(
					array(
						'event_type'      => 'reactivation_failed',
						'message'         => $response->get_error_message(),
						'subscription_id' => $subscription_id,
					),
					JSON_PRETTY_PRINT
				)
			);

			return array(
				'status'  => false,
				'message' => $response->get_error_message(),
			);
		}

		PaymentGatewayLogging::log_subscription_reactivation(
			'paypal',
			sprintf(
				'Subscription successfully reactivated from PayPal for subscription ***%s***.',
				$subscription_id
			) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'reactivation_success',
					'subscription_id' => $subscription_id,
				),
				JSON_PRETTY_PRINT
			)
		);

		return array(
			'status' => true,
		);
	}

	/**
	 * Retry subscription by reactivating suspended/cancelled subscription when possible.
	 *
	 * @param array $subscription
	 *
	 * @return array
	 */
	public function retry_subscription( $subscription ) {
		$response = array(
			'status'  => false,
			'message' => '',
		);

		$paypal_sub_id = isset( $subscription['sub_id'] ) ? $subscription['sub_id'] : ( isset( $subscription['subscription_id'] ) ? $subscription['subscription_id'] : '' );
		if ( empty( $paypal_sub_id ) ) {
			$response['message'] = __( 'Subscription ID not found', 'user-registration' );
			return $response;
		}

		$paypal_options      = $this->get_paypal_rest_credentials();
		$subscription_lookup = $this->get_paypal_subscription( $paypal_sub_id, $paypal_options );

		if ( is_wp_error( $subscription_lookup ) ) {
			$response['message'] = $subscription_lookup->get_error_message();
			return $response;
		}

		$paypal_status = strtoupper( isset( $subscription_lookup['status'] ) ? $subscription_lookup['status'] : '' );

		if ( in_array( $paypal_status, array( 'SUSPENDED', 'CANCELLED' ), true ) ) {
			$reactivate = $this->activate_paypal_subscription(
				$paypal_sub_id,
				array(
					'reason' => 'Payment retry - system initiated reactivation',
				),
				$paypal_options
			);

			if ( is_wp_error( $reactivate ) ) {
				$response['message'] = $reactivate->get_error_message();
				return $response;
			}

			$response['status']  = true;
			$response['message'] = __( 'Subscription payment retried and reactivated successfully', 'user-registration' );
			return $response;
		}

		if ( 'ACTIVE' === $paypal_status ) {
			$response['status']  = true;
			$response['message'] = __( 'Subscription is already active', 'user-registration' );
			return $response;
		}

		$response['message'] = sprintf(
			__( 'Subscription status is %s and cannot be retried', 'user-registration' ),
			$paypal_status
		);

		return $response;
	}

	/**
	 * Old IPN validation is not used for REST.
	 * Keep method for compatibility with existing callers.
	 *
	 * @param string $payment_mode
	 *
	 * @return bool
	 */
	public function validate_ipn( $payment_mode ) {
		// REST should use webhook verification instead of IPN.
		// Returning false prevents accidental IPN usage in new flow.
		PaymentGatewayLogging::log_general(
			'paypal',
			sprintf(
				'validate_ipn called on NewPaypalService; REST flow should use webhooks instead. Payment mode: %s.',
				$payment_mode
			) . "\n" . wp_json_encode(
				array(
					'event_type'   => 'compatibility_notice',
					'payment_mode' => $payment_mode,
				),
				JSON_PRETTY_PRINT
			),
			'info'
		);

		return false;
	}

	/**
	 * Optional compatibility method. If something still calls old IPN handler, use legacy service.
	 *
	 * @param array $data
	 *
	 * @return void
	 * @throws Exception
	 */
	public function handle_membership_paypal_ipn( $data ) {
		// REST should use webhooks, but delegate for compatibility where old listener still exists.
		$this->legacy_service->handle_membership_paypal_ipn( $data );
	}

	/**
	 * Get PayPal mode.
	 *
	 * @return string
	 */
	private function get_paypal_mode() {
		return get_option( 'user_registration_global_paypal_mode', 'test' ) === 'test' ? 'test' : 'production';
	}

	/**
	 * Get the option key segment for the current PayPal mode.
	 * Options are stored under _live_ / _test_ keys, but the mode value is 'production' / 'test'.
	 *
	 * @return string 'live' or 'test'
	 */
	private function get_paypal_mode_key() {
		return 'production' === $this->get_paypal_mode() ? 'live' : 'test';
	}

	/**
	 * Get PayPal REST credentials.
	 *
	 * @return array
	 */
	private function get_paypal_rest_credentials() {
		$mode     = $this->get_paypal_mode();
		$mode_key = $this->get_paypal_mode_key();

		return array(
			'mode'       => $mode,
			'client_id'  => get_option( sprintf( 'user_registration_global_paypal_%s_client_id', $mode_key ), get_option( 'user_registration_global_paypal_client_id', '' ) ),
			'secret_key' => get_option( sprintf( 'user_registration_global_paypal_%s_client_secret', $mode_key ), get_option( 'user_registration_global_paypal_client_secret', '' ) ),
			'email'      => get_option( sprintf( 'user_registration_global_paypal_%s_email_address', $mode_key ), get_option( 'user_registration_global_paypal_email_address', '' ) ),
		);
	}

	/**
	 * Get PayPal API base URL.
	 *
	 * @param string $mode
	 *
	 * @return string
	 */
	private function get_paypal_api_base_url( $mode ) {
		return 'production' === $mode
			? 'https://api-m.paypal.com'
			: 'https://api-m.sandbox.paypal.com';
	}

	/**
	 * Get OAuth access token.
	 *
	 * @param array $paypal_options
	 *
	 * @return string|WP_Error
	 */
	private function get_paypal_access_token( $paypal_options ) {
		$client_id  = trim( (string) ( isset( $paypal_options['client_id'] ) ? $paypal_options['client_id'] : '' ) );
		$secret_key = trim( (string) ( isset( $paypal_options['secret_key'] ) ? $paypal_options['secret_key'] : '' ) );
		$mode       = isset( $paypal_options['mode'] ) ? $paypal_options['mode'] : 'test';

		if ( '' === $client_id || '' === $secret_key ) {
			return new WP_Error(
				'paypal_missing_credentials',
				__( 'PayPal client ID or secret key is missing.', 'user-registration' )
			);
		}

		$cache_key = md5( $mode . '|' . $client_id . '|' . $secret_key );
		if ( isset( $this->access_tokens[ $cache_key ] ) ) {
			return $this->access_tokens[ $cache_key ];
		}

		$response = wp_remote_post(
			$this->get_paypal_api_base_url( $mode ) . '/v1/oauth2/token',
			array(
				'timeout' => 45,
				'headers' => array(
					'Accept'          => 'application/json',
					'Accept-Language' => 'en_US',
					'Authorization'   => 'Basic ' . base64_encode( $client_id . ':' . $secret_key ),
					'Content-Type'    => 'application/x-www-form-urlencoded',
				),
				'body'    => array(
					'grant_type' => 'client_credentials',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 || empty( $body['access_token'] ) ) {
			return new WP_Error(
				'paypal_access_token_failed',
				isset( $body['error_description'] ) ? $body['error_description'] : __( 'Unable to retrieve PayPal access token.', 'user-registration' ),
				$body
			);
		}

		$this->access_tokens[ $cache_key ] = $body['access_token'];

		return $body['access_token'];
	}

	/**
	 * Generic REST request helper.
	 *
	 * @param string     $method
	 * @param string     $path
	 * @param array|null $payload
	 * @param array      $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function paypal_rest_request( $method, $path, $payload, $paypal_options ) {
		$access_token = $this->get_paypal_access_token( $paypal_options );
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$args = array(
			'timeout' => 45,
			'method'  => strtoupper( $method ),
			'headers' => array(
				'Authorization'     => 'Bearer ' . $access_token,
				'Content-Type'      => 'application/json',
				'Accept'            => 'application/json',
				'PayPal-Request-Id' => wp_generate_uuid4(),
			),
		);

		if ( null !== $payload ) {
			$args['body'] = wp_json_encode( $payload );
		}

		$response = wp_remote_request(
			$this->get_paypal_api_base_url( isset( $paypal_options['mode'] ) ? $paypal_options['mode'] : 'test' ) . $path,
			$args
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$parsed = ! empty( $body ) ? json_decode( $body, true ) : array();

		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'paypal_rest_request_failed',
				isset( $parsed['message'] ) ? $parsed['message'] : __( 'PayPal API request failed.', 'user-registration' ),
				array(
					'status' => $status,
					'body'   => $parsed,
				)
			);
		}

		return is_array( $parsed ) ? $parsed : array( 'status' => $status );
	}

	/**
	 * Create order.
	 *
	 * @param array $payload
	 * @param array $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function create_paypal_rest_order( $payload, $paypal_options ) {
		return $this->paypal_rest_request( 'POST', '/v2/checkout/orders', $payload, $paypal_options );
	}

	/**
	 * Capture order.
	 *
	 * @param string $order_id
	 * @param array  $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function capture_paypal_order( $order_id, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v2/checkout/orders/' . rawurlencode( $order_id ) . '/capture',
			null,
			$paypal_options
		);
	}

	/**
	 * Create subscription.
	 *
	 * @param array $payload
	 * @param array $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function create_paypal_subscription( $payload, $paypal_options ) {
		return $this->paypal_rest_request( 'POST', '/v1/billing/subscriptions', $payload, $paypal_options );
	}

	/**
	 * Get subscription details.
	 *
	 * @param string $subscription_id
	 * @param array  $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function get_paypal_subscription( $subscription_id, $paypal_options ) {
		return $this->paypal_rest_request(
			'GET',
			'/v1/billing/subscriptions/' . rawurlencode( $subscription_id ),
			null,
			$paypal_options
		);
	}

	/**
	 * Fetch transaction list for a PayPal subscription, back to before any checkout that is still waited for.
	 *
	 * @param string $subscription_id
	 * @param array  $paypal_options
	 * @param int    $checkout_age    Seconds since the checkout started, for one older than the waiting period.
	 *
	 * @return array|WP_Error
	 */
	private function get_paypal_subscription_transactions( $subscription_id, $paypal_options, $checkout_age = 0 ) {
		$start_time = gmdate( 'Y-m-d\TH:i:s\Z', time() - max( self::APPROVED_CHECKOUT_WINDOW, $checkout_age ) - DAY_IN_SECONDS );
		$end_time   = gmdate( 'Y-m-d\TH:i:s\Z' );

		return $this->paypal_rest_request(
			'GET',
			'/v1/billing/subscriptions/' . rawurlencode( $subscription_id ) . '/transactions?start_time=' . $start_time . '&end_time=' . $end_time,
			null,
			$paypal_options
		);
	}

	/**
	 * Revise subscription.
	 *
	 * @param string $paypal_subscription_id
	 * @param array  $payload
	 * @param array  $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function revise_paypal_subscription( $paypal_subscription_id, $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode( $paypal_subscription_id ) . '/revise',
			$payload,
			$paypal_options
		);
	}

	/**
	 * Suspend subscription.
	 *
	 * @param string $subscription_id
	 * @param array  $payload
	 * @param array  $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function suspend_paypal_subscription( $subscription_id, $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode( $subscription_id ) . '/suspend',
			$payload,
			$paypal_options
		);
	}

	/**
	 * Stop the automatic subscription a manual renewal replaced.
	 *
	 * @param int   $member_id           Member ID.
	 * @param array $member_subscription Local subscription row.
	 */
	private function cancel_replaced_subscription( $member_id, $member_subscription ) {
		$paypal_id = (string) ( $member_subscription['subscription_id'] ?? '' );
		if ( 0 !== strpos( $paypal_id, 'I-' ) || $this->is_replaced_subscription( $member_id, $paypal_id ) ) {
			return;
		}

		// Recorded first, because PayPal can send the cancelled event before this request returns.
		add_user_meta( $member_id, 'urm_paypal_replaced_subscription_id', $paypal_id );

		$response = $this->cancel_paypal_subscription(
			$paypal_id,
			array( 'reason' => 'Membership renewed manually' ),
			$this->get_paypal_rest_credentials()
		);

		if ( is_wp_error( $response ) ) {
			delete_user_meta( $member_id, 'urm_paypal_replaced_subscription_id', $paypal_id );
			PaymentGatewayLogging::log_error(
				'paypal',
				sprintf( '[Member ID #%1$s] Could not cancel PayPal subscription %2$s after a manual renewal. Cancel it in PayPal if it is still active. %3$s', $member_id, $paypal_id, $response->get_error_message() )
			);
		}
	}

	/**
	 * Move the billing dates forward when the webhook, not the buyer's return, completed a renewal.
	 *
	 * @param array $member_subscription Subscription row.
	 * @return void
	 */
	private function apply_webhook_renewal( $member_subscription ) {
		$member_id = absint( $member_subscription['user_id'] ?? 0 );
		$renewals  = urm_get_membership_process( $member_id )['renew'] ?? array();
		if ( ! in_array( absint( $member_subscription['item_id'] ?? 0 ), array_map( 'absint', $renewals ), true ) ) {
			return;
		}

		$membership = $this->membership_repository->get_single_membership_by_ID( $member_subscription['item_id'] );
		( new SubscriptionService() )->update_subscription_data_for_renewal( $member_subscription, json_decode( wp_unslash( $membership['meta_value'] ), true ) );
		$this->cancel_replaced_subscription( $member_id, $member_subscription );
	}

	/**
	 * Whether this PayPal subscription was cancelled because the member renewed manually.
	 *
	 * @param int    $member_id Member ID.
	 * @param string $paypal_id PayPal subscription ID.
	 * @return bool
	 */
	private function is_replaced_subscription( $member_id, $paypal_id ) {
		return in_array( (string) $paypal_id, get_user_meta( $member_id, 'urm_paypal_replaced_subscription_id' ), true );
	}

	private function cancel_paypal_subscription( $subscription_id, $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode( $subscription_id ) . '/cancel',
			$payload,
			$paypal_options
		);
	}

	public function cancel_suspended_subscription( $subscription_id ) {
		$paypal_options = $this->get_paypal_rest_credentials();
		return $this->cancel_paypal_subscription(
			$subscription_id,
			array( 'reason' => 'Subscription period ended' ),
			$paypal_options
		);
	}

	/**
	 * Whether a PayPal subscription is live and ACTIVE — used to confirm a scheduled downgrade was actually
	 * approved before the daily cron cancels the old subscription and switches the row to it.
	 *
	 * @param string $subscription_id PayPal subscription ID.
	 * @return bool
	 */
	public function is_paypal_subscription_active( $subscription_id ) {
		$details = $this->get_paypal_subscription( $subscription_id, $this->get_paypal_rest_credentials() );
		return ! is_wp_error( $details ) && $this->is_usable_paypal_subscription( $details );
	}

	/**
	 * Whether PayPal subscription details are good enough to switch a member to it.
	 *
	 * A one-cycle subscription reports EXPIRED once its only charge is taken.
	 *
	 * @param array $details PayPal subscription details.
	 * @return bool
	 */
	public function is_usable_paypal_subscription( $details ) {
		$status = strtoupper( $details['status'] ?? '' );
		return 'ACTIVE' === $status
			|| ( 'EXPIRED' === $status && (float) ( $details['billing_info']['last_payment']['amount']['value'] ?? 0 ) > 0 );
	}

	/**
	 * Read gateway billing evidence before granting a scheduled replacement period.
	 *
	 * @param string $subscription_id PayPal subscription ID.
	 * @return array|WP_Error PayPal details or a retryable lookup error.
	 */
	public function get_scheduled_subscription_details( $subscription_id ) {
		return $this->get_paypal_subscription( $subscription_id, $this->get_paypal_rest_credentials() );
	}

	/**
	 * Recognize only the outgoing cancellation for a still-approved, bounded switch.
	 * Keep this receipt until switching so duplicate webhook/backfill delivery is safe.
	 *
	 * @param int    $member_id Member ID.
	 * @param int    $row_id Local subscription ID.
	 * @param string $paypal_id Outgoing PayPal ID.
	 * @return bool|WP_Error Whether cancellation is expected, or verification failed.
	 */
	private function is_expected_scheduled_cancellation( $member_id, $row_id, $paypal_id ) {
		$expected = get_user_meta( $member_id, self::EXPECTED_CANCEL_META_PREFIX . $paypal_id, true );
		$next     = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
		if ( ! is_array( $expected )
			|| empty( $expected['order_id'] )
			|| (int) ( $next['order_id'] ?? 0 ) !== (int) $expected['order_id']
			|| (int) ( $next['subscription_id'] ?? 0 ) !== (int) $row_id
			|| (int) ( $expected['expires_at'] ?? 0 ) < time()
		) {
			return false;
		}
		$checkout = $this->orders_repository->retrieve( $expected['order_id'] );
		$marker   = $this->get_scheduled_replacement_id( $checkout, $member_id, $row_id );
		if ( '' === $marker || ( $expected['replacement_id'] ?? '' ) !== $marker ) {
			return false;
		}
		// A paid one-time plan has no PayPal subscription left to confirm.
		if ( 'paid' === ( $checkout['order_type'] ?? '' ) ) {
			return true;
		}
		$replacement = $this->get_scheduled_subscription_details( $marker );
		if ( is_wp_error( $replacement ) ) {
			return $replacement;
		}
		if ( empty( $replacement['status'] ) ) {
			return new WP_Error( 'paypal_missing_status', 'PayPal replacement status could not be verified.' );
		}
		return 'ACTIVE' === strtoupper( $replacement['status'] );
	}

	/**
	 * PayPal reference of what replaces the plan in a scheduled change, empty while there is none.
	 *
	 * A subscription plan is replaced by the PayPal subscription created for it, a one-time plan by its paid PayPal order.
	 *
	 * @since x.x.x
	 *
	 * @param array $checkout  Local order of the scheduled change.
	 * @param int   $member_id Member ID.
	 * @param int   $row_id    Local subscription ID.
	 *
	 * @return string
	 */
	private function get_scheduled_replacement_id( $checkout, $member_id, $row_id ) {
		if ( 'paid' !== ( $checkout['order_type'] ?? '' ) ) {
			return (string) get_user_meta( $member_id, self::SCHEDULED_SUBSCRIPTION_META_PREFIX . $row_id, true );
		}

		$status = $checkout['status'] ?? '';
		// A captured order still pending counts, unless that capture has since been refunded or held for review.
		$is_paid = 'completed' === $status
			|| ( 'pending' === $status
				&& '' !== $this->get_order_checkout_meta( $checkout['ID'], self::SCHEDULED_CAPTURE_META )
				&& '' === $this->get_order_checkout_meta( $checkout['ID'], self::CAPTURE_REVIEW_META ) );

		return $is_paid ? $this->get_order_checkout_meta( $checkout['ID'], 'urm_paypal_order_id' ) : '';
	}

	/** Show actionable cancellation failures to site administrators. */
	public static function user_registration_scheduled_cancellation_notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( 'manage_options' ) || ! $screen || false === strpos( $screen->id, 'user-registration' ) ) {
			return;
		}
		$members = get_users(
			array(
				'number'     => 5,
				'fields'     => 'ID',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded admin-only lookup for actionable payment failures.
					array(
						'key'         => 'urm_paypal_scheduled_cancel_error_',
						'compare_key' => 'LIKE',
						'compare'     => 'EXISTS',
					),
				),
			)
		);
		foreach ( $members as $member_id ) {
			echo '<div class="notice notice-error"><p>';
			printf(
				/* translators: %d: member ID. */
				esc_html__( 'PayPal could not stop the outgoing subscription for member #%d during a scheduled plan change. Both subscriptions may bill. Check the PayPal payment logs and cancel the outgoing agreement in PayPal if necessary; the site will retry the switch.', 'user-registration' ),
				absint( $member_id )
			);
			echo '</p></div>';
		}
	}

	/**
	 * Stop outgoing billing only after the exact scheduled replacement is approved.
	 *
	 * Shared by redirect, ACTIVATED webhook and cron. API errors never prove that
	 * billing stopped. The local paid period and scheduled data remain untouched.
	 *
	 * @param int $member_id Member ID.
	 * @param int $subscription_id Local subscription row ID.
	 * @return bool Whether outgoing billing is confirmed stopped.
	 */
	public function cancel_scheduled_subscription_on_approval( $member_id, $subscription_id ) {
		$lock_name = 'urm_paypal_scheduled_cancel_' . absint( $subscription_id );
		$lock      = $this->subscription_repository->acquire_lock( $lock_name, self::SUBSCRIPTION_WEBHOOK_LOCK_TIMEOUT );
		if ( false === $lock ) {
			return false;
		}
		try {
			$next     = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
			$old      = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
			$order    = json_decode( get_user_meta( $member_id, 'urm_previous_order_data', true ), true );
			$row      = $this->subscription_repository->retrieve( $subscription_id );
			$checkout = $this->orders_repository->retrieve( $next['order_id'] ?? 0 );
			$marker   = $this->get_scheduled_replacement_id( $checkout, $member_id, $subscription_id );
			if ( '' === $marker || empty( $next['delayed_until'] ) || empty( $checkout )
				|| (int) ( $row['user_id'] ?? 0 ) !== (int) $member_id
				|| (int) ( $next['subscription_id'] ?? 0 ) !== (int) $subscription_id
				|| (int) ( $checkout['subscription_id'] ?? 0 ) !== (int) $subscription_id
				|| (int) ( $checkout['user_id'] ?? 0 ) !== (int) $member_id
				|| (int) ( $checkout['item_id'] ?? 0 ) !== (int) ( $next['membership'] ?? 0 )
				|| 'paypal' !== ( $checkout['payment_method'] ?? '' )
				|| ( 'paid' !== ( $checkout['order_type'] ?? '' ) && ! $this->is_paypal_subscription_active( $marker ) )
			) {
				return false;
			}
			if ( empty( $old['subscription_id'] ) ) {
				return true; // A previous free/manual plan has no gateway agreement to stop.
			}
			if ( $marker === $old['subscription_id'] || (string) ( $row['subscription_id'] ?? '' ) !== (string) $old['subscription_id'] ) {
				return false;
			}
			// The newest order need not be the one that bills this subscription.
			$order = $this->get_gateway_order( $old, $this->get_replaced_order( $old, $order ) );
			if ( 'paypal' !== ( $order['payment_method'] ?? '' ) ) {
				$result = ( new SubscriptionService() )->cancel_subscription( $order, $old, true );
				return ! empty( $result['status'] );
			}
			$options = $this->get_paypal_rest_credentials();
			$details = $this->get_paypal_subscription( $old['subscription_id'], $options );
			// The check before payment counts "not found" as stopped, so this has to as well.
			if ( is_wp_error( $details ) && 0 === strpos( $old['subscription_id'], 'I-' ) && \WP_Http::NOT_FOUND === ( $details->get_error_data()['status'] ?? 0 ) ) {
				return true;
			}
			if ( is_wp_error( $details ) || empty( $details['status'] ) ) {
				return false;
			}
			if ( in_array( strtoupper( $details['status'] ), array( 'CANCELLED', 'EXPIRED' ), true ) ) {
				return true;
			}
			$key      = self::EXPECTED_CANCEL_META_PREFIX . $old['subscription_id'];
			$expected = array(
				'replacement_id' => $marker,
				'order_id'       => (int) $next['order_id'],
				'expires_at'     => strtotime( $next['delayed_until'] ) + DAY_IN_SECONDS,
			);
			// Persist before calling PayPal: its webhook may arrive before the HTTP response.
			update_user_meta( $member_id, $key, $expected );
			if ( get_user_meta( $member_id, $key, true ) !== $expected ) {
				return false;
			}
			$result = $this->cancel_subscription( $order, $old, true );
			if ( ! empty( $result['status'] ) ) {
				delete_user_meta( $member_id, 'urm_paypal_scheduled_cancel_error_' . $subscription_id );
				return true;
			}
			// A timeout may follow a successful cancel; verify explicitly before retrying.
			$details = $this->get_paypal_subscription( $old['subscription_id'], $options );
			if ( ! is_wp_error( $details ) && in_array( strtoupper( $details['status'] ?? '' ), array( 'CANCELLED', 'EXPIRED' ), true ) ) {
				delete_user_meta( $member_id, 'urm_paypal_scheduled_cancel_error_' . $subscription_id );
				return true;
			}
			delete_user_meta( $member_id, $key );
			update_user_meta( $member_id, 'urm_paypal_scheduled_cancel_error_' . $subscription_id, $old['subscription_id'] );
			PaymentGatewayLogging::log_error( 'paypal', sprintf( 'Scheduled downgrade for member #%d needs attention: outgoing PayPal subscription %s could not be cancelled. Both subscriptions may bill; the switch will be retried.', $member_id, $old['subscription_id'] ) );
			return false;
		} finally {
			if ( true === $lock ) {
				$this->subscription_repository->release_lock( $lock_name );
			}
		}
	}

	/**
	 * Activate subscription.
	 *
	 * @param string $subscription_id
	 * @param array  $payload
	 * @param array  $paypal_options
	 *
	 * @return array|WP_Error
	 */
	private function activate_paypal_subscription( $subscription_id, $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/billing/subscriptions/' . rawurlencode( $subscription_id ) . '/activate',
			$payload,
			$paypal_options
		);
	}

	/**
	 * Check whether a PayPal resource (plan or product) still exists in the current account/mode.
	 *
	 * @param string $path          REST path, e.g. '/v1/billing/plans/{id}'.
	 * @param array  $paypal_options
	 * @return bool
	 */
	private function paypal_resource_exists( $path, $paypal_options ) {
		$response = $this->paypal_rest_request( 'GET', $path, null, $paypal_options );
		return ! is_wp_error( $response ) && ! empty( $response['id'] );
	}

	/**
	 * Get existing PayPal plan ID or create product + plan if missing.
	 *
	 * Subscription is created with plan_id, but plan needs product_id first.
	 *
	 * @param array $context
	 * @return string|WP_Error
	 */
	private function get_or_create_paypal_plan_id( $context ) {
		// 1. Runtime-provided plan id.
		$plan_id = isset( $context['data']['paypal_plan_id'] ) ? $context['data']['paypal_plan_id'] : '';
		if ( ! empty( $plan_id ) ) {
			return sanitize_text_field( $plan_id );
		}

		// 2. Cached membership-level plan id by config hash.
		$plan_cache_key = $this->build_paypal_plan_cache_key( $context );
		$plan_meta_key  = '_urm_paypal_plan_id_' . md5( $plan_cache_key );

		$cached_plan_id = get_post_meta( $context['membership'], $plan_meta_key, true );
		if ( ! empty( $cached_plan_id ) ) {
			// Verify the plan still exists in PayPal (handles sandbox resets and credential changes).
			if ( $this->paypal_resource_exists( '/v1/billing/plans/' . $cached_plan_id, $context['paypal_options'] ) ) {
				return sanitize_text_field( $cached_plan_id );
			}
			// Plan gone — clear plan and product caches so everything is rebuilt fresh.
			delete_post_meta( $context['membership'], $plan_meta_key );
			delete_post_meta( $context['membership'], '_urm_paypal_latest_plan_id' );
			delete_post_meta( $context['membership'], '_urm_paypal_product_id' );
		}

		// 3. Product is required before creating plan.
		$product_id = $this->get_or_create_paypal_product_id( $context );
		if ( is_wp_error( $product_id ) ) {
			return $product_id;
		}

		// 4. Create plan.
		$plan_payload  = $this->build_paypal_plan_payload( $context, $product_id );
		$plan_response = $this->create_paypal_plan( $plan_payload, $context['paypal_options'] );

		if ( is_wp_error( $plan_response ) ) {
			return $plan_response;
		}

		$plan_id = isset( $plan_response['id'] ) ? $plan_response['id'] : '';
		if ( empty( $plan_id ) ) {
			return new \WP_Error(
				'paypal_plan_create_failed',
				__( 'PayPal plan could not be created.', 'user-registration' )
			);
		}

		update_post_meta( $context['membership'], $plan_meta_key, sanitize_text_field( $plan_id ) );
		update_post_meta( $context['membership'], '_urm_paypal_latest_plan_id', sanitize_text_field( $plan_id ) );

		return sanitize_text_field( $plan_id );
	}

	/**
	 * Get or create PayPal product ID.
	 *
	 * @param array $context
	 * @return string|WP_Error
	 */
	private function get_or_create_paypal_product_id( $context ) {
		$product_id = get_post_meta( $context['membership'], '_urm_paypal_product_id', true );
		if ( ! empty( $product_id ) ) {
			// Verify the product still exists in PayPal (handles sandbox resets and credential changes).
			if ( $this->paypal_resource_exists( '/v1/catalogs/products/' . $product_id, $context['paypal_options'] ) ) {
				return sanitize_text_field( $product_id );
			}
			// Product gone — clear cache so a new one is created.
			delete_post_meta( $context['membership'], '_urm_paypal_product_id' );
		}

		$product_payload = array(
			'name'        => sanitize_text_field( isset( $context['membership_data']['post_title'] ) ? $context['membership_data']['post_title'] : 'Membership' ),
			'description' => sanitize_text_field( isset( $context['membership_data']['post_title'] ) ? $context['membership_data']['post_title'] : 'Membership subscription product' ),
			'type'        => 'SERVICE',
			'category'    => 'SOFTWARE',
		);

		$product_response = $this->create_paypal_product( $product_payload, $context['paypal_options'] );

		if ( is_wp_error( $product_response ) ) {
			return $product_response;
		}

		$product_id = isset( $product_response['id'] ) ? $product_response['id'] : '';
		if ( empty( $product_id ) ) {
			return new \WP_Error(
				'paypal_product_create_failed',
				__( 'PayPal product could not be created.', 'user-registration' )
			);
		}

		update_post_meta( $context['membership'], '_urm_paypal_product_id', sanitize_text_field( $product_id ) );

		return sanitize_text_field( $product_id );
	}

	/**
	 * Build PayPal plan payload from membership subscription data.
	 *
	 * @param array  $context
	 * @param string $product_id
	 * @return array
	 */
	private function build_paypal_plan_payload( $context, $product_id ) {
		$subscription_data = ! empty( $context['has_team'] )
		? array(
			'duration' => isset( $context['data']['team_data']['team_duration_period'] ) ? $context['data']['team_data']['team_duration_period'] : '',
			'value'    => isset( $context['data']['team_data']['team_duration_value'] ) ? $context['data']['team_data']['team_duration_value'] : 1,
		)
		: ( isset( $context['data']['subscription'] ) ? $context['data']['subscription'] : array() );

		$duration = strtoupper( substr( (string) ( isset( $subscription_data['duration'] ) ? $subscription_data['duration'] : '' ), 0, 1 ) );
		$value    = max( 1, (int) ( isset( $subscription_data['value'] ) ? $subscription_data['value'] : 1 ) );

		$interval_unit_map = array(
			'D' => 'DAY',
			'W' => 'WEEK',
			'M' => 'MONTH',
			'Y' => 'YEAR',
		);

		$interval_unit = isset( $interval_unit_map[ $duration ] ) ? $interval_unit_map[ $duration ] : 'MONTH';

		// Renew Manually: one REGULAR cycle then stop. Automatic: 0 = unlimited.
		$is_automatic          = ! empty( $context['is_automatic'] );
		$regular_total_cycles  = $is_automatic ? 0 : 1;
		$effective_first_price = ! empty( $context['tax_rate'] )
			? ( isset( $context['pre_tax_amount'] ) ? $context['pre_tax_amount'] : $context['regular_amount'] )
			: ( isset( $context['final_amount'] ) ? $context['final_amount'] : $context['regular_amount'] );

		// Manual + coupon/proration: bill once at the effective first-period price (no follow-on REGULAR).
		if ( ! $is_automatic && $this->has_priced_first_cycle( $context ) ) {
			$billing_cycles = array(
				array(
					'frequency'      => array(
						'interval_unit'  => $interval_unit,
						'interval_count' => $value,
					),
					'tenure_type'    => 'REGULAR',
					'sequence'       => 1,
					'total_cycles'   => 1,
					'pricing_scheme' => array(
						'fixed_price' => array(
							'currency_code' => $context['currency'],
							'value'         => $effective_first_price,
						),
					),
				),
			);
		} else {
			$billing_cycles = array(
				array(
					'frequency'      => array(
						'interval_unit'  => $interval_unit,
						'interval_count' => $value,
					),
					'tenure_type'    => 'REGULAR',
					'sequence'       => 1,
					'total_cycles'   => $regular_total_cycles,
					'pricing_scheme' => array(
						'fixed_price' => array(
							'currency_code' => $context['currency'],
							'value'         => $context['regular_amount'],
						),
					),
				),
			);
			// Coupon/proration upgrade needs a plan TRIAL cycle to override, since PayPal rejects overrides adding cycles the plan lacks.
			if ( $this->has_priced_first_cycle( $context ) ) {
				$billing_cycles = array(
					array(
						'frequency'      => array(
							'interval_unit'  => $interval_unit,
							'interval_count' => $value,
						),
						'tenure_type'    => 'TRIAL',
						'sequence'       => 1,
						'total_cycles'   => 1,
						'pricing_scheme' => array(
							'fixed_price' => array(
								'currency_code' => $context['currency'],
								'value'         => $context['regular_amount'],
							),
						),
					),
					array(
						'frequency'      => array(
							'interval_unit'  => $interval_unit,
							'interval_count' => $value,
						),
						'tenure_type'    => 'REGULAR',
						'sequence'       => 2,
						'total_cycles'   => $regular_total_cycles,
						'pricing_scheme' => array(
							'fixed_price' => array(
								'currency_code' => $context['currency'],
								'value'         => $context['regular_amount'],
							),
						),
					),
				);
			}
			// Simple trial support.
			if (
			! empty( $context['data']['trial_status'] ) &&
			'on' === $context['data']['trial_status'] &&
			! empty( $context['data']['trial_data'] )
			) {
				$trial_duration = strtoupper( substr( (string) ( isset( $context['data']['trial_data']['duration'] ) ? $context['data']['trial_data']['duration'] : '' ), 0, 1 ) );
				$trial_value    = max( 1, (int) ( isset( $context['data']['trial_data']['value'] ) ? $context['data']['trial_data']['value'] : 1 ) );
				$trial_unit     = isset( $interval_unit_map[ $trial_duration ] ) ? $interval_unit_map[ $trial_duration ] : 'MONTH';

				$billing_cycles = array(
					array(
						'frequency'    => array(
							'interval_unit'  => $trial_unit,
							'interval_count' => $trial_value,
						),
						'tenure_type'  => 'TRIAL',
						'sequence'     => 1,
						'total_cycles' => 1,
					),
					array(
						'frequency'      => array(
							'interval_unit'  => $interval_unit,
							'interval_count' => $value,
						),
						'tenure_type'    => 'REGULAR',
						'sequence'       => 2,
						'total_cycles'   => $regular_total_cycles,
						'pricing_scheme' => array(
							'fixed_price' => array(
								'currency_code' => $context['currency'],
								'value'         => $context['regular_amount'],
							),
						),
					),
				);
			}
		}

		$payload = array(
			'product_id'          => sanitize_text_field( $product_id ),
			'name'                => sanitize_text_field( isset( $context['membership_data']['post_title'] ) ? $context['membership_data']['post_title'] : 'Membership Plan' ),
			'description'         => sanitize_text_field( isset( $context['item_name'] ) ? $context['item_name'] : 'Membership subscription plan' ),
			'status'              => 'ACTIVE',
			'billing_cycles'      => $billing_cycles,
			'payment_preferences' => array(
				'auto_bill_outstanding'     => true,
				'setup_fee_failure_action'  => 'CONTINUE',
				'payment_failure_threshold' => 3,
			),
		);

		if ( ! empty( $context['team_quantity'] ) ) {
			$payload['quantity_supported'] = true;
		}

		if ( ! empty( $context['tax_rate'] ) && (float) $context['tax_rate'] > 0 ) {
			$payload['taxes'] = array(
				'percentage' => number_format( (float) $context['tax_rate'], 2, '.', '' ),
				'inclusive'  => false,
			);
		}

		return $payload;
	}

	/**
	 * Build a stable cache key for plan reuse.
	 *
	 * @param array $context
	 * @return string
	 */
	private function build_paypal_plan_cache_key( $context ) {
		$subscription_data = ! empty( $context['has_team'] )
		? array(
			'duration' => isset( $context['data']['team_data']['team_duration_period'] ) ? $context['data']['team_data']['team_duration_period'] : '',
			'value'    => isset( $context['data']['team_data']['team_duration_value'] ) ? $context['data']['team_data']['team_duration_value'] : 1,
		)
		: ( isset( $context['data']['subscription'] ) ? $context['data']['subscription'] : array() );

		return wp_json_encode(
			array(
				'membership_id'    => $context['membership'],
				'currency'         => $context['currency'],
				'amount'           => $context['regular_amount'],
				'duration'         => isset( $subscription_data['duration'] ) ? $subscription_data['duration'] : '',
				'value'            => isset( $subscription_data['value'] ) ? $subscription_data['value'] : 1,
				'team_quantity'    => isset( $context['team_quantity'] ) ? $context['team_quantity'] : '',
				'trial_status'     => isset( $context['data']['trial_status'] ) ? $context['data']['trial_status'] : '',
				'trial_data'       => isset( $context['data']['trial_data'] ) ? $context['data']['trial_data'] : array(),
				'tax_rate'         => isset( $context['tax_rate'] ) ? $context['tax_rate'] : 0,
				// Separate cached plans for Renew Manually (total_cycles=1) vs automatic (unlimited).
				'is_automatic'     => ! empty( $context['is_automatic'] ),
				// Key name kept so existing cached plan ids stay valid; proration reuses the same plan shape.
				'has_coupon_cycle' => $this->has_priced_first_cycle( $context ),
			)
		);
	}

	/**
	 * Whether the PayPal plan needs a priced TRIAL first cycle (coupon discount or upgrade proration).
	 *
	 * Full-discount subscriptions (UR-4386) and plans with their own free trial use other cycle shapes.
	 *
	 * @param array $context Normalized PayPal payment context.
	 *
	 * @return bool
	 */
	private function has_priced_first_cycle( $context ) {
		if ( ! empty( $context['data']['trial_status'] ) && 'on' === $context['data']['trial_status'] ) {
			return false;
		}

		// Zero-dollar cycles cannot be priced trial tiers in PayPal plan overrides.
		if ( ! empty( $context['is_full_discount_sub'] ) || ( isset( $context['final_amount'] ) && 0.0 === (float) $context['final_amount'] ) ) {
			return false;
		}

		return ! empty( $context['is_proration_upgrade'] )
			|| ! empty( $context['coupon_details'] );
	}

	/**
	 * Create PayPal product.
	 *
	 * @param array $payload
	 * @param array $paypal_options
	 * @return array|WP_Error
	 */
	private function create_paypal_product( $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/catalogs/products',
			$payload,
			$paypal_options
		);
	}

	/**
	 * Create PayPal billing plan.
	 *
	 * @param array $payload
	 * @param array $paypal_options
	 * @return array|WP_Error
	 */
	private function create_paypal_plan( $payload, $paypal_options ) {
		return $this->paypal_rest_request(
			'POST',
			'/v1/billing/plans',
			$payload,
			$paypal_options
		);
	}

	/**
	 * Get the REST URL for this site's PayPal webhook endpoint.
	 *
	 * @return string
	 */
	// -------------------------------------------------------------------------
	// Missed-payment backfill (hourly cron)
	// -------------------------------------------------------------------------

	/**
	 * Whether REST API credentials (client ID + secret) are present for the current mode.
	 *
	 * @return bool
	 */
	public function has_rest_credentials() {
		$options = $this->get_paypal_rest_credentials();
		return ! empty( trim( (string) ( $options['client_id'] ?? '' ) ) )
			&& ! empty( trim( (string) ( $options['secret_key'] ?? '' ) ) );
	}

	/**
	 * Map a PayPal subscription status to the local system status string.
	 *
	 * @param string $paypal_status Raw PayPal status (e.g. "ACTIVE").
	 * @return string Local status string, or empty string if unmapped.
	 */
	private function map_paypal_subscription_status( $paypal_status ) {
		$map = array(
			'ACTIVE'           => 'active',
			'SUSPENDED'        => 'canceled',
			'CANCELLED'        => 'canceled',
			'EXPIRED'          => 'expired',
			'APPROVAL_PENDING' => 'pending',
			'APPROVED'         => 'pending',
		);
		$key = strtoupper( (string) $paypal_status );
		return isset( $map[ $key ] ) ? $map[ $key ] : '';
	}

	/**
	 * PayPal's current status of a subscription as a local status, fetched at most once per run.
	 *
	 * @param string $paypal_subscription_id PayPal subscription ID.
	 * @param array  $paypal_options         REST credentials.
	 * @param array  $cache                  PayPal responses already fetched this run, by subscription ID.
	 *
	 * @return string|WP_Error Local status ('' when unrecognised), or the request error.
	 */
	private function get_live_local_status( $paypal_subscription_id, $paypal_options, &$cache ) {
		if ( ! isset( $cache[ $paypal_subscription_id ] ) ) {
			$cache[ $paypal_subscription_id ] = $this->get_paypal_subscription( $paypal_subscription_id, $paypal_options );
		}

		$live = $cache[ $paypal_subscription_id ];

		return is_wp_error( $live ) ? $live : $this->map_paypal_subscription_status( isset( $live['status'] ) ? $live['status'] : '' );
	}

	/**
	 * Fetch all PayPal webhook events of a given type within a time range.
	 * Follows HATEOAS next links to collect all pages.
	 *
	 * @param string $event_type     PayPal event type (e.g. BILLING.SUBSCRIPTION.ACTIVATED).
	 * @param string $start_time     ISO 8601 UTC start time.
	 * @param string $end_time       ISO 8601 UTC end time.
	 * @param array  $paypal_options REST credentials.
	 * @return array|\WP_Error Flat array of event objects, or WP_Error on failure.
	 */
	private function get_paypal_webhook_events( $event_type, $start_time, $end_time, $paypal_options ) {
		$all_events = array();
		$path       = sprintf(
			'/v1/notifications/webhooks-events?event_type=%s&start_time=%s&end_time=%s&page_size=50',
			rawurlencode( $event_type ),
			rawurlencode( $start_time ),
			rawurlencode( $end_time )
		);

		while ( ! empty( $path ) ) {
			$response = $this->paypal_rest_request( 'GET', $path, null, $paypal_options );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$events     = isset( $response['events'] ) ? $response['events'] : array();
			$all_events = array_merge( $all_events, $events );

			// Follow HATEOAS next link for the next page.
			$path = null;
			if ( ! empty( $response['links'] ) ) {
				foreach ( $response['links'] as $link ) {
					if ( 'next' === ( $link['rel'] ?? '' ) && ! empty( $link['href'] ) ) {
						$parsed = parse_url( $link['href'] );
						$path   = isset( $parsed['path'] ) ? $parsed['path'] : '';
						if ( ! empty( $parsed['query'] ) ) {
							$path .= '?' . $parsed['query'];
						}
						break;
					}
				}
			}
		}

		return $all_events;
	}

	/**
	 * Fetch details of a PayPal checkout order (used for one-time payments).
	 *
	 * @param string $order_id       PayPal order ID.
	 * @param array  $paypal_options
	 * @return array|WP_Error
	 */
	private function get_paypal_order_details( $order_id, $paypal_options ) {
		return $this->paypal_rest_request(
			'GET',
			'/v2/checkout/orders/' . rawurlencode( $order_id ),
			null,
			$paypal_options
		);
	}

	private function get_paypal_sale_details( $sale_id, $paypal_options ) {
		return $this->paypal_rest_request(
			'GET',
			'/v1/payments/sale/' . rawurlencode( $sale_id ),
			null,
			$paypal_options
		);
	}

	private function map_paypal_sale_state( $state ) {
		$map = array(
			'completed'          => 'completed',
			'partially_refunded' => 'completed',
			'pending'            => 'pending',
			'refunded'           => 'refunded',
			'denied'             => 'failed',
		);
		$key = strtolower( (string) $state );
		return isset( $map[ $key ] ) ? $map[ $key ] : 'completed';
	}

	private function get_paypal_capture_details( $capture_id, $paypal_options ) {
		return $this->paypal_rest_request(
			'GET',
			'/v2/payments/captures/' . rawurlencode( $capture_id ),
			null,
			$paypal_options
		);
	}

	private function map_paypal_capture_status( $status ) {
		$map = array(
			'COMPLETED'          => 'completed',
			'PARTIALLY_REFUNDED' => 'completed',
			'PENDING'            => 'pending',
			'REFUNDED'           => 'refunded',
			'DECLINED'           => 'failed',
			'FAILED'             => 'failed',
		);
		$key = strtoupper( (string) $status );
		return isset( $map[ $key ] ) ? $map[ $key ] : 'completed';
	}

	/**
	 * Backfill subscription status changes missed by webhooks.
	 *
	 * Iterates every local subscription paid via PayPal that has a stored
	 * PayPal subscription ID, fetches the current status from PayPal, and
	 * updates the local record when the statuses differ. Also refreshes
	 * next_billing_date / expiry_date from PayPal's billing_info.
	 *
	 * A 100 ms pause between API calls prevents burst rate-limiting.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @param int $now         Current Unix timestamp.
	 * @return void
	 */
	public function run_missed_subscription_backfill( $last_synced, $now ) {
		$logger = ur_get_logger();

		if ( ! $this->has_rest_credentials() ) {
			$logger->info(
				'[Backfill][Paypal][Subscription] Skipped.' . "\n" . wp_json_encode(
					array(
						'event_type' => 'backfill_skipped',
						'reason'     => 'no_rest_credentials',
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			return;
		}

		$paypal_options  = $this->get_paypal_rest_credentials();
		$effective_start = $this->backfill_window_start( $last_synced, $now );
		$start_time      = gmdate( 'Y-m-d\TH:i:s\Z', $effective_start );
		$end_time        = gmdate( 'Y-m-d\TH:i:s\Z', $now );

		$logger->info( '[Backfill][Paypal][Subscription] ======= STARTED =======', array( 'source' => 'urm-missed-payment-backfill' ) );

		// Fetch events for all subscription status event types.
		$event_types  = array(
			'BILLING.SUBSCRIPTION.ACTIVATED',
			'BILLING.SUBSCRIPTION.UPDATED',
			'BILLING.SUBSCRIPTION.SUSPENDED',
			'BILLING.SUBSCRIPTION.CANCELLED',
			'BILLING.SUBSCRIPTION.EXPIRED',
		);
		$all_events   = array();
		$count_errors = 0;

		foreach ( $event_types as $event_type ) {
			$events = $this->get_paypal_webhook_events( $event_type, $start_time, $end_time, $paypal_options );

			if ( is_wp_error( $events ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription] API error fetching events.' . "\n" . wp_json_encode(
						array(
							'event_type_queried' => $event_type,
							'error'              => $events->get_error_message(),
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				$this->backfill_failed = true;
				++$count_errors;
				continue;
			}

			$all_events = array_merge( $all_events, $events );
		}

		// Sort ascending by create_time so the most recent event for each subscription
		// is processed last and its status wins — avoids an old ACTIVATED event
		// overriding a newer SUSPENDED/CANCELLED event when both fall in the same window.
		usort(
			$all_events,
			function ( $a, $b ) {
				$ta = strtotime( isset( $a['create_time'] ) ? $a['create_time'] : '1970-01-01T00:00:00Z' );
				$tb = strtotime( isset( $b['create_time'] ) ? $b['create_time'] : '1970-01-01T00:00:00Z' );
				return $ta - $tb;
			}
		);

		$total = count( $all_events );

		$logger->info(
			'[Backfill][Paypal][Subscription] Starting subscription backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'event_types'  => $event_types,
					'window_start' => gmdate( 'Y-m-d H:i:s', $effective_start ),
					'window_end'   => gmdate( 'Y-m-d H:i:s', $now ),
					'total_found'  => $total,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$count_updated = 0;
		$count_skipped = 0;
		$live_by_id    = array();

		foreach ( $all_events as $event ) {
			$resource               = isset( $event['resource'] ) ? $event['resource'] : array();
			$paypal_subscription_id = isset( $resource['id'] ) ? $resource['id'] : '';
			$paypal_raw_status      = isset( $resource['status'] ) ? $resource['status'] : '';
			$event_type_name        = isset( $event['event_type'] ) ? $event['event_type'] : '';

			// PayPal's event list endpoint sometimes omits resource.status; derive it from event_type.
			if ( empty( $paypal_raw_status ) ) {
				$status_from_event_type = array(
					'BILLING.SUBSCRIPTION.ACTIVATED' => 'ACTIVE',
					'BILLING.SUBSCRIPTION.SUSPENDED' => 'SUSPENDED',
					'BILLING.SUBSCRIPTION.CANCELLED' => 'CANCELLED',
					'BILLING.SUBSCRIPTION.EXPIRED'   => 'EXPIRED',
				);
				$paypal_raw_status      = isset( $status_from_event_type[ $event_type_name ] ) ? $status_from_event_type[ $event_type_name ] : '';
			}

			if ( empty( $paypal_subscription_id ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription][Status] Skipped — no subscription ID in event.' . "\n" . wp_json_encode(
						array(
							'event_type' => 'skip',
							'reason'     => 'no_paypal_subscription_id',
							'event_id'   => $event['id'] ?? null,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			$paypal_status = $this->map_paypal_subscription_status( $paypal_raw_status );

			if ( empty( $paypal_status ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription][Status] Skipped — unrecognised PayPal status.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'skip',
							'reason'                 => 'unrecognised_paypal_status',
							'paypal_subscription_id' => $paypal_subscription_id,
							'paypal_raw_status'      => $paypal_raw_status,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			$subscription = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $paypal_subscription_id );

			if ( empty( $subscription ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription][Status] Skipped — no local subscription found.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'skip',
							'reason'                 => 'no_local_subscription',
							'paypal_subscription_id' => $paypal_subscription_id,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			$local_sub_id = $subscription['ID'];
			$user_id      = $subscription['user_id'];
			$local_status = $subscription['status'];
			$unpaid_order = 'active' === $paypal_status ? $this->orders_repository->get_pending_order_for_item( $local_sub_id, $subscription['item_id'] ) : array();
			$is_unpaid    = ! empty( $unpaid_order ) && $this->is_first_payment_due( $unpaid_order ) && $this->is_order_of_event( $unpaid_order, $subscription, $paypal_subscription_id );
			if ( $is_unpaid || ( 'active' === $paypal_status && $this->is_awaiting_first_payment( $user_id, $paypal_subscription_id ) ) ) {
				++$count_skipped;
				continue;
			}
			if ( $this->is_replaced_subscription( $user_id, $paypal_subscription_id ) ) {
				++$count_skipped;
				continue;
			}
			if ( 'CANCELLED' === strtoupper( $paypal_raw_status ) ) {
				$expected = $this->is_expected_scheduled_cancellation( $user_id, $local_sub_id, $paypal_subscription_id );
				if ( is_wp_error( $expected ) ) {
					$this->backfill_failed = true;
					++$count_errors;
					continue;
				}
				if ( $expected ) {
					++$count_skipped;
					continue;
				}
			}

			// The overlap re-reads old events, so a listed ACTIVE for a canceled row counts only if PayPal still reports it active.
			if ( 'canceled' === $local_status && 'active' === $paypal_status ) {
				$live_status = $this->get_live_local_status( $paypal_subscription_id, $paypal_options, $live_by_id );

				if ( is_wp_error( $live_status ) ) {
					$this->backfill_failed = true;
					++$count_errors;
					continue;
				}

				if ( 'active' !== $live_status ) {
					++$count_skipped;
					continue;
				}
			}

			// A trial row is PayPal-active too; rewriting it to 'active' would drop the trial state and its dates.
			if ( $paypal_status === $local_status || ( 'trial' === $local_status && 'active' === $paypal_status ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription][Status] Skipped — status unchanged.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'skip',
							'reason'                 => 'status_unchanged',
							'local_sub_id'           => $local_sub_id,
							'paypal_subscription_id' => $paypal_subscription_id,
							'status'                 => $local_status,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			// A row moved to a one-time or free plan keeps the old PayPal ID; that subscription must not change it.
			if ( ! $this->is_recurring_row( $subscription ) ) {
				$logger->info(
					'[Backfill][Paypal][Subscription][Status] Skipped — subscription no longer bills this member.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'skip',
							'reason'                 => 'row_not_recurring',
							'local_sub_id'           => $local_sub_id,
							'paypal_subscription_id' => $paypal_subscription_id,
							'paypal_status'          => $paypal_status,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			// PayPal can list an old SUSPENDED after a newer ACTIVATED, so confirm a downgrade with PayPal before removing access.
			$active_like_statuses = array( 'active', 'trial' );
			if ( in_array( $paypal_status, self::TERMINAL_STATUSES, true ) && in_array( $local_status, $active_like_statuses, true ) ) {
				$live_status = $this->get_live_local_status( $paypal_subscription_id, $paypal_options, $live_by_id );

				if ( is_wp_error( $live_status ) ) {
					$logger->info(
						'[Backfill][Paypal][Subscription][Status] Could not verify a listed downgrade against PayPal — left as-is this run.' . "\n" . wp_json_encode(
							array(
								'event_type'             => 'downgrade_verify_error',
								'local_sub_id'           => $local_sub_id,
								'paypal_subscription_id' => $paypal_subscription_id,
								'error'                  => $live_status->get_error_message(),
							),
							JSON_PRETTY_PRINT
						),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
					$this->backfill_failed = true;
					++$count_errors;
					continue;
				}

				if ( ! in_array( $live_status, self::TERMINAL_STATUSES, true ) ) {
					$logger->info(
						'[Backfill][Paypal][Subscription][Status] Skipped — listed downgrade is stale; PayPal reports the subscription is still current.' . "\n" . wp_json_encode(
							array(
								'event_type'             => 'skip',
								'reason'                 => 'stale_downgrade',
								'local_sub_id'           => $local_sub_id,
								'paypal_subscription_id' => $paypal_subscription_id,
								'listed_status'          => $paypal_status,
								'live_status'            => $live_status,
							),
							JSON_PRETTY_PRINT
						),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
					++$count_skipped;
					continue;
				}
			}

			$update_data       = array( 'status' => $paypal_status );
			$next_billing_time = isset( $resource['billing_info']['next_billing_time'] ) ? $resource['billing_info']['next_billing_time'] : null;

			if ( ! empty( $next_billing_time ) ) {
				try {
					$dt        = new \DateTime( $next_billing_time );
					$formatted = $dt->format( 'Y-m-d H:i:s' );

					$update_data['next_billing_date'] = $formatted;
					$update_data['expiry_date']       = $formatted;
				} catch ( \Exception $e ) {
					$logger->info(
						'[Backfill][Paypal][Subscription][Status] Could not parse next_billing_time — dates not updated.' . "\n" . wp_json_encode(
							array(
								'event_type'        => 'date_parse_error',
								'local_sub_id'      => $local_sub_id,
								'next_billing_time' => $next_billing_time,
								'error'             => $e->getMessage(),
							),
							JSON_PRETTY_PRINT
						),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
				}
			}

			// Keyed by subscription_id too, since an upgrade can switch this row between the lookup above and this write.
			$rows_affected = $this->members_subscription_repository->update_if_subscription_id_matches(
				$local_sub_id,
				$update_data,
				$paypal_subscription_id
			);

			if ( false === $rows_affected ) {
				$this->backfill_failed = true;
				++$count_errors;
				continue;
			}

			if ( 0 === $rows_affected ) {
				$fresh_sub = $this->members_subscription_repository->retrieve( $local_sub_id );
				if ( empty( $fresh_sub ) || (string) ( $fresh_sub['subscription_id'] ?? '' ) !== (string) $paypal_subscription_id ) {
					// The row switched subscriptions in the meantime; this event is stale, not an error.
					++$count_skipped;
					continue;
				}
			}

			PaymentGatewayLogging::log_general(
				'paypal',
				'[Backfill][Paypal][Subscription][Status] Subscription status updated.' . "\n" . wp_json_encode(
					array(
						'event_type'             => 'status_updated',
						'member_id'              => $user_id,
						'subscription_id'        => $local_sub_id,
						'paypal_subscription_id' => $paypal_subscription_id,
						'status_from'            => $local_status,
						'status_to'              => $paypal_status,
						'next_billing_date'      => isset( $update_data['next_billing_date'] ) ? $update_data['next_billing_date'] : null,
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);

			// Complete a zero-dollar or trial order; paid orders remain pending until run_missed_payment_backfill supplies the real sale ID.
			if ( 'active' === $paypal_status && 'active' !== $local_status ) {
				$pending_order = $this->get_pending_order_of_subscription( $local_sub_id, $subscription['item_id'], $paypal_subscription_id );
				$is_free_order = ! empty( $pending_order ) && ( (float) ( $pending_order['total_amount'] ?? 0 ) <= 0 || 'on' === ( $pending_order['trial_status'] ?? '' ) );
				if ( $is_free_order ) {
					$order_prev_status = $pending_order['status'];
					if ( ! $this->backfill_write_succeeded(
						$this->orders_repository->update(
							$pending_order['ID'],
							array(
								'status'         => 'completed',
								'transaction_id' => $paypal_subscription_id,
							)
						)
					) ) {
						++$count_errors;
						continue;
					}
					$logger->info(
						'[Backfill][Paypal][Subscription][Status] Pending order completed alongside subscription activation.' . "\n" . wp_json_encode(
							array(
								'event_type'      => 'order_completed',
								'member_id'       => $user_id,
								'order_id'        => $pending_order['ID'],
								'subscription_id' => $local_sub_id,
								'status_from'     => $order_prev_status,
								'status_to'       => 'completed',
							),
							JSON_PRETTY_PRINT
						),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
				}
			}

			++$count_updated;
		}

		$logger->info(
			'[Backfill][Paypal][Subscription] Done.' . "\n" . wp_json_encode(
				array(
					'event_type' => 'backfill_done',
					'total'      => $total,
					'updated'    => $count_updated,
					'skipped'    => $count_skipped,
					'errors'     => $count_errors,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$logger->info( '[Backfill][Paypal][Subscription] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
	}


	/**
	 * Backfill missing subscription renewal payment records from PayPal.
	 *
	 * For each local PayPal subscription, fetches transactions from PayPal
	 * within the sync window. Any COMPLETED transaction without a matching
	 * local order is created. When the only existing order uses the PayPal
	 * subscription ID as a placeholder transaction_id (set on initial sign-up),
	 * that placeholder is deleted and replaced with the real transaction ID —
	 * mirroring the Stripe backfill behaviour.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @param int $now         Current Unix timestamp.
	 * @return void
	 */
	public function run_missed_payment_backfill( $last_synced, $now ) {
		$logger = ur_get_logger();

		if ( ! $this->has_rest_credentials() ) {
			$logger->info(
				'[Backfill][PayPal][Subscription][Payments] Skipped.' . "\n" . wp_json_encode(
					array(
						'event_type' => 'backfill_skipped',
						'reason'     => 'no_rest_credentials',
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			return;
		}

		$paypal_options  = $this->get_paypal_rest_credentials();
		$effective_start = $this->backfill_window_start( $last_synced, $now );
		$start_time      = gmdate( 'Y-m-d\TH:i:s\Z', $effective_start );
		$end_time        = gmdate( 'Y-m-d\TH:i:s\Z', $now );

		$logger->info( '[Backfill][PayPal][Subscription][Payments] ======= STARTED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][PayPal][Subscription][Payments] Starting subscription payment backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => $start_time,
					'window_end'   => $end_time,
					'event_types'  => array( 'PAYMENT.SALE.COMPLETED' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = $this->get_paypal_webhook_events( 'PAYMENT.SALE.COMPLETED', $start_time, $end_time, $paypal_options );

		if ( is_wp_error( $events ) ) {
			$logger->info(
				'[Backfill][PayPal][Subscription][Payments] API error fetching PAYMENT.SALE.COMPLETED events.' . "\n" . wp_json_encode(
					array(
						'event_type' => 'api_error',
						'error'      => $events->get_error_message(),
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			$logger->info( '[Backfill][PayPal][Subscription][Payments] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
			$this->backfill_failed = true;
			return;
		}

		$total = count( $events );

		$count_created = 0;
		$count_updated = 0;
		$count_skipped = 0;
		$count_errors  = 0;

		// PayPal subscriptions with a completed sale in this window, synced once each after the loop.
		$subscriptions_to_sync = array();

		foreach ( $events as $event ) {
			$resource               = isset( $event['resource'] ) ? $event['resource'] : array();
			$transaction_id         = isset( $resource['id'] ) ? $resource['id'] : '';
			$paypal_subscription_id = isset( $resource['billing_agreement_id'] ) ? $resource['billing_agreement_id'] : '';
			$gross_amount           = (float) ( $resource['amount']['total'] ?? 0 );
			$time_string            = isset( $resource['create_time'] ) ? $resource['create_time'] : '';
			$created_at             = ! empty( $time_string ) ? gmdate( 'Y-m-d H:i:s', strtotime( $time_string ) ) : gmdate( 'Y-m-d H:i:s' );

			if ( empty( $transaction_id ) || empty( $paypal_subscription_id ) ) {
				$logger->info(
					'[Backfill][PayPal][Subscription][Payments] Skipped — missing transaction or subscription ID in event.' . "\n" . wp_json_encode(
						array(
							'event_type'     => 'skip',
							'reason'         => 'missing_ids',
							'event_id'       => $event['id'] ?? null,
							'transaction_id' => $transaction_id ?: null,
							'paypal_sub_id'  => $paypal_subscription_id ?: null,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			// If an order for this transaction exists, sync its status with PayPal live.
			$existing_payment = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
			if ( ! empty( $existing_payment ) ) {
				// The listed event's own resource is a stale snapshot, so a re-sync always needs a fresh live lookup instead.
				$sale_details = $this->get_paypal_sale_details( $transaction_id, $paypal_options );
				if ( is_wp_error( $sale_details ) || ! isset( $sale_details['state'] ) ) {
					$this->backfill_failed = true;
					++$count_errors;
					continue;
				}
				$live_state = $sale_details['state'];

				$live_status = $this->map_paypal_sale_state( $live_state );
				$prev_status = $existing_payment['status'] ?? '';

				if ( ! $this->backfill_write_succeeded( $this->orders_repository->update( $existing_payment['ID'], array( 'status' => $live_status ) ) ) ) {
					++$count_errors;
					continue;
				}
				PaymentGatewayLogging::log_general(
					'paypal',
					'[Backfill][PayPal][Subscription][Payments] Existing order status synced from PayPal live.' . "\n" . wp_json_encode(
						array(
							'event_type'        => 'order_status_synced',
							'order_id'          => $existing_payment['ID'],
							'transaction_id'    => $transaction_id,
							'paypal_live_state' => $live_state,
							'status_from'       => $prev_status,
							'status_to'         => $live_status,
						),
						JSON_PRETTY_PRINT
					),
					'success'
				);
				if ( 'completed' === $live_status ) {
					$subscriptions_to_sync[ $paypal_subscription_id ] = true;
				}
				++$count_updated;
				continue;
			}

			$fulfilled = $this->fulfill_awaited_checkout( $paypal_subscription_id, $transaction_id, $resource['amount'] ?? array(), true );
			if ( true === $fulfilled ) {
				$subscriptions_to_sync[ $paypal_subscription_id ] = true;
				++$count_updated;
				continue;
			}
			if ( false === $fulfilled ) {
				$this->backfill_failed = true;
				++$count_errors;
				continue;
			}
			if ( is_wp_error( $fulfilled ) ) {
				++$count_skipped;
				continue;
			}

			// Find local subscription by PayPal subscription ID.
			$membership_subscription = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $paypal_subscription_id );

			if ( empty( $membership_subscription ) ) {
				$logger->info(
					'[Backfill][PayPal][Subscription][Payments] Skipped — no local subscription found.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'skip',
							'reason'                 => 'no_local_subscription',
							'paypal_subscription_id' => $paypal_subscription_id,
							'transaction_id'         => $transaction_id,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			$local_sub_id = $membership_subscription['ID'];
			$user_id      = $membership_subscription['user_id'];

			// A completed zero-dollar order is the initial checkout; paid renewal sales must create a separate order.
			$placeholder           = $this->orders_repository->get_order_by_transaction_id( $paypal_subscription_id );
			$is_initial_free_order = ! empty( $placeholder ) && 'completed' === ( $placeholder['status'] ?? '' ) && ( (float) ( $placeholder['total_amount'] ?? 0 ) <= 0 );

			if ( ! empty( $placeholder ) && ! empty( $placeholder['ID'] ) && ( ! $is_initial_free_order || $gross_amount <= 0 ) ) {
				$placeholder_updated = $this->orders_repository->update(
					$placeholder['ID'],
					array(
						'status'         => 'completed',
						'transaction_id' => $transaction_id,
						'total_amount'   => $gross_amount,
					)
				);
				if ( false === $placeholder_updated ) {
					$this->backfill_failed = true;
					++$count_errors;
					continue;
				}
				$subscriptions_to_sync[ $paypal_subscription_id ] = true;
				$logger->info(
					'[Backfill][PayPal][Subscription][Payments] Placeholder order completed with real transaction ID.' . "\n" . wp_json_encode(
						array(
							'event_type'             => 'placeholder_completed',
							'local_sub_id'           => $local_sub_id,
							'order_id'               => $placeholder['ID'],
							'paypal_subscription_id' => $paypal_subscription_id,
							'transaction_id'         => $transaction_id,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_updated;
				continue;
			}

			// Query the pending order for the current plan to avoid picking an abandoned order for another plan.
			$existing_pending = $this->get_pending_order_of_subscription( $local_sub_id, $membership_subscription['item_id'], $paypal_subscription_id );
			if ( ! empty( $existing_pending ) ) {
				$pending_completed = $this->orders_repository->update(
					$existing_pending['ID'],
					array(
						'status'         => 'completed',
						'transaction_id' => $transaction_id,
						'total_amount'   => $gross_amount,
					)
				);
				if ( ! $this->backfill_write_succeeded( $pending_completed ) ) {
					++$count_errors;
					continue;
				}
				PaymentGatewayLogging::log_general(
					'paypal',
					'[Backfill][PayPal][Subscription][Payments] Pending order updated with real transaction.' . "\n" . wp_json_encode(
						array(
							'event_type'      => 'order_updated',
							'member_id'       => $user_id,
							'subscription_id' => $local_sub_id,
							'order_id'        => $existing_pending['ID'],
							'status_from'     => 'pending',
							'status_to'       => 'completed',
							'transaction_id'  => $transaction_id,
							'amount'          => $gross_amount,
						),
						JSON_PRETTY_PRINT
					),
					'success'
				);
				$subscriptions_to_sync[ $paypal_subscription_id ] = true;
				++$count_updated;
				continue;
			}

			// Create a new completed order for this payment event (the renewal webhook may race us).
			$order = $this->record_subscription_sale_once( $membership_subscription, $transaction_id, $gross_amount, $created_at, 'Backfilled order for missed PayPal payment event' );

			if ( false === $order ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					'[Backfill][PayPal][Subscription][Payments] Order for missed payment could not be recorded.' . "\n" . wp_json_encode(
						array(
							'member_id'       => $user_id,
							'subscription_id' => $local_sub_id,
							'transaction_id'  => $transaction_id,
						),
						JSON_PRETTY_PRINT
					)
				);
				$this->backfill_failed = true;
				++$count_errors;
				continue;
			}

			$subscriptions_to_sync[ $paypal_subscription_id ] = true;

			if ( null === $order ) {
				++$count_skipped;
				continue;
			}

			PaymentGatewayLogging::log_general(
				'paypal',
				'[Backfill][PayPal][Subscription][Payments] New order created for missed payment.' . "\n" . wp_json_encode(
					array(
						'event_type'       => 'order_created',
						'member_id'        => $user_id,
						'subscription_id'  => $local_sub_id,
						'status_from'      => null,
						'status_to'        => 'completed',
						'transaction_id'   => $transaction_id,
						'amount'           => $gross_amount,
						'transaction_time' => $created_at,
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);
			++$count_created;
		}

		foreach ( array_keys( $subscriptions_to_sync ) as $synced_paypal_subscription_id ) {
			if ( ! $this->sync_subscription_from_paypal( $synced_paypal_subscription_id ) ) {
				$this->backfill_failed = true;
				++$count_errors;
			}
		}

		$logger->info(
			'[Backfill][PayPal][Subscription][Payments] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'     => 'backfill_done',
					'total'          => $total,
					'orders_created' => $count_created,
					'orders_updated' => $count_updated,
					'skipped'        => $count_skipped,
					'errors'         => $count_errors,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$logger->info( '[Backfill][PayPal][Subscription][Payments] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill pending one-time PayPal payment orders.
	 *
	 * For each local pending one-time order within the sync window, checks the
	 * PayPal order status using the order ID stored in user meta. If PayPal
	 * reports the order as COMPLETED, the local record is updated with the
	 * capture ID and marked as completed, and the linked subscription is
	 * activated.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @param int $now         Current Unix timestamp.
	 * @return void
	 */
	public function run_missed_onetime_payment_backfill( $last_synced, $now ) {
		$logger = ur_get_logger();

		if ( ! $this->has_rest_credentials() ) {
			$logger->info(
				'[Backfill][PayPal][OneTime] Skipped.' . "\n" . wp_json_encode(
					array(
						'event_type' => 'backfill_skipped',
						'reason'     => 'no_rest_credentials',
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			return;
		}

		$paypal_options  = $this->get_paypal_rest_credentials();
		$effective_start = $this->backfill_window_start( $last_synced, $now );
		$start_time      = gmdate( 'Y-m-d\TH:i:s\Z', $effective_start );
		$end_time        = gmdate( 'Y-m-d\TH:i:s\Z', $now );

		$logger->info( '[Backfill][PayPal][OneTime] ======= STARTED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][PayPal][OneTime] Starting one-time payment backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => $start_time,
					'window_end'   => $end_time,
					'event_types'  => array( 'PAYMENT.CAPTURE.COMPLETED' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = $this->get_paypal_webhook_events( 'PAYMENT.CAPTURE.COMPLETED', $start_time, $end_time, $paypal_options );

		$count_completed = 0;
		$count_skipped   = 0;

		if ( is_wp_error( $events ) ) {
			$logger->info(
				'[Backfill][PayPal][OneTime] API error fetching PAYMENT.CAPTURE.COMPLETED events.' . "\n" . wp_json_encode(
					array( 'error' => $events->get_error_message() ),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			$this->backfill_failed = true;
			$events                = array();
		}

		foreach ( $events as $event ) {
			$resource   = isset( $event['resource'] ) ? $event['resource'] : array();
			$capture_id = isset( $resource['id'] ) ? $resource['id'] : '';
			$custom_id  = isset( $resource['custom_id'] ) ? $resource['custom_id'] : '';

			if ( empty( $capture_id ) || empty( $custom_id ) ) {
				++$count_skipped;
				continue;
			}

			// If an order for this capture exists, sync its status with PayPal live.
			$existing_order = $this->orders_repository->get_order_by_transaction_id( $capture_id );
			if ( ! empty( $existing_order ) ) {
				// The listed event's own resource is a stale snapshot, so a re-sync always needs a fresh live lookup instead.
				$capture_details = $this->get_paypal_capture_details( $capture_id, $paypal_options );
				if ( is_wp_error( $capture_details ) || ! isset( $capture_details['status'] ) ) {
					// A failed lookup must not be guessed as COMPLETED — that could resurrect a refunded order.
					$this->backfill_failed = true;
					++$count_skipped;
					continue;
				}

				$live_status = $this->map_paypal_capture_status( $capture_details['status'] );
				$prev_status = $existing_order['status'] ?? '';

				if ( ! $this->backfill_write_succeeded( $this->orders_repository->update( $existing_order['ID'], array( 'status' => $live_status ) ) ) ) {
					continue;
				}
				PaymentGatewayLogging::log_general(
					'paypal',
					'[Backfill][PayPal][OneTime] Existing order status synced from PayPal live.' . "\n" . wp_json_encode(
						array(
							'event_type'        => 'order_status_synced',
							'order_id'          => $existing_order['ID'],
							'capture_id'        => $capture_id,
							'paypal_live_state' => $capture_details['status'],
							'status_from'       => $prev_status,
							'status_to'         => $live_status,
						),
						JSON_PRETTY_PRINT
					),
					'success'
				);
				++$count_completed;
				continue;
			}

			$parsed          = $this->parse_custom_id( $custom_id );
			$subscription_id = absint( isset( $parsed['subscription_id'] ) ? $parsed['subscription_id'] : 0 );

			if ( empty( $subscription_id ) ) {
				$logger->info(
					'[Backfill][PayPal][OneTime] Skipped — no subscription_id in custom_id.' . "\n" . wp_json_encode(
						array(
							'event_type' => 'skip',
							'reason'     => 'no_subscription_id',
							'custom_id'  => $custom_id,
							'capture_id' => $capture_id,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$count_skipped;
				continue;
			}

			$subscription_row = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $subscription_id );

			if ( empty( $subscription_row ) ) {
				++$count_skipped;
				continue;
			}

			$order = $this->orders_repository->get_pending_order_for_item( $subscription_id, $subscription_row['item_id'] );

			if ( empty( $order ) ) {
				++$count_skipped;
				continue;
			}

			// A captured payment held for review is for an admin to settle.
			if ( '' !== $this->get_order_checkout_meta( $order['ID'], self::CAPTURE_REVIEW_META ) ) {
				++$count_skipped;
				continue;
			}

			$order_completed = $this->orders_repository->update(
				$order['ID'],
				array(
					'status'         => 'completed',
					'transaction_id' => $capture_id,
				)
			);
			if ( ! $this->backfill_write_succeeded( $order_completed ) ) {
				continue;
			}

			if ( 'pending' === ( isset( $subscription_row['status'] ) ? $subscription_row['status'] : '' ) ) {
				$subscription_activated = $this->members_subscription_repository->update(
					$subscription_row['ID'],
					array(
						'status'     => 'active',
						'start_date' => gmdate( 'Y-m-d 00:00:00' ),
					)
				);
				if ( ! $this->backfill_write_succeeded( $subscription_activated ) ) {
					continue;
				}
				// Grant deferred WordPress user role now that one-time payment is confirmed.
				( new MembersService() )->maybe_grant_pending_role( absint( $subscription_row['user_id'] ) );
				$logger->info(
					'[Backfill][PayPal][OneTime] Subscription activated.' . "\n" . wp_json_encode(
						array(
							'event_type'      => 'subscription_activated',
							'subscription_id' => $subscription_row['ID'],
							'order_id'        => $order['ID'],
							'capture_id'      => $capture_id,
						),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
			}

			++$count_completed;
			$logger->info(
				'[Backfill][PayPal][OneTime] Order completed.' . "\n" . wp_json_encode(
					array(
						'event_type'      => 'order_completed',
						'order_id'        => $order['ID'],
						'subscription_id' => $subscription_id,
						'capture_id'      => $capture_id,
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		// Second pass: activate subscriptions for orders already completed locally
		// but whose subscription status was never flipped to active.
		$orphaned        = $this->orders_repository->get_completed_paypal_onetime_with_pending_subscription();
		$count_activated = 0;

		$logger->info(
			'[Backfill][PayPal][OneTime] Checking completed orders with pending subscriptions.' . "\n" . wp_json_encode(
				array(
					'event_type'  => 'orphaned_check',
					'total_found' => count( $orphaned ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		foreach ( $orphaned as $order ) {
			$order_id            = isset( $order['ID'] ) ? $order['ID'] : '?';
			$subscription_row_id = isset( $order['subscription_id'] ) ? $order['subscription_id'] : '';

			if ( empty( $subscription_row_id ) ) {
				continue;
			}

			$subscription = $this->members_subscription_repository->get_subscription_data_by_subscription_id( $subscription_row_id );
			if ( empty( $subscription['ID'] ) ) {
				continue;
			}

			$orphan_activated = $this->members_subscription_repository->update(
				$subscription['ID'],
				array(
					'status'     => 'active',
					'start_date' => gmdate( 'Y-m-d 00:00:00' ),
				)
			);
			if ( ! $this->backfill_write_succeeded( $orphan_activated ) ) {
				continue;
			}
			// Grant deferred WordPress user role now that orphaned subscription is active.
			( new MembersService() )->maybe_grant_pending_role( absint( $subscription['user_id'] ) );
			++$count_activated;
			$logger->info(
				'[Backfill][PayPal][OneTime] Orphaned subscription activated.' . "\n" . wp_json_encode(
					array(
						'event_type'      => 'orphaned_activated',
						'order_id'        => $order_id,
						'subscription_id' => $subscription['ID'],
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		$logger->info(
			'[Backfill][PayPal][OneTime] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'              => 'backfill_done',
					'events_found'            => count( $events ),
					'completed'               => $count_completed,
					'subscriptions_activated' => $count_activated,
					'skipped'                 => $count_skipped,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][PayPal][OneTime] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill refunded orders missed by webhooks.
	 *
	 * Queries the PayPal webhook events log for PAYMENT.CAPTURE.REFUNDED and
	 * PAYMENT.SALE.REFUNDED events within the backfill window and marks matching
	 * local orders as refunded. Only events recorded after webhook registration
	 * will appear; this is best-effort for older refunds.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @param int $now         Current Unix timestamp.
	 * @return void
	 */
	public function run_missed_refund_backfill( $last_synced, $now ) {
		$logger = ur_get_logger();

		if ( ! $this->has_rest_credentials() ) {
			$logger->info(
				'[Backfill][PayPal][Refunds] Skipped.' . "\n" . wp_json_encode(
					array(
						'event_type' => 'backfill_skipped',
						'reason'     => 'no_rest_credentials',
					),
					JSON_PRETTY_PRINT
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
			return;
		}

		$paypal_options  = $this->get_paypal_rest_credentials();
		$effective_start = $this->backfill_window_start( $last_synced, $now );
		$start_time      = gmdate( 'Y-m-d\TH:i:s\Z', $effective_start );
		$end_time        = gmdate( 'Y-m-d\TH:i:s\Z', $now );

		$logger->info( '[Backfill][PayPal][Refunds] ======= STARTED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][PayPal][Refunds] Starting refund backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => $start_time,
					'window_end'   => $end_time,
					'event_types'  => array( 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.SALE.REFUNDED' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$all_events = array();
		foreach ( array( 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.SALE.REFUNDED' ) as $event_type ) {
			$events = $this->get_paypal_webhook_events( $event_type, $start_time, $end_time, $paypal_options );
			if ( is_wp_error( $events ) ) {
				$logger->info(
					'[Backfill][PayPal][Refunds] API error fetching ' . $event_type . ' events.' . "\n" . wp_json_encode(
						array( 'error' => $events->get_error_message() ),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				$this->backfill_failed = true;
			} else {
				$all_events = array_merge( $all_events, $events );
			}
		}

		$total_found   = count( $all_events );
		$total_updated = 0;
		$total_skipped = 0;

		$logger->info(
			sprintf( '[Backfill][PayPal][Refunds] Total refund events found: %d', $total_found ),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		foreach ( $all_events as $event ) {
			$event_type = isset( $event['event_type'] ) ? $event['event_type'] : '';
			$resource   = isset( $event['resource'] ) ? $event['resource'] : array();

			if ( 'PAYMENT.CAPTURE.REFUNDED' === $event_type ) {
				$transaction_id = null;
				$links          = isset( $resource['links'] ) ? $resource['links'] : array();
				foreach ( $links as $link ) {
					if ( 'up' === ( isset( $link['rel'] ) ? $link['rel'] : '' ) && ! empty( $link['href'] ) ) {
						$transaction_id = basename( rtrim( $link['href'], '/' ) );
						break;
					}
				}
			} else {
				$transaction_id = isset( $resource['sale_id'] ) ? $resource['sale_id'] : null;
			}

			if ( empty( $transaction_id ) ) {
				++$total_skipped;
				continue;
			}

			$order = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
			if ( empty( $order ) ) {
				$logger->info(
					sprintf( '[Backfill][PayPal][Refunds] No local order for transaction %s — skipping.', $transaction_id ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				++$total_skipped;
				continue;
			}

			if ( 'refunded' === $order['status'] ) {
				++$total_skipped;
				continue;
			}

			if ( ! $this->backfill_write_succeeded( $this->orders_repository->update( $order['ID'], array( 'status' => 'refunded' ) ) ) ) {
				continue;
			}
			++$total_updated;
			$logger->info(
				sprintf( '[Backfill][PayPal][Refunds] Marked order %d as refunded (transaction %s)', $order['ID'], $transaction_id ),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		$logger->info(
			'[Backfill][PayPal][Refunds] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'    => 'backfill_done',
					'total_found'   => $total_found,
					'total_updated' => $total_updated,
					'total_skipped' => $total_skipped,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][PayPal][Refunds] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill PayPal dispute events missed by webhooks.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @param int $now         Current Unix timestamp.
	 * @return void
	 */
	public function run_missed_dispute_backfill( $last_synced, $now ) {
		$logger = ur_get_logger();

		if ( ! $this->has_rest_credentials() ) {
			return;
		}

		$paypal_options  = $this->get_paypal_rest_credentials();
		$effective_start = $this->backfill_window_start( $last_synced, $now );
		$start_time      = gmdate( 'Y-m-d\TH:i:s\Z', $effective_start );
		$end_time        = gmdate( 'Y-m-d\TH:i:s\Z', $now );

		$logger->info( '[Backfill][PayPal][Disputes] ======= STARTED =======', array( 'source' => 'urm-missed-payment-backfill' ) );

		$all_events = array();
		foreach ( array( 'CUSTOMER.DISPUTE.CREATED', 'CUSTOMER.DISPUTE.RESOLVED', 'CUSTOMER.DISPUTE.UPDATED' ) as $event_type ) {
			$events = $this->get_paypal_webhook_events( $event_type, $start_time, $end_time, $paypal_options );
			if ( is_wp_error( $events ) ) {
				$logger->info(
					'[Backfill][PayPal][Disputes] API error fetching ' . $event_type . ' events.' . "\n" . wp_json_encode(
						array( 'error' => $events->get_error_message() ),
						JSON_PRETTY_PRINT
					),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				// Keep the sync time so this window is searched again on the next run.
				$this->backfill_failed = true;
			} else {
				$all_events = array_merge( $all_events, $events );
			}
		}

		usort(
			$all_events,
			static function ( $a, $b ) {
				$time_a = isset( $a['create_time'] ) ? strtotime( $a['create_time'] ) : 0;
				$time_b = isset( $b['create_time'] ) ? strtotime( $b['create_time'] ) : 0;
				return $time_a <=> $time_b;
			}
		);

		$total_handled = 0;
		foreach ( $all_events as $event ) {
			$event_type = isset( $event['event_type'] ) ? $event['event_type'] : '';
			$resource   = isset( $event['resource'] ) ? $event['resource'] : array();
			if ( empty( $event_type ) || empty( $resource ) ) {
				continue;
			}

			if ( 'CUSTOMER.DISPUTE.CREATED' === $event_type ) {
				$this->handle_paypal_dispute_created( $resource );
				++$total_handled;
			} elseif ( 'CUSTOMER.DISPUTE.RESOLVED' === $event_type ) {
				$this->handle_paypal_dispute_resolved( $resource );
				++$total_handled;
			} elseif ( 'CUSTOMER.DISPUTE.UPDATED' === $event_type ) {
				$this->handle_paypal_dispute_updated( $resource );
				++$total_handled;
			}
		}

		$logger->info(
			'[Backfill][PayPal][Disputes] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'    => 'backfill_done',
					'total_found'   => count( $all_events ),
					'total_handled' => $total_handled,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][PayPal][Disputes] ======= ENDED =======', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	// -------------------------------------------------------------------------

	public function get_webhook_url() {
		return rest_url( 'user-registration/paypal-webhook' );
	}

	/**
	 * Register or update the PayPal webhook for this site.
	 *
	 * Lists existing webhooks on the PayPal account, patches event types if our URL
	 * is already registered, or creates a new webhook. Returns the webhook ID on success.
	 * The caller is responsible for persisting the returned ID.
	 *
	 * @param array $paypal_options Credentials array (mode, client_id, secret_key).
	 * @return string|WP_Error Webhook ID on success, WP_Error on failure.
	 */
	public function register_or_update_webhook( $paypal_options ) {
		// Bump WEBHOOK_EVENTS_VERSION whenever this list changes so saved settings re-register the webhook.
		$webhook_url = $this->get_webhook_url();
		$event_types = array(
			array( 'name' => 'PAYMENT.CAPTURE.COMPLETED' ),
			array( 'name' => 'PAYMENT.CAPTURE.REFUNDED' ),
			array( 'name' => 'PAYMENT.SALE.COMPLETED' ),
			array( 'name' => 'PAYMENT.SALE.REFUNDED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.CREATED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.ACTIVATED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.UPDATED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.SUSPENDED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.CANCELLED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.EXPIRED' ),
			array( 'name' => 'BILLING.SUBSCRIPTION.PAYMENT.FAILED' ),
			array( 'name' => 'CUSTOMER.DISPUTE.CREATED' ),
			array( 'name' => 'CUSTOMER.DISPUTE.RESOLVED' ),
			array( 'name' => 'CUSTOMER.DISPUTE.UPDATED' ),
		);

		PaymentGatewayLogging::log_general(
			'paypal',
			'Starting PayPal webhook auto-registration.' . "\n" . wp_json_encode(
				array(
					'webhook_url' => $webhook_url,
					'mode'        => isset( $paypal_options['mode'] ) ? $paypal_options['mode'] : '',
				),
				JSON_PRETTY_PRINT
			),
			'info'
		);

		// PayPal requires HTTPS for webhook URLs. Skip registration on non-HTTPS
		// sites (e.g. local dev) and log a notice so the user knows why.
		if ( 0 !== strpos( $webhook_url, 'https://' ) ) {
			PaymentGatewayLogging::log_general(
				'paypal',
				'PayPal webhook registration skipped: webhook URL must use HTTPS.' . "\n" . wp_json_encode(
					array( 'webhook_url' => $webhook_url ),
					JSON_PRETTY_PRINT
				),
				'notice'
			);
			return new WP_Error(
				'paypal_webhook_https_required',
				__( 'PayPal webhook registration requires an HTTPS URL. Registration skipped for non-HTTPS sites.', 'user-registration' )
			);
		}

		$existing = $this->paypal_rest_request( 'GET', '/v1/notifications/webhooks', null, $paypal_options );

		if ( is_wp_error( $existing ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'Failed to list existing PayPal webhooks during registration.' . "\n" . wp_json_encode(
					array( 'error' => $existing->get_error_message() ),
					JSON_PRETTY_PRINT
				)
			);
			return $existing;
		}

		$existing_id = null;
		$webhooks    = isset( $existing['webhooks'] ) ? $existing['webhooks'] : array();

		PaymentGatewayLogging::log_general(
			'paypal',
			'PayPal webhooks listed, scanning for existing registration.' . "\n" . wp_json_encode(
				array(
					'total_webhooks' => count( $webhooks ),
					'looking_for'    => $webhook_url,
				),
				JSON_PRETTY_PRINT
			),
			'info'
		);

		$existing_event_types = array();

		foreach ( $webhooks as $webhook ) {
			if ( isset( $webhook['url'] ) && $webhook['url'] === $webhook_url ) {
				$existing_id          = $webhook['id'];
				$existing_event_types = isset( $webhook['event_types'] ) ? $webhook['event_types'] : array();
				break;
			}
		}

		if ( $existing_id ) {
			$desired_names  = array_column( $event_types, 'name' );
			$existing_names = array_column( $existing_event_types, 'name' );
			sort( $desired_names );
			sort( $existing_names );

			if ( $desired_names === $existing_names ) {
				PaymentGatewayLogging::log_general(
					'paypal',
					'Existing PayPal webhook already has all required event types — no update needed.' . "\n" . wp_json_encode(
						array( 'webhook_id' => $existing_id ),
						JSON_PRETTY_PRINT
					),
					'info'
				);
				return $existing_id;
			}

			PaymentGatewayLogging::log_general(
				'paypal',
				'Existing PayPal webhook found, patching event types.' . "\n" . wp_json_encode(
					array( 'webhook_id' => $existing_id ),
					JSON_PRETTY_PRINT
				),
				'info'
			);

			$patch_payload = array(
				array(
					'op'    => 'replace',
					'path'  => '/event_types',
					'value' => $event_types,
				),
			);

			$update = $this->paypal_rest_request(
				'PATCH',
				'/v1/notifications/webhooks/' . rawurlencode( $existing_id ),
				$patch_payload,
				$paypal_options
			);

			if ( is_wp_error( $update ) ) {
				PaymentGatewayLogging::log_error(
					'paypal',
					'Failed to patch PayPal webhook event types.' . "\n" . wp_json_encode(
						array(
							'webhook_id' => $existing_id,
							'error'      => $update->get_error_message(),
						),
						JSON_PRETTY_PRINT
					)
				);
				return $update;
			}

			PaymentGatewayLogging::log_general(
				'paypal',
				'PayPal webhook event types patched successfully.' . "\n" . wp_json_encode(
					array( 'webhook_id' => $existing_id ),
					JSON_PRETTY_PRINT
				),
				'success'
			);

			return $existing_id;
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			'No existing PayPal webhook found, creating new registration.' . "\n" . wp_json_encode(
				array( 'webhook_url' => $webhook_url ),
				JSON_PRETTY_PRINT
			),
			'info'
		);

		$create_result = $this->paypal_rest_request(
			'POST',
			'/v1/notifications/webhooks',
			array(
				'url'         => $webhook_url,
				'event_types' => $event_types,
			),
			$paypal_options
		);

		if ( is_wp_error( $create_result ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'Failed to create PayPal webhook.' . "\n" . wp_json_encode(
					array(
						'webhook_url' => $webhook_url,
						'error'       => $create_result->get_error_message(),
					),
					JSON_PRETTY_PRINT
				)
			);
			return $create_result;
		}

		$webhook_id = isset( $create_result['id'] ) ? $create_result['id'] : '';

		if ( empty( $webhook_id ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'PayPal webhook registration response missing ID.' . "\n" . wp_json_encode(
					array( 'response' => $create_result ),
					JSON_PRETTY_PRINT
				)
			);
			return new WP_Error(
				'paypal_webhook_no_id',
				__( 'PayPal webhook created but no ID returned.', 'user-registration' )
			);
		}

		PaymentGatewayLogging::log_general(
			'paypal',
			'PayPal webhook registered successfully.' . "\n" . wp_json_encode(
				array(
					'webhook_id'  => $webhook_id,
					'webhook_url' => $webhook_url,
				),
				JSON_PRETTY_PRINT
			),
			'success'
		);

		return $webhook_id;
	}

	/**
	 * Verify a PayPal webhook signature via the PayPal REST verification API.
	 *
	 * @param array  $headers        Associative array of PayPal webhook headers (transmission_id, transmission_time, cert_url, auth_algo, transmission_sig).
	 * @param string $body           Raw webhook request body.
	 * @param string $webhook_id     Stored PayPal webhook ID for this site.
	 * @param array  $paypal_options Credentials (mode, client_id, secret_key).
	 * @return bool True if PayPal confirms the signature is valid.
	 */
	public function verify_webhook_signature( $headers, $body, $webhook_id, $paypal_options ) {
		$event = json_decode( $body, true );

		if ( empty( $event ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'Webhook signature verification aborted: empty or invalid JSON body.'
			);
			return false;
		}

		$payload = array(
			'transmission_id'   => isset( $headers['transmission_id'] ) ? $headers['transmission_id'] : '',
			'transmission_time' => isset( $headers['transmission_time'] ) ? $headers['transmission_time'] : '',
			'cert_url'          => isset( $headers['cert_url'] ) ? $headers['cert_url'] : '',
			'auth_algo'         => isset( $headers['auth_algo'] ) ? $headers['auth_algo'] : '',
			'transmission_sig'  => isset( $headers['transmission_sig'] ) ? $headers['transmission_sig'] : '',
			'webhook_id'        => $webhook_id,
			'webhook_event'     => $event,
		);

		PaymentGatewayLogging::log_general(
			'paypal',
			'Calling PayPal webhook signature verification API.' . "\n" . wp_json_encode(
				array(
					'transmission_id' => $payload['transmission_id'],
					'auth_algo'       => $payload['auth_algo'],
					'webhook_id'      => $webhook_id,
				),
				JSON_PRETTY_PRINT
			),
			'info'
		);

		$result = $this->paypal_rest_request(
			'POST',
			'/v1/notifications/verify-webhook-signature',
			$payload,
			$paypal_options
		);

		if ( is_wp_error( $result ) ) {
			PaymentGatewayLogging::log_error(
				'paypal',
				'PayPal verification API request failed.' . "\n" . wp_json_encode(
					array( 'error' => $result->get_error_message() ),
					JSON_PRETTY_PRINT
				)
			);
			return false;
		}

		$status = isset( $result['verification_status'] ) ? strtoupper( (string) $result['verification_status'] ) : '';

		PaymentGatewayLogging::log_general(
			'paypal',
			'PayPal webhook signature verification API response received.' . "\n" . wp_json_encode(
				array( 'verification_status' => $status ),
				JSON_PRETTY_PRINT
			),
			'SUCCESS' === $status ? 'success' : 'warning'
		);

		return 'SUCCESS' === $status;
	}
}
