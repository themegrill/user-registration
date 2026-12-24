<?php
/**
 * Memberships that a form made with AI asks to create.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Memberships Class.
 */
class UR_AI_Memberships {

	const MAX_PLANS = 5;

	/**
	 * Price given to a paid plan when the request names none.
	 *
	 * @var int
	 */
	const DEFAULT_PRICE = 10;

	/**
	 * Plan types this site can create. Recurring plans, and so free trials, need Pro.
	 *
	 * @since 5.3.5
	 *
	 * @return string[]
	 */
	public static function types() {
		$types = array( 'free', 'paid' );

		if ( class_exists( '\WPEverest\URMembership\Admin\Services\MembershipService' ) && \WPEverest\URMembership\Admin\Services\MembershipService::is_plan_type_available( 'subscription' ) ) {
			$types[] = 'subscription';
		}

		return $types;
	}

	/**
	 * The memberships the site already has.
	 *
	 * @since 5.3.5
	 *
	 * @return string[] Membership names by ID.
	 */
	public static function existing() {
		if ( ! class_exists( '\\WPEverest\\URMembership\\Admin\\Services\\MembershipService' ) ) {
			return array();
		}

		$service = new \WPEverest\URMembership\Admin\Services\MembershipService();
		$names   = array();

		foreach ( (array) $service->list_active_memberships() as $membership ) {
			$membership = (array) $membership;
			$id         = isset( $membership['ID'] ) ? (int) $membership['ID'] : ( isset( $membership['id'] ) ? (int) $membership['id'] : 0 );
			$title      = isset( $membership['post_title'] ) ? $membership['post_title'] : ( isset( $membership['title'] ) ? $membership['title'] : '' );

			if ( $id && '' !== trim( (string) $title ) ) {
				$names[ $id ] = sanitize_text_field( $title );
			}
		}

		return $names;
	}

	/**
	 * The existing memberships the form can list, like the group screen: not already in another group.
	 *
	 * @since 5.3.5
	 *
	 * @return string[] Membership names by ID.
	 */
	public static function available() {
		if ( ! class_exists( '\\WPEverest\\URMembership\\Admin\\Repositories\\MembershipGroupRepository' ) ) {
			return self::existing();
		}

		$groups = new \WPEverest\URMembership\Admin\Repositories\MembershipGroupRepository();

		return array_filter(
			self::existing(),
			function ( $id ) use ( $groups ) {
				return empty( $groups->get_membership_group_by_membership_id( $id ) );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Memberships the membership field should list for an answer, empty to list every membership.
	 *
	 * @since 5.3.5
	 *
	 * @param string $source Membership source: existing or existing_all.
	 * @param mixed  $names  Names the admin picked, for existing.
	 * @return int[]
	 */
	public static function selected_ids( $source, $names ) {
		if ( 'existing_all' === $source ) {
			return count( self::available() ) === count( self::existing() ) ? array() : array_keys( self::available() );
		}

		return 'existing' === $source ? self::existing_ids( $names ) : array();
	}

	/**
	 * IDs of the existing memberships with these names.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $names Names the admin picked.
	 * @return int[]
	 */
	public static function existing_ids( $names ) {
		if ( ! is_array( $names ) ) {
			return array();
		}

		$wanted = array_map( 'strtolower', array_map( 'sanitize_text_field', array_filter( $names, 'is_string' ) ) );

		return array_values(
			array_keys(
				array_filter(
					self::available(),
					function ( $name ) use ( $wanted ) {
						return in_array( strtolower( $name ), $wanted, true );
					}
				)
			)
		);
	}

	/**
	 * The question to ask when the admin wants existing memberships but has not said which.
	 *
	 * @since 5.3.5
	 *
	 * @return array Text and the answers, each with a button label and the message it sends.
	 */
	public static function pick_question() {
		return array(
			'text'     => __( 'Which existing memberships should the form show?', 'user-registration' ),
			'choices'  => array_slice( array_values( self::available() ), 0, 30 ),
			/* translators: %s: membership names in quotes, separated by commas. */
			'template' => __( 'Use only the existing memberships %s for the membership field.', 'user-registration' ),
			'submit'   => __( 'Use selected', 'user-registration' ),
			'answers'  => array(
				array(
					'label'   => __( 'Use all of them', 'user-registration' ),
					'message' => __( 'Use all the existing memberships for the membership field.', 'user-registration' ),
				),
			),
		);
	}

	/**
	 * What a new plan can have on this site, for the gateway.
	 *
	 * @since 5.3.5
	 *
	 * @return array Plan types, whether a free trial is possible, and the currency.
	 */
	public static function options() {
		return array(
			'types'    => self::types(),
			'trial'    => in_array( 'subscription', self::types(), true ),
			'currency' => get_option( 'user_registration_payment_currency', 'USD' ),
			'existing' => array_slice( array_values( self::available() ), 0, 30 ),
			'all'      => array_slice( array_values( self::existing() ), 0, 60 ),
		);
	}

	/**
	 * The question to ask when the request wants new plans but does not describe them.
	 *
	 * @since 5.3.5
	 *
	 * @return array Text and the answers, each with a button label and the message it sends.
	 */
	public static function details_question() {
		$types    = self::types();
		$currency = get_option( 'user_registration_payment_currency', 'USD' );
		$answers  = array(
			array(
				'label'   => __( 'A free and a paid plan', 'user-registration' ),
				'message' => sprintf(
					/* translators: %s: currency code. */
					__( 'Create two new memberships: a free plan called Basic and a one time paid plan called Premium for 20 %s.', 'user-registration' ),
					$currency
				),
			),
		);

		if ( in_array( 'subscription', $types, true ) ) {
			$answers[] = array(
				'label'   => __( 'A monthly subscription', 'user-registration' ),
				'message' => sprintf(
					/* translators: %s: currency code. */
					__( 'Create one new membership: a monthly subscription plan called Premium for 10 %s every month.', 'user-registration' ),
					$currency
				),
			);
			$text      = sprintf(
				/* translators: %s: currency code. */
				__( 'What new memberships should I create? For each one tell me the name, the type (free, one time payment or subscription), the price in %s and, for a subscription, how often it bills and whether it has a free trial.', 'user-registration' ),
				$currency
			);
		} else {
			$text = sprintf(
				/* translators: %s: currency code. */
				__( 'What new memberships should I create? For each one tell me the name, the type (free or one time payment) and the price in %s. Subscriptions and free trials need User Registration Pro.', 'user-registration' ),
				$currency
			);
		}

		return array(
			'text'    => $text,
			'answers' => $answers,
		);
	}

	/**
	 * Clean the plans the AI listed.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $plans Plans from the gateway.
	 * @return array[] Plans with a name, type, price, billing period, trial and description. Empty when the membership module is off.
	 */
	public static function clean( $plans ) {
		if ( ! is_array( $plans ) || ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) ) {
			return array();
		}

		$periods = array( 'day', 'week', 'month', 'year' );
		$clean   = array();
		$names   = array();

		foreach ( $plans as $plan ) {
			if ( ! is_array( $plan ) || empty( $plan['name'] ) || ! is_string( $plan['name'] ) || empty( $plan['type'] ) || ! in_array( $plan['type'], array( 'free', 'paid', 'subscription' ), true ) ) {
				continue;
			}

			if ( ! in_array( $plan['type'], self::types(), true ) ) {
				continue;
			}

			$name = mb_substr( sanitize_text_field( $plan['name'] ), 0, 60 );

			if ( '' === $name || in_array( strtolower( $name ), $names, true ) ) {
				continue;
			}

			$names[] = strtolower( $name );
			$amount  = isset( $plan['amount'] ) && is_numeric( $plan['amount'] ) ? round( (float) $plan['amount'], 2 ) : 0;
			$item    = array(
				'name'             => $name,
				'type'             => $plan['type'],
				'amount'           => 'free' === $plan['type'] ? 0 : ( $amount > 0 ? $amount : self::DEFAULT_PRICE ),
				'assumed_price'    => 'free' !== $plan['type'] && ( $amount <= 0 || ! empty( $plan['assumed_price'] ) ),
				'billing_interval' => null,
				'billing_period'   => null,
				'trial_interval'   => null,
				'trial_period'     => null,
				'description'      => isset( $plan['description'] ) && is_string( $plan['description'] ) ? mb_substr( sanitize_text_field( $plan['description'] ), 0, 200 ) : '',
			);

			if ( 'subscription' === $plan['type'] ) {
				$interval = isset( $plan['billing_interval'] ) ? (int) $plan['billing_interval'] : 0;
				$period   = isset( $plan['billing_period'] ) ? (string) $plan['billing_period'] : '';

				$item['billing_interval'] = $interval > 0 && in_array( $period, $periods, true ) ? $interval : 1;
				$item['billing_period']   = $interval > 0 && in_array( $period, $periods, true ) ? $period : 'month';

				$trial_interval = isset( $plan['trial_interval'] ) ? (int) $plan['trial_interval'] : 0;
				$trial_period   = isset( $plan['trial_period'] ) ? (string) $plan['trial_period'] : '';

				if ( $trial_interval > 0 && in_array( $trial_period, $periods, true ) ) {
					$item['trial_interval'] = $trial_interval;
					$item['trial_period']   = $trial_period;
				}
			}

			$clean[] = $item;

			if ( count( $clean ) >= self::MAX_PLANS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * The question to ask when a form has a membership field and the request does not say which plans to use.
	 *
	 * @since 5.3.5
	 *
	 * @return array Text and the answers, each with a button label and the message it sends.
	 */
	public static function question() {
		$answers = array();
		$count   = (int) wp_count_posts( 'ur_membership' )->publish;

		if ( $count ) {
			$answers[] = array(
				'label'   => __( 'Use existing memberships', 'user-registration' ),
				'message' => __( 'Use the existing memberships for the membership field.', 'user-registration' ),
			);
		}

		$answers[] = array(
			'label'   => __( 'Create new memberships', 'user-registration' ),
			'message' => __( 'Create new memberships for this form: new ones, not the existing ones.', 'user-registration' ),
		);

		return array(
			'text'    => $count
				? __( 'This form will sign people up to a membership. Should it use your existing memberships or create new ones?', 'user-registration' )
				: __( 'This form will sign people up to a membership, but this site has none yet. Should I create new ones?', 'user-registration' ),
			'answers' => $answers,
		);
	}

	/**
	 * Shape the plans like the memberships the membership field lists, for the preview before they exist.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $plans Clean plans.
	 * @return array[]
	 */
	public static function as_listing( $plans ) {
		$currency   = get_option( 'user_registration_payment_currency', 'USD' );
		$currencies = function_exists( 'ur_payment_integration_get_currencies' ) ? ur_payment_integration_get_currencies() : array();
		$symbol     = isset( $currencies[ $currency ]['symbol'] ) ? $currencies[ $currency ]['symbol'] : '$';
		$items      = array();

		foreach ( $plans as $index => $plan ) {
			$price = $symbol . number_format( (float) $plan['amount'], 2 );

			if ( 'free' === $plan['type'] ) {
				$period = __( 'Free', 'user-registration' );
			} elseif ( 'subscription' === $plan['type'] ) {
				/* translators: 1: price, 2: number, 3: day, week, month or year. */
				$period = sprintf( __( '%1$s every %2$s %3$s', 'user-registration' ), $price, $plan['billing_interval'], $plan['billing_period'] );
			} else {
				$period = $price;
			}

			$item = array(
				'ID'     => 'new-' . ( $index + 1 ),
				'title'  => $plan['name'],
				'period' => $period,
				'type'   => $plan['type'],
				'amount' => $plan['amount'],
			);

			if ( $plan['trial_interval'] ) {
				$item['trial_status'] = 'on';
				$item['trial_data']   = array(
					'value'    => $plan['trial_interval'],
					'duration' => $plan['trial_period'],
				);
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Describe the plans in one line for the admin.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $plans Clean plans.
	 * @return string For example "Basic (free), Gold (paid, 10), Pro (subscription, 10 every 1 month, 1 week free trial)".
	 */
	public static function summary( $plans ) {
		$parts    = array();
		$currency = get_option( 'user_registration_payment_currency', 'USD' );

		foreach ( $plans as $plan ) {
			if ( 'free' === $plan['type'] ) {
				$text = __( 'free', 'user-registration' );
			} elseif ( 'paid' === $plan['type'] ) {
				/* translators: 1: currency, 2: price. */
				$text = sprintf( __( 'one time payment, %1$s %2$s', 'user-registration' ), $currency, $plan['amount'] );
			} else {
				/* translators: 1: currency, 2: price, 3: number, 4: day, week, month or year. */
				$text = sprintf( __( 'subscription, %1$s %2$s every %3$s %4$s', 'user-registration' ), $currency, $plan['amount'], $plan['billing_interval'], $plan['billing_period'] );

				if ( $plan['trial_interval'] ) {
					/* translators: 1: number, 2: day, week, month or year. */
					$text .= ', ' . sprintf( __( '%1$s %2$s free trial', 'user-registration' ), $plan['trial_interval'], $plan['trial_period'] );
				}
			}

			if ( ! empty( $plan['assumed_price'] ) ) {
				$text .= ', ' . __( 'example price, change it if needed', 'user-registration' );
			}

			$parts[] = $plan['name'] . ' (' . $text . ')';
		}

		return implode( '; ', $parts );
	}

	/**
	 * Settings line for the preview: the plans that will be made with the draft.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $plans Clean plans.
	 * @return array[] One line with a label and a value, or none.
	 */
	public static function describe( $plans ) {
		if ( ! $plans ) {
			return array();
		}

		return array(
			array(
				'label' => __( 'New memberships', 'user-registration' ),
				'value' => self::summary( $plans ),
			),
		);
	}

	/**
	 * Create the plans and put them in a new group, so a form can show only them.
	 *
	 * Uses the same code as the Memberships screen, through the abilities. A name that is taken gets a number added.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $plans Clean plans.
	 * @param string  $title Form title, used to name the group.
	 * @return array|WP_Error The new group's ID and the plan IDs, or an error when no plan could be made.
	 */
	public static function create( $plans, $title ) {
		$ids     = array();
		$map     = array();
		$message = '';

		foreach ( $plans as $plan ) {
			$input = array(
				'name'        => self::free_name( $plan['name'], 'ur_membership' ),
				'description' => $plan['description'],
				'enabled'     => true,
				'type'        => $plan['type'],
				'amount'      => (string) $plan['amount'],
			);

			if ( 'subscription' === $plan['type'] ) {
				$input['billing_interval'] = $plan['billing_interval'];
				$input['billing_period']   = $plan['billing_period'];
				$input['trial_interval']   = $plan['trial_interval'];
				$input['trial_period']     = $plan['trial_period'];
			}

			$result = UR_Abilities_Plans::create_membership( $input );

			if ( is_wp_error( $result ) || empty( $result['id'] ) ) {
				$message = '' === $message && is_wp_error( $result ) ? wp_strip_all_tags( $result->get_error_message() ) : $message;
				continue;
			}

			$ids[]                              = (int) $result['id'];
			$map[ strtolower( $plan['name'] ) ] = (int) $result['id'];
		}

		if ( count( $ids ) < count( $plans ) ) {
			// Do not make a form that shows only some of the plans that were asked for.
			self::remove( $ids, 0 );

			return new WP_Error( 'ur_ai_memberships_failed', '' !== $message ? $message : __( 'The memberships could not be created.', 'user-registration' ) );
		}

		if ( ! $ids ) {
			return new WP_Error( 'ur_ai_memberships_failed', '' !== $message ? $message : __( 'The memberships could not be created.', 'user-registration' ) );
		}

		$group = UR_Abilities_Plans::create_membership_group(
			array(
				'name'     => self::free_name( sprintf( /* translators: %s: form title. */ __( '%s plans', 'user-registration' ), $title ), 'ur_membership_groups' ),
				'enabled'  => true,
				'mode'     => 'single',
				'plan_ids' => $ids,
			)
		);

		if ( is_wp_error( $group ) || empty( $group['id'] ) ) {
			self::remove( $ids, 0 );

			return new WP_Error( 'ur_ai_memberships_group_failed', is_wp_error( $group ) ? wp_strip_all_tags( $group->get_error_message() ) : __( 'The membership group could not be created.', 'user-registration' ) );
		}

		return array(
			'group_id' => (int) $group['id'],
			'plan_ids' => $ids,
			'plan_map' => $map,
		);
	}

	/**
	 * Delete plans made by create(), their group and their access rules, so a failed form leaves nothing behind.
	 *
	 * @since 5.3.5
	 *
	 * @param int[] $plan_ids Plan IDs.
	 * @param int   $group_id Group ID, 0 when there is none.
	 */
	public static function remove( $plan_ids, $group_id ) {
		foreach ( $plan_ids as $plan_id ) {
			$rules = get_posts(
				array(
					'post_type'      => 'urcr_access_rule',
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => 'urcr_membership_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => (int) $plan_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);

			foreach ( $rules as $rule_id ) {
				wp_delete_post( $rule_id, true );
			}

			wp_delete_post( (int) $plan_id, true );
		}

		if ( $group_id ) {
			wp_delete_post( (int) $group_id, true );
		}
	}

	/**
	 * Add a number to a name until no plan or group has it.
	 *
	 * @since 5.3.5
	 *
	 * @param string $name      Wanted name.
	 * @param string $post_type ur_membership or ur_membership_groups.
	 * @return string
	 */
	private static function free_name( $name, $post_type ) {
		$taken = array_map(
			'strtolower',
			wp_list_pluck(
				get_posts(
					array(
						'post_type'      => $post_type,
						'post_status'    => 'any',
						'posts_per_page' => -1,
					)
				),
				'post_title'
			)
		);
		$name  = wp_strip_all_tags( $name );
		$try   = $name;
		$count = 1;

		while ( in_array( strtolower( $try ), $taken, true ) ) {
			++$count;
			$try = $name . ' ' . $count;
		}

		return $try;
	}
}
