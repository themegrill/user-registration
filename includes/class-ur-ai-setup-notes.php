<?php
/**
 * Setup notes shown next to an AI generated form preview.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Setup_Notes Class.
 */
class UR_AI_Setup_Notes {

	const DOCS_URL = 'https://docs.wpuserregistration.com/';

	/**
	 * Where to get more fields: the addons page on Pro, the upgrade page otherwise.
	 *
	 * The upgrade page is the same one the template screen links to.
	 *
	 * @since 5.3.5
	 *
	 * @return string
	 */
	public static function get_pro_url() {
		if ( defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE ) {
			return admin_url( 'admin.php?page=user-registration-addons' );
		}

		return apply_filters(
			'user_registration_upgrade_url',
			ur_utm_url(
				'https://wpuserregistration.com/upgrade/',
				array(
					'source'  => 'ai-form-generation',
					'medium'  => 'link',
					'content' => 'pro-field-notice',
				)
			)
		);
	}

	/**
	 * Whether Pro is installed but has no active license.
	 *
	 * @since 5.3.5
	 *
	 * @return bool
	 */
	public static function license_missing() {
		return defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE && ! ( function_exists( 'ur_get_license_plan' ) && ur_get_license_plan() );
	}

	/**
	 * Where a notice about a Pro feature should send the admin.
	 *
	 * @since 5.3.5
	 *
	 * @return array Link url and label.
	 */
	public static function get_pro_link() {
		if ( self::license_missing() ) {
			return array(
				'url'   => admin_url( 'admin.php?page=user-registration-settings&tab=license' ),
				'label' => __( 'Activate license', 'user-registration' ),
			);
		}

		return array(
			'url'   => self::get_pro_url(),
			'label' => defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE ? __( 'Open addons', 'user-registration' ) : __( 'See Pro', 'user-registration' ),
		);
	}

	/**
	 * Needs the AI may report.
	 *
	 * @since 5.3.5
	 *
	 * @return string[]
	 */
	public static function allowed_types() {
		return array( 'membership', 'payment', 'captcha', 'email_marketing', 'condition_trigger', 'conditional_logic', 'content_restriction', 'addon_failed', 'other' );
	}

	/**
	 * Tell the admin whether people can pay when they join a membership on this form.
	 *
	 * @since 5.3.5
	 *
	 * @return array[] One note when no payment gateway is set up, otherwise none.
	 */
	public static function payment_gateway_notes() {
		if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) || ! function_exists( 'urm_get_all_active_payment_gateways' ) ) {
			return array();
		}

		if ( urm_get_all_active_payment_gateways( 'paid' ) ) {
			return array();
		}

		return array(
			array(
				'title'   => __( 'No payment gateway is set up', 'user-registration' ),
				'message' => __( 'This site has not set up any payment gateway yet, so people cannot pay for a paid plan while they register. Set one up in the payment settings.', 'user-registration' ),
				'url'     => admin_url( 'admin.php?page=user-registration-settings&tab=payment' ),
				'label'   => __( 'Open payment settings', 'user-registration' ),
				'docs'    => self::DOCS_URL,
			),
		);
	}

	/**
	 * A line for the chat answer that lists the payments people can use at registration. Empty when none are set up.
	 *
	 * @since 5.3.5
	 *
	 * @return string
	 */
	public static function payment_gateway_summary() {
		if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) || ! function_exists( 'urm_get_all_active_payment_gateways' ) ) {
			return '';
		}

		$gateways = array_values( urm_get_all_active_payment_gateways( 'paid' ) );

		/* translators: %s: payment gateways that are set up, for example Stripe, PayPal. */
		return $gateways ? sprintf( __( 'These payments will be available to pay during registration: %s.', 'user-registration' ), implode( ', ', $gateways ) ) : '';
	}

	/**
	 * Keep only known needs with plain text details.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $needs Needs from the gateway.
	 * @return array
	 */
	public static function clean_needs( $needs ) {
		$clean = array();

		if ( ! is_array( $needs ) ) {
			return $clean;
		}

		foreach ( $needs as $need ) {
			if ( ! is_array( $need ) || empty( $need['type'] ) || ! in_array( $need['type'], self::allowed_types(), true ) ) {
				continue;
			}

			$clean[] = array(
				'type'   => $need['type'],
				'detail' => isset( $need['detail'] ) && is_string( $need['detail'] ) ? sanitize_text_field( $need['detail'] ) : '',
			);
		}

		return array_slice( $clean, 0, 6 );
	}

	/**
	 * Build the notes that tell the admin what to finish and where.
	 *
	 * @since 5.3.5
	 *
	 * @param array $needs Clean needs.
	 * @return array Notes with title, message, url, label and docs.
	 */
	public static function build( $needs ) {
		$notes = array();
		$pro   = defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE;
		$link  = self::get_pro_link();
		$get   = $link['url'];

		foreach ( $needs as $need ) {
			$detail = $need['detail'];

			switch ( $need['type'] ) {
				case 'membership':
					$note = self::membership_note();

					if ( $note ) {
						$notes[] = $note;
					}
					break;
				case 'addon_failed':
					$notes[] = array(
						'title'   => __( 'An addon could not be turned on', 'user-registration' ),
						'message' => $detail,
						'url'     => admin_url( 'admin.php?page=user-registration-dashboard#features' ),
						'label'   => __( 'Open features', 'user-registration' ),
						'docs'    => self::DOCS_URL,
					);
					break;
				case 'content_restriction':
					$notes[] = array(
						'title'   => __( 'Turn on Content Restriction', 'user-registration' ),
						'message' => __( 'Giving a membership access to content needs the Content Restriction module and the Membership module, and one of them is off on this site. Turn them on in Features, then ask for the access again.', 'user-registration' ),
						'url'     => admin_url( 'admin.php?page=user-registration-dashboard#features' ),
						'label'   => __( 'Open features', 'user-registration' ),
						'docs'    => self::DOCS_URL,
					);
					break;
				case 'payment':
					$notes[] = array(
						'title'   => __( 'Add your payment keys', 'user-registration' ),
						'message' => $pro
							? __( 'Add the payment field to this form in the builder. Then enter your payment keys in the payment settings so people can pay.', 'user-registration' )
							: __( 'Taking payments needs Pro. After you upgrade, add the payment field in the builder and enter your payment keys in the payment settings.', 'user-registration' ),
						'url'     => $pro && ! self::license_missing() ? admin_url( 'admin.php?page=user-registration-settings&tab=payment' ) : $get,
						'label'   => $pro && ! self::license_missing() ? __( 'Open payment settings', 'user-registration' ) : $link['label'],
						'docs'    => self::DOCS_URL,
					);
					break;
				case 'conditional_logic':
					if ( ! function_exists( 'URCL' ) ) {
						$notes[] = array(
							'title'   => __( 'Conditional logic needs Pro', 'user-registration' ),
							'message' => self::license_missing()
								? __( 'Showing or hiding fields based on answers was not added because this site has no active license. Activate your license, turn on the Conditional Logic addon, then ask for it again.', 'user-registration' )
								: ( $pro
								? __( 'Showing or hiding fields based on answers was not added. Install and turn on the Conditional Logic addon, then ask for it again.', 'user-registration' )
								: __( 'Showing or hiding fields based on answers was not added. It is a Pro feature. Upgrade to Pro and turn on the Conditional Logic addon, then ask for it again.', 'user-registration' ) ),
							'url'     => $get,
							'label'   => $link['label'],
							'docs'    => self::DOCS_URL,
						);
					}
					break;
				case 'condition_trigger':
					$notes[] = array(
						'title'   => __( 'A condition could not use that field', 'user-registration' ),
						'message' => sprintf(
							/* translators: %s: field labels. */
							__( 'Showing or hiding fields based on %s was not added. Conditional Logic cannot read an answer from headings, HTML blocks or rich text boxes. Base the condition on a text, text area, choice or other input field instead.', 'user-registration' ),
							'' !== $detail ? $detail : __( 'that field', 'user-registration' )
						),
						'url'     => self::DOCS_URL,
						'label'   => __( 'Open documentation', 'user-registration' ),
						'docs'    => '',
					);
					break;
				case 'captcha':
					$notes[] = array(
						'title'   => __( 'Turn on spam protection', 'user-registration' ),
						'message' => __( 'Choose a captcha and add its keys in the security settings. Then switch it on for this form.', 'user-registration' ),
						'url'     => admin_url( 'admin.php?page=user-registration-settings&tab=registration_login&section=captcha' ),
						'label'   => __( 'Open captcha settings', 'user-registration' ),
						'docs'    => 'https://docs.wpuserregistration.com/docs/how-to-integrate-google-recaptcha/',
					);
					break;
				case 'email_marketing':
					$tool    = '' !== $detail ? $detail : __( 'your email marketing tool', 'user-registration' );
					$notes[] = array(
						'title'   => sprintf(
							/* translators: %s: email marketing tool name. */
							__( 'Connect %s', 'user-registration' ),
							$tool
						),
						'message' => __( 'The form has a newsletter checkbox. Install and connect the email marketing addon, then switch it on in the form settings so people who tick it are added to your list.', 'user-registration' ),
						'url'     => $get,
						'label'   => $link['label'],
						'docs'    => self::DOCS_URL,
					);
					break;
				default:
					$notes[] = array(
						'title'   => '' !== $detail ? $detail : __( 'Something to finish by hand', 'user-registration' ),
						'message' => __( 'The AI cannot build this for you. The documentation shows how to set it up.', 'user-registration' ),
						'url'     => self::DOCS_URL,
						'label'   => __( 'Open documentation', 'user-registration' ),
						'docs'    => '',
					);
			}
		}

		return $notes;
	}

	/**
	 * Note for a form that signs people up to a membership.
	 *
	 * @since 5.3.5
	 *
	 * @return array|null Null when the site already has plans.
	 */
	private static function membership_note() {
		$docs = self::DOCS_URL;

		if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) ) {
			return array(
				'title'   => __( 'Turn on Membership', 'user-registration' ),
				'message' => __( 'Membership is not switched on for this site, so the membership field could not be added. Turn it on, create your plans, then add the membership field to this form.', 'user-registration' ),
				'url'     => admin_url( 'admin.php?page=user-registration-dashboard#features' ),
				'label'   => __( 'Open features', 'user-registration' ),
				'docs'    => $docs,
			);
		}

		$plans = get_posts(
			array(
				'post_type'      => 'ur_membership',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $plans ) ) {
			return array(
				'title'   => __( 'Create a membership plan', 'user-registration' ),
				'message' => __( 'The form has a membership field, but this site has no membership plans yet. Create a plan so people can choose it.', 'user-registration' ),
				'url'     => admin_url( 'admin.php?page=user-registration-membership&action=add_new_membership' ),
				'label'   => __( 'Create a plan', 'user-registration' ),
				'docs'    => $docs,
			);
		}

		return null;
	}
}
