<?php
/**
 * Helpers every ability area shares: paging, date ranges, the Membership and Pro locks and the missing-record error.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Helpers every ability area shares: paging, date ranges, the Membership and Pro locks and the missing-record error. */
class UR_Abilities_Common {
	/**
	 * Initialize a page response.
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	
	public static function page( $input ) {
		return array(
			'items'    => array(),
			'page'     => isset( $input['page'] ) ? absint( $input['page'] ) : 1,
			'per_page' => isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 20,
			'has_more' => false,
		);
	}

	/**
	 * Run a save with the HTML filter of post content turned off, then turn it back on.
	 *
	 * Forms and content rules are stored as JSON in the post content. For a user without the unfiltered_html right, such as the
	 * AI user, WordPress rewrites the quotes inside any HTML in that JSON and breaks it, for example a Terms label with a link.
	 * What the AI sends is cleaned before it is saved, so the filter is left off for this one save only.
	 *
	 * @since 5.3.4
	 *
	 * @param callable $callback What saves the post.
	 * @return mixed What the callback returns.
	 */
	
	public static function save_without_html_filter( $callback ) {
		$filtered = function_exists( 'kses_remove_filters' ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );

		if ( $filtered ) {
			kses_remove_filters();
		}

		try {
			return call_user_func( $callback );
		} finally {
			if ( $filtered ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Check optional Y-m-d dates are real and in ascending order.
	 *
	 * @param array  $input    Validated input.
	 * @param string $from_key Start date key.
	 * @param string $to_key   End date key.
	 * @return WP_Error|null
	 */
	
	public static function date_range_error( $input, $from_key, $to_key ) {
		$dates = array();
		foreach ( array( $from_key, $to_key ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $input[ $key ] );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $input[ $key ] ) {
				return UR_Abilities_Error::invalid( 'ur_abilities_date_range', __( 'Use valid dates with the start date on or before the end date.', 'user-registration' ) );
			}
			$dates[] = $input[ $key ];
		}
		if ( 2 === count( $dates ) && $dates[0] > $dates[1] ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_date_range', __( 'Use valid dates with the start date on or before the end date.', 'user-registration' ) );
		}
		return null;
	}

	/**
	 * Whether the membership module and its repositories are loaded.
	 *
	 * @return bool
	 */
	
	public static function membership_ready() {
		return ur_check_module_activation( 'membership' ) && class_exists( '\WPEverest\URMembership\Admin\Repositories\MembersRepository' );
	}

	/**
	 * Return a uniform error when membership is turned off.
	 *
	 * @return WP_Error
	 */
	
	public static function membership_unavailable() {
		return UR_Abilities_Error::forbidden( 'ur_abilities_membership_disabled', __( 'Membership is not enabled on this site.', 'user-registration' ) );
	}

	/**
	 * Return the same lock the plan editor shows for a Pro-only plan type.
	 *
	 * @return WP_Error
	 */
	
	public static function pro_only() {
		// The status sits in the error data with the upgrade link, so this one is built by hand.
		return new WP_Error(
			'ur_ability_plan_required',
			__( 'Subscription type is a paid feature.', 'user-registration' ),
			array(
				'status'      => 403,
				'upgrade_url' => ur_utm_url(
					'https://wpuserregistration.com/upgrade/',
					array(
						'source'  => 'ai-abilities',
						'medium'  => 'button',
						'content' => 'subscription-type',
					)
				),
			)
		);
	}

	/**
	 * Return a uniform missing-record error.
	 *
	 * @return WP_Error
	 */
	
	public static function not_found() {
		return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Registration record not found.', 'user-registration' ) );
	}
}
