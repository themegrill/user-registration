<?php
/**
 * ThemeGrill AI Cloud gateway client.
 *
 * @package UserRegistration\AI
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Gateway class.
 */
class UR_AI_Gateway {

	const PRODUCT         = 'user-registration';
	const OPTION          = 'user_registration_ai_credentials';
	const VERIFY_PREFIX   = 'user_registration_ai_verify_';
	const DEFAULT_GATEWAY = 'https://ai.themegrill.com';

	/**
	 * Hook into WordPress.
	 *
	 * @since 5.3.5
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register the route the gateway calls to confirm this site owns its domain.
	 *
	 * @since 5.3.5
	 */
	public static function register_routes() {
		register_rest_route(
			'user-registration/v1',
			'/gateway-verify',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'verify_token' ),
				'permission_callback' => '__return_true', // The gateway has no login. The one-time token is the proof.
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Confirm a one-time token this site issued, then delete it.
	 *
	 * @since 5.3.5
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function verify_token( $request ) {
		$key   = self::VERIFY_PREFIX . $request->get_param( 'token' );
		$valid = '' !== $request->get_param( 'token' ) && false !== get_transient( $key );

		if ( $valid ) {
			delete_transient( $key );
		}

		return rest_ensure_response( array( 'valid' => $valid ) );
	}

	/**
	 * Ask the gateway for a registration form.
	 *
	 * Registers the site on first use, and once more when the gateway rejects the stored token.
	 *
	 * @since 5.3.5
	 *
	 * @param string $prompt  What the admin wants the form to collect.
	 * @param string $change  A change to make to the current form, empty for a new form.
	 * @param array  $current The form the change applies to.
	 * @param array  $history The admin's earlier requests, oldest first.
	 * @return array|WP_Error Gateway response with the form and the site's usage.
	 */
	public static function generate( $prompt, $change = '', $current = array(), $history = array() ) {
		$token = self::get_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = self::generate_request( $prompt, $token, $change, $current, $history );

		if ( 401 === $response['code'] ) {
			delete_option( self::OPTION );

			$token = self::get_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$response = self::generate_request( $prompt, $token, $change, $current, $history );
		}

		if ( is_wp_error( $response['data'] ) ) {
			return $response['data'];
		}

		if ( 200 !== $response['code'] || empty( $response['data']['form'] ) ) {
			return new WP_Error( 'ur_ai_gateway_error', self::error_message( $response ) );
		}

		return $response['data'];
	}

	/**
	 * Ask the gateway for the choices of one field.
	 *
	 * @since 5.3.5
	 *
	 * @param string   $prompt   What the choices should be.
	 * @param string   $label    Label of the field.
	 * @param string[] $existing Choices the field has now.
	 * @return array|WP_Error Gateway response with the choices and the site's usage.
	 */
	public static function choices( $prompt, $label = '', $existing = array() ) {
		$token = self::get_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$body     = array(
			'prompt'   => $prompt,
			'label'    => $label,
			'existing' => $existing,
			'product'  => self::PRODUCT,
		);
		$response = self::request( '/ai/v1/choices', $body, $token );

		if ( 401 === $response['code'] ) {
			delete_option( self::OPTION );

			$token = self::get_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$response = self::request( '/ai/v1/choices', $body, $token );
		}

		if ( is_wp_error( $response['data'] ) ) {
			return $response['data'];
		}

		if ( 200 !== $response['code'] || empty( $response['data']['choices'] ) ) {
			return new WP_Error( 'ur_ai_gateway_error', self::error_message( $response, __( 'The AI service could not write the choices. Please try again.', 'user-registration' ) ) );
		}

		return $response['data'];
	}

	/**
	 * Get the stored site token, registering the site when there is none.
	 *
	 * @since 5.3.5
	 *
	 * @return string|WP_Error
	 */
	private static function get_token() {
		$credentials = get_option( self::OPTION, array() );

		if ( ! empty( $credentials['site_token'] ) ) {
			return $credentials['site_token'];
		}

		$verify_token = wp_generate_password( 32, false );

		set_transient( self::VERIFY_PREFIX . $verify_token, 1, 5 * MINUTE_IN_SECONDS );

		$response = self::request(
			'/ai/v1/register',
			array(
				'domain'       => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'product'      => self::PRODUCT,
				'wp_version'   => get_bloginfo( 'version' ),
				'verify_token' => $verify_token,
			)
		);

		if ( is_wp_error( $response['data'] ) ) {
			return $response['data'];
		}

		if ( 200 !== $response['code'] || empty( $response['data']['site_token'] ) ) {
			return new WP_Error( 'ur_ai_gateway_register', self::error_message( $response ) );
		}

		update_option( self::OPTION, array( 'site_token' => $response['data']['site_token'] ), false );

		return $response['data']['site_token'];
	}

	/**
	 * Send one generate request.
	 *
	 * @since 5.3.5
	 *
	 * @param string $prompt  Prompt.
	 * @param string $token   Site token.
	 * @param string $change  A change to make to the current form, empty for a new form.
	 * @param array  $current The form the change applies to.
	 * @param array  $history The admin's earlier requests, oldest first.
	 * @return array HTTP status code and decoded body, or a WP_Error in place of the body.
	 */
	private static function generate_request( $prompt, $token, $change = '', $current = array(), $history = array() ) {
		$labels = ur_get_registered_form_fields_with_default_labels();
		$types  = array();

		$available = ur_get_registered_form_fields();

		if ( function_exists( 'ur_check_module_activation' ) && ur_check_module_activation( 'membership' ) ) {
			$available[] = 'membership';
		}

		if ( UR_AI_Addons::can_enable() ) {
			$available = array_merge( $available, UR_AI_Addons::inactive_types() );
		}

		foreach ( $available as $type ) {
			$types[ $type ] = isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
		}

		$settings                     = UR_AI_Settings::catalog( array_keys( $types ) );
		$settings['email_tools']      = UR_AI_Email_Tools::catalog();
		$settings['membership_plans'] = UR_AI_Memberships::options();
		$settings['content_access']   = UR_AI_Content_Access::catalog();

		if ( '' !== $change ) {
			return self::request(
				'/ai/v1/update',
				array(
					'prompt'        => $prompt,
					'refine_prompt' => $change,
					'current_form'  => $current,
					'history'       => $history,
					'product'       => self::PRODUCT,
					'field_types'   => $types,
					'settings'      => $settings,
				),
				$token
			);
		}

		return self::request(
			'/ai/v1/generate',
			array(
				'prompt'      => $prompt,
				'product'     => self::PRODUCT,
				'field_types' => $types,
				'settings'    => $settings,
			),
			$token
		);
	}

	/**
	 * Post JSON to the gateway.
	 *
	 * @since 5.3.5
	 *
	 * @param string $path  Gateway path.
	 * @param array  $body  Request body.
	 * @param string $token Site token. Empty for registration.
	 * @return array HTTP status code and decoded body, or a WP_Error in place of the body.
	 */
	private static function request( $path, $body, $token = '' ) {
		/**
		 * Filters the ThemeGrill AI Cloud gateway address.
		 *
		 * @since 5.3.5
		 *
		 * @param string $url Gateway address without a trailing slash.
		 */
		$base    = apply_filters(
			'user_registration_ai_gateway_url',
			untrailingslashit( defined( 'TG_AI_GATEWAY_URL' ) ? TG_AI_GATEWAY_URL : self::DEFAULT_GATEWAY )
		);
		$headers = array( 'Content-Type' => 'application/json' );

		if ( '' !== $token ) {
			$headers['X-TG-Token'] = $token;

			// The licence tells the gateway which plan the site is on, and so how many requests it gets a day.
			$license_key = get_option( 'user-registration_license_key' );

			if ( $license_key && is_string( $license_key ) ) {
				$body['license_key'] = $license_key;
			}
		}

		$response = wp_remote_post(
			$base . $path,
			array(
				'timeout' => 100,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'code' => 0,
				'data' => new WP_Error( 'ur_ai_gateway_unreachable', __( 'The AI service could not be reached. Please try again later.', 'user-registration' ) ),
			);
		}

		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'data' => json_decode( wp_remote_retrieve_body( $response ), true ),
		);
	}

	/**
	 * Pick the message to show the admin for a failed gateway response.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $response HTTP status code and decoded body.
	 * @param string $fallback Message when the gateway gave none.
	 * @return string
	 */
	private static function error_message( $response, $fallback = '' ) {
		$detail = is_array( $response['data'] ) && isset( $response['data']['detail'] ) ? $response['data']['detail'] : '';

		if ( is_array( $detail ) && isset( $detail['message'] ) ) {
			$detail = $detail['message'];
		}

		if ( 429 === $response['code'] && ! is_string( $detail ) ) {
			return __( 'The daily limit for AI generation is reached. Please try again tomorrow.', 'user-registration' );
		}

		if ( is_string( $detail ) && '' !== $detail ) {
			return $detail;
		}

		return '' !== $fallback ? $fallback : __( 'The AI service could not create a form. Please try again.', 'user-registration' );
	}
}
