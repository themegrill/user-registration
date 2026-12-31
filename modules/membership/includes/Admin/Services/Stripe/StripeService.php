<?php
/**
 * StripeService.
 *
 * @package UserRegistration
 */

namespace WPEverest\URMembership\Admin\Services\Stripe;

use Stripe\Exception\ApiErrorException;
use WPEverest\URMembership\Admin\Repositories\MembershipRepository;
use WPEverest\URMembership\Admin\Repositories\MembersOrderRepository;
use WPEverest\URMembership\Admin\Repositories\MembersSubscriptionRepository;
use WPEverest\URMembership\Admin\Repositories\OrdersRepository;
use WPEverest\URMembership\Admin\Services\CouponService;
use WPEverest\URMembership\Admin\Services\EmailService;
use WPEverest\URMembership\Admin\Services\MembersService;
use WPEverest\URMembership\Admin\Services\OrderService;
use WPEverest\URMembership\Admin\Services\SubscriptionService;
use WPEverest\URMembership\Admin\Services\PaymentGatewayLogging;
use WPEverest\URMembership\Admin\Services\UpgradeMembershipService;
use WPEverest\URMembership\Local_Currency\Admin\CoreFunctions;

/**
 * Stripe Service Class.
 */
class StripeService {

	/**
	 * Members checked per run when retrying old-subscription cancellations after paid upgrades.
	 */
	private const UPGRADE_RECONCILE_BATCH = 50;

	/**
	 * Outcomes of checking with Stripe whether an upgrade payment was taken; unknown means Stripe could not be reached.
	 */
	private const CHARGE_PAID    = 'paid';
	private const CHARGE_UNPAID  = 'unpaid';
	private const CHARGE_UNKNOWN = 'unknown';

	/**
	 * PaymentIntent statuses Stripe still allows to be cancelled.
	 */
	private const CANCELABLE_INTENT_STATUSES = array( 'requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture' );

	/**
	 * Minor units a PaymentIntent may fall short of the order total, absorbing per-line tax rounding.
	 */
	const PAYMENT_AMOUNT_TOLERANCE = 1;

	/**
	 * Members orders repository instance.
	 *
	 * @var MembersOrderRepository
	 */
	protected $members_orders_repository;

	/**
	 * Members subscription repository instance.
	 *
	 * @var MembersSubscriptionRepository
	 */
	protected $members_subscription_repository;

	/**
	 * Membership repository instance.
	 *
	 * @var MembershipRepository
	 */
	protected $membership_repository;

	/**
	 * Orders repository instance.
	 *
	 * @var OrdersRepository
	 */
	protected $orders_repository;

	/**
	 * Set when a missed-payment backfill skipped an invoice it could not resolve or save during this request.
	 *
	 * @var bool
	 */
	private $backfill_failed = false;

	/**
	 * Construct.
	 *
	 * @throws \Exception Thrown when the request fails.
	 */
	public function __construct() {

		// Initialize necessary repositories.
		$this->members_orders_repository       = new MembersOrderRepository();
		$this->members_subscription_repository = new MembersSubscriptionRepository();
		$this->membership_repository           = new MembershipRepository();
		$this->orders_repository               = new OrdersRepository();

		if ( ! class_exists( 'Stripe\Stripe' ) ) {
			require_once plugin_dir_path( __FILE__ ) . 'lib/stripe-php/init.php';
		}

		try {
			$stripe_settings = self::get_stripe_settings();

			if ( empty( $stripe_settings['secret_key'] ) ) {
				throw new \Exception( 'Stripe secret key is not configured' );
			}

			// Set your secret key.
			\Stripe\Stripe::setApiKey( $stripe_settings['secret_key'] );

		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to initialize Stripe service' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'INITIALIZATION_FAILED',
						'error_message' => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);
		}
	}

	/**
	 * Get Stripe settings.
	 *
	 * @return array
	 */
	public static function get_stripe_settings() {
		$is_enabled        = get_option( 'user_registration_stripe_enabled', '' );
		$stripe_default    = ur_string_to_bool( get_option( 'urm_is_new_installation', false ) );
		$has_user_changed  = ur_string_to_bool( get_option( 'urm_stripe_updated_connection_status', false ) );
		$is_stripe_enabled = ( $is_enabled ) ? $is_enabled : ( $has_user_changed ? $stripe_default : ! $stripe_default );

		$mode            = get_option( 'user_registration_stripe_test_mode', false ) ? 'test' : 'live';
		$publishable_key = get_option( sprintf( 'user_registration_stripe_%s_publishable_key', $mode ) );
		$secret_key      = get_option( sprintf( 'user_registration_stripe_%s_secret_key', $mode ) );

		return array(
			'is_stipe_enabled' => $is_stripe_enabled,
			'mode'             => $mode,
			'publishable_key'  => $publishable_key,
			'secret_key'       => $secret_key,
		);
	}

	/**
	 * Validate that a Stripe PaymentMethod's livemode matches the configured mode.
	 *
	 * Returns ['valid' => true] on match, or ['valid' => false, 'message' => '...'] on mismatch.
	 *
	 * @param string $payment_method_id Stripe PaymentMethod ID (pm_...).
	 * @return array
	 */
	public function validate_card_mode( $payment_method_id ) {
		$stripe_settings = self::get_stripe_settings();
		$mode            = $stripe_settings['mode'];

		try {
			$payment_method    = \Stripe\PaymentMethod::retrieve( $payment_method_id );
			$current_member_id = get_current_user_id();
			$ur_log            = new PaymentGatewayLogging();
			$ur_log->log(
				'stripe',
				'[Member ID #' . $current_member_id . '] Payment method retrieved.' . "\n" . wp_json_encode(
					array(
						'member_id'      => $current_member_id,
						'payment_method' => $payment_method,
					),
					JSON_PRETTY_PRINT
				)
			);

			if ( ! $payment_method->livemode && 'live' === $mode ) {
				return array(
					'valid'   => false,
					'message' => __( 'Test card numbers are not accepted in live mode. Please use a real payment card.', 'user-registration' ),
				);
			}

			if ( $payment_method->livemode && 'test' === $mode ) {
				return array(
					'valid'   => false,
					'message' => __( 'Real card numbers are not accepted in test mode. Please use a Stripe test card.', 'user-registration' ),
				);
			}

			return array( 'valid' => true );

		} catch ( \Exception $e ) {
			return array(
				'valid'   => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Default for webhook registration.
	 *
	 * @return string[]
	 */
	public static function get_handled_webhook_events() {
		return array(
			'invoice.payment_succeeded',
			'invoice.paid',
			'invoice.payment_failed',
			'payment_intent.payment_failed',
			'charge.refunded',
			'charge.dispute.created',
			'charge.dispute.updated',
			'charge.dispute.closed',
			// Fires when a delayed-start Subscription Schedule (100% coupon) actually starts and
			// materializes its subscription, so we can back-fill the real subscription id. UR-4386.
			'customer.subscription.created',
		);
	}

	/**
	 * Create webhook endpoint in Stripe for a given mode.
	 *
	 * @param string $mode 'test' or 'live'.
	 * @return array
	 */
	public static function create_webhook( $mode ) {
		if ( ! class_exists( 'Stripe\Stripe' ) ) {
			require_once plugin_dir_path( __FILE__ ) . 'lib/stripe-php/init.php';
		}
		$secret_key = get_option( 'user_registration_stripe_' . $mode . '_secret_key', '' );
		if ( empty( $secret_key ) ) {
			return array(
				'success' => false,
				'message' => 'No API key configured for ' . $mode . ' mode',
			);
		}

		$webhook_id_option     = 'user_registration_stripe_webhook_id_' . $mode;
		$webhook_secret_option = 'user_registration_stripe_webhook_secret_' . $mode;
		$existing_webhook_id   = get_option( $webhook_id_option, '' );

		if ( ! empty( $existing_webhook_id ) ) {
			try {
				\Stripe\Stripe::setApiKey( $secret_key );
				$webhook = \Stripe\WebhookEndpoint::retrieve( $existing_webhook_id );
				if ( $webhook && $webhook->id ) {
					$required_events = apply_filters( 'urm_stripe_webhook_enabled_events', self::get_handled_webhook_events(), $mode );
					$current_events  = isset( $webhook->enabled_events ) ? (array) $webhook->enabled_events : array();
					$is_catch_all    = in_array( '*', $current_events, true );
					$missing_events  = array_diff( $required_events, $current_events );

					if ( ! $is_catch_all && ! empty( $missing_events ) ) {
						$updated_events = array_values( array_unique( array_merge( $current_events, $required_events ) ) );
						\Stripe\WebhookEndpoint::update(
							$webhook->id,
							array( 'enabled_events' => $updated_events )
						);
					}

					return array(
						'success'    => true,
						'message'    => 'Webhook already exists for ' . $mode . ' mode',
						'webhook_id' => $webhook->id,
						'mode'       => $mode,
					);
				}
			} catch ( \Exception $e ) {
				delete_option( $webhook_id_option );
				delete_option( $webhook_secret_option );
			}
		}

		try {
			\Stripe\Stripe::setApiKey( $secret_key );
			$webhook_url    = rest_url( 'user-registration/stripe-webhook' );
			$default_events = self::get_handled_webhook_events();
			$enabled_events = apply_filters( 'urm_stripe_webhook_enabled_events', $default_events, $mode );
			$webhook        = \Stripe\WebhookEndpoint::create(
				array(
					'url'            => $webhook_url,
					'enabled_events' => array_values( array_filter( (array) $enabled_events ) ),
					'api_version'    => '2023-10-16',
				)
			);

			$signing_secret = isset( $webhook->secret ) ? $webhook->secret : ( isset( $webhook->signing_secret ) ? $webhook->signing_secret : '' );
			if ( ! empty( $signing_secret ) ) {
				update_option( $webhook_secret_option, $signing_secret );
			}
			update_option( $webhook_id_option, $webhook->id );

			return array(
				'success'        => true,
				'message'        => 'Webhook created successfully for ' . $mode . ' mode',
				'webhook_id'     => $webhook->id,
				'webhook_secret' => $signing_secret,
				'mode'           => $mode,
			);
		} catch ( ApiErrorException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Webhook creation failed' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'WEBHOOK_CREATE_FAILED',
						'error_message' => $e->getMessage(),
						'mode'          => $mode,
					),
					JSON_PRETTY_PRINT
				)
			);
			return array(
				'success' => false,
				'message' => $e->getMessage(),
				'mode'    => $mode,
			);
		}
	}

	/**
	 * Ensure webhook exists for current mode (for backwards compatibility on first payment).
	 */
	public static function ensure_webhook_for_current_mode() {
		$settings = self::get_stripe_settings();
		$mode     = isset( $settings['mode'] ) ? $settings['mode'] : 'test';
		$secret   = get_option( 'user_registration_stripe_webhook_secret_' . $mode, '' );
		if ( ! empty( $secret ) ) {
			return;
		}
		$legacy = get_option( 'user_registration_stripe_webhook_secret', '' );
		if ( ! empty( $legacy ) ) {
			return;
		}
		$result = self::create_webhook( $mode );
		if ( ! empty( $result['success'] ) ) {
			PaymentGatewayLogging::log_general(
				'stripe',
				'Webhook created on first payment' . "\n" . wp_json_encode(
					array(
						'event_type' => 'webhook_ensure',
						'mode'       => $mode,
					),
					JSON_PRETTY_PRINT
				),
				'notice'
			);
		}
	}

	/**
	 * Deprecation function for creating price and product in stripe.
	 *
	 * @deprecated 5.1.5 Use sync_product_and_price_in_stripe().
	 * @param array $post_data          Post data.
	 * @param array $meta_data          Meta data.
	 * @param bool  $should_create_new_price Should create new price.
	 * @return array|void
	 */
	public function create_stripe_product_and_price( $post_data, $meta_data, $should_create_new_price ) {
		$product_version = UR_PRO_ACTIVE ? '6.1.4' : '5.1.5';
		ur_deprecated_function( __METHOD__, $product_version, 'sync_product_and_price_in_stripe' );
		return $this->sync_product_and_price_in_stripe( $post_data );
	}

	/**
	 * Create or Update product and price in stripe based on provided data.
	 *
	 * @param array $membership Membership data.
	 * @return array|void
	 */
	public function sync_product_and_price_in_stripe( $membership ) {

		if ( empty( $membership ) ) {
			return;
		}

		$stripe_settings = self::get_stripe_settings();
		if ( empty( $stripe_settings['secret_key'] ) ) {
			return;
		}

		$membership_metas = $membership['meta_value'] ?? array();

		if ( ! is_array( $membership_metas ) ) {
			$membership_metas = json_decode( $membership_metas, true );
		}

		if ( empty( $membership_metas['type'] ) ) {
			return;
		}

		$membership_id   = $membership['ID'];
		$membership_type = $membership_metas['type'];

		$product_name = $membership['post_title'] ?? __( 'Membership Plan', 'user-registration' );
		$amount       = $membership_metas['amount'] ?? 0;
		$currency     = get_option( 'user_registration_payment_currency', 'USD' );

		$stripe_meta = $membership_metas['payment_gateways']['stripe'] ?? array();
		$product_id  = $stripe_meta['product_id'] ?? '';
		$price_id    = $stripe_meta['price_id'] ?? '';

		$amount_in_stripe = $this->calculate_stripe_amount( $amount, $currency );
		$product          = null;

		// Ensure Product Exists.
		if ( ! empty( $product_id ) ) {
			try {
				$product = \Stripe\Product::retrieve( $product_id );
			} catch ( \Stripe\Exception\InvalidRequestException $e ) {
				$product = null;
			}
		}

		if ( ! $product ) {
			$product = \Stripe\Product::create(
				array(
					'name'     => $product_name,
					'metadata' => array(
						'membership_id' => $membership_id,
					),
				)
			);
		}

		$product_id = $product->id;

		// Ensure Price Exists / Is Correct.
		$price_id = $this->ensure_price_in_stripe(
			$membership_type,
			$product_id,
			$price_id,
			$amount_in_stripe,
			$currency,
			$membership_metas
		);

		// Update meta.
		if ( ! isset( $membership_metas['payment_gateways']['stripe'] ) || ! is_array( $membership_metas['payment_gateways']['stripe'] ) ) {
			$membership_metas['payment_gateways']['stripe'] = array();
		}

		$membership_metas['payment_gateways']['stripe']['product_id'] = $product_id;
		$membership_metas['payment_gateways']['stripe']['price_id']   = $price_id;

		update_post_meta(
			$membership_id,
			'ur_membership',
			wp_json_encode( $membership_metas )
		);

		return array( 'success' => true );
	}

	/**
	 * Resolve one mapped form field to the member's submitted value.
	 *
	 * @param int          $member_id Member ID.
	 * @param string|array $field     Mapped field name, or names for a multiselect.
	 * @return string
	 */
	private function get_synced_value( $member_id, $field ) {
		// Moved to ur_get_synced_field_value() in core so Mollie (a separate plugin) can reuse it instead of duplicating.
		return ur_get_synced_field_value( $member_id, $field );
	}

	/**
	 * Build the Stripe customer payload, letting field sync override the defaults.
	 *
	 * @param int    $member_id  Member ID.
	 * @param string $user_email Registered email, used when sync does not map one.
	 * @param string $username   Username, used when sync does not map a name.
	 * @return array
	 */
	private function build_customer_payload( $member_id, $user_email, $username ) {
		$payload = array(
			'email' => $user_email,
			'name'  => $username,
		);

		$form_id = function_exists( 'ur_get_form_id_by_userid' ) ? ur_get_form_id_by_userid( $member_id ) : 0;

		if ( ! $form_id || ! ur_string_to_bool( ur_get_single_post_meta( $form_id, 'user_registration_enable_sync_fields_with_stripe', false ) ) ) {
			return $payload;
		}

		$address_keys = array( 'city', 'country', 'line1', 'line2', 'postal_code', 'state' );
		$top_level    = array(
			'name'        => 'full_name',
			'description' => 'description',
			'phone'       => 'phone',
			'email'       => 'email',
		);

		foreach ( $top_level as $stripe_key => $sync_key ) {
			$mapped = maybe_unserialize( ur_get_single_post_meta( $form_id, 'user_registration_stripe_sync_' . $sync_key, '' ) );
			$value  = $mapped ? $this->get_synced_value( $member_id, $mapped ) : '';

			// A blank mapped field must never overwrite a good default.
			if ( '' !== $value ) {
				$payload[ $stripe_key ] = $value;
			}
		}

		foreach ( array(
			'address'  => '',
			'shipping' => 'shipping_',
		) as $group => $prefix ) {
			// Each group has its own enable toggle in the form settings; turning it off must stop
			// sending that group's mapped values, not just hide the fields.
			$enable_option = 'shipping' === $group
				? 'user_registration_enable_sync_shipping_address_with_stripe'
				: 'user_registration_enable_sync_address_with_stripe';

			if ( ! ur_string_to_bool( ur_get_single_post_meta( $form_id, $enable_option, false ) ) ) {
				continue;
			}

			$address = array();

			foreach ( $address_keys as $address_key ) {
				$mapped = ur_get_single_post_meta( $form_id, 'user_registration_stripe_sync_' . $prefix . $address_key, '' );
				$value  = $mapped ? $this->get_synced_value( $member_id, $mapped ) : '';

				// A country field stores {"country":"..","state":".."} as one meta value; pull the requested part out of it.
				if ( in_array( $address_key, array( 'country', 'state' ), true ) && '' !== $value && '{' === $value[0] ) {
					$decoded = json_decode( $value, true );
					$value   = is_array( $decoded ) && isset( $decoded[ $address_key ] ) ? $decoded[ $address_key ] : '';
				}

				if ( '' !== $value ) {
					$address[ $address_key ] = $value;
				}
			}

			if ( empty( $address ) ) {
				continue;
			}

			if ( 'shipping' === $group ) {
				$shipping_name = $this->get_synced_value( $member_id, maybe_unserialize( ur_get_single_post_meta( $form_id, 'user_registration_stripe_sync_shipping_full_name', '' ) ) );
				$shipping_name = '' !== $shipping_name ? $shipping_name : $payload['name'];

				$payload['shipping'] = array(
					'name'    => $shipping_name,
					'address' => $address,
				);

				$shipping_phone = $this->get_synced_value( $member_id, ur_get_single_post_meta( $form_id, 'user_registration_stripe_sync_shipping_phone', '' ) );

				if ( '' !== $shipping_phone ) {
					$payload['shipping']['phone'] = $shipping_phone;
				}

				continue;
			}

			$payload['address'] = $address;
		}

		/**
		 * Filters the Stripe customer payload built for a membership signup.
		 *
		 * @param array $payload   Customer payload.
		 * @param int   $member_id Member ID.
		 * @param int   $form_id   Form ID.
		 *
		 * @since x.x.x
		 */
		return apply_filters( 'user_registration_membership_stripe_customer_payload', $payload, $member_id, $form_id );
	}

	/**
	 * Process Stripe payment.
	 *
	 * @param array $payment_data  Payment data.
	 * @param array $response_data Response data.
	 * @return array
	 */
	public function process_stripe_payment( $payment_data, $response_data ) {
		self::ensure_webhook_for_current_mode();
		$currency   = get_option( 'user_registration_payment_currency', 'USD' );
		$user_email = $response_data['email'];
		$member_id  = $response_data['member_id'];
		$username   = ! empty( $response_data['username'] ) ? $response_data['username'] : '';
		$amount     = 0;
		$team_id    = $payment_data['team_id'] ?? 0;
		if ( $team_id && ! empty( $payment_data['team_data'] ) ) {
			$team_data  = $payment_data['team_data'];
			$seat_model = $team_data['seat_model'] ?? '';

			if ( 'fixed' === $seat_model ) {
				$amount = (float) $team_data['team_price'];
			} else {
				$team_seats = absint( $team_data['team_seats'] ?? 0 );
				if ( $team_seats <= 0 ) {
					PaymentGatewayLogging::log_error(
						'stripe',
						'Payment stopped - Invalid team seats' . "\n" . wp_json_encode(
							array(
								'error_code' => 'INVALID_TEAM_SEATS',
								'amount'     => $amount,
								'member_id'  => $member_id,
							),
							JSON_PRETTY_PRINT
						)
					);
					if ( empty( $payment_data['upgrade'] ) && ! $this->is_existing_member( $member_id ) ) {
						wp_delete_user( absint( $member_id ) );
						if ( $team_id ) {
							wp_delete_post( absint( $team_id ) );
						}
					}
					wp_send_json_error(
						array(
							'message' => __( 'Stripe Payment stopped, Invalid team seats.', 'user-registration' ),
						)
					);
				}
				$pricing_model = $team_data['pricing_model'] ?? '';
				if ( 'per_seat' === $pricing_model ) {
					$amount = $team_seats * (float) $team_data['per_seat_price'];
				} else {
					$tier = $payment_data['team_tier_info'] ?? '';
					if ( ! $tier ) {
						PaymentGatewayLogging::log_error(
							'stripe',
							'Payment stopped - Invalid pricing tier' . "\n" . wp_json_encode(
								array(
									'error_code' => 'INVALID_TIER',
									'amount'     => $amount,
									'member_id'  => $member_id,
								),
								JSON_PRETTY_PRINT
							)
						);
						if ( empty( $payment_data['upgrade'] ) && ! $this->is_existing_member( $member_id ) ) {
							wp_delete_user( absint( $member_id ) );
							if ( $team_id ) {
								wp_delete_post( absint( $team_id ) );
							}
						}
						wp_send_json_error(
							array(
								'message' => __( 'Stripe Payment stopped, Invalid pricing tier.', 'user-registration' ),
							)
						);
					}
					$amount = $team_seats * (float) $payment_data['team_tier_info']['tier_per_seat_price'];
				}
			}

			$membership_type = $team_data['team_plan_type'] ?? 'unknown';
			if ( 'one-time' === $membership_type ) {
				$membership_type = 'paid';
			}
		} else {
			$amount          = $payment_data['amount'];
			$membership_type = $payment_data['type'] ?? 'unknown';
		}

		$local_currency = ! empty( $response_data['switched_currency'] ) ? $response_data['switched_currency'] : '';
		$ur_zone_id     = ! empty( $response_data['urm_zone_id'] ) ? $response_data['urm_zone_id'] : '';

		if ( ! empty( $local_currency ) && ! empty( $ur_zone_id ) && UR_PRO_ACTIVE && ur_check_module_activation( 'local-currency' ) && class_exists( CoreFunctions::class ) ) {
			$pricing_data        = CoreFunctions::ur_get_pricing_zone_by_id( $ur_zone_id );
			$local_currency_data = ! empty( $payment_data['local_currency'] ) ? $payment_data['local_currency'] : array();

			// Switch currency only when the membership has local currency enabled; otherwise the
			// unconverted global amount ships in the local currency (20 USD as 20 NPR ≈ $0.13). Mirrors PayPal.
			if ( ! empty( $local_currency_data ) && ur_string_to_bool( $local_currency_data['is_enable'] ) ) {
				$currency = $local_currency;
				$amount   = CoreFunctions::ur_get_amount_after_conversion( $amount, $currency, $pricing_data, $local_currency_data, $ur_zone_id );
			}
		}

		PaymentGatewayLogging::log_transaction_start(
			'stripe',
			sprintf( ' [Member ID #%s] Processing Stripe payment', $member_id ) . "\n" . wp_json_encode(
				array(
					'member_id'       => $member_id,
					'amount'          => $amount,
					'currency'        => $currency,
					'membership_type' => $membership_type,
					'email'           => $user_email,
				),
				JSON_PRETTY_PRINT
			),
		);

		$response = array(
			'type' => $membership_type,
		);

		if ( isset( $payment_data['upgrade'] ) && $payment_data['upgrade'] ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- The empty payment branch is left unchanged because removing it would change the case structure.
			// $amount already holds the resolved (and converted) chargeable_amount — nothing to do.
		} elseif ( isset( $payment_data['coupon'] ) && ! empty( $payment_data['coupon'] ) && ur_check_module_activation( 'coupon' ) ) {
			$coupon_service    = new CouponService();
			$coupon_validation = $coupon_service->validate(
				array(
					'coupon'        => $payment_data['coupon'],
					'membership_id' => isset( $payment_data['item_id'] ) ? absint( $payment_data['item_id'] ) : 0,
				)
			);

			if ( $coupon_validation['status'] ) {
				$coupon_details = ur_get_coupon_details( $payment_data['coupon'] );

				if ( isset( $coupon_details['coupon_discount_type'] ) && isset( $coupon_details['coupon_discount'] ) ) {
					$discount_amount = ( 'fixed' === $coupon_details['coupon_discount_type'] ) ? $coupon_details['coupon_discount'] : $amount * $coupon_details['coupon_discount'] / 100;
					$amount          = $amount - $discount_amount;
				}
			}
		}

		if ( ! empty( $response_data['tax_rate'] ) && ! empty( $response_data['tax_calculation_method'] ) && ur_string_to_bool( $response_data['tax_calculation_method'] ) ) {
			$tax_rate   = (float) $response_data['tax_rate'];
			$tax_amount = $amount * $tax_rate / 100;
			$amount     = $amount + $tax_amount;
		}

		// UR-4386: allow a 100%-coupon subscription (amount 0) past the min-amount guards below;
		// it is created with a delayed start in create_subscription().
		$is_full_discount_subscription = ( 'subscription' === $membership_type )
			&& ( (float) $amount <= 0.0 )
			&& ! empty( $payment_data['coupon'] )
			&& ur_check_module_activation( 'coupon' );

		$amount = $this->calculate_stripe_amount( abs( $amount ), $currency );

		if ( $amount < 1 && ! $is_full_discount_subscription ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Payment stopped - Amount less than minimum' . "\n" . wp_json_encode(
					array(
						'error_code' => 'AMOUNT_TOO_LOW',
						'amount'     => $amount,
						'member_id'  => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			if ( empty( $payment_data['upgrade'] ) && ! $this->is_existing_member( $member_id ) ) {
				wp_delete_user( absint( $member_id ) );
			}
			wp_send_json_error(
				array(
					'message' => __( 'Stripe Payment stopped, Total amount after discount cannot be less than One.', 'user-registration' ),
				)
			);
		}
		// Return if invalid amount. A full-discount subscription legitimately has a $0 first
		// charge (delayed-start schedule), so it must not be aborted here. UR-4386.
		if ( ! $is_full_discount_subscription && ( empty( $amount ) || user_registration_sanitize_amount( 0, $currency ) == $amount ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Payment stopped - Invalid or empty amount' . "\n" . wp_json_encode(
					array(
						'error_code' => 'INVALID_AMOUNT',
						'amount'     => $amount,
						'member_id'  => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);
			if ( empty( $payment_data['upgrade'] ) && ! $this->is_existing_member( $member_id ) ) {
				wp_delete_user( absint( $member_id ) );
			}
			wp_send_json_error(
				array(
					'message' => __( 'Stripe Payment stopped, Invalid/Empty amount', 'user-registration' ),
				)
			);
		}

		try {
			$existing_customer_id = get_user_meta( $member_id, 'ur_payment_customer', true );

			if ( ! empty( $existing_customer_id ) ) {
				// Reuse the existing Stripe customer (e.g. during upgrades/renewals).
				try {
					$customer = \Stripe\Customer::retrieve( $existing_customer_id );
					if ( isset( $customer->deleted ) && $customer->deleted ) {
						$existing_customer_id = '';
					}
				} catch ( \Stripe\Exception\ApiErrorException $e ) {
					$existing_customer_id = '';
				}
			}

			if ( empty( $existing_customer_id ) ) {
				PaymentGatewayLogging::log_api_request(
					'stripe',
					sprintf( ' [Member ID #%s] Creating Stripe customer', $member_id ) . "\n" . wp_json_encode(
						array(
							'endpoint'  => 'Customer::create',
							'email'     => $user_email,
							'member_id' => $member_id,
						),
						JSON_PRETTY_PRINT
					),
				);

				$customer = \Stripe\Customer::create(
					$this->build_customer_payload( $member_id, $user_email, $username )
				);

				update_user_meta( $member_id, 'ur_payment_customer', $customer->id );

				PaymentGatewayLogging::log_api_response(
					'stripe',
					sprintf( ' [Member ID #%s] Stripe customer created successfully.', $member_id ) . "\n" . wp_json_encode(
						array(
							'customer_id' => $customer->id,
							'member_id'   => $member_id,
						),
						JSON_PRETTY_PRINT
					),
				);
			} else {
				PaymentGatewayLogging::log_api_response(
					'stripe',
					sprintf( ' [Member ID #%s] Reusing existing Stripe customer.', $member_id ) . "\n" . wp_json_encode(
						array(
							'customer_id' => $customer->id,
							'member_id'   => $member_id,
						),
						JSON_PRETTY_PRINT
					),
				);
			}

			$response['stripe_cus_id'] = $customer->id;
			if ( 'paid' === $membership_type ) {
				PaymentGatewayLogging::log_api_request(
					'stripe',
					sprintf( ' [Member ID #%s] Creating payment intent.', $member_id ) . "\n" . wp_json_encode(
						array(
							'endpoint'    => 'PaymentIntent::create',
							'amount'      => $amount,
							'currency'    => $currency,
							'customer_id' => $customer->id,
						),
						JSON_PRETTY_PRINT
					),
				);

				$intent = \Stripe\PaymentIntent::create(
					array(
						'amount'               => $amount,
						'currency'             => $currency,
						'payment_method_types' => array( 'card' ),
						'customer'             => $customer->id,
					)
				);

				$response['client_secret'] = $intent->client_secret;
				$this->orders_repository->update( $response_data['order_id'], array( 'transaction_id' => $intent->id ) );
				PaymentGatewayLogging::log_transaction_success(
					'stripe',
					sprintf( ' [Member ID #%s] Payment intent created successfully.', $member_id ) . "\n" . wp_json_encode(
						array(
							'payment_intent_id' => $intent->id,
							'membership_type'   => $membership_type,
							JSON_PRETTY_PRINT,
						),
					)
				);
			}

							return $response;
		} catch ( ApiErrorException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe API error occurred' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'STRIPE_API_ERROR',
						'error_message' => $e->getMessage(),
						'member_id'     => $member_id,
					),
					JSON_PRETTY_PRINT
				),
			);

			if ( empty( $payment_data['upgrade'] ) && ! $this->is_existing_member( $member_id ) ) {
				wp_delete_user( absint( $member_id ) );
			}

			wp_send_json_error(
				array(
					'message' => __( 'Stripe Payment stopped, Incomplete Stripe setup.', 'user-registration' ),
				)
			);
		}
	}

	/**
	 * Return a failed order response, optionally logging an error.
	 *
	 * @param array       $response    Base response array.
	 * @param string      $message     User-facing error message.
	 * @param string|null $log_message Optional. Message for PaymentGatewayLogging::log_error.
	 * @param array       $log_context Optional. Context for log.
	 * @return array
	 */
	private function update_order_error( array $response, $message, $log_message = null, $log_context = array() ) {
		$response['status']  = false;
		$response['message'] = $message;
		if ( null !== $log_message && '' !== $log_message ) {
			PaymentGatewayLogging::log_error( 'stripe', $log_message, $log_context );
		}
		return $response;
	}

	/**
	 * Update order after Stripe payment confirmation.
	 *
	 * @param array $data Data from frontend.
	 * @return array
	 */
	public function update_order( $data ) {
		$payment_status         = sanitize_text_field( $data['payment_status'] );
		$member_id              = isset( $_POST['member_id'] ) ? absint( wp_unslash( $_POST['member_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$membership_process     = urm_get_membership_process( $member_id );
		$selected_membership_id = isset( $_POST['selected_membership_id'] ) && '' !== $_POST['selected_membership_id'] ? absint( wp_unslash( $_POST['selected_membership_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$current_membership_id  = isset( $_POST['current_membership_id'] ) && '' !== $_POST['current_membership_id'] ? absint( wp_unslash( $_POST['current_membership_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$is_purchasing_multiple = ! empty( $membership_process['multiple'] ) && in_array( $selected_membership_id, $membership_process['multiple'], true );
		$is_upgrading           = ! empty( $membership_process['upgrade'] ) && isset( $membership_process['upgrade'][ $current_membership_id ] );
		$transaction_id         = $data['payment_result']['paymentIntent']['id'] ?? '';
		$order_id               = $data['order_id'] ?? '';

		if ( empty( $transaction_id ) || preg_match( '/^sub_/', $transaction_id ) ) {
			$transaction_id = $data['payment_result']['latest_invoice']['payment_intent']['id'] ?? '';
		}

		$three_d_secure_2_source = $data['payment_result']['latest_invoice']['payment_intent']['next_action']['use_stripe_sdk']['three_d_secure_2_source'] ?? '';

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			sprintf( ' [Member ID #%s] Stripe payment confirmation callback received.', $member_id ) . "\n" . wp_json_encode(
				array(
					'webhook_type'           => 'payment_confirmation',
					'transaction_id'         => $transaction_id,
					'payment_status'         => $payment_status,
					'member_id'              => $member_id,
					'is_upgrade'             => $is_upgrading,
					'is_purchasing_multiple' => $is_purchasing_multiple,
				),
				JSON_PRETTY_PRINT
			),
		);

		$response = array(
			'status' => true,
		);

		// A failed client-side confirmation (card validation error, decline, 3DS
		// abandonment) is a normal gateway outcome, not a verification anomaly:
		// surface the gateway's own message and leave the order pending for retry.
		if ( 'failed' === $payment_status ) {
			// For upgrades, verify against Stripe before trusting a client-side failure so a paid new subscription is still finalized.
			if ( $is_upgrading ) {
				$verified_upgrade = $this->verify_and_complete_paid_upgrade_order( $member_id );
				if ( ! empty( $verified_upgrade['status'] ) ) {
					return $verified_upgrade;
				}
			}

			$client_error_message = sanitize_text_field( wp_unslash( $data['payment_result']['error']['message'] ?? '' ) );
			$client_error_code    = sanitize_text_field( wp_unslash( $data['payment_result']['error']['code'] ?? '' ) );

			if ( '' === $client_error_message ) {
				$client_error_message = __( 'Payment could not be completed. Please check your card details and try again.', 'user-registration' );
			}

			return $this->update_order_error(
				$response,
				$client_error_message,
				'Stripe payment confirmation failed on the client side.',
				array(
					'error_code' => '' !== $client_error_code ? $client_error_code : 'PAYMENT_FAILED',
					'member_id'  => $member_id,
					'order_id'   => $order_id,
				)
			);
		}

		$stripe_settings = self::get_stripe_settings();

		if ( empty( $stripe_settings['secret_key'] ) ) {
			return $this->update_order_error( $response, __( 'Stripe secret key is not configured.', 'user-registration' ) );
		}

		\Stripe\Stripe::setApiKey( $stripe_settings['secret_key'] );

		$pi_id = sanitize_text_field( $transaction_id );

		if ( empty( $pi_id ) ) {
			$pi_id = sanitize_text_field( ! empty( $data['payment_result']['latest_invoice']['payment_intent']['id'] ) ? $data['payment_result']['latest_invoice']['payment_intent']['id'] : '' );
		}

		if ( empty( $pi_id ) ) {
			$existing_order = $this->members_orders_repository->get_member_orders( $member_id );
			$is_renewing    = ! empty( $membership_process['renew'] ) && in_array( $current_membership_id, array_map( 'absint', $membership_process['renew'] ), true );

			// A completed earlier order is not proof of payment for a renewal, upgrade or extra purchase, unless the
			// request names the Stripe subscription saved on it: trials and free coupons have no PaymentIntent to verify.
			$subscription_ref  = sanitize_text_field( wp_unslash( $data['payment_result']['id'] ?? '' ) );
			$is_order_verified = 0 === strpos( $subscription_ref, 'sub_' ) && ! empty( $existing_order['transaction_id'] ) && $subscription_ref === $existing_order['transaction_id'];

			if ( ( $is_order_verified || ( ! $is_renewing && ! $is_upgrading && ! $is_purchasing_multiple ) ) && ! empty( $existing_order ) && 'completed' === $existing_order['status'] ) {
				$response['status']  = true;
				$response['message'] = __( 'Payment already verified.', 'user-registration' );
				return $response;
			}

			return $this->update_order_error(
				$response,
				__( 'Payment verification failed: missing payment identifier.', 'user-registration' ),
				'Payment confirmation rejected: missing PaymentIntent ID',
				array(
					'error_code' => 'MISSING_PAYMENT_INTENT',
					'member_id'  => $member_id,
				)
			);
		}

		try {
			$intent = \Stripe\PaymentIntent::retrieve( $pi_id );
		} catch ( \Stripe\Exception\ApiErrorException $ex ) {
			return $this->update_order_error(
				$response,
				__( 'Payment verification failed.', 'user-registration' ),
				'Stripe API error occurred while retrieving PaymentIntent',
				array(
					'error_code'        => 'STRIPE_API_ERROR',
					'error_message'     => $ex->getMessage(),
					'member_id'         => $member_id,
					'payment_intent_id' => $pi_id,
				)
			);
		}

		if ( ! $intent->livemode && 'live' === $stripe_settings['mode'] ) {
			$response['status']  = false;
			$response['message'] = __( 'Test card numbers are not accepted in live mode. Please use a real payment card.', 'user-registration' );
			return $response;
		}

		if ( $intent->livemode && 'test' === $stripe_settings['mode'] ) {
			$response['status']  = false;
			$response['message'] = __( 'Real card numbers are not accepted in test mode. Please use a Stripe test card.', 'user-registration' );
			return $response;
		}

		if ( 'succeeded' !== $intent->status ) {
			$response['status']  = false;
			$response['message'] = __( 'Payment not completed.', 'user-registration' );
			return $response;
		}

		$payment_status = $intent->status;

		$latest_order = $this->orders_repository->get_order_by_transaction_id( $intent->id );
		$latest_order = is_array( $latest_order ) ? $latest_order : ( $latest_order ? (array) $latest_order : array() );

		if ( empty( $latest_order ) || (int) $member_id !== (int) $latest_order['user_id'] ) {
			return $this->update_order_error(
				$response,
				__( 'Order not found for this member.', 'user-registration' ),
				'Order not found for member',
				array(
					'error_code' => 'ORDER_NOT_FOUND',
					'member_id'  => $member_id,
				)
			);
		}

		$team_id = urm_get_order_team_id( $latest_order );

		if ( ! empty( $latest_order ) && 'stripe' !== $latest_order['payment_method'] ) {
			return $this->update_order_error(
				$response,
				__( 'Payment method mismatch: order payment method is not stripe', 'user-registration' ),
				'Payment method mismatch: order payment method is not stripe',
				array(
					'error_code'     => 'PAYMENT_METHOD_MISMATCH',
					'member_id'      => $member_id,
					'order_id'       => $latest_order['ID'],
					'payment_method' => $latest_order['payment_method'],
				)
			);
			$response['status']  = false; // phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable -- The unreachable code is left in place because deleting it is outside this style pass.
			$response['message'] = __( 'Invalid payment method for this order.', 'user-registration' ); // phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable -- The unreachable code is left in place because deleting it is outside this style pass.
			return $response; // phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable -- The unreachable code is left in place because deleting it is outside this style pass.
		}

		$member_order = $this->members_orders_repository->get_member_orders( $member_id );
		$member_order = is_array( $member_order ) ? $member_order : array();

		// The verified PaymentIntent must own the order being confirmed, otherwise a settled intent from an earlier order completes whichever order is newest.
		if ( empty( $member_order ) || (int) $latest_order['ID'] !== (int) $member_order['ID'] ) {
			return $this->update_order_error(
				$response,
				__( 'Payment verification failed for this order.', 'user-registration' ),
				'Payment confirmation rejected: PaymentIntent belongs to a different order',
				array(
					'error_code'        => 'TRANSACTION_ORDER_MISMATCH',
					'member_id'         => $member_id,
					'payment_intent_id' => $pi_id,
					'intent_order_id'   => $latest_order['ID'],
					'target_order_id'   => $member_order['ID'] ?? 0,
				)
			);
		}

		if ( $this->is_amount_checked_order( $latest_order ) && ! $this->is_payment_intent_covering_order( $intent, $latest_order ) ) {
			return $this->update_order_error(
				$response,
				__( 'Payment verification failed for this order.', 'user-registration' ),
				'Payment confirmation rejected: PaymentIntent amount or currency does not match the order',
				array(
					'error_code'        => 'PAYMENT_AMOUNT_MISMATCH',
					'member_id'         => $member_id,
					'order_id'          => $latest_order['ID'],
					'payment_intent_id' => $pi_id,
					'intent_amount'     => $intent->amount,
					'intent_currency'   => $intent->currency,
					'order_total'       => $latest_order['total_amount'],
				)
			);
		}

		// Exclude the order that actually owns this transaction (already fetched above), not the
		// client-supplied order_id which can arrive empty on the registration/first-purchase
		// flow. Otherwise the order's own transaction is treated as a duplicate and the payment
		// is reported "already verified" without ever completing the order/subscription.
		if ( $this->members_orders_repository->does_transaction_id_exists( $transaction_id, $latest_order['ID'] ) ) {

			$duplicate_order = $this->orders_repository->get_order_by_transaction_id( $transaction_id );
			if ( ! empty( $duplicate_order ) && absint( $duplicate_order['user_id'] ) === $member_id ) {
				$response['status']  = true;
				$response['message'] = __( 'Payment already verified.', 'user-registration' );
				return $response;
			}

			$response['status']  = false;
			$response['message'] = __( 'Duplicate transaction id.', 'user-registration' );

			return $response;
		}

		$membership       = $this->membership_repository->get_single_membership_by_ID( $latest_order['item_id'] );
		$membership_metas = wp_unslash( json_decode( $membership['meta_value'], true ) );
		if ( $team_id ) {
			$team_data = get_post_meta( $team_id, 'urm_team_data', true );
			if ( ! $team_data ) {
				return $this->update_order_error(
					$response,
					__( 'Invalid team data.', 'user-registration' ),
					'Invalid team data',
					array(
						'error_code' => 'INVALID_TEAM_DATA',
						'member_id'  => $member_id,
					)
				);
			}
			$membership_type = $team_data['team_plan_type'] ?? 'unknown';
		} else {
			$membership_type = $membership_metas['type'] ?? 'unknown';
		}

		if ( 'failed' === $payment_status ) {
			$is_renewing = $this->is_renewing_membership( $membership_process, $latest_order['item_id'] );

			$error_msg = __( 'Stripe Payment failed.', 'user-registration' );
			$error_msg = $data['payment_result']['error']['message'] ?? $error_msg;

			PaymentGatewayLogging::log_transaction_failure(
				'stripe',
				'Stripe payment failed',
				array(
					'error_code'      => 'PAYMENT_FAILED',
					'error_message'   => $error_msg,
					'member_id'       => $member_id,
					'transaction_id'  => $transaction_id,
					'membership_type' => $membership_type,
					'is_renewing'     => $is_renewing,
				)
			);

			$this->members_orders_repository->update(
				$latest_order['ID'],
				array(
					'status' => 'failed',
				)
			);

			do_action( 'ur_membership_order_status_failed', $latest_order['ID'], $latest_order, 'failed' );

			if ( ! $is_upgrading && ! $is_renewing && ! $is_purchasing_multiple && ! $this->is_existing_member( $member_id ) ) {
				if ( $this->can_discard_pending_member( $member_id ) ) {
					wp_delete_user( absint( $member_id ) );
				}
				$this->members_orders_repository->delete_member_order( $member_id );
			}
			if ( $is_renewing ) {
				$this->clear_renewal_marker( $member_id, $latest_order['item_id'] );

				do_action( 'user_registration_membership_renewal_failed', $member_id, $latest_order['item_id'] );
			}

			$response['message'] = $error_msg;
			$response['status']  = false;

			return $response;
		} elseif ( 'succeeded' === $payment_status ) {
			// Same lock the invoice webhook holds, so confirm_payment and invoice.paid cannot both send the email.
			$release_confirm_lock = static function () {};
			$held_confirm_lock    = false;
			if ( property_exists( $this, 'members_subscription_repository' ) && is_object( $this->members_subscription_repository ) && method_exists( $this->members_subscription_repository, 'acquire_lock' ) && '' !== (string) $pi_id ) {
				$confirm_lock_name   = 'urm_stripe_inv_' . md5( (string) $pi_id );
				$confirm_lock_result = $this->members_subscription_repository->acquire_lock( $confirm_lock_name );
				if ( false === $confirm_lock_result ) {
					// Webhook may still be finishing emails under the lock after it already claimed the order.
					// Returning an error here would skip auto-login and, for upgrades, wrongly revert the plan.
					$settled_order = $this->members_orders_repository->get_member_orders( $member_id );
					$settled_order = is_array( $settled_order ) ? $settled_order : array();
					if (
						! empty( $settled_order )
						&& (int) $latest_order['ID'] === (int) $settled_order['ID']
						&& 'completed' === ( $settled_order['status'] ?? '' )
						&& 'stripe' === ( $settled_order['payment_method'] ?? '' )
						&& ! empty( $settled_order['transaction_id'] )
						&& hash_equals( (string) $settled_order['transaction_id'], (string) $pi_id )
					) {
						if ( method_exists( $this->members_subscription_repository, 'get_subscription_data_by_member_and_membership_id' ) ) {
							$settled_subscription = $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $settled_order['item_id'], $settled_order['subscription_id'] ?? 0 );
						} else {
							$settled_subscription = array();
						}
						if ( ! empty( $settled_subscription['ID'] ) && in_array( $settled_order['order_type'] ?? '', array( 'paid', 'subscription' ), true ) && in_array( $settled_subscription['status'] ?? '', array( 'pending', 'trial' ), true ) ) {
							$this->members_subscription_repository->update(
								$settled_subscription['ID'],
								array(
									'status'     => 'active',
									'start_date' => gmdate( 'Y-m-d 00:00:00' ),
								)
							);
						}

						PaymentGatewayLogging::log_general(
							'stripe',
							'Payment confirmation waited on the invoice lock; order already completed' . "\n" . wp_json_encode(
								array(
									'event_type'        => 'confirm_lock_timeout_order_settled',
									'member_id'         => $member_id,
									'order_id'          => $settled_order['ID'],
									'payment_intent_id' => $pi_id,
								),
								JSON_PRETTY_PRINT
							),
							'notice'
						);

						$response['message'] = $is_upgrading ? __( 'Membership upgraded successfully.', 'user-registration' ) : get_option( 'user_registration_successful_membership_creation_message', esc_html__( 'New member has been successfully created.', 'user-registration' ) );
						$response['status']  = true;

						return $response;
					}

					return $this->update_order_error(
						$response,
						__( 'Payment confirmation is already in progress. Please wait a moment and try again.', 'user-registration' ),
						'Payment confirmation timed out waiting for the invoice lock',
						array(
							'error_code'        => 'INVOICE_LOCK_TIMEOUT',
							'member_id'         => $member_id,
							'payment_intent_id' => $pi_id,
						)
					);
				}
				if ( true === $confirm_lock_result ) {
					$held_confirm_lock    = true;
					$release_confirm_lock = function () use ( $confirm_lock_name, &$held_confirm_lock ) {
						if ( $held_confirm_lock ) {
							$held_confirm_lock = false;
							$this->members_subscription_repository->release_lock( $confirm_lock_name );
						}
					};
				}
			}

			try {
				$member_order = $this->members_orders_repository->get_member_orders( $member_id );

				// The retrieved PaymentIntent must belong to the order being completed. Verification runs
				// against the order that owns the transaction while completion applies to the member's newest
				// order; without this guard a succeeded PaymentIntent from an earlier order can be replayed to
				// complete a newer pending order, renewing/extending a membership with no new payment.
				if ( empty( $member_order ) || (int) $latest_order['ID'] !== (int) $member_order['ID'] ) {
					return $this->update_order_error(
						$response,
						__( 'Payment verification failed.', 'user-registration' ),
						'Payment confirmation rejected: PaymentIntent does not belong to the order being completed',
						array(
							'error_code'        => 'PAYMENT_INTENT_ORDER_MISMATCH',
							'member_id'         => $member_id,
							'payment_intent_id' => $pi_id,
							'verified_order_id' => $latest_order['ID'],
							'target_order_id'   => $member_order['ID'] ?? 0,
						)
					);
				}

				$orders_repo       = ( property_exists( $this, 'orders_repository' ) && is_object( $this->orders_repository ) ) ? $this->orders_repository : null;
				$can_track_email   = is_object( $orders_repo ) && method_exists( $orders_repo, 'get_stripe_payment_email_due' ) && method_exists( $orders_repo, 'clear_stripe_payment_email_due' );
				$finish_settlement = function () use ( $orders_repo, $can_track_email, $member_order, $member_id, $is_upgrading, &$response ) {
					$member_subscription = $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $member_order['item_id'], $member_order['subscription_id'] ?? 0 );
					// The webhook may have completed the order and then died before activating the subscription.
					if ( ! empty( $member_subscription['ID'] ) && in_array( $member_order['order_type'] ?? '', array( 'paid', 'subscription' ), true ) && in_array( $member_subscription['status'] ?? '', array( 'pending', 'trial' ), true ) ) {
						$this->members_subscription_repository->update(
							$member_subscription['ID'],
							array(
								'status'     => 'active',
								'start_date' => gmdate( 'Y-m-d 00:00:00' ),
							)
						);
					}
					if ( ! $can_track_email ) {
						return;
					}
					$due_kind = (string) $orders_repo->get_stripe_payment_email_due( $member_order['ID'] );
					if ( '' === $due_kind ) {
						return;
					}
					$membership                     = $this->membership_repository->get_single_membership_by_ID( $member_order['item_id'] );
					$membership_metas               = wp_unslash( json_decode( $membership['meta_value'], true ) );
					$membership_metas['post_title'] = $membership['post_title'];
					$member_subscription            = $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $member_order['item_id'], $member_order['subscription_id'] ?? 0 );
					$response                       = $this->sendEmail( $member_order['ID'], $member_subscription, is_array( $membership_metas ) ? $membership_metas : array(), $member_id, $response, $is_upgrading || 'upgrade' === $due_kind );
					$orders_repo->clear_stripe_payment_email_due( $member_order['ID'] );
				};

				if ( 'completed' === $member_order['status'] ) {
					$finish_settlement();
					$response['message'] = $is_upgrading ? __( 'Membership upgraded successfully.', 'user-registration' ) : get_option( 'user_registration_successful_membership_creation_message', esc_html__( 'New member has been successfully created.', 'user-registration' ) );
					$response['status']  = true;

					return $response;
				}

				$membership                     = $this->membership_repository->get_single_membership_by_ID( $member_order['item_id'] );
				$membership_metas               = wp_unslash( json_decode( $membership['meta_value'], true ) );
				$membership_metas['post_title'] = $membership['post_title'];
				// Deferred upgrades leave the subscription row on the old item_id until payment is confirmed, so look up by subscription_id.
				$member_subscription = ( $is_upgrading && ! empty( $member_order['subscription_id'] ) )
					? $this->members_subscription_repository->retrieve( $member_order['subscription_id'] )
					: $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $member_order['item_id'], $member_order['subscription_id'] ?? 0 );
				$uses_open_claim     = is_object( $orders_repo ) && method_exists( $orders_repo, 'complete_open_order' );
				if ( $uses_open_claim ) {
					$is_order_updated = $orders_repo->complete_open_order( $member_order['ID'], $transaction_id );
				} else {
					$is_order_updated = $this->members_orders_repository->update(
						$member_order['ID'],
						array(
							'status'         => 'completed',
							'transaction_id' => $transaction_id,
						)
					);
				}

				if ( false === $is_order_updated ) {
					return $this->update_order_error(
						$response,
						__( 'Payment could not be completed. Please try again.', 'user-registration' ),
						'Payment confirmation failed to complete the order',
						array(
							'error_code' => 'ORDER_COMPLETE_FAILED',
							'member_id'  => $member_id,
							'order_id'   => $member_order['ID'],
						)
					);
				}

				// 0 rows means another delivery already claimed this order; finish any leftover activation or email.
				if ( $uses_open_claim && empty( $is_order_updated ) ) {
					$finish_settlement();
					$response['message'] = $is_upgrading ? __( 'Membership upgraded successfully.', 'user-registration' ) : get_option( 'user_registration_successful_membership_creation_message', esc_html__( 'New member has been successfully created.', 'user-registration' ) );
					$response['status']  = true;

					return $response;
				}

				$owes_payment_email = $is_order_updated && in_array( $member_order['order_type'], array( 'paid', 'subscription' ), true );
				if ( $owes_payment_email && $can_track_email && method_exists( $orders_repo, 'mark_stripe_payment_email_due' ) ) {
					$orders_repo->mark_stripe_payment_email_due( $member_order['ID'], $is_upgrading ? 'upgrade' : 'payment' );
				}

				if ( $owes_payment_email ) {
					$subscription_update = array(
						'status'     => 'active',
						'start_date' => gmdate( 'Y-m-d 00:00:00' ),
					);
					if ( $is_upgrading ) {
						$subscription_update = array_merge(
							$this->apply_deferred_stripe_upgrade( $member_id, $member_order ),
							$subscription_update
						);
					}

					$this->members_subscription_repository->update(
						$member_subscription['ID'],
						$subscription_update
					);
					$member_subscription = array_merge( $member_subscription, $subscription_update );

					if ( $is_upgrading ) {
						PaymentGatewayLogging::log_general(
							'stripe',
							'Upgrade payment completed - Order status changed to completed' . "\n" . wp_json_encode(
								array(
									'event_type'      => 'upgrade_payment_completed',
									'old_status'      => $member_order['status'] ?? 'unknown',
									'new_status'      => 'completed',
									'order_id'        => $member_order['ID'],
									'member_id'       => $member_id,
									'transaction_id'  => $transaction_id,
									'membership_type' => $membership_type,
								),
								JSON_PRETTY_PRINT
							),
							'success'
						);
					} else {
						PaymentGatewayLogging::log_general(
							'stripe',
							'Order status changed to completed' . "\n" . wp_json_encode(
								array(
									'event_type'      => 'status_change',
									'old_status'      => $member_order['status'] ?? 'unknown',
									'new_status'      => 'completed',
									'order_id'        => $member_order['ID'],
									'member_id'       => $member_id,
									'transaction_id'  => $transaction_id,
									'membership_type' => $membership_type,
								),
								JSON_PRETTY_PRINT
							),
							'success'
						);
					}

					PaymentGatewayLogging::log_general(
						'stripe',
						'Subscription status changed to active' . "\n" . wp_json_encode(
							array(
								'event_type'      => $is_upgrading ? 'upgrade_subscription_activated' : 'status_change',
								'old_status'      => $member_subscription['status'] ?? 'unknown',
								'new_status'      => 'active',
								'subscription_id' => $member_subscription['ID'],
								'member_id'       => $member_id,
								'membership_type' => $membership_type,
								'is_upgrade'      => $is_upgrading,
							),
							JSON_PRETTY_PRINT
						),
						'success'
					);

					$response = $this->sendEmail( $member_order['ID'], $member_subscription, $membership_metas, $member_id, $response, $is_upgrading );
					if ( $can_track_email ) {
						$orders_repo->clear_stripe_payment_email_due( $member_order['ID'] );
					}
				}
			} finally {
				$release_confirm_lock();
			}
		}

		return $response;
	}

	/**
	 * Sends an email.
	 *
	 * @param int   $ID                  The ID of the order.
	 * @param mixed $member_subscription The subscription details of the member.
	 * @param array $membership_metas    Metadata related to the membership.
	 * @param int   $member_id           The ID of the member.
	 * @param array $response            The response data.
	 * @param bool  $is_upgrading        Whether this is an upgrade.
	 *
	 * @return array The result of the email operation.
	 */
	public function sendEmail( int $ID, $member_subscription, array $membership_metas, int $member_id, array $response, $is_upgrading = false ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Public method and parameter names.
		$order_id      = $ID; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Public parameter name.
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
			'membership'       => $member_subscription['item_id'],
		);

		$mail_send = $email_service->send_email( $email_data, 'payment_successful' );

		if ( ! $mail_send ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Payment email could not be sent' . "\n" . wp_json_encode(
					array(
						'error_code' => 'EMAIL_SEND_FAILED',
						'member_id'  => $member_id,
						'order_id'   => $order_id,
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

		return array(
			'message' => $is_upgrading ? __( 'Membership upgraded successfully.', 'user-registration' ) : get_option( 'user_registration_successful_membership_creation_message', esc_html__( 'New member has been successfully created.', 'user-registration' ) ),
			'status'  => true,
		);
	}

	/**
	 * Whether a membership is being renewed.
	 *
	 * The renew list holds integer IDs (`absint()` when the renewal starts) while order and subscription rows
	 * return the membership ID as a string, so a strict comparison of the raw values never matches.
	 *
	 * @param array      $membership_process Membership process of the member.
	 * @param int|string $membership_id      Membership ID.
	 * @return bool
	 */
	private function is_renewing_membership( $membership_process, $membership_id ) {
		return ! empty( $membership_process['renew'] ) && in_array( absint( $membership_id ), array_map( 'absint', (array) $membership_process['renew'] ), true );
	}

	/**
	 * Whether a paid order's PaymentIntent amount is built from the same inputs as its total, so the two can be compared.
	 *
	 * Only a plain one-time purchase qualifies. Subscriptions are priced by Stripe invoices, and upgrades, renewals and
	 * team orders are priced by other paths. Read from the order and the member's server-side state, never from request input.
	 *
	 * @param array $order Order row (needs `ID`, `user_id`, `item_id` and `order_type`).
	 * @return bool
	 */
	private function is_amount_checked_order( $order ) {
		if ( 'paid' !== ( $order['order_type'] ?? '' ) || $this->is_team_order( $order['ID'] ) ) {
			return false;
		}

		$upgrade_meta = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $order['ID'], 'is_proration_upgrade' );

		if ( ! empty( $upgrade_meta['meta_value'] ) ) {
			return false;
		}

		return ! $this->is_renewing_membership( urm_get_membership_process( $order['user_id'] ), $order['item_id'] );
	}

	/**
	 * Whether an order belongs to a team, read from the team post the server linked to it, never from request input.
	 *
	 * @param int|string $order_id Order ID.
	 * @return bool
	 */
	private function is_team_order( $order_id ) {
		return ! empty(
			get_posts(
				array(
					'post_type'      => 'ur_membership_team',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'meta_key'       => 'urm_order_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup per confirmation.
					'meta_value'     => absint( $order_id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one indexed lookup per confirmation.
				)
			)
		);
	}

	/**
	 * Whether a succeeded PaymentIntent paid at least the order it is confirming, in the store currency.
	 *
	 * Only underpayment is rejected: the order total already includes tax and coupons, and a larger charge cannot
	 * be a price-manipulation attempt. A local-currency order is not compared, because its fixed-coupon discount is
	 * converted in a different order than in the order total and the two can legitimately differ.
	 *
	 * @param \Stripe\PaymentIntent $intent Succeeded PaymentIntent.
	 * @param array                 $order  Order row (needs `ID` and `total_amount`).
	 * @return bool
	 */
	private function is_payment_intent_covering_order( $intent, $order ) {
		$local_currency = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $order['ID'], 'local_currency' );

		if ( ! empty( $local_currency['meta_value'] ) ) {
			return true;
		}

		$currency = strtoupper( get_option( 'user_registration_payment_currency', 'USD' ) );

		if ( strtoupper( (string) $intent->currency ) !== $currency ) {
			return false;
		}

		$expected = $this->calculate_stripe_amount( (float) $order['total_amount'], $currency );

		return (int) $intent->amount >= $expected - self::PAYMENT_AMOUNT_TOLERANCE;
	}

	/**
	 * Remove a membership from the member's renewal list.
	 *
	 * A renewal that did not complete must not stay marked as in progress, or the member can never start another.
	 *
	 * @param int|string $member_id     Member user ID.
	 * @param int|string $membership_id Membership ID.
	 * @return void
	 */
	private function clear_renewal_marker( $member_id, $membership_id ) {
		$membership_process          = urm_get_membership_process( $member_id );
		$membership_process['renew'] = array_values(
			array_filter(
				(array) $membership_process['renew'],
				function ( $renewing_id ) use ( $membership_id ) {
					return absint( $renewing_id ) !== absint( $membership_id );
				}
			)
		);

		update_user_meta( absint( $member_id ), 'urm_membership_process', $membership_process );
	}

	/**
	 * Whether the current request may delete a pending member after a failed payment.
	 *
	 * The member themselves, an admin, or the logged-out browser whose registration session created the pending member.
	 *
	 * @param int|string $member_id Pending member user ID.
	 * @return bool
	 */
	private function can_discard_pending_member( $member_id ) {
		return absint( $member_id ) === get_current_user_id() || current_user_can( 'edit_users' ) || ( ! is_user_logged_in() && \WPEverest\URMembership\AJAX::verify_pending_member_session( absint( $member_id ) ) );
	}

	/**
	 * Whether a member has already paid, so a failed payment is not a failed new registration.
	 *
	 * Only a user created for this checkout may be deleted when the payment fails; a member who already
	 * completed an order (a renewal, another membership, a retry) must keep their account, orders and subscription.
	 *
	 * @param int|string $member_id Member user ID.
	 * @return bool
	 */
	private function is_existing_member( $member_id ) {
		return $this->orders_repository->has_completed_order_for_user( absint( $member_id ) );
	}

	/**
	 * Build subscription column updates from deferred upgrade user meta.
	 *
	 * @since 5.3.4
	 *
	 * @param int    $member_id              Member user ID.
	 * @param array  $member_order           Order row for the upgrade.
	 * @param string $stripe_subscription_id Optional confirmed Stripe subscription ID.
	 * @return array Subscription columns to apply, or empty array for delayed/non-deferred upgrades.
	 */
	private function apply_deferred_stripe_upgrade( int $member_id, array $member_order, string $stripe_subscription_id = '' ): array {
		$next_subscription     = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
		$previous_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );

		if ( ! is_array( $next_subscription ) || empty( $next_subscription ) ) {
			PaymentGatewayLogging::log_error( 'stripe', sprintf( '[Member ID #%d] Upgrade order #%d has no deferred upgrade data to apply.', $member_id, $member_order['ID'] ?? 0 ) );
			return array();
		}

		if ( ! empty( $next_subscription['delayed_until'] ) ) {
			return array();
		}

		// The meta is per member, so a later attempt may have replaced it; never apply another order's plan.
		if ( isset( $next_subscription['order_id'] ) && (int) ( $member_order['ID'] ?? 0 ) !== (int) $next_subscription['order_id'] ) {
			PaymentGatewayLogging::log_error( 'stripe', sprintf( '[Member ID #%d] Deferred upgrade data belongs to another order than #%d; not applied.', $member_id, $member_order['ID'] ?? 0 ) );
			return array();
		}

		$prepare_context = $next_subscription;
		if ( empty( $prepare_context['subscription_data'] ) && is_array( $previous_subscription ) ) {
			$prepare_context['subscription_data'] = $previous_subscription;
		}

		$subscription_service = new SubscriptionService();
		$upgrade_fields       = $subscription_service->prepare_upgrade_subscription_data(
			$member_order['item_id'],
			$member_id,
			$prepare_context
		);

		// Callers decide the final active/trial status after payment succeeds.
		unset( $upgrade_fields['status'] );

		if ( '' !== $stripe_subscription_id ) {
			$upgrade_fields['subscription_id'] = sanitize_text_field( $stripe_subscription_id );
		} elseif ( 'paid' === ( $member_order['order_type'] ?? '' ) ) {
			$upgrade_fields['subscription_id'] = '';
		} elseif ( 'subscription' === ( $member_order['order_type'] ?? '' ) && ! empty( $member_order['ID'] ) ) {
			$pending_sub = $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $member_order['ID'], 'urm_pending_stripe_subscription_id' );
			if ( ! empty( $pending_sub['meta_value'] ) ) {
				$upgrade_fields['subscription_id'] = sanitize_text_field( $pending_sub['meta_value'] );
			}
		}

		return $upgrade_fields;
	}

	/**
	 * Retry cancelling the old subscription for upgrades that were paid but never finished cancelling it.
	 *
	 * Stripe webhooks and browser requests can fail mid-way, so a scheduled reconcile finishes the job idempotently.
	 *
	 * @since 5.3.4
	 *
	 * @return void
	 */
	public function retry_pending_upgrade_cancellations(): void {
		$member_ids = array();
		$page       = 1;
		do {
			$batch      = get_users(
				array(
					'meta_key' => 'urm_previous_subscription_data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'fields'   => 'ID',
					'number'   => self::UPGRADE_RECONCILE_BATCH,
					'paged'    => $page++,
				)
			);
			$member_ids = array_merge( $member_ids, $batch );
		} while ( count( $batch ) === self::UPGRADE_RECONCILE_BATCH ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- count() stays in the loop condition because the batch is measured on every pass.

		foreach ( $member_ids as $member_id ) {
			$member_id = absint( $member_id );
			$next      = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
			$previous  = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );

			if ( ! is_array( $next ) || ! is_array( $previous ) || 'stripe' !== ( $next['payment_method'] ?? '' ) || ! empty( $next['delayed_until'] ) || empty( $previous['ID'] ) ) {
				continue;
			}

			$order = $this->orders_repository->retrieve( absint( $next['order_id'] ?? 0 ) );
			if ( empty( $order ) || 'completed' !== ( $order['status'] ?? '' ) ) {
				continue;
			}

			// A row still on the old Stripe subscription means the upgrade was not applied, so that subscription is the live plan.
			$current = $this->members_subscription_repository->retrieve( $previous['ID'] );
			if ( empty( $current ) || ( ! empty( $previous['subscription_id'] ) && ( $current['subscription_id'] ?? '' ) === $previous['subscription_id'] ) ) {
				continue;
			}

			$this->cancel_previous_upgrade_subscription( $member_id );
		}
	}

	/**
	 * Confirm with Stripe that a subscription is paid and return the local status to store for it.
	 *
	 * @since 5.3.4
	 *
	 * @param string $stripe_subscription_id Stripe subscription ID.
	 * @return string 'active', 'trial', or '' when Stripe does not report it as paid or cannot be reached.
	 */
	private function get_live_local_subscription_status( string $stripe_subscription_id ): string {
		try {
			$stripe_status = \Stripe\Subscription::retrieve( $stripe_subscription_id )->status;
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			PaymentGatewayLogging::log_error( 'stripe', 'Failed to verify Stripe subscription status: ' . $e->getMessage() );
			return '';
		}

		$status_map = array(
			'active'   => 'active',
			'trialing' => 'trial',
		);

		return $status_map[ $stripe_status ] ?? '';
	}

	/**
	 * Stop the Stripe subscription a renewal replaces, so the member is not billed on both.
	 *
	 * It is stopped once the new subscription is paid (active or trialing). While the new one still needs
	 * 3D Secure the old one keeps the member covered, and is remembered until the new subscription's first paid invoice.
	 *
	 * @param string     $old_subscription_id Stripe subscription ID the renewal replaces.
	 * @param string     $new_subscription_id Stripe subscription ID created by the renewal.
	 * @param int|string $member_id           Member user ID.
	 * @param string     $new_stripe_status   Status Stripe reported for the new subscription.
	 * @return void
	 */
	private function stop_replaced_subscription( $old_subscription_id, $new_subscription_id, $member_id, $new_stripe_status ) {
		if ( empty( $old_subscription_id ) || $old_subscription_id === $new_subscription_id || 0 !== strpos( (string) $old_subscription_id, 'sub_' ) || 0 === strpos( (string) $old_subscription_id, 'sub_sched_' ) ) {
			return;
		}

		if ( ! in_array( $new_stripe_status, array( 'active', 'trialing' ), true ) ) {
			update_user_meta(
				absint( $member_id ),
				'urm_stripe_replaced_subscription',
				array(
					'old' => sanitize_text_field( $old_subscription_id ),
					'new' => sanitize_text_field( $new_subscription_id ),
				)
			);

			return;
		}

		try {
			$old_subscription = \Stripe\Subscription::retrieve( $old_subscription_id );

			if ( $old_subscription && ! in_array( $old_subscription->status, array( 'canceled', 'incomplete_expired' ), true ) ) {
				$old_subscription->cancel();

				PaymentGatewayLogging::log_general(
					'stripe',
					'Replaced Stripe subscription canceled after renewal' . "\n" . wp_json_encode(
						array(
							'event_type'          => 'renewal_replaced_subscription_canceled',
							'old_subscription_id' => $old_subscription_id,
							'new_subscription_id' => $new_subscription_id,
							'member_id'           => $member_id,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);
			}

			delete_user_meta( absint( $member_id ), 'urm_stripe_replaced_subscription' );
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to cancel the Stripe subscription replaced by a renewal: ' . $e->getMessage(),
				array(
					'error_code'          => 'REPLACED_SUBSCRIPTION_CANCEL_FAILED',
					'old_subscription_id' => $old_subscription_id,
					'new_subscription_id' => $new_subscription_id,
					'member_id'           => $member_id,
				)
			);
		}
	}

	/**
	 * Create Stripe subscription.
	 *
	 * @param string $customer_id       Customer ID.
	 * @param string $payment_method_id Payment method ID.
	 * @param int    $member_id         Member ID.
	 * @param bool   $is_upgrading      Whether this is an upgrade.
	 * @param int    $team_id           Team ID.
	 * @return array|\WP_Error
	 */
	public function create_subscription( $customer_id, $payment_method_id, $member_id, $is_upgrading, $team_id ) {
		self::ensure_webhook_for_current_mode();
		$member_order     = $this->members_orders_repository->get_member_orders( $member_id );
		$membership       = $this->membership_repository->get_single_membership_by_ID( $member_order['item_id'] );
		$membership_metas = wp_unslash( json_decode( $membership['meta_value'], true ) );

		$membership_metas['post_title'] = $membership['post_title'];

		// Deferred upgrades leave the subscription row on the old item_id until payment is confirmed.
		$member_subscription = ( $is_upgrading && ! empty( $member_order['subscription_id'] ) )
			? $this->members_subscription_repository->retrieve( $member_order['subscription_id'] )
			: $this->members_subscription_repository->get_subscription_data_by_member_and_membership_id( $member_id, $membership['ID'], $member_order['subscription_id'] ?? 0 );
		$is_automatic        = 'automatic' === get_option( 'user_registration_renewal_behaviour', 'automatic' );

		$membership_process = urm_get_membership_process( $member_id );
		$is_renewing        = $this->is_renewing_membership( $membership_process, $member_order['item_id'] );
		$next_subscription  = $is_upgrading ? json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true ) : array();
		$is_delayed_upgrade = $is_upgrading && ! empty( $next_subscription['delayed_until'] );
		$previous_sub_data  = $is_upgrading ? json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true ) : array();
		// The local row is overwritten with the new subscription's ID below, so keep the one a renewal or immediate upgrade replaces.
		if ( $is_renewing ) {
			$replaced_subscription_id = $member_subscription['subscription_id'] ?? '';
		} elseif ( $is_upgrading && ! $is_delayed_upgrade ) {
			$replaced_subscription_id = ! empty( $previous_sub_data['subscription_id'] ) ? $previous_sub_data['subscription_id'] : ( $member_subscription['subscription_id'] ?? '' );
		} else {
			$replaced_subscription_id = '';
		}

		$response = array(
			'status' => false,
		);

		if ( $team_id ) {
			$team_data = get_post_meta( $team_id, 'urm_team_data', true );
			if ( ! $team_data ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Invalid team data' . "\n" . wp_json_encode(
						array(
							'error_code' => 'INVALID_TEAM_DATA',
							'member_id'  => $member_id,
						),
						JSON_PRETTY_PRINT
					)
				);

				return $response;
			}
			$membership_type = $team_data['team_plan_type'] ?? 'unknown';
			if ( 'one-time' === $membership_type ) {
				$membership_type = 'paid';
				PaymentGatewayLogging::log_error(
					'stripe',
					'Not a subscription membership' . "\n" . wp_json_encode(
						array(
							'error_code' => 'NOT_SUBSCRIPTION',
							'member_id'  => $member_id,
						),
						JSON_PRETTY_PRINT
					)
				);

				return $response;
			} else {
				$subscription_value    = $team_data['team_duration_value'];
				$subscription_duration = $team_data['team_duration_period'];
			}
		} else {
			$membership_type       = $membership_metas['type'] ?? 'unknown';
			$subscription_value    = $membership_metas['subscription']['value'];
			$subscription_duration = $membership_metas['subscription']['duration'];
		}

		PaymentGatewayLogging::log_api_request(
			'stripe',
			'Creating Stripe subscription',
			array(
				'customer_id'       => $customer_id,
				'payment_method_id' => $payment_method_id,
				'member_id'         => $member_id,
				'is_upgrading'      => $is_upgrading,
				'membership_type'   => $membership_type,
			)
		);

		if ( empty( $member_subscription ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Subscription not found for member' . "\n" . wp_json_encode(
					array(
						'error_code' => 'SUBSCRIPTION_NOT_FOUND',
						'member_id'  => $member_id,
					),
					JSON_PRETTY_PRINT
				)
			);

			return $response;
		}

		$stripe_product_details = $membership_metas['payment_gateways']['stripe'] ?? array();

		if ( ! is_array( $stripe_product_details ) || empty( $stripe_product_details['price_id'] ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe product details missing or invalid for membership' . "\n" . wp_json_encode(
					array(
						'error_code'     => 'STRIPE_PRODUCT_NOT_CONFIGURED',
						'member_id'      => $member_id,
						'stripe_details' => is_array( $stripe_product_details ) ? $stripe_product_details : gettype( $stripe_product_details ),
					),
					JSON_PRETTY_PRINT
				)
			);
			$response['status']  = false;
			$response['message'] = __( 'Stripe is not properly configured for this membership. Please save the membership settings to re-sync with Stripe.', 'user-registration' );
			return $response;
		}

		try {

			$order_detail     = $this->orders_repository->get_order_detail( $member_order['ID'] );
			$order_repository = new OrdersRepository();
			$local_currency   = $order_repository->get_order_meta_by_order_id_and_meta_key( $order_detail['order_id'], 'local_currency' );
			$tax_data_meta    = $order_repository->get_order_meta_by_order_id_and_meta_key( $order_detail['order_id'], 'tax_data' );
			$tax_data         = ! empty( $tax_data_meta['meta_value'] ) ? json_decode( $tax_data_meta['meta_value'], true ) : array();

			$currency = ! empty( $local_currency['meta_value'] )
				? strtoupper( $local_currency['meta_value'] )
				: strtoupper( get_option( 'user_registration_payment_currency', 'USD' ) );

			$total_amount = ! empty( $member_order['total_amount'] )
				? (float) $member_order['total_amount']
				: 0.0;

			$total_amount = $this->calculate_stripe_amount( $total_amount, $currency );

			$customer            = \Stripe\Customer::retrieve( $customer_id );
			$payment_method      = \Stripe\PaymentMethod::retrieve( $payment_method_id );
			$current_stripe_mode = self::get_stripe_settings()['mode'];
			if ( ! $payment_method->livemode && 'live' === $current_stripe_mode ) {
				$response['status']  = false;
				$response['message'] = __( 'Test card numbers are not accepted in live mode. Please use a real payment card.', 'user-registration' );
				return $response;
			}

			if ( $payment_method->livemode && 'test' === $current_stripe_mode ) {
				$response['status']  = false;
				$response['message'] = __( 'Real card numbers are not accepted in test mode. Please use a Stripe test card.', 'user-registration' );
				return $response;
			}
			$payment_method->attach(
				array(
					'customer' => $customer->id,
				)
			);

			\Stripe\Customer::update(
				$customer->id,
				array(
					'invoice_settings' => array(
						'default_payment_method' => $payment_method->id,
					),
				)
			);

			// Re-resolve the Stripe price for team pricing, local currency, or a missing stored price_id.
			$is_local_currency_subscription = ! $team_id && ! empty( $local_currency['meta_value'] );
			$stored_price_id                = $stripe_product_details['price_id'] ?? '';

			// Use the pre-tax amount so Stripe applies the tax rate on top (visible on its invoice).
			$price_amount = $total_amount;
			if ( $is_local_currency_subscription && ! empty( $tax_data['tax_rate'] ) ) {
				$price_amount = (int) round( $total_amount / ( 1 + floatval( $tax_data['tax_rate'] ) / 100 ) );
			}

			if ( $team_id || $is_local_currency_subscription || empty( $stored_price_id ) ) {
				$effective_price_id = $this->ensure_price_in_stripe(
					'subscription',
					$stripe_product_details['product_id'] ?? '',
					$stored_price_id,
					$price_amount,
					$currency,
					array(
						'subscription_duration' => $subscription_duration,
						'subscription_value'    => $subscription_value,
					)
				);
			} else {
				$effective_price_id = $stored_price_id;
			}

			// UR-4386: 100% coupon on a subscription => first period free. Create a Stripe
			// Subscription Schedule starting one billing period out (nothing charged now; full
			// price bills from the next cycle) instead of a normal subscription.
			$is_full_discount_subscription = ( ! $team_id )
				&& ( 'subscription' === $membership_type )
				&& ( 0.0 === (float) $member_order['total_amount'] )
				&& ! empty( $order_detail['coupon'] )
				&& ur_check_module_activation( 'coupon' );

			if ( $is_full_discount_subscription ) {
				// Server-side re-validation: the coupon must exist, be active, and truly zero the
				// plan amount, so a forged $0 order cannot obtain a free period.
				$coupon_details = ur_get_coupon_details( $order_detail['coupon'] );
				$plan_amount    = floatval( $membership_metas['amount'] ?? 0 );
				$discount_type  = $coupon_details['coupon_discount_type'] ?? 'fixed';
				$discount_value = floatval( $coupon_details['coupon_discount'] ?? 0 );
				$discount       = ( 'percent' === $discount_type ) ? ( $plan_amount * $discount_value / 100 ) : $discount_value;
				$is_zeroed      = ! empty( $coupon_details )
					&& ! empty( $coupon_details['coupon_status'] )
					&& ( $plan_amount > 0 )
					&& ( 0.0 === round( max( 0, $plan_amount - $discount ), 2 ) );

				if ( $is_zeroed ) {
					$start_ts = ( new \DateTime( "+ {$subscription_value} {$subscription_duration}" ) )->getTimestamp();

					// UR-4386: the price above came from the discounted order total (0) => a $0 recurring
					// price for local-currency / missing-price subs. Re-resolve against the FULL amount.
					$schedule_full_amount = $plan_amount;
					if ( $is_local_currency_subscription ) {
						$lc_full = $order_repository->get_order_meta_by_order_id_and_meta_key( $order_detail['order_id'], 'local_currency_converted_amount' );
						if ( ! empty( $lc_full['meta_value'] ) ) {
							$schedule_full_amount = (float) $lc_full['meta_value'];
						}
					}

					// Pre-tax minor units; tax is added on top via the phase's default_tax_rates.
					$schedule_price_minor = $this->calculate_stripe_amount( $schedule_full_amount, $currency );

					// Force a fresh price for local currency (stored price_id is in the global currency).
					$effective_price_id = $this->ensure_price_in_stripe(
						'subscription',
						$stripe_product_details['product_id'] ?? '',
						$is_local_currency_subscription ? '' : $stored_price_id,
						$schedule_price_minor,
						$currency,
						array(
							'subscription_duration' => $subscription_duration,
							'subscription_value'    => $subscription_value,
						)
					);

					// Single open-ended phase starting one billing period in the future: nothing is
					// charged until start_date, then the plan bills at full price indefinitely.
					$phase = array(
						'items' => array(
							array( 'price' => $effective_price_id ),
						),
					);

					// Reflect membership tax on the scheduled subscription's invoices.
					if ( ! empty( $tax_data['tax_rate'] ) ) {
						$stripe_tax_rate_id = $this->get_or_create_stripe_tax_rate( floatval( $tax_data['tax_rate'] ) );
						if ( ! empty( $stripe_tax_rate_id ) ) {
							$phase['default_tax_rates'] = array( $stripe_tax_rate_id );
						}
					}

					$schedule_args = array(
						'customer'         => $customer->id,
						'start_date'       => $start_ts,
						'end_behavior'     => 'release',
						'phases'           => array( $phase ),
						'default_settings' => array(
							'default_payment_method' => $payment_method->id,
						),
					);

					try {
						$schedule = \Stripe\SubscriptionSchedule::create( $schedule_args );
					} catch ( \Exception $schedule_ex ) {
						// UR-4386: schedule not created -> keep order/subscription pending (no access);
						// don't delete the registered user.
						PaymentGatewayLogging::log_error(
							'stripe',
							'Stripe subscription schedule creation failed (100% coupon)' . "\n" . wp_json_encode(
								array(
									'error_code'    => 'STRIPE_SCHEDULE_CREATE_FAILED',
									'error_message' => $schedule_ex->getMessage(),
									'member_id'     => $member_id,
								),
								JSON_PRETTY_PRINT
							)
						);
						$this->members_orders_repository->update( $member_order['ID'], array( 'status' => 'pending' ) );
						$this->members_subscription_repository->update( $member_order['subscription_id'], array( 'status' => 'pending' ) );

						$response['subscription'] = array(
							'id'             => '',
							'status'         => 'pending',
							'latest_invoice' => array( 'payment_intent' => null ),
						);
						$response['message']      = __( 'Registration complete, but the subscription could not be scheduled yet. Your membership is pending.', 'user-registration' );
						$response['status']       = true;

						return $response;
					}

					PaymentGatewayLogging::log_api_response(
						'stripe',
						'Stripe subscription schedule created (100% coupon, delayed start)',
						array(
							'schedule_id' => $schedule->id,
							'start_date'  => $start_ts,
							'member_id'   => $member_id,
						)
					);

					// Store the schedule id; the webhook back-fills the real subscription id once it starts.
					update_user_meta( $member_id, 'urm_stripe_schedule_id', sanitize_text_field( $schedule->id ) );

					// UR-4386: schedule created (sub_sched_ returned) -> billing is set up, so activate
					// now. First charge is one period later; if it fails, handle_failed_invoice() reverts
					// to pending once Stripe has no retry left.
					$this->members_orders_repository->update(
						$member_order['ID'],
						array(
							'status'         => 'completed',
							'transaction_id' => $schedule->id,
						)
					);

					$schedule_update = array(
						'subscription_id' => sanitize_text_field( $schedule->id ),
						'status'          => 'active',
					);
					$upgrade_fields  = $is_upgrading ? $this->apply_deferred_stripe_upgrade( $member_id, $member_order, $schedule->id ) : array();

					$this->members_subscription_repository->update(
						$member_order['subscription_id'],
						array_merge( $upgrade_fields, $schedule_update )
					);

					if ( $is_upgrading && ! $is_delayed_upgrade && ! empty( $upgrade_fields ) ) {
						$this->cancel_previous_upgrade_subscription( $member_id, is_array( $previous_sub_data ) ? $previous_sub_data : array(), $schedule->id );
					} elseif ( $is_renewing ) {
						$this->stop_replaced_subscription( $replaced_subscription_id, $schedule->id, $member_id, 'active' );
					}

					$this->sendEmail( $member_order['ID'], $member_subscription, $membership_metas, $member_id, $response );

					// Subscription-shaped payload the checkout JS expects (active + null payment_intent => no SCA).
					$response['subscription'] = array(
						'id'             => $schedule->id,
						'status'         => 'active',
						'schedule'       => $schedule->id,
						'latest_invoice' => array( 'payment_intent' => null ),
					);
					$response['message']      = __( 'New member has been successfully created. The subscription is scheduled to start after the free coupon period.', 'user-registration' );
					$response['status']       = true;

					return $response;
				}
			}

			$subscription_details = array(
				'customer'         => $customer->id,
				'items'            => array(
					array(
						'price' => $effective_price_id,
					),
				),
				'payment_settings' => array(
					'save_default_payment_method' => 'on_subscription',
				),
			);

			$subscription_details['expand'] = array( 'latest_invoice.payments' );

			// Handle trial period.
			if ( isset( $membership_metas['trial_status'] ) && 'on' === $membership_metas['trial_status'] && ! $team_id ) {
				$trail_period                      = strtotime( date( 'Y-m-d H:i:s', strtotime( '+' . $membership_metas['trial_data']['value'] . ' ' . $membership_metas['trial_data']['duration'] ) ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
				$subscription_details['trial_end'] = $trail_period;
			}

			// Handle coupon section.
			if ( ! empty( $order_detail['coupon'] ) ) {
				$coupon_details = ur_get_coupon_details( $order_detail['coupon'] );
				if ( ! empty( $coupon_details['stripe_coupon_id'] ) ) {
					$subscription_details['discounts'] = array( array( 'coupon' => $coupon_details['stripe_coupon_id'] ) );
				}
			}

			// Apply tax rate to Stripe subscription so tax is reflected in Stripe invoices.
			if ( ! empty( $tax_data['tax_rate'] ) ) {
				$stripe_tax_rate_id = $this->get_or_create_stripe_tax_rate( floatval( $tax_data['tax_rate'] ) );
				if ( ! empty( $stripe_tax_rate_id ) ) {
					$subscription_details['default_tax_rates'] = array( $stripe_tax_rate_id );
				}
			}

			if ( $is_upgrading ) {
				PaymentGatewayLogging::log_general(
					'stripe',
					'Processing Stripe membership upgrade' . "\n" . wp_json_encode(
						array(
							'event_type'      => 'upgrade_processing',
							'member_id'       => $member_id,
							'membership_type' => $membership_type,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);

				$previous_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );

				if ( $previous_subscription ) {
					$previous_membership = $this->membership_repository->get_single_membership_by_ID( $previous_subscription['item_id'] );

					if ( ! empty( $previous_membership['meta_value'] ) ) {
						$previous_membership_metas = json_decode( wp_unslash( $previous_membership['meta_value'] ), true );

						if ( isset( $previous_membership_metas['type'], $previous_membership_metas['amount'] ) && 'free' !== $previous_membership_metas['type'] ) {
							$new_price     = isset( $membership_metas['amount'] ) ? (float) $membership_metas['amount'] : 0;
							$current_price = (float) $previous_membership_metas['amount'];

							// Convert both plans' base prices into $currency (resolved above from the order).
							$global_currency = strtoupper( get_option( 'user_registration_payment_currency', 'USD' ) );

							if ( $currency !== $global_currency && class_exists( CoreFunctions::class ) ) {
								if ( ! empty( $membership_metas['local_currency'] ) && ur_string_to_bool( $membership_metas['local_currency']['is_enable'] ) ) {
									$new_zone_id = CoreFunctions::ur_get_zone_id_by_currency( $membership_metas['local_currency'], $currency );
									if ( ! empty( $new_zone_id ) ) {
										$new_pricing_data = CoreFunctions::ur_get_pricing_zone_by_id( $new_zone_id );
										$new_price        = CoreFunctions::ur_get_amount_after_conversion( $new_price, $currency, $new_pricing_data, $membership_metas['local_currency'], $new_zone_id );
									}
								}

								if ( ! empty( $previous_membership_metas['local_currency'] ) && ur_string_to_bool( $previous_membership_metas['local_currency']['is_enable'] ) ) {
									$current_zone_id = CoreFunctions::ur_get_zone_id_by_currency( $previous_membership_metas['local_currency'], $currency );
									if ( ! empty( $current_zone_id ) ) {
										$current_pricing_data = CoreFunctions::ur_get_pricing_zone_by_id( $current_zone_id );
										$current_price        = CoreFunctions::ur_get_amount_after_conversion( $current_price, $currency, $current_pricing_data, $previous_membership_metas['local_currency'], $current_zone_id );
									}
								}
							}

							$previous_membership_metas['amount'] = $current_price;

							$membership_upgrade_service      = new UpgradeMembershipService();
							$previous_membership_metas['ID'] = $previous_membership['ID'];
							$upgrade_details                 = $membership_upgrade_service->get_upgrade_details( $previous_membership_metas );
							$upgrade_type                    = $upgrade_details['upgrade_type'] ?? '';
							$first_month_price               = $new_price - $current_price;

							if ( 'full' === $upgrade_type ) {
								$first_month_price = $new_price;
							}

							if ( ( $new_price > $current_price ) && ( ! empty( $order_detail['coupon'] ) || 'pro-rata' == $upgrade_type ) ) {
								if ( isset( $order_detail['coupon'] ) && ! empty( $order_detail['coupon'] ) && ur_check_module_activation( 'coupon' ) ) {
									$coupon_details  = ur_get_coupon_details( $order_detail['coupon'] );
									$discount_amount = ( 'fixed' === $coupon_details['coupon_discount_type'] ) ? $coupon_details['coupon_discount'] : $first_month_price * $coupon_details['coupon_discount'] / 100;

									if ( 'full' === $upgrade_type ) {
										$amount = $discount_amount;
									} else {
										$amount = $current_price + $discount_amount;
									}
								} elseif ( 'pro-rata' === $upgrade_type ) {
									$proration_result = $membership_upgrade_service->handle_subscription_to_paid_or_subscription_membership_upgrade(
										$previous_membership_metas,
										$membership_metas,
										$previous_subscription,
										false
									);
									$chargeable       = isset( $proration_result['chargeable_amount'] ) ? floatval( $proration_result['chargeable_amount'] ) : floatval( $new_price );
									$amount           = max( 0, $new_price - $chargeable );
								}

								$amount = $this->calculate_stripe_amount( $amount, $currency );

								PaymentGatewayLogging::log_general(
									'stripe',
									'Creating upgrade discount coupon' . "\n" . wp_json_encode(
										array(
											'event_type' => 'upgrade_coupon_created',
											'member_id'  => $member_id,
											'old_price'  => $current_price,
											'new_price'  => $new_price,
											'discount_amount' => $amount,
										),
										JSON_PRETTY_PRINT
									),
									'debug'
								);

								$coupon = \Stripe\Coupon::create(
									array(
										'amount_off' => $amount,
										'currency'   => strtolower( $currency ),
										'duration'   => 'once',
										'name'       => 'UpgradeCoupon',
									)
								);

								$subscription_details['discounts'] = array( array( 'coupon' => $coupon->id ) );
							}
						}
					}
				}

				$next_subscription = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
				if ( ! empty( $next_subscription['delayed_until'] ) ) {
					$subscription_details['trial_end'] = strtotime( $next_subscription['delayed_until'] );

					PaymentGatewayLogging::log_general(
						'stripe',
						'Upgrade scheduled with delayed start' . "\n" . wp_json_encode(
							array(
								'event_type'    => 'upgrade_delayed_start',
								'member_id'     => $member_id,
								'delayed_until' => $next_subscription['delayed_until'],
							),
							JSON_PRETTY_PRINT
						),
						'notice'
					);
				} elseif (
					! empty( $previous_subscription['trial_end_date'] ) &&
					isset( $membership_metas['type'], $membership_metas['trial_status'] ) &&
					'subscription' === $membership_metas['type'] &&
					'on' === $membership_metas['trial_status']
				) {
					$subscription_details['trial_end'] = strtotime( $previous_subscription['trial_end_date'] );

					PaymentGatewayLogging::log_general(
						'stripe',
						'Upgrade preserving trial period' . "\n" . wp_json_encode(
							array(
								'event_type'     => 'upgrade_trial_preserved',
								'member_id'      => $member_id,
								'trial_end_date' => $previous_subscription['trial_end_date'],
							),
							JSON_PRETTY_PRINT
						),
						'notice'
					);
				}
			}

			if ( ! $is_automatic && $is_renewing && $is_upgrading ) {
				// An upgrade that is also flagged as a renewal still ends on the old expiry plus one period.
				$next_billing_date = new \DateTime( $member_subscription['next_billing_date'] );
				$today             = new \DateTime( 'today' );
				if ( $next_billing_date < $today ) {
					$next_billing_date = $today;
				}
				$subscription_details['cancel_at'] = $next_billing_date->modify( "+ $subscription_value $subscription_duration" )->getTimestamp();
			} elseif ( ! $is_automatic && ( $is_renewing || ! $is_upgrading ) ) {
				// A plan trial is for the first purchase. Leaving it on a renewal makes the current
				// period the trial, and cancel-at-period-end would then end the renewal before it is charged.
				if ( $is_renewing ) {
					unset( $subscription_details['trial_end'] );
				}
				$subscription_details = array_merge(
					$subscription_details,
					$this->manual_subscription_end( $is_renewing, (string) $subscription_value, (string) $subscription_duration )
				);
			}

			PaymentGatewayLogging::log_debug(
				'stripe',
				'Creating subscription with details',
				array(
					'price_id'    => $stripe_product_details['price_id'],
					'customer_id' => $customer_id,
					'member_id'   => $member_id,
					'has_trial'   => isset( $subscription_details['trial_end'] ),
					'has_coupon'  => isset( $subscription_details['discounts'] ),
				)
			);

			$subscription        = \Stripe\Subscription::create( $subscription_details );
			$subscription_status = $subscription->status ?? '';
			$new_stripe_status   = $subscription_status;
			PaymentGatewayLogging::log_api_response(
				'stripe',
				'Stripe subscription created',
				array(
					'subscription_id'     => $subscription->id,
					'subscription_status' => $subscription_status,
					'member_id'           => $member_id,
					'membership_type'     => $membership_type,
				)
			);

			$payments_data  = isset( $subscription->latest_invoice->payments->data ) ? (array) $subscription->latest_invoice->payments->data : array();
			$payment_intent = ! empty( $payments_data ) ? ( $payments_data[0]->payment->payment_intent ?? null ) : null;

			if ( empty( $payment_intent ) && isset( $subscription->latest_invoice->payment_intent ) ) {
				$payment_intent = $subscription->latest_invoice->payment_intent;
			}

			// Retrieve the PaymentIntent (newer Stripe API returns only an id) and expose it on the
			// invoice so the front-end can run 3D Secure / SCA.
			if ( ! empty( $payment_intent ) && is_string( $payment_intent ) ) {
				try {
					$payment_intent = \Stripe\PaymentIntent::retrieve( $payment_intent );
				} catch ( \Exception $e ) {
					$payment_intent = null;
				}
			}

			if ( ! empty( $payment_intent ) && ! is_string( $payment_intent ) && isset( $subscription->latest_invoice ) ) {
				$subscription->latest_invoice->payment_intent = $payment_intent;
			}

			$three_ds2_source = '';
			if ( ! empty( $payment_intent ) && ! is_string( $payment_intent ) ) {
				$three_ds2_source = $payment_intent->next_action->use_stripe_sdk->three_d_secure_2_source ?? '';
			}

			$pi_id = '';
			if ( ! empty( $payment_intent ) ) {
				$pi_id = is_string( $payment_intent ) ? $payment_intent : ( $payment_intent->id ?? '' );
			}

			if ( 'active' === $subscription_status || 'trialing' === $subscription_status || ( 'incomplete' === $subscription_status && ! empty( $three_ds2_source ) ) ) {
				$status         = ( 'incomplete' === $subscription_status && ! empty( $three_ds2_source ) ) ? 'pending' : 'completed';
				$transaction_id = ! empty( $pi_id ) ? $pi_id : $subscription->id;
				$this->members_orders_repository->update(
					$member_order['ID'],
					array(
						'status'         => $status,
						'transaction_id' => $transaction_id,
					)
				);

				switch ( $subscription_status ) {
					case 'trialing':
						$subscription_status = ( $is_upgrading && ! empty( $next_subscription['delayed_until'] ) ) ? 'active' : 'trial';
						break;
					case 'incomplete':
						if ( ! empty( $three_ds2_source ) ) {
							$subscription_status = 'pending';
						}
						break;
					default:
						break;
				}

				if ( $is_upgrading && 'pending' === $subscription_status ) {
					// Defer local subscription mutation until 3DS confirmation succeeds.
					$order_repository->delete_order_meta(
						array(
							'order_id' => $member_order['ID'],
							'meta_key' => 'urm_pending_stripe_subscription_id',
						)
					);
					$order_repository->update_order_meta(
						array(
							'order_id'   => $member_order['ID'],
							'meta_key'   => 'urm_pending_stripe_subscription_id',
							'meta_value' => sanitize_text_field( $subscription->id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The query is left unchanged because rewriting it would change the SQL.
						)
					);
				} else {
					$subscription_update = array(
						'subscription_id' => sanitize_text_field( $subscription->id ),
						'status'          => $subscription_status,
					);
					$upgrade_fields      = array();
					if ( $is_upgrading ) {
						$upgrade_fields      = $this->apply_deferred_stripe_upgrade( $member_id, $member_order, $subscription->id );
						$subscription_update = array_merge( $upgrade_fields, $subscription_update );
					}

					// Without deferred fields (and not a delayed upgrade) the saved change belongs to another membership or attempt, so this row must not take the new subscription id.
					if ( ! $is_upgrading || ! empty( $upgrade_fields ) || ! empty( $next_subscription['delayed_until'] ) ) {
						$this->members_subscription_repository->update(
							$member_order['subscription_id'],
							$subscription_update
						);
						$member_subscription = array_merge( $member_subscription, $subscription_update );
					}
				}

				if ( $is_upgrading && ! $is_delayed_upgrade && in_array( $new_stripe_status, array( 'active', 'trialing' ), true ) ) {
					$this->cancel_previous_upgrade_subscription( $member_id, is_array( $previous_sub_data ) ? $previous_sub_data : array(), $subscription->id );
				} else {
					$this->stop_replaced_subscription( $replaced_subscription_id, $subscription->id, $member_id, $new_stripe_status );
				}

				PaymentGatewayLogging::log_debug(
					'stripe',
					'[Member ID #' . $member_id . '] Subscription record updated with Stripe subscription ID' . "\n" . wp_json_encode(
						array(
							'local_subscription_id'  => $member_order['subscription_id'],
							'stripe_subscription_id' => $subscription->id,
							'subscription_status'    => $subscription_status,
						),
						JSON_PRETTY_PRINT
					)
				);

				// Send the confirmation email / log success only once the first invoice is paid.
				// On 3D Secure/SCA the order is still pending here; the email is sent later in handle_stripe_payment_confirmation().
				if ( 'completed' === $status ) {
					PaymentGatewayLogging::log_transaction_success(
						'stripe',
						'Stripe subscription activated successfully',
						array(
							'subscription_id'     => $subscription->id,
							'subscription_status' => $subscription_status,
							'order_id'            => $member_order['ID'],
							'member_id'           => $member_id,
							'membership_type'     => $membership_type,
						)
					);

					$this->sendEmail( $member_order['ID'], $member_subscription, $membership_metas, $member_id, $response );

					$response['message'] = get_option( 'user_registration_successful_membership_creation_message', esc_html__( 'New member has been successfully created.', 'user-registration' ) );
				} else {
					PaymentGatewayLogging::log_general(
						'stripe',
						'Stripe subscription created, awaiting 3D Secure confirmation' . "\n" . wp_json_encode(
							array(
								'subscription_id'     => $subscription->id,
								'subscription_status' => $subscription_status,
								'order_id'            => $member_order['ID'],
								'member_id'           => $member_id,
								'membership_type'     => $membership_type,
							),
							JSON_PRETTY_PRINT
						),
						'notice'
					);

					$response['message'] = __( 'Payment requires additional verification.', 'user-registration' );
				}

				$response['subscription'] = $subscription;
				$response['status']       = true;
			} elseif ( 'incomplete' === $subscription_status ) {
				PaymentGatewayLogging::log_general(
					'stripe',
					'Stripe subscription requires 3D Secure verification' . "\n" . wp_json_encode(
						array(
							'subscription_id'     => $subscription->id,
							'subscription_status' => $subscription_status,
							'member_id'           => $member_id,
							'membership_type'     => $membership_type,
							'requires_action'     => true,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);

				// Persist the PaymentIntent ID even for non-3DS2 incomplete subscriptions so confirm_payment() and webhooks match the order.
				if ( ! empty( $member_order['ID'] ) && ! empty( $pi_id ) ) {
					$this->members_orders_repository->update(
						$member_order['ID'],
						array(
							'status'         => 'pending',
							'transaction_id' => sanitize_text_field( $pi_id ),
						)
					);
				}

				if ( $is_upgrading ) {
					// Keep the existing subscription active on the old plan until 3DS succeeds.
					$order_repository->delete_order_meta(
						array(
							'order_id' => $member_order['ID'],
							'meta_key' => 'urm_pending_stripe_subscription_id',
						)
					);
					$order_repository->update_order_meta(
						array(
							'order_id'   => $member_order['ID'],
							'meta_key'   => 'urm_pending_stripe_subscription_id',
							'meta_value' => sanitize_text_field( $subscription->id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The query is left unchanged because rewriting it would change the SQL.
						)
					);
				} else {
					$this->members_subscription_repository->update(
						$member_order['subscription_id'],
						array(
							'subscription_id' => sanitize_text_field( $subscription->id ),
							'status'          => 'pending',
						)
					);
				}

				$this->stop_replaced_subscription( $replaced_subscription_id, $subscription->id, $member_id, $new_stripe_status );

				$response['subscription'] = $subscription;
				$response['message']      = __( 'Payment requires additional verification.', 'user-registration' );
				$response['status']       = true;
			}

			return $response;
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe subscription creation failed' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'STRIPE_SUBSCRIPTION_ERROR',
						'error_message'   => $e->getMessage(),
						'member_id'       => $member_id,
						'membership_type' => $membership_type,
					),
					JSON_PRETTY_PRINT
				)
			);

			if ( $is_renewing ) {
				// Without this the order stays pending and the marker blocks every later renewal.
				$this->members_orders_repository->update( $member_order['ID'], array( 'status' => 'failed' ) );
				$this->clear_renewal_marker( $member_id, $member_order['item_id'] );

				do_action( 'user_registration_membership_renewal_failed', $member_id, $member_order['item_id'] );
			}

			if ( ! $is_upgrading && ! $is_renewing && ! $this->is_existing_member( $member_id ) ) {
				if ( $this->can_discard_pending_member( $member_id ) ) {
					wp_delete_user( absint( $member_id ) );
				}
				$this->members_orders_repository->delete_member_order( $member_id );
				$customer = \Stripe\Customer::retrieve( $customer_id );
				$customer->delete();
			}

			wp_send_json_error(
				array(
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Sync coupon to Stripe.
	 *
	 * @param array $data            Coupon data.
	 * @param array $old_coupon_data Old coupon data.
	 *
	 * @return array
	 * @throws ApiErrorException When Stripe API error occurs.
	 */
	public function sync_coupon( $data, $old_coupon_data ) {

		$currency         = get_option( 'user_registration_payment_currency', 'USD' );
		$all_coupon       = \Stripe\Coupon::all();
		$coupon_exists    = false;
		$stripe_coupon_id = '';
		foreach ( $all_coupon->data as $key => $coupon ) {
			if ( isset( $coupon->metadata->coupon ) && strtolower( $data['post_data']['post_content'] ) === $coupon->metadata->coupon ) {
				$coupon_exists    = true;
				$stripe_coupon_id = $coupon->id;
			}
		}
		// Delete coupon if new changes introduced.
		if ( $coupon_exists && ( $old_coupon_data['coupon_discount'] !== $data['post_meta_data']['coupon_discount'] || $old_coupon_data['coupon_discount_type'] !== $data['post_meta_data']['coupon_discount_type'] ) ) {
			$coupon = \Stripe\Coupon::retrieve( $stripe_coupon_id );
			$coupon->delete();
		}
		$amount = $this->calculate_stripe_amount( abs( $data['post_meta_data']['coupon_discount'] ), $currency );

		$coupon_details = array(
			'currency' => strtolower( $currency ),
			'duration' => 'once',
			'metadata' => array(
				'coupon' => strtolower( $data['post_data']['post_content'] ),
			),
		);
		if ( 'fixed' === $data['post_meta_data']['coupon_discount_type'] ) {
			$coupon_details['amount_off'] = $amount;
		} elseif ( 'percent' === $data['post_meta_data']['coupon_discount_type'] ) {
			$coupon_details['percent_off'] = $data['post_meta_data']['coupon_discount'];
		}
		$coupon           = \Stripe\Coupon::create( $coupon_details );
		$stripe_coupon_id = $coupon->id;

		$data['post_meta_data']['stripe_coupon_id'] = $stripe_coupon_id;

		return $data;
	}

	/**
	 * Cancel Stripe subscription.
	 *
	 * @param array $order         Order data.
	 * @param array $subscription  Subscription data.
	 * @param bool  $force_cancel  When true, cancel immediately; otherwise cancel at period end.
	 * @return array
	 */
	public function cancel_subscription( $order, $subscription, $force_cancel = false ) {

		$response = array(
			'status' => false,
		);

		if ( empty( $subscription['subscription_id'] ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe subscription ID not found for cancellation' . "\n" . wp_json_encode(
					array(
						'error_code' => 'MISSING_SUBSCRIPTION_ID',
						'order_id'   => $order['ID'] ?? 'unknown',
					),
					JSON_PRETTY_PRINT
				)
			);

			return $response;
		}

		PaymentGatewayLogging::log_general(
			'stripe',
			'Cancelling Stripe subscription' . "\n" . wp_json_encode(
				array(
					'event_type'      => 'cancellation_initiated',
					'subscription_id' => $subscription['subscription_id'],
					'force_cancel'    => $force_cancel,
					'order_id'        => $order['ID'] ?? 'unknown',
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);

		$stripe_subscription_id = $subscription['subscription_id'];
		$deleted_sub            = null;

		try {
			// Delayed-start checkouts store a schedule id until the webhook back-fills the real subscription id.
			if ( $force_cancel && 0 === strpos( $stripe_subscription_id, 'sub_sched_' ) ) {
				$schedule = \Stripe\SubscriptionSchedule::retrieve( $stripe_subscription_id );

				if ( in_array( $schedule->status, array( 'not_started', 'active', 'canceled' ), true ) ) {
					// Cancelling a schedule also cancels any subscription it has already started.
					if ( 'canceled' !== $schedule->status ) {
						$schedule->cancel();
					}

					$response['status'] = true;

					PaymentGatewayLogging::log_general(
						'stripe',
						'Subscription schedule cancelled successfully' . "\n" . wp_json_encode(
							array(
								'event_type'  => 'cancellation_success',
								'schedule_id' => $stripe_subscription_id,
							),
							JSON_PRETTY_PRINT
						),
						'success'
					);

					return $response;
				}

				// Released or completed schedules hand billing over to a standalone subscription.
				$stripe_subscription_id = ! empty( $schedule->released_subscription ) ? $schedule->released_subscription : $schedule->subscription;

				if ( empty( $stripe_subscription_id ) ) {
					return $response;
				}
			}

			$stripe_subscription = \Stripe\Subscription::retrieve( $stripe_subscription_id );

			// Already canceled at Stripe: nothing left to stop, so this counts as success.
			if ( $force_cancel && $stripe_subscription && in_array( $stripe_subscription->status, array( 'canceled', 'incomplete_expired' ), true ) ) {
				$response['status'] = true;

				return $response;
			}

			if ( $stripe_subscription ) {
				if ( $force_cancel ) {
					$deleted_sub = $stripe_subscription->cancel();
				} else {
					$deleted_sub = \Stripe\Subscription::update(
						$stripe_subscription_id,
						array(
							'cancel_at_period_end' => true,
						)
					);
				}
			}
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to cancel Stripe subscription' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'STRIPE_CANCELLATION_ERROR',
						'subscription_id' => $subscription['subscription_id'],
						'error_message'   => $e->getMessage(),
						'order_id'        => $order['ID'] ?? 'unknown',
					),
					JSON_PRETTY_PRINT
				)
			);

			return $response;
		}

		$canceled_now     = isset( $deleted_sub['canceled_at'] ) && '' !== $deleted_sub['canceled_at'];
		$cancel_at_period = ! empty( $deleted_sub['cancel_at_period_end'] );

		if ( $canceled_now || ( ! $force_cancel && $cancel_at_period ) ) {
			$response['status'] = true;

			PaymentGatewayLogging::log_general(
				'stripe',
				'Subscription cancelled successfully' . "\n" . wp_json_encode(
					array(
						'event_type'           => 'cancellation_success',
						'subscription_id'      => $subscription['subscription_id'],
						'canceled_at'          => ! empty( $deleted_sub['canceled_at'] ) ? date( 'Y-m-d H:i:s', $deleted_sub['canceled_at'] ) : '', // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- date() is left unchanged because gmdate() would shift the stored calendar day.
						'cancel_at_period_end' => $deleted_sub['cancel_at_period_end'] ?? false,
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);
		}

		return $response;
	}

	/**
	 * What Stripe says about a subscription or schedule that an upgrade through another gateway has to stop.
	 *
	 * @since x.x.x
	 *
	 * @param string $stripe_subscription_id Subscription or schedule ID.
	 *
	 * @return string `stopped` when it bills no more or Stripe has none with this ID, `live` while it can still bill, `unknown` when Stripe cannot be asked.
	 */
	public function get_subscription_state( $stripe_subscription_id ) {
		try {
			$subscription = 0 === strpos( $stripe_subscription_id, 'sub_sched_' )
				? \Stripe\SubscriptionSchedule::retrieve( $stripe_subscription_id )
				: \Stripe\Subscription::retrieve( $stripe_subscription_id );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return 'resource_missing' === $e->getStripeCode() ? 'stopped' : 'unknown';
		}

		return in_array( $subscription->status, array( 'canceled', 'incomplete_expired' ), true ) ? 'stopped' : 'live';
	}

	/**
	 * Reactivates a Stripe subscription if it has been soft-cancelled (cancel_at_period_end).
	 *
	 * @param string $subscription_id Stripe's Subscription ID.
	 *
	 * @return array Response with status flag and message.
	 */
	public function reactivate_subscription( $subscription_id ) {
		$response = array(
			'status' => false,
		);

		if ( empty( $subscription_id ) ) {
			return array(
				'status'  => false,
				'message' => __( 'This subscription can no longer be reactivated. Please purchase the plan again.', 'user-registration' ),
			);
		}

		try {
			$subscription = \Stripe\Subscription::retrieve( $subscription_id );

			if ( isset( $subscription->id ) ) {
				if ( 'canceled' !== $subscription->status && ( 'active' === $subscription->status || true === $subscription->cancel_at_period_end ) ) {
					// A manual renewal is already set to end after the one period the member paid for.
					// Clearing that would turn it into an automatic subscription.
					if ( true === $subscription->cancel_at_period_end && ! $this->renewal_is_manual( $subscription_id ) ) {
						\Stripe\Subscription::update(
							$subscription_id,
							array(
								'cancel_at_period_end' => false,
							)
						);
					}

					return array(
						'status'  => true,
						'message' => __( 'Subscription reactivated successfully.', 'user-registration' ),
					);
				} else {
					PaymentGatewayLogging::log_general(
						'stripe',
						'Subscription not reactivable' . "\n" . wp_json_encode(
							array(
								'subscription_id'     => $subscription_id,
								'subscription_status' => $subscription->status,
								'event_type'          => 'reactivation_failed',
							),
							JSON_PRETTY_PRINT
						),
						'info'
					);

					$response['message'] = ( 'canceled' === $subscription->status )
						? __( 'This subscription has been permanently cancelled and cannot be reactivated. Please purchase the plan again to re-subscribe.', 'user-registration' )
						: __( 'This subscription cannot be reactivated. Please purchase the plan again or contact support.', 'user-registration' );
				}
			} else {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Subscription not found in Stripe' . "\n" . wp_json_encode(
						array(
							'error_code'      => 'SUBSCRIPTION_NOT_FOUND_IN_STRIPE',
							'subscription_id' => $subscription_id,
						),
						JSON_PRETTY_PRINT
					)
				);

				$response['message'] = __( 'This subscription can no longer be reactivated. Please purchase the plan again.', 'user-registration' );
			}
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			$stripe_code    = method_exists( $e, 'getStripeCode' ) ? (string) $e->getStripeCode() : '';
			$is_missing_sub = ( 'resource_missing' === $stripe_code )
				|| false !== stripos( $e->getMessage(), 'No such subscription' );

			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to reactivate Stripe subscription' . "\n" . wp_json_encode(
					array(
						'error_code'      => $is_missing_sub ? 'SUBSCRIPTION_NOT_FOUND_IN_STRIPE' : 'STRIPE_REACTIVATION_ERROR',
						'subscription_id' => $subscription_id,
						'error_message'   => $e->getMessage(),
						'stripe_code'     => $stripe_code,
					),
					JSON_PRETTY_PRINT
				)
			);

			$response['message'] = $is_missing_sub
				? __( 'This subscription can no longer be reactivated. Please purchase the plan again.', 'user-registration' )
				: __( 'Could not reach Stripe to reactivate your subscription. Please try again later or contact support.', 'user-registration' );
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to reactivate Stripe subscription' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'STRIPE_REACTIVATION_ERROR',
						'subscription_id' => $subscription_id,
						'error_message'   => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			$response['message'] = __( 'Could not reach Stripe to reactivate your subscription. Please try again later or contact support.', 'user-registration' );
		}

		return $response;
	}

	/**
	 * Handle Stripe webhook.
	 *
	 * @param array  $event           Event data.
	 * @param string $subscription_id Subscription ID.
	 * @return void
	 */
	public function handle_webhook( $event, $subscription_id ) {
		// Verify that the event was sent by Stripe.
		if ( isset( $event['id'] ) ) {
			try {
				$event_id        = sanitize_text_field( $event['id'] );
				$event           = json_decode( wp_json_encode( \Stripe\Event::retrieve( $event_id ) ), true );
				$subscription_id = $this->extract_stripe_id( $event['data']['object']['subscription'] ?? $event['data']['object']['parent']['subscription_details']['subscription'] ?? null ) ?? $subscription_id;
			} catch ( \Exception $e ) {
				PaymentGatewayLogging::log_webhook_received(
					'stripe',
					$e->getMessage(),
					array(
						'webhook_type'    => 'invoice.payment_failed',
						'subscription_id' => $subscription_id,
						'event_id'        => $event['id'] ?? 'unknown',
					)
				);

				wp_die();
			}
		} else {
			wp_die();
		}
		switch ( $event['type'] ) {
			case 'invoice.payment_succeeded':
			case 'invoice.paid':
				$this->handle_succeeded_invoice( $event, $subscription_id );
				break;
			case 'invoice.payment_failed':
				$this->handle_failed_invoice( $event, $subscription_id );
				break;
			case 'payment_intent.payment_failed':
				$this->handle_failed_payment_intent( $event );
				break;
			case 'charge.refunded':
				$this->handle_refunded_charge( $event );
				break;
			case 'charge.dispute.created':
				$this->handle_dispute_created( $event );
				break;
			case 'charge.dispute.updated':
				$this->handle_dispute_updated( $event );
				break;
			case 'charge.dispute.closed':
				$this->handle_dispute_closed( $event );
				break;
			case 'customer.subscription.created':
				$this->handle_scheduled_subscription_started( $event );
				break;
			default:
				break;
		}
	}

	/**
	 * Back-fill the real Stripe subscription id when a delayed-start Subscription Schedule
	 * (created for a 100% coupon, UR-4386) starts. Until it starts, the local order/subscription
	 * store the schedule id (sub_sched_...); this swaps in the materialized subscription id so
	 * renewals and cancellations keep working.
	 *
	 * @param array $event Stripe event.
	 * @return void
	 */
	public function handle_scheduled_subscription_started( $event ) {
		$object      = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$schedule_id = isset( $object['schedule'] ) ? $object['schedule'] : '';
		$real_sub_id = isset( $object['id'] ) ? $object['id'] : '';

		// Only scheduled subscriptions carry a schedule id; ignore all other subscription creations.
		if ( empty( $schedule_id ) || empty( $real_sub_id ) ) {
			return;
		}

		$local = $this->members_subscription_repository->get_membership_by_subscription_id( $schedule_id, true );
		if ( empty( $local ) ) {
			return;
		}

		$this->members_subscription_repository->update(
			$local['sub_id'],
			array( 'subscription_id' => sanitize_text_field( $real_sub_id ) )
		);

		update_user_meta( $local['user_id'], 'ur_stripe_subscription_id', sanitize_text_field( $real_sub_id ) );

		PaymentGatewayLogging::log_general(
			'stripe',
			'Delayed-start schedule materialized; back-filled subscription id' . "\n" . wp_json_encode(
				array(
					'event_type'      => 'schedule_subscription_backfill',
					'schedule_id'     => $schedule_id,
					'subscription_id' => $real_sub_id,
					'member_id'       => $local['user_id'],
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);
	}

	/**
	 * Handle successful invoice webhook.
	 *
	 * Records the invoice's order and moves the subscription to the invoice's billing period. An invoice whose order is
	 * already settled and whose period the stored expiry already covers is a redelivery and changes nothing, so a replay
	 * or an out-of-order invoice never extends or shortens access.
	 *
	 * @param array  $event           Event.
	 * @param string $subscription_id Subscription ID.
	 * @return void
	 */
	public function handle_succeeded_invoice( $event, $subscription_id ) {
		$webhook_type = ! empty( $event['type'] ) ? $event['type'] : 'invoice.payment_succeeded';

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Invoice payment succeeded webhook received',
			array(
				'webhook_type'    => $webhook_type,
				'subscription_id' => $subscription_id,
				'event_id'        => $event['id'] ?? 'unknown',
			)
		);

		if ( null === $subscription_id ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Subscription ID is null in webhook' . "\n" . wp_json_encode(
					array(
						'error_code'   => 'NULL_SUBSCRIPTION_ID',
						'webhook_type' => $webhook_type,
					),
					JSON_PRETTY_PRINT
				)
			);

			return;
		}

		$current_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription_id, true );

		if ( empty( $current_subscription ) && isset( $this->orders_repository ) && method_exists( $this->orders_repository, 'get_order_id_by_meta' ) ) {
			$pending_order_id = $this->orders_repository->get_order_id_by_meta( 'urm_pending_stripe_subscription_id', $subscription_id );
			if ( $pending_order_id > 0 ) {
				$pending_order = $this->orders_repository->retrieve( $pending_order_id );
				$pending_sub   = ! empty( $pending_order['subscription_id'] ) ? $this->members_subscription_repository->retrieve( $pending_order['subscription_id'] ) : array();
				if ( ! empty( $pending_order ) && ! empty( $pending_sub ) ) {
					$local_status = $this->get_live_local_subscription_status( $subscription_id );
					if ( '' === $local_status ) {
						return;
					}
					$member_id = absint( $pending_order['user_id'] );
					try {
						$payment_intent = $this->get_invoice_payment_intent_id( $event['data']['object'] );
					} catch ( \Stripe\Exception\ApiErrorException $e ) {
						PaymentGatewayLogging::log_error( 'stripe', 'Failed to resolve the invoice payment intent: ' . $e->getMessage() );
						$payment_intent = '';
					}
					$upgrade_fields = $this->apply_deferred_stripe_upgrade( $member_id, $pending_order, $subscription_id );
					if ( empty( $upgrade_fields ) ) {
						return;
					}
					// Read before the cancel step clears it.
					$prev_sub_data = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
					$old_item_id   = absint( $prev_sub_data['item_id'] ?? $pending_sub['item_id'] ?? 0 );
					$sub_update    = array_merge( $upgrade_fields, array( 'status' => $local_status ) );
					$this->members_subscription_repository->update( $pending_sub['ID'], $sub_update );
					$this->orders_repository->update(
						$pending_order_id,
						array(
							'status'         => 'completed',
							'transaction_id' => ! empty( $payment_intent ) ? sanitize_text_field( $payment_intent ) : sanitize_text_field( $subscription_id ),
						)
					);
					$this->cancel_previous_upgrade_subscription( $member_id );
					( new MembersService() )->maybe_grant_pending_role( $member_id );
					$process = urm_get_membership_process( $member_id );
					if ( ! empty( $process['upgrade'][ $old_item_id ] ) ) {
						unset( $process['upgrade'][ $old_item_id ] );
						update_user_meta( $member_id, 'urm_membership_process', $process );
					}
					update_user_meta( $member_id, 'urm_is_user_upgraded', 1 );
					return;
				}
			}
		}

		if ( empty( $current_subscription ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Subscription not found for subscription ID' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'SUBSCRIPTION_NOT_FOUND',
						'subscription_id' => $subscription_id,
					),
					JSON_PRETTY_PRINT
				)
			);

			return;
		}
		// Successful invoice means access should continue. Keep canceled (admin/gateway cancel)
		// terminal; everything else — including expired after a late renewal — becomes active.
		$subscription_status = ( 'canceled' === ( $current_subscription['status'] ?? '' ) ) ? 'canceled' : 'active';

		$member_id     = $current_subscription['user_id'];
		$membership_id = $current_subscription['item_id'];
		$invoice_id    = $event['data']['object']['id'];
		try {
			$payment_intent_id = $this->get_invoice_payment_intent_id( $event['data']['object'] );
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to resolve the PaymentIntent of an invoice' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'INVOICE_PAYMENT_LOOKUP_FAILED',
						'invoice_id'    => $invoice_id,
						'error_message' => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			wp_die();
		}
		$invoice_amount = isset( $event['data']['object']['amount_paid'] ) ? (int) $event['data']['object']['amount_paid'] : (int) ( $event['data']['object']['amount_due'] ?? 0 );

		// Serialize concurrent invoice.payment_succeeded / invoice.paid deliveries for the same PaymentIntent or $0 invoice.
		$lock_key      = ! empty( $payment_intent_id ) ? $payment_intent_id : $invoice_id;
		$lock_name     = 'urm_stripe_inv_' . md5( (string) $lock_key );
		$has_lock_api  = method_exists( $this->members_subscription_repository, 'acquire_lock' )
			&& method_exists( $this->members_subscription_repository, 'release_lock' );
		$lock_acquired = false;

		if ( $has_lock_api ) {
			$lock_result = $this->members_subscription_repository->acquire_lock( $lock_name );
			if ( false === $lock_result ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Timed out waiting for invoice webhook lock' . "\n" . wp_json_encode(
						array(
							'error_code'        => 'INVOICE_LOCK_TIMEOUT',
							'subscription_id'   => $subscription_id,
							'invoice_id'        => $invoice_id,
							'payment_intent_id' => $payment_intent_id,
						),
						JSON_PRETTY_PRINT
					)
				);
				wp_die();
			}
			if ( null === $lock_result ) {
				PaymentGatewayLogging::log_general(
					'stripe',
					'Invoice webhook lock unavailable; continuing without serialization' . "\n" . wp_json_encode(
						array(
							'event_type'        => 'invoice_lock_unavailable',
							'subscription_id'   => $subscription_id,
							'invoice_id'        => $invoice_id,
							'payment_intent_id' => $payment_intent_id,
						),
						JSON_PRETTY_PRINT
					),
					'warning'
				);
			}
			$lock_acquired = true === $lock_result;
		}

		$release_invoice_lock = function () use ( &$lock_acquired, $lock_name ) {
			if ( $lock_acquired ) {
				$lock_acquired = false;
				$this->members_subscription_repository->release_lock( $lock_name );
			}
		};

		// Centralized abort helper ensures the lock is always released before wp_die() exits.
		$abort_invoice_webhook = function ( string $message, array $context ) use ( $release_invoice_lock ): void {
			PaymentGatewayLogging::log_error(
				'stripe',
				$message . "\n" . wp_json_encode( $context, JSON_PRETTY_PRINT )
			);
			$release_invoice_lock();
			wp_die();
		};

		try {
			// Stop replaced subscriptions inside the lock so concurrent invoice deliveries do not race on remote cancels.
			$replaced_subscription = get_user_meta( absint( $member_id ), 'urm_stripe_replaced_subscription', true );
			if ( is_array( $replaced_subscription ) && ( $replaced_subscription['new'] ?? '' ) === $subscription_id ) {
				$this->stop_replaced_subscription( $replaced_subscription['old'] ?? '', $subscription_id, $member_id, 'active' );
			}

			$this->cancel_replaced_subscription_for_paid_upgrade( absint( $member_id ), $current_subscription, $subscription_id );

			// Skip order creation for $0 invoices while keeping trial/pending state intact until the first paid invoice.
			if ( empty( $payment_intent_id ) ) {
				$locked_subscription = $this->members_subscription_repository->retrieve( $current_subscription['sub_id'] );
				$locked_status       = is_array( $locked_subscription ) ? ( $locked_subscription['status'] ?? '' ) : ( $current_subscription['status'] ?? '' );
				$subscription_status = ( 'canceled' === $locked_status ) ? 'canceled' : 'active';
				$keeps_trial_state   = in_array( $locked_status, array( 'trial', 'pending' ), true );

				if ( $keeps_trial_state ) {
					$log_message = 'Skipping order creation for zero-amount trial invoice';
					$log_event   = 'invoice_without_payment_intent_trial_kept';
				} else {
					$this->sync_local_subscription_from_stripe( $subscription_id, $current_subscription, $subscription_status );

					$log_message = 'Skipping order creation for invoice without payment_intent; local subscription synced from Stripe';
					$log_event   = 'invoice_without_payment_intent_synced';
				}

				PaymentGatewayLogging::log_general(
					'stripe',
					$log_message . "\n" . wp_json_encode(
						array(
							'event_type'      => $log_event,
							'subscription_id' => $subscription_id,
							'invoice_id'      => $invoice_id,
							'member_id'       => $member_id,
							'amount_paid'     => $invoice_amount,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);
				return;
			}
			// Create new order.
			$order_info = array(
				'membership_data' => array(
					'membership'     => $membership_id,
					'payment_method' => 'stripe',
				),
			);

			$membership       = $this->membership_repository->get_single_membership_by_ID( $membership_id );
			$membership_metas = wp_unslash( json_decode( $membership['meta_value'], true ) );
			$membership_type  = $membership_metas['type'] ?? 'unknown';

			$order_service    = new OrderService();
			$order_repository = new OrdersRepository();

			$order_created                    = false;
			$completed_existing_pending_order = false;
			$lost_open_claim                  = false;
			$existing_order                   = $order_repository->get_order_by_transaction_id( $payment_intent_id );
			$upgrade_email_kind               = function () use ( $member_id, $membership_id ) {
				$upgrade_targets = array();
				$process_now     = urm_get_membership_process( $member_id );
				foreach ( (array) ( $process_now['upgrade'] ?? array() ) as $upgrade_row ) {
					if ( is_array( $upgrade_row ) && isset( $upgrade_row['to'] ) ) {
						$upgrade_targets[] = absint( $upgrade_row['to'] );
					}
				}

				return in_array( absint( $membership_id ), $upgrade_targets, true ) ? 'upgrade' : 'payment';
			};
			$claim_open_order                 = function ( $open_order_id, $open_transaction_id, $failure_message ) use ( $order_repository, $abort_invoice_webhook, $upgrade_email_kind, $current_subscription, &$completed_existing_pending_order, &$lost_open_claim ) {
				$uses_open_claim = method_exists( $order_repository, 'complete_open_order' );
				if ( $uses_open_claim ) {
					$claimed = $order_repository->complete_open_order( $open_order_id, $open_transaction_id );
				} else {
					$fields = array( 'status' => 'completed' );
					if ( null !== $open_transaction_id ) {
						$fields['transaction_id'] = sanitize_text_field( $open_transaction_id );
					}
					$claimed = $order_repository->update( $open_order_id, $fields );
				}
				if ( false === $claimed ) {
					$abort_invoice_webhook(
						$failure_message,
						array(
							'error_code'      => 'INVOICE_ORDER_UPDATE_FAILED',
							'order_id'        => $open_order_id,
							'subscription_id' => $current_subscription['sub_id'] ?? '',
							'transaction_id'  => $open_transaction_id,
						)
					);
				}
				if ( $uses_open_claim && empty( $claimed ) ) {
					$lost_open_claim = true;
					return;
				}
				$completed_existing_pending_order = true;
				if ( method_exists( $order_repository, 'mark_stripe_payment_email_due' ) ) {
					$order_repository->mark_stripe_payment_email_due( $open_order_id, $upgrade_email_kind() );
				}
			};
			if ( empty( $existing_order ) ) {
				// Link an unlinked registration order instead of creating a duplicate.
				$existing_by_subscription = $order_repository->get_order_by_subscription( $current_subscription['sub_id'] );
				// Only a Stripe order for this plan. A pending PayPal order on a reused subscription must not be completed by this invoice.
				$can_adopt_order = ! empty( $existing_by_subscription )
					&& 'stripe' === ( $existing_by_subscription['payment_method'] ?? '' )
					&& ( empty( $existing_by_subscription['item_id'] ) || (int) $existing_by_subscription['item_id'] === (int) $membership_id )
					&& empty( $existing_by_subscription['transaction_id'] )
					&& 'on' !== ( $existing_by_subscription['trial_status'] ?? 'off' );
				if ( $can_adopt_order ) {
					$order_id = $existing_by_subscription['ID'];
					$was_open = in_array( $existing_by_subscription['status'] ?? '', array( 'pending', 'failed', '' ), true );
					if ( $was_open ) {
						$claim_open_order(
							$order_id,
							$payment_intent_id,
							'Failed to link and complete existing order via invoice webhook'
						);
					} else {
						$order_updated = $order_repository->update(
							$order_id,
							array(
								'transaction_id' => sanitize_text_field( $payment_intent_id ),
								'status'         => 'completed',
							)
						);
						if ( false === $order_updated ) {
							$abort_invoice_webhook(
								'Failed to link and complete existing order via invoice webhook',
								array(
									'error_code'      => 'INVOICE_ORDER_UPDATE_FAILED',
									'order_id'        => $order_id,
									'subscription_id' => $current_subscription['sub_id'],
									'transaction_id'  => $payment_intent_id,
								)
							);
						}
					}
					if ( ! $lost_open_claim ) {
						PaymentGatewayLogging::log_general(
							'stripe',
							'Found existing order by subscription ID — updating instead of creating duplicate' . "\n" . wp_json_encode(
								array(
									'event_type'      => 'existing_order_updated_by_webhook',
									'order_id'        => $order_id,
									'subscription_id' => $current_subscription['sub_id'],
									'transaction_id'  => $payment_intent_id,
								),
								JSON_PRETTY_PRINT
							),
							'notice'
						);
					}
				} else {
					$order_data                                   = $order_service->prepare_orders_data( $order_info, $member_id, $current_subscription );
					$order_data['orders_data']['status']          = 'completed';
					$order_data['orders_data']['user_id']         = $member_id;
					$order_data['orders_data']['created_by']      = $member_id;
					$order_data['orders_data']['trial_status']    = 'off';
					$order_data['orders_data']['notes']           = sanitize_text_field( esc_html__( 'Generated with stripe webhook', 'user-registration' ) );
					$order_data['orders_data']['total_amount']    = $membership_metas['amount'];
					$order_data['orders_data']['transaction_id']  = $payment_intent_id ? sanitize_text_field( $payment_intent_id ) : '';
					$order_data['orders_data']['subscription_id'] = $current_subscription['sub_id'];

					$created_order = $order_repository->create( $order_data );
					if ( is_array( $created_order ) ) {
						$order_id = absint( $created_order['ID'] ?? $created_order['id'] ?? 0 );
					} else {
						$order_id = absint( $created_order );
					}
					if ( empty( $order_id ) ) {
						$abort_invoice_webhook(
							'Failed to create order via invoice webhook',
							array(
								'error_code'        => 'INVOICE_ORDER_CREATE_FAILED',
								'subscription_id'   => $current_subscription['sub_id'],
								'payment_intent_id' => $payment_intent_id,
								'member_id'         => $member_id,
							)
						);
					}
					$order_created = true;
				}
			} else {
				$order_id = $existing_order['ID'] ?? $existing_order['id'] ?? '';
				// Complete an initial 3DS or previously failed order matched by its PaymentIntent ID.
				if ( ! empty( $order_id ) && in_array( $existing_order['status'] ?? '', array( 'pending', 'failed' ), true ) ) {
					$claim_open_order(
						$order_id,
						null,
						'Failed to complete pending order via invoice webhook'
					);
					if ( ! $lost_open_claim ) {
						PaymentGatewayLogging::log_general(
							'stripe',
							'Pending order completed via invoice webhook' . "\n" . wp_json_encode(
								array(
									'event_type'      => 'existing_order_completed_by_webhook',
									'order_id'        => $order_id,
									'old_status'      => $existing_order['status'] ?? '',
									'subscription_id' => $current_subscription['sub_id'],
									'transaction_id'  => $payment_intent_id,
								),
								JSON_PRETTY_PRINT
							),
							'notice'
						);
					}
				}
			}

			if ( $order_created ) {
				PaymentGatewayLogging::log_general(
					'stripe',
					'New renewal order created via webhook' . "\n" . wp_json_encode(
						array(
							'event_type'      => 'renewal_order_created',
							'order_id'        => $order_id,
							'subscription_id' => $subscription_id,
							'invoice_id'      => $invoice_id,
							'amount'          => $membership_metas['amount'],
							'member_id'       => $member_id,
							'membership_type' => $membership_type,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);
			}

			$invoice_period = $this->get_invoice_period( $event['data']['object'] );
			$has_period     = ! empty( $invoice_period );
			if ( ! $has_period ) {
				$invoice_period = array(
					'start' => time(),
					'end'   => strtotime( SubscriptionService::get_expiry_date( gmdate( 'Y-m-d' ), $membership_metas['subscription']['duration'], $membership_metas['subscription']['value'] ) . ' UTC' ),
				);
			}

			// Re-read inside the lock so a concurrent delivery sees the latest subscription status and expiry.
			$stored_subscription = $this->members_subscription_repository->retrieve( $current_subscription['sub_id'] );
			$stored_expiry       = (int) strtotime( $stored_subscription['expiry_date'] ?? '' );
			$current_sub_status  = $stored_subscription['status'] ?? ( $current_subscription['status'] ?? '' );
			// The value above the lock was read before this row. A cancel that landed in between must stay canceled.
			$subscription_status = ( 'canceled' === $current_sub_status ) ? 'canceled' : 'active';
			$extends_access      = strtotime( gmdate( 'Y-m-d', $invoice_period['end'] ) ) > $stored_expiry;
			$order_applied       = ! empty( $existing_order ) && ! in_array( $existing_order['status'] ?? '', array( 'pending', 'failed' ), true );
			// Without a billing period the end is derived from today, so only the settled order can recognise a redelivery.
			$is_replay = $order_applied && ( ! $has_period || ! $extends_access );

			if ( $lost_open_claim && ! empty( $order_id ) ) {
				$claimed_order = $order_repository->get_order_by_transaction_id( $payment_intent_id );
				if ( empty( $claimed_order ) || in_array( $claimed_order['status'] ?? '', array( 'pending', 'failed', '' ), true ) ) {
					$abort_invoice_webhook(
						'Invoice webhook lost the open-order claim and the order is still open',
						array(
							'error_code'        => 'INVOICE_ORDER_CLAIM_LOST',
							'order_id'          => $order_id,
							'payment_intent_id' => $payment_intent_id,
							'member_id'         => $member_id,
						)
					);
				}
			}

			$due_kind           = ( ! empty( $order_id ) && method_exists( $order_repository, 'get_stripe_payment_email_due' ) ) ? (string) $order_repository->get_stripe_payment_email_due( $order_id ) : '';
			$send_payment_email = $completed_existing_pending_order;
			if ( ! $send_payment_email && '' !== $due_kind && ( ! $lost_open_claim || $lock_acquired ) ) {
				$send_payment_email = true;
			}
			$payment_email_sent        = false;
			$send_signup_payment_email = function () use ( &$payment_email_sent, $send_payment_email, &$order_id, $order_repository, $member_id, $membership_id, $membership, &$membership_metas, $current_subscription, $upgrade_email_kind ) {
				if ( $payment_email_sent || ! $send_payment_email || empty( $order_id ) ) {
					return;
				}
				$payment_email_sent             = true;
				$due_now                        = method_exists( $order_repository, 'get_stripe_payment_email_due' ) ? (string) $order_repository->get_stripe_payment_email_due( $order_id ) : '';
				$is_upgrading_email             = 'upgrade' === $due_now || 'upgrade' === $upgrade_email_kind();
				$subscription_for_email         = $this->members_subscription_repository->retrieve( $current_subscription['sub_id'] );
				$membership_metas['post_title'] = $membership['post_title'] ?? ( $membership_metas['post_title'] ?? '' );
				if ( $is_upgrading_email ) {
					$this->send_paid_upgrade_email(
						absint( $member_id ),
						array(
							'ID'      => $order_id,
							'item_id' => $membership_id,
						),
						is_array( $subscription_for_email ) ? $subscription_for_email : array()
					);
				} else {
					$this->sendEmail(
						(int) $order_id,
						is_array( $subscription_for_email ) ? $subscription_for_email : array(),
						is_array( $membership_metas ) ? $membership_metas : array(),
						absint( $member_id ),
						array( 'status' => true ),
						false
					);
				}
				if ( method_exists( $order_repository, 'clear_stripe_payment_email_due' ) ) {
					$order_repository->clear_stripe_payment_email_due( $order_id );
				}
			};

			// A replay changes nothing, except that a member still waiting for their first payment to be recognised is activated.
			if ( $is_replay && ! in_array( $current_sub_status, array( 'pending', 'trial' ), true ) ) {
				$send_signup_payment_email();
				PaymentGatewayLogging::log_general(
					'stripe',
					'Invoice already applied; subscription left unchanged' . "\n" . wp_json_encode(
						array(
							'event_type'      => 'invoice_already_applied',
							'subscription_id' => $subscription_id,
							'invoice_id'      => $invoice_id,
							'order_id'        => $order_id,
							'member_id'       => $member_id,
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);

				return;
			}

			$subscription_update = array( 'status' => $subscription_status );
			$next_billing_date   = null;

			if ( $extends_access && ! $is_replay ) {
				$next_billing_date   = gmdate( 'Y-m-d 00:00:00', $invoice_period['end'] );
				$subscription_update = array(
					'start_date'        => gmdate( 'Y-m-d 00:00:00', $invoice_period['start'] ),
					'next_billing_date' => $next_billing_date,
					'expiry_date'       => $next_billing_date,
				) + $subscription_update;
			}

			$membership_process = urm_get_membership_process( $member_id );
			$is_renewing        = ! $is_replay && $this->is_renewing_membership( $membership_process, $membership_id );

			if ( $is_renewing && is_array( $stored_subscription ) ) {
				$subscription_service = new SubscriptionService();
				// The lookup row's ID is the plan. The subscription row itself has the billing date.
				$subscription_service->update_subscription_data_for_renewal( $stored_subscription, $membership_metas );
				// A manual renewal keeps days already paid for. Those dates were just booked from the
				// current expiry. The invoice only covers a period starting today, so writing it last
				// would drop the leftover days and leave Stripe to bill them later.
				if ( 'manual' === urm_get_renewal_behaviour( absint( $member_id ), absint( $stored_subscription['ID'] ?? 0 ) ) ) {
					unset( $subscription_update['start_date'], $subscription_update['next_billing_date'], $subscription_update['expiry_date'] );
					$booked_subscription = $this->members_subscription_repository->retrieve( $current_subscription['sub_id'] );
					$next_billing_date   = is_array( $booked_subscription ) ? ( $booked_subscription['next_billing_date'] ?? null ) : null;
				} else {
					// The renewal rolls the dates a cycle forward; when the invoice period is not applied, put the stored ones back.
					$subscription_update += array_intersect_key( $stored_subscription, array_flip( array( 'start_date', 'expiry_date', 'next_billing_date' ) ) );
				}
			}

			// An automatic renewal follows Stripe, so the invoice period is written after the renewal booking.
			$subscription_updated = $this->members_subscription_repository->update( $current_subscription['sub_id'], $subscription_update );
			if ( false === $subscription_updated ) {
				$abort_invoice_webhook(
					'Failed to update subscription status via invoice webhook',
					array(
						'error_code'          => 'INVOICE_SUBSCRIPTION_UPDATE_FAILED',
						'subscription_id'     => $subscription_id,
						'local_subscription'  => $current_subscription['sub_id'],
						'subscription_status' => $subscription_status,
						'member_id'           => $member_id,
					)
				);
			}

			if ( 'active' === $subscription_status && class_exists( MembersService::class ) ) {
				( new MembersService() )->maybe_grant_pending_role( absint( $member_id ) );
			}

			// Webhook-first settlement skips update_order()'s sendEmail() path once this order is completed.
			$send_signup_payment_email();

			if ( $is_replay ) {
				return;
			}

			PaymentGatewayLogging::log_webhook_processed(
				'stripe',
				'Subscription renewed successfully',
				array(
					'subscription_id'     => $subscription_id,
					'new_billing_date'    => $next_billing_date,
					'subscription_status' => $subscription_status,
					'member_id'           => $member_id,
					'membership_type'     => $membership_type,
				)
			);

			if ( $is_renewing ) {
				delete_transient( 'urm_pending_login_' . $member_id );
			}
		} finally {
			$release_invoice_lock();
		}
	}

	/**
	 * Get the billing period an invoice paid for, from its line items.
	 *
	 * The invoice's own period fields describe usage, not the subscription cycle, so the line with the latest
	 * end decides (a proration credit ends inside the cycle the recurring charge opens).
	 *
	 * @param array $invoice Invoice object from a Stripe event.
	 * @return array Timestamps under `start` and `end`; empty when the invoice carries no line period.
	 */
	private function get_invoice_period( $invoice ) {
		$period = array();

		foreach ( $invoice['lines']['data'] ?? array() as $line ) {
			$start = (int) ( $line['period']['start'] ?? 0 );
			$end   = (int) ( $line['period']['end'] ?? 0 );

			if ( $start > 0 && $end > ( $period['end'] ?? 0 ) ) {
				$period = array(
					'start' => $start,
					'end'   => $end,
				);
			}
		}

		return $period;
	}

	/**
	 * Resolve the PaymentIntent that paid an invoice, whatever Stripe API version rendered the event.
	 *
	 * Events rendered before 2025-03-31.basil carry `payment_intent` on the invoice. Later versions
	 * drop it and events never expand `payments`, so the invoice is fetched with it expanded.
	 *
	 * @param array $invoice Invoice object from a Stripe event.
	 * @return string PaymentIntent id, or an empty string when no PaymentIntent paid the invoice.
	 * @throws \Exception When the invoice cannot be fetched from Stripe.
	 */
	private function get_invoice_payment_intent_id( $invoice ) {
		$payment_intent_id = $this->extract_stripe_id( $invoice['payment_intent'] ?? null );
		if ( ! empty( $payment_intent_id ) ) {
			return $payment_intent_id;
		}

		$payments = \Stripe\Invoice::retrieve(
			array(
				'id'     => $invoice['id'],
				'expand' => array( 'payments' ),
			)
		)->toArray()['payments']['data'] ?? array();

		foreach ( $payments as $payment ) {
			if ( 'paid' === ( $payment['status'] ?? '' ) && ! empty( $payment['payment']['payment_intent'] ) ) {
				return $this->extract_stripe_id( $payment['payment']['payment_intent'] ) ?? '';
			}
		}

		return '';
	}

	/**
	 * Handle failed invoice webhook.
	 *
	 * @param array  $event           Event.
	 * @param string $subscription_id Subscription ID.
	 * @return void
	 */
	public function handle_failed_invoice( $event, $subscription_id ) {
		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Invoice payment failed webhook received',
			array(
				'webhook_type'    => 'invoice.payment_failed',
				'subscription_id' => $subscription_id,
				'event_id'        => isset( $event['id'] ) ? $event['id'] : 'unknown',
			)
		);

		if ( empty( $subscription_id ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Subscription ID is empty in invoice.payment_failed webhook' . "\n" . wp_json_encode(
					array(
						'error_code'   => 'NULL_SUBSCRIPTION_ID',
						'webhook_type' => 'invoice.payment_failed',
					),
					JSON_PRETTY_PRINT
				)
			);

			return;
		}

		$current_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription_id, true );

		if ( empty( $current_subscription ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Subscription not found for subscription ID' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'SUBSCRIPTION_NOT_FOUND',
						'subscription_id' => $subscription_id,
					),
					JSON_PRETTY_PRINT
				)
			);

			return;
		}

		$member_id = $current_subscription['user_id'];

		// Stripe sends this event on every retry; while it is still retrying, a paying member keeps access like the past_due expiry hold.
		if ( ! empty( $event['data']['object']['next_payment_attempt'] ) && 'active' === ( $current_subscription['status'] ?? '' ) ) {
			PaymentGatewayLogging::log_webhook_processed(
				'stripe',
				'Invoice payment failed, Stripe will retry; subscription status kept',
				array(
					'subscription_id'      => $subscription_id,
					'sub_id'               => $current_subscription['sub_id'],
					'member_id'            => $member_id,
					'status'               => $current_subscription['status'],
					'next_payment_attempt' => $event['data']['object']['next_payment_attempt'],
				)
			);

			return;
		}

		$this->members_subscription_repository->update(
			$current_subscription['sub_id'],
			array(
				'status' => 'pending',
			)
		);

		PaymentGatewayLogging::log_webhook_processed(
			'stripe',
			'Invoice payment failed handled',
			array(
				'subscription_id' => $subscription_id,
				'sub_id'          => $current_subscription['sub_id'],
				'member_id'       => $member_id,
			)
		);
		// Keep pending-login transient while Stripe still has retries or 3DS confirmation pending on the initial payment.
		$awaiting_initial_retry = 'pending' === ( $current_subscription['status'] ?? '' ) && ! empty( $event['data']['object']['next_payment_attempt'] );
		if ( ! $awaiting_initial_retry ) {
			delete_transient( 'urm_pending_login_' . $member_id );
		}
	}

	/**
	 * Handle failed payment intent webhook.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	public function handle_failed_payment_intent( $event ) {
		$payment_intent    = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$payment_intent_id = isset( $payment_intent['id'] ) ? $payment_intent['id'] : '';

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Payment intent payment failed webhook received',
			array(
				'webhook_type'      => 'payment_intent.payment_failed',
				'payment_intent_id' => $payment_intent_id,
				'event_id'          => isset( $event['id'] ) ? $event['id'] : 'unknown',
			)
		);

		if ( empty( $payment_intent_id ) ) {
			return;
		}

		$order = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );

		$order_id = ( ! empty( $order ) && isset( $order['ID'] ) ) ? $order['ID'] : ( isset( $order['id'] ) ? $order['id'] : null );
		if ( $order_id && ! in_array( $order['status'] ?? '', array( 'completed', 'refunded' ), true ) ) {
			$this->orders_repository->update(
				$order_id,
				array(
					'status' => 'failed',
				)
			);
			PaymentGatewayLogging::log_webhook_processed(
				'stripe',
				'Order marked as failed for failed payment intent',
				array(
					'order_id'          => $order_id,
					'payment_intent_id' => $payment_intent_id,
				)
			);
			if ( ! empty( $order['user_id'] ) ) {
				delete_transient( 'urm_pending_login_' . $order['user_id'] );
			}
		}
	}

	/**
	 * Handle charge.refunded webhook: mark the linked order as refunded and
	 * revoke membership access on a full refund.
	 *
	 * @param array $event Stripe event array.
	 * @return void
	 */
	public function handle_refunded_charge( $event ) {
		$charge            = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$payment_intent_id = is_array( $charge )
			? ( isset( $charge['payment_intent'] ) ? $charge['payment_intent'] : null )
			: ( $charge->payment_intent ?? null );

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Charge refunded webhook received',
			array(
				'webhook_type'      => 'charge.refunded',
				'payment_intent_id' => $payment_intent_id ?? 'unknown',
				'event_id'          => isset( $event['id'] ) ? $event['id'] : 'unknown',
			)
		);

		if ( empty( $payment_intent_id ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'charge.refunded webhook: no payment_intent on charge.',
				array( 'error_code' => 'NO_PAYMENT_INTENT' )
			);
			return;
		}

		$order = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );
		if ( empty( $order ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				sprintf( 'charge.refunded: no local order for PaymentIntent %s.', $payment_intent_id ),
				array(
					'error_code'        => 'ORDER_NOT_FOUND',
					'payment_intent_id' => $payment_intent_id,
				)
			);
			return;
		}

		$is_fully_refunded = is_array( $charge )
			? ! empty( $charge['refunded'] )
			: ! empty( $charge->refunded );

		$subscription_canceled = $this->apply_refund_to_order_and_subscription( $order, $is_fully_refunded, $charge );

		if ( $subscription_canceled ) {
			$status_note = '; membership subscription canceled';
		} elseif ( $is_fully_refunded ) {
			$status_note = '; subscription unchanged (order does not belong to current subscription)';
		} else {
			$status_note = '; partial refund — subscription unchanged';
		}

		PaymentGatewayLogging::log_webhook_processed(
			'stripe',
			sprintf(
				'Order %d marked as refunded (PaymentIntent %s)%s.',
				$order['ID'],
				$payment_intent_id,
				$status_note
			),
			array(
				'order_id'              => $order['ID'],
				'payment_intent_id'     => $payment_intent_id,
				'is_fully_refunded'     => $is_fully_refunded,
				'subscription_canceled' => $subscription_canceled,
				'subscription_id'       => $order['subscription_id'] ?? null,
			)
		);
	}

	/**
	 * Check whether a refunded order belongs to the subscription's current plan and Stripe subscription.
	 *
	 * Upgrades reuse the same local subscription row, so an earlier order's PaymentIntent can point to a
	 * row that now holds a newer plan or Stripe subscription; refunding that old charge must not cancel it.
	 *
	 * @param array             $order        Order row from OrdersRepository.
	 * @param array             $subscription Subscription row from MembersSubscriptionRepository.
	 * @param array|object|null $charge       Optional Stripe charge object/array from the refund event.
	 * @return bool
	 */
	private function order_belongs_to_current_subscription( $order, $subscription, $charge = null ) {
		if ( ! empty( $order['item_id'] ) && ! empty( $subscription['item_id'] ) && (int) $order['item_id'] !== (int) $subscription['item_id'] ) {
			return false;
		}

		$current_stripe_sub_id = $subscription['subscription_id'] ?? '';
		if ( empty( $current_stripe_sub_id ) ) {
			return true;
		}

		$order_tx_id = $order['transaction_id'] ?? '';
		if ( ! empty( $order_tx_id ) && 0 === strpos( $order_tx_id, 'sub_' ) && $order_tx_id !== $current_stripe_sub_id ) {
			return false;
		}

		$invoice_id = null;
		if ( is_array( $charge ) ) {
			$invoice_id = $this->extract_stripe_id( $charge['invoice'] ?? null );
		} elseif ( is_object( $charge ) && ! empty( $charge->invoice ) ) {
			$invoice_id = $this->extract_stripe_id( $charge->invoice );
		}

		if ( ! empty( $invoice_id ) ) {
			try {
				$invoice           = \Stripe\Invoice::retrieve( $invoice_id );
				$invoice_data      = is_object( $invoice ) && method_exists( $invoice, 'toArray' ) ? $invoice->toArray() : (array) $invoice;
				$charge_stripe_sub = $this->extract_stripe_id( $invoice_data['subscription'] ?? $invoice_data['parent']['subscription_details']['subscription'] ?? null );

				if ( ! empty( $charge_stripe_sub ) && $charge_stripe_sub !== $current_stripe_sub_id ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Failed to verify invoice subscription during refund check: ' . $e->getMessage(),
					array(
						'error_code' => 'STRIPE_REFUND_INVOICE_LOOKUP_ERROR',
						'order_id'   => $order['ID'] ?? 0,
						'invoice_id' => $invoice_id,
					)
				);
				// Fail closed so a transient lookup failure on an old charge cannot cancel the active subscription.
				return false;
			}
		}

		return true;
	}

	/**
	 * Mark an order refunded and, on a full refund, cancel the linked subscription
	 * so content restriction (active/trial only) drops access immediately.
	 *
	 * Unlike revoke_membership_for_dispute(), which stops the Stripe subscription at once, a refund sets
	 * cancel_at_period_end through cancel_subscription(): the money is already returned, so no further
	 * billing is the only thing left to stop.
	 *
	 * @param array             $order             Order row from OrdersRepository.
	 * @param bool              $is_fully_refunded Whether Stripe reports the charge as fully refunded.
	 * @param array|object|null $charge            Optional Stripe charge payload from the refund event.
	 * @return bool True when the linked subscription was canceled; false when only the order was updated.
	 */
	private function apply_refund_to_order_and_subscription( $order, $is_fully_refunded = true, $charge = null ) {
		if ( empty( $order['ID'] ) ) {
			return false;
		}

		$this->orders_repository->update( $order['ID'], array( 'status' => 'refunded' ) );

		if ( ! $is_fully_refunded ) {
			return false;
		}

		$subscription_id = ! empty( $order['subscription_id'] ) ? absint( $order['subscription_id'] ) : 0;
		$subscription    = $subscription_id ? $this->members_subscription_repository->retrieve( $subscription_id ) : array();

		// Refunding a replaced plan's charge must not revoke the member's current active subscription.
		if ( ! empty( $subscription ) && ! $this->order_belongs_to_current_subscription( $order, $subscription, $charge ) ) {
			PaymentGatewayLogging::log_general(
				'stripe',
				'Skipping subscription cancellation for refunded order from a previous plan or Stripe subscription' . "\n" . wp_json_encode(
					array(
						'event_type'            => 'refund_skipped_replaced_subscription',
						'order_id'              => $order['ID'],
						'order_item_id'         => $order['item_id'] ?? 0,
						'subscription_id'       => $subscription_id,
						'subscription_item_id'  => $subscription['item_id'] ?? 0,
						'current_stripe_sub_id' => $subscription['subscription_id'] ?? '',
					),
					JSON_PRETTY_PRINT
				),
				'notice'
			);
			return false;
		}

		// Clear pending login before the subscription guard so one-time or orphaned orders are covered too.
		$member_id = ! empty( $order['user_id'] ) ? absint( $order['user_id'] ) : 0;
		if ( $member_id ) {
			delete_transient( 'urm_pending_login_' . $member_id );
			ur_clear_pending_member_session( $member_id );
		}

		if ( ! $subscription_id || empty( $subscription ) ) {
			return false;
		}

		// Local cancel first — content restriction only grants active/trial.
		if ( 'canceled' !== ( $subscription['status'] ?? '' ) ) {
			$this->members_subscription_repository->update(
				$subscription_id,
				array(
					'status' => 'canceled',
				)
			);
		}

		// Stop further Stripe billing when this was a recurring subscription.
		if ( ! empty( $subscription['subscription_id'] ) ) {
			// The local cancel already happened, so a Stripe failure must not 500 the webhook or abort a backfill batch.
			try {
				$this->cancel_subscription( $order, $subscription );
			} catch ( \Throwable $e ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Failed to cancel Stripe subscription after refund' . "\n" . wp_json_encode(
						array(
							'error_code'      => 'STRIPE_REFUND_CANCELLATION_ERROR',
							'subscription_id' => $subscription['subscription_id'],
							'order_id'        => $order['ID'],
							'error_message'   => $e->getMessage(),
						),
						JSON_PRETTY_PRINT
					)
				);
			}
		}

		return true;
	}

	/**
	 * Whether a refunded order has nothing left to revoke.
	 *
	 * True when the order has no subscription row to cancel, that subscription is already canceled,
	 * or the subscription row now belongs to a newer plan or Stripe subscription.
	 *
	 * @param array             $order  Order row from OrdersRepository.
	 * @param array|object|null $charge Optional Stripe charge payload from the refund event.
	 * @return bool
	 */
	private function is_refund_subscription_canceled( $order, $charge = null ) {
		$subscription_id = ! empty( $order['subscription_id'] ) ? absint( $order['subscription_id'] ) : 0;
		if ( ! $subscription_id ) {
			return true;
		}

		$subscription = $this->members_subscription_repository->retrieve( $subscription_id );

		return empty( $subscription )
			|| 'canceled' === ( $subscription['status'] ?? '' )
			|| ! $this->order_belongs_to_current_subscription( $order, $subscription, $charge );
	}

	/**
	 * Handle charge.dispute.created: flag membership, notify admin and, for a real dispute, revoke access.
	 *
	 * An inquiry (`warning_*` status) moves no money, so it is only flagged and reported.
	 *
	 * @param array $event Stripe event array.
	 * @return void
	 */
	public function handle_dispute_created( $event ) {
		$dispute = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$order   = $this->resolve_order_from_dispute( $dispute );

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Charge dispute created webhook received',
			array(
				'webhook_type' => 'charge.dispute.created',
				'dispute_id'   => $dispute['id'] ?? 'unknown',
				'event_id'     => $event['id'] ?? 'unknown',
				'order_id'     => $order['ID'] ?? null,
			)
		);

		if ( empty( $order['ID'] ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'charge.dispute.created: no local order for dispute.',
				array(
					'error_code'        => 'ORDER_NOT_FOUND',
					'dispute_id'        => $dispute['id'] ?? 'unknown',
					'payment_intent_id' => $dispute['payment_intent'] ?? '',
					'charge_id'         => $dispute['charge'] ?? '',
				)
			);
			return;
		}

		$existing_flag = get_user_meta( absint( $order['user_id'] ), 'urm_stripe_dispute', true );
		$same_dispute  = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $dispute['id'] ?? '' ) === (string) $existing_flag['dispute_id'];
		$already_seen  = $same_dispute;
		$is_inquiry    = $this->is_inquiry_dispute( $dispute );
		// Do not overwrite a later outcome if created is replayed out of order.
		$already_closed = $same_dispute
			&& ! empty( $existing_flag['status'] )
			&& $this->is_final_dispute_status( $existing_flag['status'] );

		if ( ! $already_closed ) {
			$this->flag_order_dispute( $order, $dispute, $is_inquiry ? $dispute['status'] : 'open' );
		}

		if ( ! $is_inquiry && ! $already_closed ) {
			$this->revoke_membership_for_dispute( $order, $dispute );
		}

		if ( ! $already_seen ) {
			$this->notify_admin_of_dispute( $order, $dispute, $is_inquiry ? 'inquiry' : 'created' );
		}

		PaymentGatewayLogging::log_webhook_processed(
			'stripe',
			sprintf( $is_inquiry ? 'Inquiry %s: order %d flagged, membership kept.' : 'Dispute %s: order %d flagged and membership revoked.', $dispute['id'] ?? '', $order['ID'] ),
			array(
				'order_id'   => $order['ID'],
				'dispute_id' => $dispute['id'] ?? '',
				'member_id'  => $order['user_id'] ?? 0,
			)
		);
	}

	/**
	 * Handle charge.dispute.closed: update flag; ensure access stays revoked.
	 *
	 * Revokes for a real dispute (including won). If created was missed, a won close must still
	 * cancel access; admins restore manually after a won dispute. A closed inquiry
	 * (`warning_closed`) never revoked and is left alone.
	 *
	 * @param array $event Stripe event array.
	 * @return void
	 */
	public function handle_dispute_closed( $event ) {
		$dispute        = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$dispute_status = isset( $dispute['status'] ) ? sanitize_text_field( $dispute['status'] ) : '';
		$order          = $this->resolve_order_from_dispute( $dispute );

		PaymentGatewayLogging::log_webhook_received(
			'stripe',
			'Charge dispute closed webhook received',
			array(
				'webhook_type'   => 'charge.dispute.closed',
				'dispute_id'     => $dispute['id'] ?? 'unknown',
				'dispute_status' => $dispute_status,
				'event_id'       => $event['id'] ?? 'unknown',
				'order_id'       => $order['ID'] ?? null,
			)
		);

		if ( empty( $order['ID'] ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'charge.dispute.closed: no local order for dispute.',
				array(
					'error_code' => 'ORDER_NOT_FOUND',
					'dispute_id' => $dispute['id'] ?? 'unknown',
				)
			);
			return;
		}

		$existing_flag  = get_user_meta( absint( $order['user_id'] ), 'urm_stripe_dispute', true );
		$already_closed = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $dispute['id'] ?? '' ) === (string) $existing_flag['dispute_id']
			&& ! empty( $existing_flag['status'] )
			&& (string) $dispute_status === (string) $existing_flag['status'];

		$this->flag_order_dispute( $order, $dispute, $dispute_status ? $dispute_status : 'closed' );
		if ( ! $this->is_inquiry_dispute( $dispute ) ) {
			$this->revoke_membership_for_dispute( $order, $dispute );
		}

		if ( ! $already_closed ) {
			$this->notify_admin_of_dispute( $order, $dispute, 'closed' );
		}

		PaymentGatewayLogging::log_webhook_processed(
			'stripe',
			sprintf( 'Dispute %s closed as %s for order %d.', $dispute['id'] ?? '', $dispute_status, $order['ID'] ),
			array(
				'order_id'       => $order['ID'],
				'dispute_id'     => $dispute['id'] ?? '',
				'dispute_status' => $dispute_status,
				'member_id'      => $order['user_id'] ?? 0,
			)
		);
	}

	/**
	 * Handle charge.dispute.updated: an inquiry that escalates to a real dispute revokes access.
	 *
	 * @param array $event Stripe event array.
	 * @return void
	 */
	public function handle_dispute_updated( $event ) {
		$dispute = isset( $event['data']['object'] ) ? $event['data']['object'] : array();
		$order   = $this->resolve_order_from_dispute( $dispute );

		if ( empty( $order['ID'] ) || $this->is_inquiry_dispute( $dispute ) || $this->is_final_dispute_status( $dispute['status'] ?? '' ) ) {
			return;
		}

		$existing_flag = get_user_meta( absint( $order['user_id'] ), 'urm_stripe_dispute', true );
		$same_dispute  = is_array( $existing_flag )
			&& ! empty( $existing_flag['dispute_id'] )
			&& (string) ( $dispute['id'] ?? '' ) === (string) $existing_flag['dispute_id'];

		// Only an inquiry that was flagged earlier needs escalating; a real dispute is already revoked.
		if ( $same_dispute && ! empty( $existing_flag['status'] ) && ! $this->is_inquiry_dispute( array( 'status' => $existing_flag['status'] ) ) ) {
			return;
		}

		$this->flag_order_dispute( $order, $dispute, 'open' );
		$this->revoke_membership_for_dispute( $order, $dispute );
		$this->notify_admin_of_dispute( $order, $dispute, 'created' );

		PaymentGatewayLogging::log_webhook_processed(
			'stripe',
			sprintf( 'Dispute %s escalated: order %d flagged and membership revoked.', $dispute['id'] ?? '', $order['ID'] ),
			array(
				'order_id'   => $order['ID'],
				'dispute_id' => $dispute['id'] ?? '',
				'member_id'  => $order['user_id'] ?? 0,
			)
		);
	}

	/**
	 * Whether a Stripe dispute is only an inquiry (early warning, no funds withdrawn).
	 *
	 * @param array $dispute Stripe dispute.
	 * @return bool
	 */
	private function is_inquiry_dispute( $dispute ) {
		return isset( $dispute['status'] ) && 0 === strpos( (string) $dispute['status'], 'warning_' );
	}

	/**
	 * Whether a dispute status is a final outcome.
	 *
	 * @param string $status Stripe dispute status or local flag status.
	 * @return bool
	 */
	private function is_final_dispute_status( $status ) {
		return in_array( (string) $status, array( 'won', 'lost', 'warning_closed', 'closed', 'charge_refunded' ), true );
	}

	/**
	 * Resolve the local order for a Stripe dispute object.
	 *
	 * @param array $dispute Stripe dispute object.
	 * @return array
	 */
	private function resolve_order_from_dispute( $dispute ) {
		$payment_intent_id = isset( $dispute['payment_intent'] ) ? $dispute['payment_intent'] : '';

		if ( empty( $payment_intent_id ) && ! empty( $dispute['charge'] ) ) {
			try {
				$charge            = \Stripe\Charge::retrieve( $dispute['charge'] );
				$payment_intent_id = $charge->payment_intent ?? '';
			} catch ( \Exception $e ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Failed to retrieve charge for dispute Order lookup: ' . $e->getMessage(),
					array(
						'error_code' => 'CHARGE_RETRIEVE_FAILED',
						'charge_id'  => $dispute['charge'],
					)
				);
			}
		}

		if ( empty( $payment_intent_id ) ) {
			return array();
		}

		$order = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );

		return is_array( $order ) ? $order : array();
	}

	/**
	 * Store dispute flag on the member for admin review.
	 *
	 * @param array  $order   Local order.
	 * @param array  $dispute Stripe dispute.
	 * @param string $status  Local dispute status label.
	 * @return void
	 */
	private function flag_order_dispute( $order, $dispute, $status ) {
		$user_id = absint( $order['user_id'] ?? 0 );
		if ( ! $user_id ) {
			return;
		}

		$flag = array(
			'dispute_id'        => sanitize_text_field( $dispute['id'] ?? '' ),
			'status'            => sanitize_text_field( $status ),
			'reason'            => sanitize_text_field( $dispute['reason'] ?? '' ),
			'amount'            => isset( $dispute['amount'] ) ? absint( $dispute['amount'] ) : 0,
			'currency'          => sanitize_text_field( $dispute['currency'] ?? '' ),
			'order_id'          => absint( $order['ID'] ),
			'payment_intent_id' => sanitize_text_field( $dispute['payment_intent'] ?? ( $order['transaction_id'] ?? '' ) ),
			'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
		);

		update_user_meta( $user_id, 'urm_stripe_dispute', $flag );
	}

	/**
	 * Mark order refunded and cancel membership for a disputed charge.
	 *
	 * @param array $order   Local order.
	 * @param array $dispute Stripe dispute.
	 * @return void
	 */
	private function revoke_membership_for_dispute( $order, $dispute ) {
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
			$this->cancel_stripe_subscription_immediately( $subscription['subscription_id'], $order['ID'] ?? 0 );
		}

		if ( ! empty( $order['user_id'] ) ) {
			delete_transient( 'urm_pending_login_' . absint( $order['user_id'] ) );
			ur_clear_pending_member_session( absint( $order['user_id'] ) );
		}

		PaymentGatewayLogging::log_general(
			'stripe',
			sprintf( 'Dispute revoke: order %d refunded; subscription %d canceled.', $order['ID'], $subscription_id ) . "\n" . wp_json_encode(
				array(
					'event_type'      => 'dispute_revoke',
					'order_id'        => $order['ID'],
					'subscription_id' => $subscription_id,
					'dispute_id'      => $dispute['id'] ?? '',
					'member_id'       => $order['user_id'] ?? 0,
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);
	}

	/**
	 * Cancel a Stripe subscription immediately (dispute / chargeback).
	 *
	 * @param string $stripe_subscription_id Stripe subscription id.
	 * @param int    $order_id               Local order id for logs.
	 * @return void
	 */
	private function cancel_stripe_subscription_immediately( $stripe_subscription_id, $order_id = 0 ) {
		try {
			$stripe_sub = \Stripe\Subscription::retrieve( $stripe_subscription_id );
			if ( $stripe_sub && ! in_array( $stripe_sub->status, array( 'canceled', 'incomplete_expired' ), true ) ) {
				$stripe_sub->cancel();
			}
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to cancel Stripe subscription after dispute: ' . $e->getMessage(),
				array(
					'error_code'      => 'DISPUTE_CANCEL_FAILED',
					'subscription_id' => $stripe_subscription_id,
					'order_id'        => $order_id,
				)
			);
		}
	}

	/**
	 * Email admins when a Stripe dispute is opened or closed.
	 *
	 * @param array  $order      Local order.
	 * @param array  $dispute    Stripe dispute.
	 * @param string $event_kind created|closed.
	 * @return void
	 */
	private function notify_admin_of_dispute( $order, $dispute, $event_kind ) {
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
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] Stripe inquiry opened', 'user-registration' ), $blogname );
			/* translators: 1: dispute id, 2: reason, 3: username, 4: order id */
			$message = sprintf(
				__( "A Stripe inquiry was opened against a membership payment.\n\nDispute ID: %1\$s\nReason: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nNo funds were withdrawn and membership access has not been changed. Respond to the inquiry in your Stripe Dashboard; access is revoked if it becomes a dispute.", 'user-registration' ),
				$dispute['id'] ?? '',
				$dispute['reason'] ?? '',
				$username,
				absint( $order['ID'] )
			);
		} elseif ( 'closed' === $event_kind ) {
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] Stripe dispute closed', 'user-registration' ), $blogname );
			/* translators: 1: dispute id, 2: dispute status, 3: username, 4: order id */
			$message = sprintf(
				__( "A Stripe dispute has been closed.\n\nDispute ID: %1\$s\nOutcome: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nReview the member and restore access manually if the dispute was won.", 'user-registration' ),
				$dispute['id'] ?? '',
				$dispute['status'] ?? '',
				$username,
				absint( $order['ID'] )
			);
		} else {
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] Stripe dispute opened — membership revoked', 'user-registration' ), $blogname );
			/* translators: 1: dispute id, 2: reason, 3: username, 4: order id */
			$message = sprintf(
				__( "A Stripe dispute was opened against a membership payment.\n\nDispute ID: %1\$s\nReason: %2\$s\nMember: %3\$s\nOrder ID: %4\$d\n\nMembership access has been revoked. Respond to the dispute in your Stripe Dashboard.", 'user-registration' ),
				$dispute['id'] ?? '',
				$dispute['reason'] ?? '',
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
	 * Validate Stripe setup.
	 *
	 * @return bool
	 */
	public function validate_setup() {
		$stripe_settings = self::get_stripe_settings();

		return ( empty( $stripe_settings['publishable_key'] ) || empty( $stripe_settings['secret_key'] ) || empty( $stripe_settings['is_stipe_enabled'] ) );
	}

	/**
	 * Verify with Stripe whether an upgrade's charge actually succeeded when the client reported failure.
	 *
	 * Completes the local order and subscription when Stripe confirms the new subscription or
	 * PaymentIntent succeeded, allowing confirm_payment() to finish the upgrade flow.
	 *
	 * @param int $member_id Member user ID.
	 * @return array Status and message array.
	 */
	private function verify_and_complete_paid_upgrade_order( int $member_id ): array {
		$stripe_settings = self::get_stripe_settings();
		if ( empty( $stripe_settings['secret_key'] ) ) {
			return array( 'status' => false );
		}

		\Stripe\Stripe::setApiKey( $stripe_settings['secret_key'] );

		$member_order = $this->members_orders_repository->get_member_orders( $member_id );
		if ( empty( $member_order ) || 'stripe' !== ( $member_order['payment_method'] ?? '' ) ) {
			return array( 'status' => false );
		}

		$subscription          = ! empty( $member_order['subscription_id'] ) ? $this->members_subscription_repository->retrieve( $member_order['subscription_id'] ) : array();
		$subscription          = is_array( $subscription ) ? $subscription : array();
		$previous_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
		$previous_subscription = is_array( $previous_subscription ) ? $previous_subscription : array();

		if ( self::CHARGE_PAID !== $this->get_upgrade_charge_state( $member_order, $subscription, $previous_subscription ) ) {
			return array( 'status' => false );
		}

		// The plan change is deferred until payment, so a charge confirmed here must apply it to the row.
		$upgrade_fields = $this->apply_deferred_stripe_upgrade( $member_id, $member_order );
		if ( ! empty( $upgrade_fields ) && ! empty( $subscription['ID'] ) ) {
			$local_status             = ! empty( $upgrade_fields['subscription_id'] ) ? $this->get_live_local_subscription_status( $upgrade_fields['subscription_id'] ) : '';
			$upgrade_fields['status'] = '' !== $local_status ? $local_status : 'active';
			$this->members_subscription_repository->update( $subscription['ID'], $upgrade_fields );
			$subscription = array_merge( $subscription, $upgrade_fields );
		}

		$this->ensure_paid_upgrade_records_active( $member_id, $member_order, $subscription );

		if ( 'completed' !== ( $member_order['status'] ?? '' ) ) {
			$this->send_paid_upgrade_email( $member_id, $member_order, $subscription );
		}

		PaymentGatewayLogging::log_general(
			'stripe',
			'Client reported failed confirmation for a paid upgrade; completing from Stripe state' . "\n" . wp_json_encode(
				array(
					'event_type'      => 'upgrade_confirmed_from_stripe',
					'member_id'       => $member_id,
					'order_id'        => $member_order['ID'] ?? 0,
					'subscription_id' => $subscription['subscription_id'] ?? '',
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);

		return array(
			'status'  => true,
			'message' => __( 'Membership upgraded successfully.', 'user-registration' ),
		);
	}

	/**
	 * Send the payment emails for an upgrade completed from Stripe state instead of the client confirmation.
	 *
	 * @param int   $member_id    Member user ID.
	 * @param array $order        Upgrade order row.
	 * @param array $subscription Local subscription row of the upgrade.
	 * @return void
	 */
	private function send_paid_upgrade_email( int $member_id, array $order, array $subscription ): void {
		$membership = $this->membership_repository->get_single_membership_by_ID( $order['item_id'] ?? 0 );
		if ( empty( $membership['meta_value'] ) || empty( $order['ID'] ) ) {
			return;
		}

		$membership_metas               = wp_unslash( json_decode( $membership['meta_value'], true ) );
		$membership_metas['post_title'] = $membership['post_title'];

		$this->sendEmail( $order['ID'], $subscription, $membership_metas, $member_id, array( 'status' => true ), true );
	}

	/**
	 * Ensure a paid upgrade's local order and subscription rows are marked completed and active.
	 *
	 * @param int   $member_id    Member user ID.
	 * @param array $order        Latest order row.
	 * @param array $subscription Local subscription row.
	 * @return void
	 */
	private function ensure_paid_upgrade_records_active( int $member_id, array $order, array $subscription ): void {
		if ( ! empty( $order['ID'] ) && 'completed' !== ( $order['status'] ?? '' ) ) {
			$this->members_orders_repository->update(
				$order['ID'],
				array(
					'status' => 'completed',
				)
			);
		}

		if ( ! empty( $subscription['ID'] ) && ! in_array( $subscription['status'] ?? '', array( 'active', 'trial' ), true ) ) {
			$this->members_subscription_repository->update(
				$subscription['ID'],
				array(
					'status'     => 'active',
					'start_date' => gmdate( 'Y-m-d 00:00:00' ),
				)
			);
		}

		delete_transient( 'urm_pending_login_' . $member_id );
	}

	/**
	 * Cancel the replaced subscription once the upgrade's own subscription has a paid invoice.
	 *
	 * Ignores invoices of any other subscription, since the upgrade snapshot outlives an abandoned upgrade.
	 *
	 * @param int    $member_id              Member user ID.
	 * @param array  $paid_subscription      Membership lookup row of the paid subscription, keyed by its local row ID in sub_id.
	 * @param string $stripe_subscription_id Stripe ID of the paid subscription.
	 * @return void
	 */
	private function cancel_replaced_subscription_for_paid_upgrade( int $member_id, array $paid_subscription, string $stripe_subscription_id ): void {
		$previous_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
		$next_subscription     = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );

		if ( ! is_array( $previous_subscription ) || empty( $previous_subscription['ID'] ) || ! empty( $next_subscription['delayed_until'] ) ) {
			return;
		}

		$is_upgrade_row = absint( $previous_subscription['ID'] ) === absint( $paid_subscription['sub_id'] ?? 0 );
		if ( $is_upgrade_row && ( $previous_subscription['subscription_id'] ?? '' ) !== $stripe_subscription_id ) {
			$this->cancel_previous_upgrade_subscription( $member_id, $previous_subscription, $stripe_subscription_id );
		}
	}

	/**
	 * Cancel the previous subscription replaced by an immediate upgrade and clear previous-plan markers.
	 *
	 * Leaves urm_membership_process['upgrade'] intact when called before confirm_payment() so the
	 * confirmation callback still recognizes the upgrade; callers completing the upgrade clear it separately.
	 *
	 * @param int    $member_id                  Member user ID.
	 * @param array  $previous_subscription      Snapshot from urm_previous_subscription_data.
	 * @param string $new_stripe_subscription_id Newly created Stripe subscription or schedule ID.
	 * @return bool True when the previous subscription was canceled or none needed cancellation.
	 */
	public function cancel_previous_upgrade_subscription( int $member_id, array $previous_subscription = array(), string $new_stripe_subscription_id = '' ): bool {
		if ( empty( $previous_subscription ) ) {
			$decoded               = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
			$previous_subscription = is_array( $decoded ) ? $decoded : array();
		}

		if ( empty( $previous_subscription ) ) {
			delete_user_meta( $member_id, 'urm_stripe_replaced_subscription' );
			return true;
		}

		$next_subscription = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
		if ( ! empty( $next_subscription['delayed_until'] ) ) {
			return false;
		}

		// The old subscription is the live plan until the local row has moved off it.
		$current = $this->members_subscription_repository->retrieve( $previous_subscription['ID'] ?? 0 );
		if ( ! empty( $previous_subscription['subscription_id'] ) && ( empty( $current ) || ( $current['subscription_id'] ?? '' ) === $previous_subscription['subscription_id'] ) ) {
			PaymentGatewayLogging::log_error( 'stripe', sprintf( '[Member ID #%d] Previous subscription not cancelled because the local subscription still uses it.', $member_id ) );
			return false;
		}

		$old_remote_id  = $previous_subscription['subscription_id'] ?? '';
		$previous_order = json_decode( get_user_meta( $member_id, 'urm_previous_order_data', true ), true );
		$previous_order = is_array( $previous_order ) ? $previous_order : array();

		// Never cancel the newly created Stripe subscription if IDs match.
		$needs_remote_cancel = ! empty( $old_remote_id ) && $old_remote_id !== $new_stripe_subscription_id;
		$canceled            = ! $needs_remote_cancel;

		if ( $needs_remote_cancel ) {
			if ( ! empty( $previous_order['payment_method'] ) ) {
				$subscription_service = new SubscriptionService();
				$cancel_result        = $subscription_service->cancel_subscription( $previous_order, $previous_subscription, true );
				$canceled             = ! empty( $cancel_result['status'] );
			} elseif ( 0 === strpos( (string) $old_remote_id, 'sub_' ) ) {
				$cancel_result = $this->cancel_subscription( array(), $previous_subscription, true );
				$canceled      = ! empty( $cancel_result['status'] );
			}
		}

		if ( $canceled ) {
			delete_user_meta( $member_id, 'urm_next_subscription_data' );
			delete_user_meta( $member_id, 'urm_previous_subscription_data' );
			delete_user_meta( $member_id, 'urm_previous_order_data' );
			delete_user_meta( $member_id, 'urm_stripe_replaced_subscription' );
		} else {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to cancel previous subscription during Stripe upgrade',
				array(
					'error_code'          => 'UPGRADE_OLD_SUBSCRIPTION_CANCEL_FAILED',
					'member_id'           => $member_id,
					'old_subscription_id' => $old_remote_id,
					'new_subscription_id' => $new_stripe_subscription_id,
				)
			);
		}

		return $canceled;
	}

	/**
	 * Revert subscription.
	 *
	 * @param int $member_id Member ID.
	 *
	 * @return void
	 */
	public function revert_subscription( int $member_id ): void {
		$last_subscription = json_decode( get_user_meta( $member_id, 'urm_previous_subscription_data', true ), true );
		if ( ! is_array( $last_subscription ) || empty( $last_subscription['ID'] ) ) {
			return;
		}
		$subscription_id = $last_subscription['ID'];
		$next            = json_decode( get_user_meta( $member_id, 'urm_next_subscription_data', true ), true );
		$upgrade_order   = ! empty( $next['order_id'] ) ? $this->orders_repository->retrieve( absint( $next['order_id'] ) ) : $this->members_orders_repository->get_member_orders( $member_id );
		$last_order      = is_array( $upgrade_order ) ? $upgrade_order : array();
		$subscription    = $this->members_subscription_repository->retrieve( $subscription_id );
		$pending_meta    = ! empty( $last_order['ID'] ) ? $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $last_order['ID'], 'urm_pending_stripe_subscription_id' ) : array();
		$new_stripe_id   = $pending_meta['meta_value'] ?? '';

		$charge_state = 'stripe' === ( $last_order['payment_method'] ?? '' ) ? $this->get_upgrade_charge_state( $last_order, $subscription, $last_subscription ) : self::CHARGE_UNPAID;

		// Stripe being unreachable says nothing about payment, so keep everything for a later visit to retry.
		if ( self::CHARGE_UNKNOWN === $charge_state ) {
			return;
		}

		if ( self::CHARGE_PAID === $charge_state ) {
			$upgrade_fields = $this->apply_deferred_stripe_upgrade( $member_id, $last_order );
			if ( empty( $upgrade_fields ) ) {
				return;
			}
			$local_status = '' !== $new_stripe_id ? $this->get_live_local_subscription_status( $new_stripe_id ) : '';
			$this->members_subscription_repository->update( $subscription_id, array_merge( $upgrade_fields, array( 'status' => '' !== $local_status ? $local_status : 'active' ) ) );
			if ( ! empty( $last_order['ID'] ) && 'completed' !== ( $last_order['status'] ?? '' ) ) {
				$this->members_orders_repository->update( $last_order['ID'], array( 'status' => 'completed' ) );
			}
			$this->cancel_previous_upgrade_subscription( $member_id );
			( new MembersService() )->maybe_grant_pending_role( $member_id );
			delete_transient( 'urm_pending_login_' . $member_id );
			update_user_meta( $member_id, 'urm_is_user_upgraded', 1 );
			$membership_process    = urm_get_membership_process( $member_id );
			$current_membership_id = absint( $_POST['current_membership_id'] ?? $last_subscription['item_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! empty( $membership_process ) && isset( $membership_process['upgrade'][ $current_membership_id ] ) ) {
				unset( $membership_process['upgrade'][ $current_membership_id ] );
				update_user_meta( $member_id, 'urm_membership_process', $membership_process );
			}
			return;
		}

		// Stop the unpaid new charge first so a late 3DS completion cannot bill the member after this cleanup.
		if ( 'stripe' === ( $last_order['payment_method'] ?? '' ) && ! $this->cancel_unpaid_upgrade_payment( $last_order, $new_stripe_id ) ) {
			return;
		}

		// Deferred upgrades never touch the row, so restoring the stale snapshot would overwrite later renewals.
		$was_mutated = (string) ( $subscription['item_id'] ?? '' ) !== (string) ( $last_subscription['item_id'] ?? '' )
			|| (string) ( $subscription['subscription_id'] ?? '' ) !== (string) ( $last_subscription['subscription_id'] ?? '' );
		if ( $was_mutated ) {
			$restore_fields = $last_subscription;
			unset( $restore_fields['ID'] );
			$this->members_subscription_repository->update( $subscription_id, $restore_fields );
		}
		if ( ! empty( $last_order['ID'] ) && 'completed' !== ( $last_order['status'] ?? '' ) ) {
			$this->orders_repository->settle_coupon_claim( $last_order['ID'], 'failed' );
			$this->orders_repository->delete_order_meta(
				array(
					'order_id' => $last_order['ID'],
					'meta_key' => 'urm_pending_stripe_subscription_id',
				)
			);
			$this->orders_repository->delete( $last_order['ID'] );
		}

		delete_user_meta( $member_id, 'urm_previous_subscription_data' );
		delete_user_meta( $member_id, 'urm_next_subscription_data' );
		delete_user_meta( $member_id, 'urm_previous_order_data' );
		delete_user_meta( $member_id, 'urm_pending_role' );
		delete_user_meta( $member_id, 'urm_stripe_replaced_subscription' );
		$membership_process    = urm_get_membership_process( $member_id );
		$current_membership_id = absint( $_POST['current_membership_id'] ?? $last_subscription['item_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $current_membership_id && ! empty( $membership_process ) && isset( $membership_process['upgrade'][ $current_membership_id ] ) ) {
			unset( $membership_process['upgrade'][ $current_membership_id ] );
			update_user_meta( $member_id, 'urm_membership_process', $membership_process );
		}
	}

	/**
	 * Ask Stripe whether the new upgrade payment was taken before reverting.
	 *
	 * @param array $order                 Latest order row.
	 * @param array $subscription          Current local subscription row.
	 * @param array $previous_subscription Snapshot from urm_previous_subscription_data.
	 * @return string One of the CHARGE_* constants; CHARGE_UNKNOWN when Stripe could not be reached.
	 */
	private function get_upgrade_charge_state( $order, $subscription, $previous_subscription = array() ) {
		try {
			$stripe_settings = self::get_stripe_settings();
			if ( ! empty( $stripe_settings['secret_key'] ) ) {
				\Stripe\Stripe::setApiKey( $stripe_settings['secret_key'] );
			}

			if ( 'subscription' === ( $order['order_type'] ?? '' ) ) {
				$pending_meta          = ! empty( $order['ID'] ) ? $this->orders_repository->get_order_meta_by_order_id_and_meta_key( $order['ID'], 'urm_pending_stripe_subscription_id' ) : array();
				$new_subscription_id   = ! empty( $pending_meta['meta_value'] ) ? $pending_meta['meta_value'] : '';
				$old_subscription_id   = $previous_subscription['subscription_id'] ?? '';
				$local_subscription_id = $subscription['subscription_id'] ?? '';

				// Never mistake the still-active old subscription for the new upgrade subscription.
				if ( '' === $new_subscription_id && '' !== $local_subscription_id && $local_subscription_id !== $old_subscription_id ) {
					$new_subscription_id = $local_subscription_id;
				}
				if ( 0 === strpos( (string) $new_subscription_id, 'sub_sched_' ) ) {
					$schedule = \Stripe\SubscriptionSchedule::retrieve( $new_subscription_id );
					if ( in_array( $schedule->status, array( 'not_started', 'active' ), true ) ) {
						return self::CHARGE_PAID;
					}
				} elseif ( ! empty( $new_subscription_id ) ) {
					$stripe_subscription = \Stripe\Subscription::retrieve( $new_subscription_id );
					if ( in_array( $stripe_subscription->status, array( 'active', 'trialing' ), true ) ) {
						return self::CHARGE_PAID;
					}
				}
			}
			if ( ! empty( $order['transaction_id'] ) && 0 === strpos( (string) $order['transaction_id'], 'pi_' ) ) {
				$intent = \Stripe\PaymentIntent::retrieve( $order['transaction_id'] );
				return 'succeeded' === $intent->status ? self::CHARGE_PAID : self::CHARGE_UNPAID;
			}
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			PaymentGatewayLogging::log_error( 'stripe', 'Failed to verify Stripe charge before revert: ' . $e->getMessage() );
			return self::CHARGE_UNKNOWN;
		}
		return self::CHARGE_UNPAID;
	}

	/**
	 * Stop the unpaid Stripe charge of an abandoned upgrade so it can never be completed later.
	 *
	 * @since 5.3.4
	 *
	 * @param array  $order         Upgrade order row.
	 * @param string $new_stripe_id New Stripe subscription ID from the order's pending marker, if any.
	 * @return bool False when Stripe could not be reached or refused, so the caller keeps its state and retries later.
	 */
	private function cancel_unpaid_upgrade_payment( array $order, string $new_stripe_id ): bool {
		if ( 'subscription' === ( $order['order_type'] ?? '' ) ) {
			if ( '' === $new_stripe_id ) {
				return true;
			}
			// Paid since the check: leave it, so the next visit completes the upgrade instead of cancelling a paid subscription.
			if ( '' !== $this->get_live_local_subscription_status( $new_stripe_id ) ) {
				return false;
			}
			$cancelled = $this->cancel_subscription( $order, array( 'subscription_id' => $new_stripe_id ), true );
			if ( empty( $cancelled['status'] ) ) {
				PaymentGatewayLogging::log_error( 'stripe', sprintf( 'Abandoned upgrade order #%d: could not cancel the unpaid Stripe subscription; will retry.', $order['ID'] ?? 0 ) );
			}
			return ! empty( $cancelled['status'] );
		}

		if ( empty( $order['transaction_id'] ) || 0 !== strpos( (string) $order['transaction_id'], 'pi_' ) ) {
			return true;
		}

		try {
			$intent = \Stripe\PaymentIntent::retrieve( $order['transaction_id'] );
			if ( in_array( $intent->status, self::CANCELABLE_INTENT_STATUSES, true ) ) {
				$intent->cancel();
			}
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			PaymentGatewayLogging::log_error( 'stripe', 'Failed to cancel the unpaid upgrade payment: ' . $e->getMessage() );
			return false;
		}
		return true;
	}

	/**
	 * Refund an order.
	 *
	 * @param array $order        Order data.
	 * @param array $subscription Subscription data.
	 * @return array
	 */
	public function refund( $order, $subscription ) {
		$response = array(
			'status' => false,
		);
		if ( 'stripe' !== $order['payment_method'] || 0 === absint( $order['total_amount'] ) ) {
			return $response;
		}
		if ( 'subscription' === $order['order_type'] ) {
			return $this->refund_subscription( $subscription, null, true );
		} else {
			return $this->refund_transaction( $order['transaction_id'] );
		}
	}

	/**
	 * Refund subscription.
	 *
	 * @param array    $subscription       Subscription data.
	 * @param int|null $refund_amount      Refund amount.
	 * @param bool     $cancel_subscription Whether to cancel subscription.
	 * @param bool     $cancel_at_end_period Whether to cancel at period end.
	 * @return array
	 */
	public function refund_subscription( $subscription, $refund_amount = null, $cancel_subscription = false, $cancel_at_end_period = false ) {
		try {
			$response        = array(
				'status' => false,
			);
			$subscription_id = $subscription['subscription_id'];
			if ( empty( $subscription_id ) ) {
				return $response;
			}

			$subscription = \Stripe\Subscription::retrieve( $subscription_id );

			$invoice_id = $subscription->latest_invoice;
			if ( ! $invoice_id ) {
				return $response;
			}
			$invoice = \Stripe\Invoice::retrieve( $invoice_id );

			$charge_id = $invoice->charge;
			if ( ! $charge_id ) {
				return $response;
			}

			$refund_params = array(
				'charge' => $charge_id,
			);
			if ( null !== $refund_amount ) {
				$refund_params['amount'] = $refund_amount;
			}

			$refund = \Stripe\Refund::create( $refund_params );

			$cancel_result = null;
			if ( $cancel_subscription ) {
				\Stripe\Subscription::update(
					$subscription_id,
					array(
						'cancel_at_period_end' => $cancel_at_end_period,
					)
				);

				if ( ! $cancel_at_end_period ) {
					$subscription->cancel();
				}
			}

			return array(
				'success'      => true,
				'refund'       => $refund,
				'cancellation' => $cancel_result,
			);
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}
	}

	/**
	 * Refund transaction using payment intent ID.
	 *
	 * @param string $payment_intent_id Payment intent ID.
	 * @return array
	 */
	public function refund_transaction( $payment_intent_id ) {
		try {
			// Full refund using payment intent.
			$refund = \Stripe\Refund::create(
				array(
					'payment_intent' => $payment_intent_id,
				)
			);

			return array(
				'success' => true,
				'refund'  => $refund,
			);

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}
	}

	/**
	 * Checks if the product exists or not in stripe.
	 *
	 * @param string $product_id Product ID.
	 *
	 * @since 4.4.2
	 * @return array
	 */
	public function check_exists_product_in_stripe( $product_id ) {
		try {
			$product = \Stripe\Product::retrieve( $product_id );

			return array(
				'success' => true,
				'product' => $product,
			);
		} catch ( \Stripe\Exception\ApiErrorException $ex ) {
			return array(
				'success' => false,
				'message' => $ex->getMessage(),
			);
		} catch ( \Exception $ex ) {
			return array(
				'success' => false,
				'message' => $ex->getMessage(),
			);
		}
	}

	/**
	 * Checks if price id exists or not in stripe.
	 *
	 * @param string $price_id Price ID.
	 *
	 * @since 4.4.2
	 * @return array
	 */
	public function check_price_exists_in_stripe( $price_id ) {
		try {
			$price = \Stripe\Price::retrieve( $price_id );

			return array(
				'success' => true,
				'price'   => $price,
			);
		} catch ( \Stripe\Exception\ApiErrorException $ex ) {
			return array(
				'success' => false,
				'message' => $ex->getMessage(),
			);
		}
	}

	/**
	 * Creates price for existing product if price_id not found.
	 *
	 * @param string $product_id Product ID.
	 * @param array  $meta_data  Meta data.
	 *
	 * @since 4.4.2
	 * @return array
	 */
	public function create_stripe_price_for_existing_product( $product_id, $meta_data ) {
		$currency = get_option( 'user_registration_payment_currency', 'USD' );

		try {
			// Calculate amount in cents, or leave as-is for zero-decimal currencies.
			$amount = $this->calculate_stripe_amount( abs( $meta_data['amount'] ), $currency );

			// Prepare price data.
			$price_details = array(
				'unit_amount' => $amount,
				'currency'    => strtolower( $currency ),
				'product'     => $product_id,
			);

			// Add recurring details if it's a subscription.
			if ( 'subscription' === $meta_data['type'] ) {
				$price_details['recurring'] = array(
					'interval'       => $meta_data['subscription']['duration'],
					'interval_count' => $meta_data['subscription']['value'],
				);
			}

			// Create new price in Stripe.
			$price = \Stripe\Price::create( $price_details );

			return array(
				'success' => true,
				'price'   => $price,
			);

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Error creating Stripe price' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'PRICE_CREATION_FAILED',
						'error_message' => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Reads the live Stripe subscription status without triggering a retry.
	 *
	 * @param string $stripe_subscription_id Stripe subscription ID.
	 * @return string|\WP_Error Stripe subscription status, or WP_Error if it could not be read.
	 */
	public function get_subscription_status( $stripe_subscription_id ) {
		$stripe_subscription = $this->get_subscription( $stripe_subscription_id );

		return is_wp_error( $stripe_subscription ) ? $stripe_subscription : (string) ( $stripe_subscription->status ?? '' );
	}

	/**
	 * Reads the live Stripe subscription without triggering a retry.
	 *
	 * Callers that need both the status and the dates can use the returned object instead of retrieving twice.
	 *
	 * @param string $stripe_subscription_id Stripe subscription ID.
	 * @return \Stripe\Subscription|\WP_Error The Stripe subscription, or WP_Error if it could not be read.
	 */
	public function get_subscription( $stripe_subscription_id ) {
		try {
			$stripe_subscription = \Stripe\Subscription::retrieve( $stripe_subscription_id );

			return $stripe_subscription ? $stripe_subscription : new \WP_Error( 'urm_stripe_subscription_not_found', __( 'Subscription not found in Stripe', 'user-registration' ) );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'urm_stripe_status_check_failed', $e->getMessage() );
		}
	}

	/**
	 * Normalize a Stripe id that may arrive as a string or an expanded object/array.
	 *
	 * @param mixed $value Stripe id, expanded object, or null.
	 * @return string|null
	 */
	private function extract_stripe_id( $value ) {
		if ( empty( $value ) ) {
			return null;
		}
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) && ! empty( $value['id'] ) ) {
			return (string) $value['id'];
		}
		if ( is_object( $value ) && ! empty( $value->id ) ) {
			return (string) $value->id;
		}

		return null;
	}

	/**
	 * Push Stripe's current period end and status onto the matching local membership row.
	 *
	 * Used when a renewal invoice has no payment_intent (so we skip order creation) and when
	 * the retry cron finds Stripe already active while the local row is still expired.
	 *
	 * @param string     $stripe_subscription_id Stripe subscription ID.
	 * @param array|null $current_subscription   Optional local membership row.
	 * @param string     $preferred_status       Optional local status override (e.g. 'active').
	 * @return bool True when the local row was updated.
	 */
	public function sync_local_subscription_from_stripe( $stripe_subscription_id, $current_subscription = null, $preferred_status = '' ) {
		if ( empty( $stripe_subscription_id ) ) {
			return false;
		}

		if ( empty( $current_subscription ) ) {
			$current_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $stripe_subscription_id, true );
		}

		if ( empty( $current_subscription['sub_id'] ) ) {
			return false;
		}

		try {
			$stripe_subscription = \Stripe\Subscription::retrieve( $stripe_subscription_id );
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to sync local subscription from Stripe' . "\n" . wp_json_encode(
					array(
						'error_code'      => 'STRIPE_SYNC_FAILED',
						'subscription_id' => $stripe_subscription_id,
						'error_message'   => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			return false;
		}

		if ( empty( $stripe_subscription ) ) {
			return false;
		}

		return $this->apply_stripe_subscription_to_local( $stripe_subscription, $current_subscription, $preferred_status );
	}

	/**
	 * Stripe cancellation params for a membership on Renew Manually.
	 *
	 * A renewal cancels when the period Stripe just opened ends, so that period is billed once.
	 * A cancel date further out, on the old expiry plus one period, makes Stripe bill the gap.
	 * The plugin keeps those already-paid days on the local expiry. A first purchase still ends
	 * one period after checkout, which lines up with the period Stripe opens.
	 *
	 * @param bool   $is_renewing Whether the member is renewing an existing membership.
	 * @param string $value       Plan interval count.
	 * @param string $duration    Plan interval unit.
	 * @return array
	 */
	private function manual_subscription_end( $is_renewing, $value, $duration ) {
		if ( $is_renewing ) {
			return array( 'cancel_at_period_end' => true );
		}

		return array(
			'cancel_at' => ( new \DateTime( "+ $value $duration" ) )->getTimestamp(),
		);
	}

	/**
	 * Whether Stripe's period end should replace the local billing dates.
	 *
	 * A manual renewal's expiry sits past the Stripe period, because the subscription cancels
	 * at period end while the plugin keeps days the member had already paid for. Copying the
	 * period end back would drop those days. An automatic subscription follows Stripe, including
	 * when Stripe's date is earlier.
	 *
	 * @param array  $local_subscription Local row. Uses user_id and the local subscription ID.
	 * @param string $stripe_period_end  MySQL datetime of the Stripe period end.
	 * @return bool
	 */
	private function should_apply_stripe_period_end( $local_subscription, $stripe_period_end ) {
		$local_expiry = strtotime( (string) ( $local_subscription['expiry_date'] ?? '' ) );
		$stripe_end   = strtotime( (string) $stripe_period_end );

		if ( ! $local_expiry || ! $stripe_end || $stripe_end >= $local_expiry ) {
			return true;
		}

		$member_id = absint( $local_subscription['user_id'] ?? $local_subscription['member_id'] ?? 0 );
		$local_id  = absint( $local_subscription['sub_id'] ?? $local_subscription['ID'] ?? $local_subscription['subscription_id'] ?? 0 );

		return 'manual' !== urm_get_renewal_behaviour( $member_id, $local_id );
	}

	/**
	 * Whether a manual membership still has access after Stripe has canceled.
	 *
	 * Renew Manually ends the Stripe subscription when the paid period ends, while the local
	 * expiry can sit later by the days the member had already paid for. Marking the row canceled
	 * at Stripe's date would drop those days. The daily expiry check ends it when that date arrives.
	 *
	 * @param array $local_subscription Local subscription row.
	 * @return bool
	 */
	private function manual_access_outlasts_stripe( $local_subscription ) {
		$local_expiry = strtotime( (string) ( $local_subscription['expiry_date'] ?? '' ) );
		if ( ! $local_expiry || $local_expiry <= time() ) {
			return false;
		}

		$member_id = absint( $local_subscription['user_id'] ?? $local_subscription['member_id'] ?? 0 );
		$local_id  = absint( $local_subscription['sub_id'] ?? $local_subscription['ID'] ?? $local_subscription['subscription_id'] ?? 0 );

		return 'manual' === urm_get_renewal_behaviour( $member_id, $local_id );
	}

	/**
	 * Whether this Stripe subscription is a Renew Manually membership.
	 *
	 * Reactivate must not clear cancel-at-period-end for one of these: that flag is the one
	 * charge the member paid for, not a cancellation they asked for.
	 *
	 * @param string $stripe_subscription_id Stripe subscription ID.
	 * @return bool
	 */
	private function renewal_is_manual( $stripe_subscription_id ) {
		if ( ! is_object( $this->members_subscription_repository ) || ! method_exists( $this->members_subscription_repository, 'get_membership_by_subscription_id' ) ) {
			return false;
		}

		$local = $this->members_subscription_repository->get_membership_by_subscription_id( $stripe_subscription_id, true );
		if ( ! is_array( $local ) ) {
			return false;
		}

		$member_id = absint( $local['user_id'] ?? 0 );
		$local_id  = absint( $local['sub_id'] ?? $local['ID'] ?? 0 );

		return 'manual' === urm_get_renewal_behaviour( $member_id, $local_id );
	}

	/**
	 * Get the end of the current billing period of a Stripe subscription as a timestamp.
	 *
	 * Since Stripe API 2025-03-31.basil `current_period_end` is on each subscription item; older versions
	 * have it on the subscription. The account's API version decides, so both are read.
	 *
	 * @param object $stripe_subscription Stripe Subscription object.
	 * @return int Zero when Stripe sent no period end.
	 */
	private function get_stripe_subscription_period_end( $stripe_subscription ) {
		$ends = array();

		if ( isset( $stripe_subscription->current_period_end ) ) {
			$ends[] = (int) $stripe_subscription->current_period_end;
		}

		if ( isset( $stripe_subscription->items->data ) && is_iterable( $stripe_subscription->items->data ) ) {
			foreach ( $stripe_subscription->items->data as $item ) {
				if ( isset( $item->current_period_end ) ) {
					$ends[] = (int) $item->current_period_end;
				}
			}
		}

		return $ends ? max( $ends ) : 0;
	}

	/**
	 * Write period end / status from an already-retrieved Stripe subscription onto the local row.
	 *
	 * @param object $stripe_subscription  Stripe Subscription object.
	 * @param array  $current_subscription Local membership row (needs sub_id).
	 * @param string $preferred_status     Optional local status override.
	 * @return bool
	 */
	public function apply_stripe_subscription_to_local( $stripe_subscription, $current_subscription, $preferred_status = '' ) {
		if ( empty( $current_subscription['sub_id'] ) || empty( $stripe_subscription ) ) {
			return false;
		}

		$update_data = array();

		if ( ! isset( $current_subscription['expiry_date'] ) && ! empty( $current_subscription['sub_id'] ) ) {
			$stored_subscription = $this->members_subscription_repository->retrieve( $current_subscription['sub_id'] );
			if ( is_array( $stored_subscription ) ) {
				$current_subscription = array_merge( $stored_subscription, $current_subscription );
			}
		}

		$current_period_end = $this->get_stripe_subscription_period_end( $stripe_subscription );
		if ( $current_period_end > 0 ) {
			$next_billing_date = gmdate( 'Y-m-d H:i:s', $current_period_end );
			if ( $this->should_apply_stripe_period_end( $current_subscription, $next_billing_date ) ) {
				$update_data['next_billing_date'] = $next_billing_date;
				$update_data['expiry_date']       = $next_billing_date;
			}
		}

		$stripe_status = isset( $stripe_subscription->status ) ? (string) $stripe_subscription->status : '';
		if ( '' !== $preferred_status ) {
			$update_data['status'] = sanitize_text_field( $preferred_status );
		} elseif ( in_array( $stripe_status, array( 'active', 'trialing' ), true ) ) {
			$update_data['status'] = 'active';
		}

		if ( empty( $update_data ) ) {
			return false;
		}

		$updated = $this->members_subscription_repository->update( $current_subscription['sub_id'], $update_data );

		if ( $updated ) {
			PaymentGatewayLogging::log_general(
				'stripe',
				'Local subscription synced from Stripe' . "\n" . wp_json_encode(
					array(
						'event_type'          => 'local_subscription_synced_from_stripe',
						'local_sub_id'        => $current_subscription['sub_id'],
						'stripe_subscription' => $stripe_subscription->id ?? '',
						'stripe_status'       => $stripe_status,
						'update_data'         => $update_data,
						'member_id'           => $current_subscription['user_id'] ?? 'unknown',
					),
					JSON_PRETTY_PRINT
				),
				'notice'
			);
		}

		return (bool) $updated;
	}

	/**
	 * Retries subscription for Stripe subscription payments.
	 *
	 * @param array $subscription Subscription data.
	 * @return array
	 */
	public function retry_subscription( $subscription ) {
		$response = array(
			'status'  => false,
			'message' => '',
		);

		if ( empty( $subscription['sub_id'] ) ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe subscription ID not found for retry' . "\n" . wp_json_encode(
					array(
						'error_code' => 'MISSING_SUBSCRIPTION_ID',
					),
					JSON_PRETTY_PRINT
				)
			);

			$response['message'] = __( 'Subscription ID not found', 'user-registration' );

			return $response;
		}

		if ( ! empty( $subscription['member_id'] ) && get_user_meta( absint( $subscription['member_id'] ), 'urm_retry_unrecoverable_' . $subscription['sub_id'], true ) ) {
			$response['message'] = __( 'Subscription no longer exists at Stripe and will not be retried', 'user-registration' );

			return $response;
		}

		PaymentGatewayLogging::log_general(
			'stripe',
			'Retrying Stripe subscription payment' . "\n" . wp_json_encode(
				array(
					'event_type'      => 'retry_initiated',
					'subscription_id' => $subscription['sub_id'],
					'user_id'         => $subscription['user_id'] ?? 'unknown',
					'item_id'         => $subscription['item_id'] ?? 'unknown',
				),
				JSON_PRETTY_PRINT
			),
			'notice'
		);

		try {
			$stripe_subscription = \Stripe\Subscription::retrieve( $subscription['sub_id'] );

			if ( ! $stripe_subscription ) {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Stripe subscription not found for retry' . "\n" . wp_json_encode(
						array(
							'subscription_id' => $subscription['sub_id'],
						),
						JSON_PRETTY_PRINT
					)
				);

				$response['message'] = __( 'Subscription not found in Stripe', 'user-registration' );

				return $response;
			}

			if ( in_array( $stripe_subscription->status, array( 'past_due', 'unpaid' ), true ) ) {
				// Update subscription to retry payment.
				$updated_subscription = \Stripe\Subscription::update(
					$subscription['sub_id'],
					array(
						'default_payment_method' => $stripe_subscription->default_payment_method,
						'off_session'            => true,
					)
				);

				PaymentGatewayLogging::log_api_response(
					'stripe',
					'Stripe subscription updated for retry',
					array(
						'subscription_id' => $subscription['sub_id'],
						'old_status'      => $stripe_subscription->status,
						'new_status'      => $updated_subscription->status,
					)
				);

				if ( 'active' === $updated_subscription->status || 'trialing' === $updated_subscription->status ) {
					$local_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription['sub_id'], true );
					if ( ! empty( $local_subscription ) ) {
						$this->apply_stripe_subscription_to_local( $updated_subscription, $local_subscription, 'active' );
					}

					PaymentGatewayLogging::log_transaction_success(
						'stripe',
						'Subscription payment retry successful',
						array(
							'subscription_id' => $subscription['sub_id'],
							'user_id'         => $subscription['user_id'] ?? 'unknown',
							'status'          => $updated_subscription->status,
						)
					);

					$response['status']  = true;
					$response['message'] = __( 'Subscription payment retried successfully', 'user-registration' );
				} else {
					// 'past_due' means Stripe is still actively dunning; 'unpaid' means Stripe has already exhausted its own retries.
					$log_message = 'past_due' === $updated_subscription->status
						? 'Subscription payment retry - still awaiting payment, gateway dunning in progress'
						: 'Subscription payment retry - unexpected status';

					$log_context = wp_json_encode(
						array(
							'subscription_id' => $subscription['sub_id'],
							'status'          => $updated_subscription->status,
						),
						JSON_PRETTY_PRINT
					);

					if ( 'past_due' === $updated_subscription->status ) {
						PaymentGatewayLogging::log_general( 'stripe', $log_message . "\n" . $log_context, 'notice' );
					} else {
						PaymentGatewayLogging::log_error( 'stripe', $log_message . "\n" . $log_context );
					}

					// Notify user via email about a failed retry attempt.
					$current_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription['sub_id'], true );
					if ( ! empty( $current_subscription ) ) {
						$member_id = $current_subscription['user_id'];

						// urm_is_payment_retrying is a counter, not a one-shot flag - notify on every attempt.
						if ( 1 <= (int) get_user_meta( $member_id, 'urm_is_payment_retrying', true ) ) {
							$latest_order     = $this->members_orders_repository->get_member_orders( $member_id );
							$membership       = $this->membership_repository->get_single_membership_by_ID( $current_subscription['item_id'] );
							$membership_metas = wp_unslash( json_decode( $membership['meta_value'], true ) );
							$email_service    = new EmailService();
							$email_data       = array(
								'subscription'     => $current_subscription,
								'order'            => $latest_order,
								'membership_metas' => $membership_metas,
								'member_id'        => $member_id,
							);
							$email_service->send_email( $email_data, 'payment_retry_failed' );
						}
						$response['message'] = __( 'Subscription retry did not resolve the issue', 'user-registration' );
					}
				}
			} elseif ( 'active' === $stripe_subscription->status || 'trialing' === $stripe_subscription->status ) {
				// Stripe already collected (or never left active). Sync local dates/status so an
				// expired WP row does not stay expired while Stripe keeps billing (inflowmind Mika).
				$local_subscription = $this->members_subscription_repository->get_membership_by_subscription_id( $subscription['sub_id'], true );
				if ( ! empty( $local_subscription ) ) {
					$this->apply_stripe_subscription_to_local( $stripe_subscription, $local_subscription, 'active' );
				}

				PaymentGatewayLogging::log_general(
					'stripe',
					'Subscription is already active on Stripe - local membership synced' . "\n" . wp_json_encode(
						array(
							'subscription_id' => $subscription['sub_id'],
							'status'          => $stripe_subscription->status,
							'user_id'         => $subscription['user_id'] ?? 'unknown',
						),
						JSON_PRETTY_PRINT
					),
					'notice'
				);
				$response['status']  = true;
				$response['message'] = __( 'Subscription is already active', 'user-registration' );
			} else {
				PaymentGatewayLogging::log_error(
					'stripe',
					'Subscription cannot be recovered.' . "\n" . wp_json_encode(
						array(
							'subscription_id' => $subscription['sub_id'],
							'status'          => $stripe_subscription->status,
						),
						JSON_PRETTY_PRINT
					)
				);

				/* translators: %s: subscription status returned by the gateway. */
				$response['message'] = sprintf( __( 'Subscription status is %s and cannot be retried', 'user-registration' ), $stripe_subscription->status );
			}

			return $response;
		} catch ( ApiErrorException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe subscription retry failed' . "\n" . wp_json_encode(
					array(
						'error_code'      => $e->getStripeCode(),
						'error_message'   => $e->getMessage(),
						'subscription_id' => $subscription['subscription_id'],
						'member_id'       => $subscription['member_id'] ?? 'unknown',
					),
					JSON_PRETTY_PRINT
				)
			);

			// A missing subscription can never come back (deleted, or created under the other API mode),
			// so stop the daily cron from retrying this row forever.
			if ( 'resource_missing' === $e->getStripeCode() && ! empty( $subscription['member_id'] ) ) {
				// The failure detail is already in the log entry above, so store only a timestamp:
				// it is never empty, and keeps the gateway's message out of user meta.
				update_user_meta(
					absint( $subscription['member_id'] ),
					'urm_retry_unrecoverable_' . $subscription['sub_id'],
					current_time( 'mysql' )
				);
			}

			$response['message'] = $e->getMessage();

			return $response;
		}
	}

	/**
	 * Validate Stripe API credentials.
	 *
	 * @return bool True if credentials are valid, false otherwise.
	 */
	public function validate_credentials() {
		try {
			\Stripe\Account::retrieve();
			PaymentGatewayLogging::log_general(
				'stripe',
				'Stripe credentials validated successfully' . "\n" . wp_json_encode(
					array(
						'event_type' => 'credential_validation',
					),
					JSON_PRETTY_PRINT
				),
				'success'
			);

			return true;
		} catch ( \Stripe\Exception\AuthenticationException $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe authentication failed - Invalid credentials' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'AUTHENTICATION_FAILED',
						'error_message' => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			return false;
		} catch ( \Exception $e ) {

			PaymentGatewayLogging::log_error(
				'stripe',
				'Stripe credential validation failed' . "\n" . wp_json_encode(
					array(
						'error_code'    => 'VALIDATION_ERROR',
						'error_message' => $e->getMessage(),
					),
					JSON_PRETTY_PRINT
				)
			);

			return false;
		}
	}

	/**
	 * Calculate the amount to be sent to Stripe based on the currency and amount.
	 *
	 * @param int    $amount   The amount in the standard currency format (e.g., 10.00 for $10).
	 * @param string $currency The currency code (e.g., 'USD', 'JPY').
	 * @return int The amount in the smallest currency unit (e.g., cents for USD).
	 */
	private function calculate_stripe_amount( $amount, $currency ) {

		// Stripe's zero-decimal charge currencies that this plugin already special-cased.
		// IDR is two-decimal on Stripe, so it stays on the * 100 path.
		$zero_decimal = array( 'JPY', 'KRW', 'VND', 'CLP' );

		if ( in_array( strtoupper( $currency ), $zero_decimal, true ) ) {
			return (int) round( $amount );
		}

		return (int) round( $amount * 100 );
	}

	/**
	 * Ensure the price exists in Stripe and is up to date, otherwise create a new price.
	 *
	 * @param string $type             The type of the price, e.g., 'paid' or 'subscription'.
	 * @param string $product_id       The Stripe product ID to which the price is associated.
	 * @param string $price_id         The existing Stripe price ID, if any.
	 * @param int    $amount           The amount in the smallest currency unit.
	 * @param string $currency         The currency code (e.g., 'USD', 'JPY').
	 * @param array  $membership_metas The membership metadata which may contain subscription details.
	 * @return string The final price ID.
	 */
	private function ensure_price_in_stripe(
		$type,
		$product_id,
		$price_id,
		$amount,
		$currency,
		$membership_metas
	) {
		$interval = $membership_metas['subscription_duration']
			?? $membership_metas['subscription']['duration']
			?? null;

		$interval_count = (int) (
			$membership_metas['subscription_value']
			?? $membership_metas['subscription']['value']
			?? 1
		);

		// Create price if missing.
		if ( empty( $price_id ) ) {
			return $this->create_price_in_stripe(
				$type,
				$product_id,
				$amount,
				$currency,
				$interval,
				$interval_count
			);
		}

		// Try retrieving existing price.
		$existing_price = null;

		try {
			$existing_price = \Stripe\Price::retrieve( $price_id );
		} catch ( \Stripe\Exception\InvalidRequestException $e ) {
			return $this->create_price_in_stripe(
				$type,
				$product_id,
				$amount,
				$currency,
				$interval,
				$interval_count
			);
		}

		if ( ! $existing_price ) {
			return $this->create_price_in_stripe(
				$type,
				$product_id,
				$amount,
				$currency,
				$interval,
				$interval_count
			);
		}

		// Check if price amount has been updated.
		$needs_new = (
			$existing_price->unit_amount !== $amount
		);

		if ( empty( $existing_price->recurring ) && 'subscription' === $type ) {
			// If price is not recurring but type is subscription, we need to create a new price.
			$needs_new = true;
		} elseif ( ! empty( $existing_price->recurring ) && 'subscription' !== $type ) {
			// If price is recurring but type is not subscription, we need a new price.
			$needs_new = true;
		} elseif ( ! empty( $existing_price->recurring ) && 'subscription' === $type ) {
			// If price is recurring but interval or interval count has been updated, we need to create a new price.
			$needs_new = $needs_new || $existing_price->recurring->interval !== $interval ||
				$existing_price->recurring->interval_count !== $interval_count;
		}

		if ( $needs_new ) {
			return $this->create_price_in_stripe(
				$type,
				$product_id,
				$amount,
				$currency,
				$interval,
				$interval_count
			);
		}

		return $price_id;
	}

	/**
	 * Create a new price in Stripe for the given product with the specified details.
	 *
	 * @param string      $type           The type of the price, e.g., 'paid' or 'subscription'.
	 * @param string      $product_id     The Stripe product ID to which the price will be associated.
	 * @param int         $amount         The amount for the price in the smallest currency unit.
	 * @param string      $currency       The currency code (e.g., 'USD', 'JPY').
	 * @param string|null $interval       The interval for recurring prices (e.g., 'month', 'year').
	 * @param integer     $interval_count The number of intervals between billing cycles.
	 * @return string The ID of the newly created Stripe price.
	 * @throws \Exception Thrown when the request fails.
	 */
	private function create_price_in_stripe(
		$type,
		$product_id,
		$amount,
		$currency,
		$interval = null,
		$interval_count = 1
	) {

		$data = array(
			'unit_amount' => $amount,
			'currency'    => $currency,
			'product'     => $product_id,
		);

		if ( 'subscription' === $type ) {
			if ( 'year' === $interval && $interval_count > 3 ) {
				throw new \Exception(
					__( 'Stripe does not support yearly subscription periods greater than 3 years.', 'user-registration' )
				);
			}
			$data['recurring'] = array(
				'interval'       => $interval,
				'interval_count' => $interval_count,
			);
		}

		$price = \Stripe\Price::create( $data );

		return $price->id;
	}

	/**
	 * Map a Stripe subscription status onto a value the membership status column allows.
	 *
	 * Stripe's own words (trialing, past_due, unpaid) are not in that column. Writing one is
	 * stored as an empty string, and an empty status logs the member out on the next request.
	 * past_due means Stripe is still retrying, so the current local status stays. A blank local
	 * status is not a real one, so that row is repaired to active. A trialing subscription whose
	 * local row is already active (retry and delayed-upgrade paths store it that way) stays active.
	 *
	 * @param string $stripe_status Raw Stripe status.
	 * @param string $local_status  Current local status.
	 * @return string Local status, or an empty string when nothing should be written.
	 */
	private function map_stripe_subscription_status( $stripe_status, $local_status ) {
		$allowed = array( 'active', 'canceled', 'expired', 'trial', 'pending' );

		switch ( $stripe_status ) {
			case 'active':
			case 'canceled':
				return $stripe_status;
			case 'trialing':
				return 'active' === $local_status ? 'active' : 'trial';
			case 'past_due':
				return in_array( $local_status, $allowed, true ) ? $local_status : 'active';
			case 'unpaid':
			case 'incomplete':
				return 'pending';
			case 'incomplete_expired':
				return 'expired';
			default:
				return '';
		}
	}

	/**
	 * Backfill missed subscription update record.
	 *
	 * @param string $last_synced Last synced timestamp to fetch events from.
	 * @return void
	 */
	public function run_missed_subscription_backfill( $last_synced ) {
		$logger = ur_get_logger();
		$logger->info( '[Backfill][Stripe][Status] ---------- STARTED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][Stripe][Status] Starting subscription status sync.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => gmdate( 'Y-m-d H:i:s', $last_synced ),
					'window_end'   => gmdate( 'Y-m-d H:i:s' ),
					'event_types'  => array( 'customer.subscription.updated', 'customer.subscription.deleted' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = \Stripe\Event::all(
			array(
				'types'   => array( 'customer.subscription.updated', 'customer.subscription.deleted' ),
				'created' => array(
					'gte' => $last_synced,
				),
				'limit'   => 100,
			)
		);

		$count_updated      = 0;
		$count_skipped      = 0;
		$seen_subscriptions = array();

		foreach ( $events->autoPagingIterator() as $event ) {
			$subscription    = $event->data->object;
			$subscription_id = isset( $subscription->id ) ? $subscription->id : '';

			if ( empty( $subscription_id ) ) {
				++$count_skipped;
				continue;
			}

			// Stripe lists events newest first. The first snapshot for a subscription is the current one.
			if ( isset( $seen_subscriptions[ $subscription_id ] ) ) {
				continue;
			}
			$seen_subscriptions[ $subscription_id ] = true;

			$membership_subscription = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $subscription_id );

			if ( empty( $membership_subscription ) ) {
				++$count_skipped;
				continue;
			}

			$stripe_status = isset( $subscription->status ) ? (string) $subscription->status : '';
			$local_status  = isset( $membership_subscription['status'] ) ? (string) $membership_subscription['status'] : '';
			$mapped_status = $this->map_stripe_subscription_status( $stripe_status, $local_status );

			if ( '' === $mapped_status ) {
				++$count_skipped;
				$logger->info(
					sprintf( '[Backfill][Stripe][Status] Skipped subscription %s with unmapped Stripe status "%s"', $subscription_id, $stripe_status ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			// Stripe has finished the one period it billed. The membership still runs to the later local expiry.
			if ( 'canceled' === $mapped_status && $this->manual_access_outlasts_stripe( $membership_subscription ) ) {
				++$count_skipped;
				$logger->info(
					sprintf( '[Backfill][Stripe][Status] Left subscription %s active; its expiry is still after the canceled Stripe period', $subscription_id ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			if ( in_array( $stripe_status, array( 'active', 'trialing' ), true ) && 'canceled' === $local_status && ! empty( $subscription->cancel_at_period_end ) ) {
				// Stripe stays active or trialing until the period ends. Do not reopen a membership already marked canceled.
				++$count_skipped;
				continue;
			}

			$update_data = array();

			if ( $mapped_status !== $local_status ) {
				$update_data['status'] = $mapped_status;
			}

			// A live row whose status already matches still needs its period end, or the billing date goes stale when Stripe moves the trial end.
			$refresh_dates      = $mapped_status !== $local_status || in_array( $mapped_status, array( 'active', 'trial' ), true );
			$current_period_end = $this->get_stripe_subscription_period_end( $subscription );
			if ( $refresh_dates && $current_period_end > 0 ) {
				$next_billing_date = gmdate( 'Y-m-d H:i:s', $current_period_end );
				$local_next        = isset( $membership_subscription['next_billing_date'] ) ? (string) $membership_subscription['next_billing_date'] : '';
				$local_expiry      = isset( $membership_subscription['expiry_date'] ) ? (string) $membership_subscription['expiry_date'] : '';
				if ( ( $next_billing_date !== $local_next || $next_billing_date !== $local_expiry ) && $this->should_apply_stripe_period_end( $membership_subscription, $next_billing_date ) ) {
					$update_data['next_billing_date'] = $next_billing_date;
					$update_data['expiry_date']       = $next_billing_date;
				}
			}

			if ( empty( $update_data ) ) {
				continue;
			}

			$this->members_subscription_repository->update(
				$membership_subscription['ID'],
				$update_data
			);

			++$count_updated;

			if ( isset( $update_data['status'] ) ) {
				$logger->info(
					sprintf( '[Backfill][Stripe][Status] Updated subscription ID %d to status "%s"', $membership_subscription['ID'], $mapped_status ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);

				// Only a paid Stripe "active" completes the order; a past_due repair to active has not been paid.
				if ( 'active' === $stripe_status ) {
					$pending_order = $this->orders_repository->get_order_by_subscription( $membership_subscription['ID'] );
					if ( ! empty( $pending_order ) && 'pending' === ( $pending_order['status'] ?? '' ) ) {
						$this->orders_repository->update(
							$pending_order['ID'],
							array( 'status' => 'completed' )
						);
						$logger->info(
							sprintf( '[Backfill][Stripe][Status] Completed pending order %d alongside subscription %d activation.', $pending_order['ID'], $membership_subscription['ID'] ),
							array( 'source' => 'urm-missed-payment-backfill' )
						);
					}
				}
			} else {
				$logger->info(
					sprintf( '[Backfill][Stripe][Status] Refreshed billing dates for subscription ID %d', $membership_subscription['ID'] ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
			}
		}

		$logger->info(
			'[Backfill][Stripe][Status] Done.' . "\n" . wp_json_encode(
				array(
					'event_type' => 'backfill_done',
					'updated'    => $count_updated,
					'skipped'    => $count_skipped,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][Stripe][Status] ---------- ENDED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Whether a missed-payment backfill in this request skipped an invoice it could not resolve or save.
	 *
	 * The scheduler keeps the Stripe payment sync time when this is true, so the window is searched again next run.
	 *
	 * @return bool
	 */
	public function has_backfill_failure() {
		return $this->backfill_failed;
	}

	/**
	 * Backfill missed payments events record.
	 *
	 * @param string $last_synced Last synced timestamp to fetch events from.
	 * @return void
	 */
	public function run_missed_payment_backfill( $last_synced ) {
		$logger = ur_get_logger();
		$logger->info( '[Backfill][Stripe][Payments] ---------- STARTED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][Stripe][Payments] Starting subscription payment backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => gmdate( 'Y-m-d H:i:s', $last_synced ),
					'window_end'   => gmdate( 'Y-m-d H:i:s' ),
					'event_types'  => array( 'invoice.payment_succeeded', 'invoice.paid' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = \Stripe\Event::all(
			array(
				'types'   => array( 'invoice.payment_succeeded', 'invoice.paid' ),
				'created' => array(
					'gte' => $last_synced,
				),
				'limit'   => 100,
			)
		);

		$count_created    = 0;
		$count_linked     = 0;
		$count_completed  = 0;
		$count_activated  = 0;
		$count_skipped    = 0;
		$seen_invoices    = array();
		$activate_pending = function ( array $subscription_row, string $stripe_sub_id, array $invoice_data ) use ( $logger ): bool {
			if ( 'pending' === ( $subscription_row['status'] ?? '' ) ) {
				$update_data    = array( 'status' => 'active' );
				$invoice_period = $this->get_invoice_period( $invoice_data );
				if ( ! empty( $invoice_period['end'] ) ) {
					$next_billing_date = gmdate( 'Y-m-d 00:00:00', $invoice_period['end'] );
					$update_data       = array(
						'start_date'        => gmdate( 'Y-m-d 00:00:00', $invoice_period['start'] ),
						'next_billing_date' => $next_billing_date,
						'expiry_date'       => $next_billing_date,
					) + $update_data;
				}

				$activated = $this->members_subscription_repository->update(
					$subscription_row['ID'],
					$update_data
				);

				if ( false === $activated ) {
					$this->backfill_failed = true;
					$logger->error(
						sprintf( '[Backfill][Stripe][Payments] Could not activate pending subscription %d (%s)', $subscription_row['ID'], $stripe_sub_id ),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
					return false;
				}
			}
			if ( class_exists( MembersService::class ) && ! empty( $subscription_row['user_id'] ) ) {
				( new MembersService() )->maybe_grant_pending_role( absint( $subscription_row['user_id'] ) );
			}
			return true;
		};

		$mark_recovered_payment_email_due = function ( $order_id, array $subscription_row ) {
			if ( empty( $order_id ) || ! is_object( $this->orders_repository ) || ! method_exists( $this->orders_repository, 'mark_stripe_payment_email_due' ) ) {
				return;
			}
			$process         = function_exists( 'urm_get_membership_process' ) ? urm_get_membership_process( $subscription_row['user_id'] ?? 0 ) : array();
			$upgrade_targets = array();
			foreach ( (array) ( is_array( $process ) ? ( $process['upgrade'] ?? array() ) : array() ) as $upgrade_row ) {
				if ( is_array( $upgrade_row ) && isset( $upgrade_row['to'] ) ) {
					$upgrade_targets[] = absint( $upgrade_row['to'] );
				}
			}
			$kind = in_array( absint( $subscription_row['item_id'] ?? 0 ), $upgrade_targets, true ) ? 'upgrade' : 'payment';
			$this->orders_repository->mark_stripe_payment_email_due( $order_id, $kind );
		};

		$send_recovered_payment_email = function ( $order_id, array $subscription_row ) {
			if ( ! method_exists( $this, 'sendEmail' ) || ! property_exists( $this, 'membership_repository' ) || ! is_object( $this->membership_repository ) || empty( $order_id ) ) {
				return;
			}
			$due_kind = ( is_object( $this->orders_repository ) && method_exists( $this->orders_repository, 'get_stripe_payment_email_due' ) )
				? (string) $this->orders_repository->get_stripe_payment_email_due( $order_id )
				: '';
			if ( '' === $due_kind ) {
				return;
			}
			$membership = $this->membership_repository->get_single_membership_by_ID( $subscription_row['item_id'] ?? 0 );
			if ( empty( $membership['meta_value'] ) ) {
				return;
			}
			$membership_metas = wp_unslash( json_decode( $membership['meta_value'], true ) );
			if ( ! is_array( $membership_metas ) ) {
				return;
			}
			$membership_metas['post_title'] = $membership['post_title'] ?? '';
			$stored                         = $this->members_subscription_repository->retrieve( $subscription_row['ID'] ?? 0 );
			$is_upgrade                     = 'upgrade' === $due_kind;
			if ( $is_upgrade ) {
				$this->send_paid_upgrade_email(
					absint( $subscription_row['user_id'] ?? 0 ),
					array(
						'ID'      => $order_id,
						'item_id' => $subscription_row['item_id'] ?? 0,
					),
					is_array( $stored ) ? $stored : array()
				);
			} else {
				$this->sendEmail(
					(int) $order_id,
					is_array( $stored ) ? $stored : array(),
					$membership_metas,
					absint( $subscription_row['user_id'] ?? 0 ),
					array( 'status' => true ),
					false
				);
			}
			if ( is_object( $this->orders_repository ) && method_exists( $this->orders_repository, 'clear_stripe_payment_email_due' ) ) {
				$this->orders_repository->clear_stripe_payment_email_due( $order_id );
			}
		};

		foreach ( $events->autoPagingIterator() as $event ) {
			$invoice_data    = $event->data->object->toArray();
			$subscription_id = $this->extract_stripe_id( $invoice_data['subscription'] ?? $invoice_data['parent']['subscription_details']['subscription'] ?? null );

			// invoice.paid and invoice.payment_succeeded both list the same invoice; handle it once.
			if ( empty( $subscription_id ) || isset( $seen_invoices[ $invoice_data['id'] ] ) ) {
				++$count_skipped;
				continue;
			}

			$seen_invoices[ $invoice_data['id'] ] = true;
			$membership_subscription              = $this->members_subscription_repository->get_subscription_by_subscription_id_meta( $subscription_id );

			if ( ! empty( $membership_subscription ) ) {
				try {
					$payment_intent_id = $this->get_invoice_payment_intent_id( $invoice_data );
				} catch ( \Exception $e ) {
					// Skip only this invoice so the rest of the window is still recovered; the flag keeps the window for the next run.
					$this->backfill_failed = true;
					$logger->error(
						sprintf( '[Backfill][Stripe][Payments] Could not resolve the PaymentIntent of invoice %s: %s', $invoice_data['id'] ?? '', $e->getMessage() ),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
					++$count_skipped;
					continue;
				}

				if ( empty( $payment_intent_id ) ) {
					++$count_skipped;
					continue;
				}

				$backfill_lock_name    = 'urm_stripe_inv_' . md5( (string) $payment_intent_id );
				$release_backfill_lock = static function () {};
				if ( is_object( $this->members_subscription_repository ) && method_exists( $this->members_subscription_repository, 'acquire_lock' ) ) {
					$backfill_lock_result = $this->members_subscription_repository->acquire_lock( $backfill_lock_name );
					if ( false === $backfill_lock_result ) {
						$this->backfill_failed = true;
						$logger->error(
							sprintf( '[Backfill][Stripe][Payments] Timed out waiting for the invoice lock on PaymentIntent %s', $payment_intent_id ),
							array( 'source' => 'urm-missed-payment-backfill' )
						);
						++$count_skipped;
						continue;
					}
					if ( true === $backfill_lock_result ) {
						$release_backfill_lock = function () use ( $backfill_lock_name ) {
							$this->members_subscription_repository->release_lock( $backfill_lock_name );
						};
					}
				}

				try {
					$payment = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );

					if ( empty( $payment ) ) {
						// Registration can save its order before the PaymentIntent is known; link the signup invoice to it instead of duplicating it.
						$unlinked_order = 'subscription_create' === ( $invoice_data['billing_reason'] ?? '' ) ? $this->orders_repository->get_unlinked_order_by_subscription( $membership_subscription['ID'] ) : array();
						if ( ! empty( $unlinked_order ) ) {
							if ( method_exists( $this->orders_repository, 'complete_open_order' ) ) {
								$linked = $this->orders_repository->complete_open_order( $unlinked_order['ID'], $payment_intent_id );
							} else {
								$linked = $this->orders_repository->update(
									$unlinked_order['ID'],
									array(
										'transaction_id' => sanitize_text_field( $payment_intent_id ),
										'status'         => 'completed',
									)
								);
							}

							if ( false === $linked ) {
								$this->backfill_failed = true;
								$logger->error(
									sprintf( '[Backfill][Stripe][Payments] Could not link PaymentIntent %s to order %d', $payment_intent_id, $unlinked_order['ID'] ),
									array( 'source' => 'urm-missed-payment-backfill' )
								);
								++$count_skipped;
								continue;
							}

							// Mark before activation so a later retry can still send if activation fails here.
							if ( ! empty( $linked ) ) {
								$mark_recovered_payment_email_due( $unlinked_order['ID'], $membership_subscription );
							}

							if ( ! $activate_pending( $membership_subscription, $subscription_id, $invoice_data ) ) {
								++$count_skipped;
								continue;
							}

							++$count_linked;
							$logger->info(
								sprintf( '[Backfill][Stripe][Payments] Linked PaymentIntent %s to existing order %d (subscription %s)', $payment_intent_id, $unlinked_order['ID'], $subscription_id ),
								array( 'source' => 'urm-missed-payment-backfill' )
							);
							$send_recovered_payment_email( $unlinked_order['ID'], $membership_subscription );
							continue;
						}

						$payment = $this->orders_repository->get_order_by_transaction_id( $subscription_id );
						if ( ! empty( $payment ) ) {
							$this->orders_repository->delete( $payment['ID'] );
						}

						$subscription   = $this->members_subscription_repository->retrieve( $membership_subscription['ID'] );
						$payment_intent = \Stripe\PaymentIntent::retrieve( $payment_intent_id );
						$paid_amount    = $payment_intent->amount_received / 100; // Convert from cents to dollars.
						$created_at     = gmdate( 'Y-m-d H:i:s', $invoice_data['created'] );

						$order_data = array(
							'orders_data'      => array(
								'user_id'         => absint( $subscription['user_id'] ),
								'item_id'         => $subscription['item_id'],
								'subscription_id' => $subscription['ID'],
								'created_by'      => $subscription['user_id'],
								'transaction_id'  => $payment_intent_id,
								'payment_method'  => 'stripe',
								'total_amount'    => $paid_amount,
								'status'          => 'completed',
								'order_type'      => 'subscription',
								'trial_status'    => 'off',
								'notes'           => 'Backfilled order for missed payment event',
								'created_at'      => $created_at,
							),
							'orders_meta_data' => array(
								array(
									'meta_key'   => 'is_admin_created',
									'meta_value' => false, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The query is left unchanged because rewriting it would change the SQL.
								),
							),
						);
						if ( empty( $this->orders_repository->create( $order_data ) ) ) {
							$this->backfill_failed = true;
							$logger->error(
								sprintf( '[Backfill][Stripe][Payments] Could not save the order for PaymentIntent %s (subscription %s)', $payment_intent_id, $subscription_id ),
								array( 'source' => 'urm-missed-payment-backfill' )
							);
							++$count_skipped;
							continue;
						}

						if ( ! $activate_pending( $membership_subscription, $subscription_id, $invoice_data ) ) {
							++$count_skipped;
							continue;
						}

						++$count_created;
						$logger->info(
							sprintf( '[Backfill][Stripe][Payments] Created missing order for PaymentIntent %s (subscription %s)', $payment_intent_id, $subscription_id ),
							array( 'source' => 'urm-missed-payment-backfill' )
						);
					} elseif ( in_array( $payment['status'] ?? '', array( 'pending', 'failed' ), true ) ) {
						if ( method_exists( $this->orders_repository, 'complete_open_order' ) ) {
							$completed = $this->orders_repository->complete_open_order( $payment['ID'], null );
						} else {
							$completed = $this->orders_repository->update(
								$payment['ID'],
								array( 'status' => 'completed' )
							);
						}

						if ( false === $completed ) {
							$this->backfill_failed = true;
							$logger->error(
								sprintf( '[Backfill][Stripe][Payments] Could not complete order %d for PaymentIntent %s', $payment['ID'], $payment_intent_id ),
								array( 'source' => 'urm-missed-payment-backfill' )
							);
							++$count_skipped;
							continue;
						}

						if ( ! empty( $completed ) ) {
							$mark_recovered_payment_email_due( $payment['ID'], $membership_subscription );
						}

						if ( ! $activate_pending( $membership_subscription, $subscription_id, $invoice_data ) ) {
							++$count_skipped;
							continue;
						}

						++$count_completed;
						$logger->info(
							sprintf( '[Backfill][Stripe][Payments] Completed pending order %d for PaymentIntent %s (subscription %s)', $payment['ID'], $payment_intent_id, $subscription_id ),
							array( 'source' => 'urm-missed-payment-backfill' )
						);
						$send_recovered_payment_email( $payment['ID'], $membership_subscription );
					} elseif ( 'pending' === ( $membership_subscription['status'] ?? '' ) ) {
						if ( ! $activate_pending( $membership_subscription, $subscription_id, $invoice_data ) ) {
							++$count_skipped;
							continue;
						}

						++$count_activated;
						$logger->info(
							sprintf( '[Backfill][Stripe][Payments] Activated pending subscription %d for already-completed PaymentIntent %s (subscription %s)', $membership_subscription['ID'], $payment_intent_id, $subscription_id ),
							array( 'source' => 'urm-missed-payment-backfill' )
						);
						// An earlier claim may have marked the email due and then failed before sending.
						$send_recovered_payment_email( $payment['ID'] ?? 0, $membership_subscription );
					} else {
						$send_recovered_payment_email( $payment['ID'] ?? 0, $membership_subscription );
						++$count_skipped;
					}
				} finally {
					$release_backfill_lock();
				}
			} else {
				++$count_skipped;
			}
		}

		$logger->info(
			'[Backfill][Stripe][Payments] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'              => 'backfill_done',
					'orders_created'          => $count_created,
					'orders_linked'           => $count_linked,
					'orders_completed'        => $count_completed,
					'subscriptions_activated' => $count_activated,
					'skipped'                 => $count_skipped,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][Stripe][Payments] ---------- ENDED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill missed one-time (paid type) Stripe payment records.
	 *
	 * Finds payment_intent.succeeded events that have no associated subscription
	 * (i.e. one-time payments) and activates any local orders/subscriptions that
	 * are still pending for the matching PaymentIntent ID.
	 *
	 * @param int $last_synced Unix timestamp — fetch events created on or after this time.
	 * @return void
	 */
	public function run_missed_onetime_payment_backfill( $last_synced ) {
		$logger = ur_get_logger();
		$logger->info( '[Backfill][Stripe][OneTime] ---------- STARTED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][Stripe][OneTime] Starting one-time payment backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => gmdate( 'Y-m-d H:i:s', $last_synced ),
					'window_end'   => gmdate( 'Y-m-d H:i:s' ),
					'event_types'  => array( 'payment_intent.succeeded' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = \Stripe\Event::all(
			array(
				'types'   => array( 'payment_intent.succeeded' ),
				'created' => array(
					'gte' => $last_synced,
				),
				'limit'   => 100,
			)
		);

		$total_found   = 0;
		$total_updated = 0;

		foreach ( $events->autoPagingIterator() as $event ) {
			$payment_intent = $event->data->object;

			// Skip subscription invoices — those are handled by run_missed_payment_backfill.
			if ( ! empty( $payment_intent->invoice ) ) {
				continue;
			}

			$payment_intent_id = $payment_intent->id ?? null;
			if ( empty( $payment_intent_id ) ) {
				continue;
			}

			++$total_found;

			$order = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );
			if ( empty( $order ) ) {
				$logger->info(
					sprintf( '[Backfill][Stripe][OneTime] No local order found for PaymentIntent %s — skipping.', $payment_intent_id ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			if ( 'pending' !== $order['status'] ) {
				$logger->info(
					sprintf( '[Backfill][Stripe][OneTime] Order %d for PaymentIntent %s already has status "%s" — skipping.', $order['ID'], $payment_intent_id, $order['status'] ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			if ( $this->is_amount_checked_order( $order ) && ! $this->is_payment_intent_covering_order( $payment_intent, $order ) ) {
				$logger->warning(
					sprintf( '[Backfill][Stripe][OneTime] PaymentIntent %s paid less than order %d or in another currency — leaving it pending.', $payment_intent_id, $order['ID'] ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			// Mark the order as completed.
			$this->orders_repository->update(
				$order['ID'],
				array( 'status' => 'completed' )
			);

			// Activate the linked subscription.
			if ( ! empty( $order['subscription_id'] ) ) {
				$membership_subscription = $this->members_subscription_repository->retrieve( $order['subscription_id'] );
				if ( ! empty( $membership_subscription ) && 'pending' === $membership_subscription['status'] ) {
					$this->members_subscription_repository->update(
						$membership_subscription['ID'],
						array(
							'status'     => 'active',
							'start_date' => gmdate( 'Y-m-d 00:00:00' ),
						)
					);
					$logger->info(
						sprintf( '[Backfill][Stripe][OneTime] Activated subscription %d for order %d (PaymentIntent %s)', $membership_subscription['ID'], $order['ID'], $payment_intent_id ),
						array( 'source' => 'urm-missed-payment-backfill' )
					);
				}
			}

			++$total_updated;
			$logger->info(
				sprintf( '[Backfill][Stripe][OneTime] Completed order %d for PaymentIntent %s', $order['ID'], $payment_intent_id ),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		$logger->info(
			sprintf( '[Backfill][Stripe][OneTime] Total found: %d, Total updated: %d', $total_found, $total_updated ),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][Stripe][OneTime] ---------- ENDED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill refunded orders missed by webhooks.
	 *
	 * Fetches charge.refunded events from Stripe within the backfill window and
	 * marks matching local orders as refunded.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @return void
	 */
	public function run_missed_refund_backfill( $last_synced ) {
		$logger = ur_get_logger();
		$logger->info( '[Backfill][Stripe][Refunds] ---------- STARTED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][Stripe][Refunds] Starting refund backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => gmdate( 'Y-m-d H:i:s', $last_synced ),
					'window_end'   => gmdate( 'Y-m-d H:i:s' ),
					'event_types'  => array( 'charge.refunded' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = \Stripe\Event::all(
			array(
				'types'   => array( 'charge.refunded' ),
				'created' => array( 'gte' => $last_synced ),
				'limit'   => 100,
			)
		);

		$total_found   = 0;
		$total_updated = 0;

		foreach ( $events->autoPagingIterator() as $event ) {
			$charge            = $event->data->object;
			$payment_intent_id = $charge->payment_intent ?? null;

			if ( empty( $payment_intent_id ) ) {
				continue;
			}

			++$total_found;

			$order = $this->orders_repository->get_order_by_transaction_id( $payment_intent_id );
			if ( empty( $order ) ) {
				$logger->info(
					sprintf( '[Backfill][Stripe][Refunds] No local order for PaymentIntent %s — skipping.', $payment_intent_id ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			$is_fully_refunded = ! empty( $charge->refunded );

			// A partial refund may already have marked the order refunded, so the final full refund must still revoke access, but a fully handled order is a no-op on later runs.
			$is_already_handled = 'refunded' === $order['status'] && ( ! $is_fully_refunded || $this->is_refund_subscription_canceled( $order, $charge ) );
			if ( $is_already_handled ) {
				$logger->info(
					sprintf( '[Backfill][Stripe][Refunds] Order %d already refunded — skipping.', $order['ID'] ),
					array( 'source' => 'urm-missed-payment-backfill' )
				);
				continue;
			}

			$subscription_canceled = $this->apply_refund_to_order_and_subscription( $order, $is_fully_refunded, $charge );
			++$total_updated;

			if ( $subscription_canceled ) {
				$backfill_note = '; membership subscription canceled';
			} elseif ( $is_fully_refunded ) {
				$backfill_note = '; subscription unchanged (order does not belong to current subscription)';
			} else {
				$backfill_note = '; partial refund — subscription unchanged';
			}

			$logger->info(
				sprintf(
					'[Backfill][Stripe][Refunds] Marked order %d as refunded (PaymentIntent %s)%s',
					$order['ID'],
					$payment_intent_id,
					$backfill_note
				),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		$logger->info(
			'[Backfill][Stripe][Refunds] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'    => 'backfill_done',
					'total_found'   => $total_found,
					'total_updated' => $total_updated,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][Stripe][Refunds] ---------- ENDED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Backfill dispute events missed by webhooks.
	 *
	 * Fetches charge.dispute.created / charge.dispute.closed within the window
	 * and applies the same handlers used by live webhooks.
	 *
	 * @param int $last_synced Unix timestamp of the previous sync.
	 * @return void
	 */
	public function run_missed_dispute_backfill( $last_synced ) {
		$logger = ur_get_logger();
		$logger->info( '[Backfill][Stripe][Disputes] ---------- STARTED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
		$logger->info(
			'[Backfill][Stripe][Disputes] Starting dispute backfill.' . "\n" . wp_json_encode(
				array(
					'event_type'   => 'backfill_start',
					'window_start' => gmdate( 'Y-m-d H:i:s', $last_synced ),
					'window_end'   => gmdate( 'Y-m-d H:i:s' ),
					'event_types'  => array( 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed' ),
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);

		$events = \Stripe\Event::all(
			array(
				'types'   => array( 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed' ),
				'created' => array( 'gte' => $last_synced ),
				'limit'   => 100,
			)
		);

		// Stripe returns newest-first; process oldest-first so created runs before closed.
		$ordered_events = array();
		foreach ( $events->autoPagingIterator() as $event ) {
			$ordered_events[] = json_decode( wp_json_encode( $event ), true );
		}
		usort(
			$ordered_events,
			static function ( $a, $b ) {
				return (int) ( $a['created'] ?? 0 ) <=> (int) ( $b['created'] ?? 0 );
			}
		);

		$total_found   = count( $ordered_events );
		$total_handled = 0;

		foreach ( $ordered_events as $event_array ) {
			if ( empty( $event_array['type'] ) ) {
				continue;
			}

			if ( 'charge.dispute.created' === $event_array['type'] ) {
				$this->handle_dispute_created( $event_array );
				++$total_handled;
			} elseif ( 'charge.dispute.updated' === $event_array['type'] ) {
				$this->handle_dispute_updated( $event_array );
				++$total_handled;
			} elseif ( 'charge.dispute.closed' === $event_array['type'] ) {
				$this->handle_dispute_closed( $event_array );
				++$total_handled;
			}

			$logger->info(
				sprintf( '[Backfill][Stripe][Disputes] Processed %s (%s).', $event_array['id'] ?? '', $event_array['type'] ),
				array( 'source' => 'urm-missed-payment-backfill' )
			);
		}

		$logger->info(
			'[Backfill][Stripe][Disputes] Done.' . "\n" . wp_json_encode(
				array(
					'event_type'    => 'backfill_done',
					'total_found'   => $total_found,
					'total_handled' => $total_handled,
				),
				JSON_PRETTY_PRINT
			),
			array( 'source' => 'urm-missed-payment-backfill' )
		);
		$logger->info( '[Backfill][Stripe][Disputes] ---------- ENDED ----------', array( 'source' => 'urm-missed-payment-backfill' ) );
	}

	/**
	 * Returns an existing Stripe Tax Rate ID for the given percentage, creating one if needed.
	 * IDs are cached per mode (test/live) in WordPress options to avoid duplicate Tax Rates in Stripe.
	 *
	 * @param mixed $percentage Percentage.
	 */
	private function get_or_create_stripe_tax_rate( $percentage ) {
		$mode        = self::get_stripe_settings()['mode'] ?? 'test';
		$option_key  = 'urm_stripe_tax_rate_' . $mode . '_' . str_replace( '.', '_', (string) $percentage );
		$tax_rate_id = get_option( $option_key );

		if ( ! empty( $tax_rate_id ) ) {
			return $tax_rate_id;
		}

		try {
			$tax_rate = \Stripe\TaxRate::create(
				array(
					'display_name' => 'Tax',
					'percentage'   => $percentage,
					'inclusive'    => false,
				)
			);
			update_option( $option_key, $tax_rate->id );
			return $tax_rate->id;
		} catch ( \Exception $e ) {
			PaymentGatewayLogging::log_error(
				'stripe',
				'Failed to create Stripe Tax Rate',
				array(
					'error_code'    => 'TAX_RATE_CREATE_FAILED',
					'percentage'    => $percentage,
					'error_message' => $e->getMessage(),
				)
			);
			return '';
		}
	}
}
