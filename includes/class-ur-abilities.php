<?php
/**
 * WordPress abilities shared by Free, Pro and addons.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Registers abilities only when WordPress initializes its native API. */
class UR_Abilities {
	/** Billing and trial periods a plan can use, as the plan editor offers them. */
	const PLAN_PERIODS = array( 'day', 'week', 'month', 'year' );

	/** The plan slugs of the feature lists, defined once so a name cannot drift between files. */
	const PLAN_FREE         = 'free';
	const PLAN_PERSONAL     = 'personal';
	const PLAN_PLUS         = 'plus';
	const PLAN_PROFESSIONAL = 'professional';
	const PLAN_AGENCY       = 'themegrill agency';

	/** The Agency license names itself this in the license lookup, and PLAN_AGENCY in the feature lists. */
	const LICENSE_AGENCY = 'agency';

	/** The plans from the lowest to the highest. */
	const PLAN_LADDER = array( self::PLAN_FREE, self::PLAN_PERSONAL, self::PLAN_PLUS, self::PLAN_PROFESSIONAL, self::PLAN_AGENCY );

	/** Attach lazy hooks; older WordPress versions never invoke them. */
	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		UR_Abilities_Settings::init();
		UR_Abilities_Role::init();
		UR_Abilities_Connect::init();
		UR_Abilities_Access::init();
		UR_Abilities_Tabs::init();
	}

	/** Register the shared category. */
	public static function register_category() {
		if ( ! self::enabled() ) {
			return;
		}
		wp_register_ability_category(
			'user-registration',
			array(
				'label'       => __( 'User Registration', 'user-registration' ),
				'description' => __( 'Read registration forms, members, membership plans, subscriptions and payments.', 'user-registration' ),
			)
		);
	}

	/**
	 * Whether the site admin allows AI abilities.
	 *
	 * Off for new installs; existing sites are switched on once by UR_Install on update.
	 *
	 * @return bool
	 */
	private static function enabled() {
		return ur_option_checked( 'user_registration_enable_abilities', false );
	}

	/**
	 * Get every ability area: the built-in ones first, then the ones added by modules and addons.
	 *
	 * @since 5.3.4
	 *
	 * @return array Areas keyed by slug.
	 */
	public static function get_areas() {
		/**
		 * Filters the AI ability areas, so a module or an addon can add its own from its own code.
		 *
		 * Each area is an array with a translated `label`, an optional `description` shown as the area's tooltip, an optional `gate`
		 * (`modules` for a module or addon feature, which is then covered by the Modules and addons switch instead of its own), an optional `groups` list
		 * that puts abilities doing the same kind of job under one switch (each a `label` and `abilities`, a list of ability names, keyed by
		 * group slug; `view` labels the switch for all read abilities, which always share one), an optional `plan` (list of plan slugs allowed to use it,
		 * empty for every site) and `abilities`, keyed by ability name. Each ability takes:
		 * `label`, `description`, `level` (`read`, `write` or `delete`, default `read`), `input` (property schemas),
		 * `required` (property names), `output` (a schema, see UR_Abilities::object_schema()), `permission` and
		 * `execute` (callables), and optionally `idempotent` and `caps`, the rights the ability's own code asks for beyond its permission check, lent to the AI user while it runs. Set `confirm` to true and give a `preview` callable that
		 * returns a plain sentence, and the ability first shows that preview and only runs when called again with the
		 * `confirm_token` it handed out. `confirm` can also be a callable that gets the input and returns whether this
		 * request needs the preview, so only the risky requests of an ability wait for a confirmation. The ability is
		 * registered as `user-registration/{name}`.
		 *
		 * An addon adds nothing when it is not active, because its code never runs to add the area.
		 *
		 *     add_filter(
		 *         'user_registration_ability_areas',
		 *         function ( $areas ) {
		 *             $areas['gift-cards'] = array(
		 *                 'label'     => __( 'Gift cards', 'my-addon' ),
		 *                 'gate'      => 'modules',
		 *                 'plan'      => array( 'plus', 'professional' ),
		 *                 'abilities' => array(
		 *                     'list-gift-cards' => array(
		 *                         'label'       => __( 'List gift cards', 'my-addon' ),
		 *                         'description' => __( 'List gift cards.', 'my-addon' ),
		 *                         'output'      => UR_Abilities::object_schema( array( 'total' => array( 'type' => 'integer' ) ) ),
		 *                         'permission'  => array( 'My_Addon_Abilities', 'can_read' ),
		 *                         'execute'     => array( 'My_Addon_Abilities', 'list_gift_cards' ),
		 *                     ),
		 *                 ),
		 *             );
		 *             return $areas;
		 *         }
		 *     );
		 *
		 * @since 5.3.4
		 *
		 * @param array $areas Areas keyed by slug.
		 */
		$areas = apply_filters( 'user_registration_ability_areas', self::core_areas() );

		return is_array( $areas ) ? $areas : array();
	}

	/** Register every area through the same path, so each ability is treated alike. */
	public static function register_abilities() {
		if ( ! self::enabled() ) {
			return;
		}

		$registered = array();

		foreach ( self::get_areas() as $slug => $area ) {
			if ( empty( $area['abilities'] ) || ! is_array( $area['abilities'] ) ) {
				continue;
			}

			foreach ( $area['abilities'] as $name => $ability ) {
				$name = sanitize_key( $name );

				if ( '' === $name || isset( $registered[ $name ] ) || ! self::is_complete( $ability ) ) {
					continue;
				}

				$registered[ $name ] = true;

				$level = self::level( $ability );

				/**
				 * Filters whether an ability is available to AI assistants.
				 *
				 * The default is the switch that covers the ability, which follows the access chosen for the area until it is saved. A module can hook in to hide
				 * abilities for its own reasons. A hidden ability is not registered, so the AI cannot see or call it.
				 *
				 * @since 5.3.4
				 *
				 * @param bool   $enabled Whether the ability is available.
				 * @param string $slug    Area slug.
				 * @param string $name    Ability name, without the `user-registration/` prefix.
				 * @param string $level   Level of the ability: `read`, `write` or `delete`.
				 */
				if ( ! apply_filters( 'user_registration_ability_enabled', UR_Abilities_Access::is_enabled( $slug, $name, $level, $area ), $slug, $name, $level ) ) {
					continue;
				}

				$confirm     = ! empty( $ability['confirm'] );
				$properties  = $ability['input'] ?? array();
				$changes_off = UR_Abilities_Access::changes_off( $level );

				if ( $confirm ) {
					$properties['confirm_token'] = UR_Abilities_Safety::token_schema();
				}

				$input = self::object_schema( $properties );

				$input['required'] = $ability['required'] ?? array();

				if ( empty( $input['required'] ) ) {
					$input['default'] = array();
				}

				wp_register_ability(
					'user-registration/' . $name,
					array(
						'label'               => $ability['label'],
						'description'         => $changes_off ? __( 'Not available now: ', 'user-registration' ) . UR_Abilities_Access::changes_off_message() . ' ' . $ability['description'] : $ability['description'],
						'category'            => 'user-registration',
						'input_schema'        => $input,
						'output_schema'       => $confirm ? UR_Abilities_Safety::output_schema( $ability['output'] ) : $ability['output'],
						'permission_callback' => UR_Abilities_Activity::wrap_permission(
							$name,
							$level,
							UR_Abilities_Role::wrap_permission(
								$name,
								function ( $args = null ) use ( $slug, $area, $ability, $changes_off ) {
									if ( $changes_off ) {
										return UR_Abilities_Access::changes_off_error();
									}

									$locked = self::plan_error( $slug, $area );

									return is_wp_error( $locked ) ? $locked : call_user_func( $ability['permission'], $args );
								},
								(array) ( $ability['caps'] ?? array() )
							)
						),
						'execute_callback'    => UR_Abilities_Activity::wrap_execute( $name, $level, UR_Abilities_Role::wrap_execute( $name, $confirm ? UR_Abilities_Safety::wrap( $name, $ability ) : $ability['execute'] ) ),
						'meta'                => array(
							'show_in_rest' => true,
							'mcp'          => array(
								'public' => true,
								'type'   => 'tool',
							),
							'annotations'  => array(
								'readonly'    => 'read' === $level,
								'destructive' => 'delete' === $level,
								'idempotent'  => $ability['idempotent'] ?? ( 'read' === $level ),
							),
						),
					)
				);
			}
		}
	}

	/**
	 * Get the level of an ability.
	 *
	 * @since 5.3.4
	 *
	 * @param array $ability Ability definition.
	 * @return string `read`, `write` or `delete`.
	 */
	public static function level( $ability ) {
		return isset( $ability['level'] ) && in_array( $ability['level'], array( 'write', 'delete' ), true ) ? $ability['level'] : 'read';
	}

	/**
	 * Whether an ability has what it needs to be registered.
	 *
	 * @since 5.3.4
	 *
	 * @param mixed $ability Ability definition.
	 * @return bool
	 */
	private static function is_complete( $ability ) {
		return is_array( $ability )
			&& ! empty( $ability['label'] )
			&& is_string( $ability['label'] )
			&& ! empty( $ability['description'] )
			&& is_string( $ability['description'] )
			&& ! empty( $ability['output'] )
			&& is_array( $ability['output'] )
			&& is_array( $ability['input'] ?? array() )
			&& is_array( $ability['required'] ?? array() )
			&& is_callable( $ability['permission'] ?? null )
			&& is_callable( $ability['execute'] ?? null )
			&& ( empty( $ability['confirm'] ) || is_callable( $ability['preview'] ?? null ) );
	}

	/**
	 * Tell the AI which plan an area needs when the site's plan does not include it.
	 *
	 * @since 5.3.4
	 *
	 * @param string $slug Area slug.
	 * @param array  $area Area definition.
	 * @return true|WP_Error True when the site may use the area.
	 */
	private static function plan_error( $slug, $area ) {
		$plans = isset( $area['plan'] ) ? (array) $area['plan'] : array();

		return self::plan_allows( $plans ) ? true : self::plan_required_error( $area['label'] ?? $slug, $plans, $slug );
	}

	/**
	 * Whether the site's plan is one of the listed plans. An empty list or a list with free in it allows every site.
	 *
	 * @since 5.3.4
	 *
	 * @param array $plans Plan slugs, for example personal, plus, professional.
	 * @return bool
	 */
	public static function plan_allows( $plans ) {
		$plans = array_filter( array_map( 'trim', array_map( 'strtolower', (array) $plans ) ) );

		if ( empty( $plans ) || in_array( self::PLAN_FREE, $plans, true ) ) {
			return true;
		}

		// The license lookup leaves a space in front of the plan name, for example " plus".
		$license   = ur_get_license_plan();
		$site_plan = ! empty( $license->item_plan ) ? trim( strtolower( $license->item_plan ) ) : '';

		// The Agency license is named agency in the license and themegrill agency in the feature lists.
		return in_array( $site_plan, $plans, true ) || ( self::LICENSE_AGENCY === $site_plan && in_array( self::PLAN_AGENCY, $plans, true ) );
	}

	/**
	 * Build the answer for something the site's plan does not include, with the plans that do and the upgrade link.
	 *
	 * @since 5.3.4
	 *
	 * @param string $label   What is locked, for example Coupons.
	 * @param array  $plans   Plan slugs that include it.
	 * @param string $content Marks where the upgrade link was shown from.
	 * @return WP_Error
	 */
	public static function plan_required_error( $label, $plans, $content ) {
		$plans       = array_values( array_filter( array_map( 'trim', array_map( 'strtolower', (array) $plans ) ) ) );
		$recommended = self::lowest_plan( $plans );
		$names       = array(
			self::PLAN_PERSONAL     => __( 'Personal', 'user-registration' ),
			self::PLAN_PLUS         => __( 'Plus', 'user-registration' ),
			self::PLAN_PROFESSIONAL => __( 'Professional', 'user-registration' ),
			self::PLAN_AGENCY       => __( 'Agency', 'user-registration' ),
		);
		$url         = ur_utm_url(
			'https://wpuserregistration.com/upgrade/',
			array(
				'source'  => 'ai-abilities',
				'medium'  => 'button',
				'content' => $content,
			)
		);

		return new WP_Error(
			'ur_ability_plan_required',
			isset( $names[ $recommended ] )
				/* translators: 1: what is locked, for example Coupons. 2: plan name, for example Plus. 3: upgrade link. */
				? sprintf( __( 'Your plan does not include %1$s. Upgrade to the %2$s plan or a higher one to use it: %3$s', 'user-registration' ), $label, $names[ $recommended ], $url )
				/* translators: 1: what is locked, for example Coupons. 2: upgrade link. */
				: sprintf( __( 'Your plan does not include %1$s. Upgrade to a higher plan to use it: %2$s', 'user-registration' ), $label, $url ),
			array(
				'status'           => 403,
				'required_plans'   => $plans,
				'recommended_plan' => $recommended,
				'upgrade_url'      => $url,
			)
		);
	}

	/**
	 * Name the lowest plan that includes something.
	 *
	 * @since 5.3.4
	 *
	 * @param array $plans Plan slugs.
	 * @return string One of free, personal, plus, professional or themegrill agency.
	 */
	public static function lowest_plan( $plans ) {
		$plans = array_map( 'strtolower', (array) $plans );

		foreach ( self::PLAN_LADDER as $plan ) {
			if ( in_array( $plan, $plans, true ) ) {
				return $plan;
			}
		}

		return self::PLAN_FREE;
	}

	/**
	 * The areas that ship with the plugin.
	 *
	 * @since 5.3.4
	 *
	 * @return array
	 */
	private static function core_areas() {
		$id                             = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$string                         = array( 'type' => 'string' );
		$pagination                     = array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 10000,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
		$form                           = self::object_schema(
			array(
				'id'     => $id,
				'title'  => $string,
				'status' => $string,
			)
		);
		$member                         = self::object_schema(
			array(
				'id'                  => $id,
				'username'            => $string,
				'email'               => $string,
				'display_name'        => $string,
				'registered_at'       => $string,
				'form_id'             => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'registration_status' => array(
					'type' => 'string',
					'enum' => array( 'approved', 'pending', 'denied', 'unknown' ),
				),
				'email_verified'      => array( 'type' => array( 'boolean', 'null' ) ),
			)
		);
		$detail                         = $form;
		$detail['properties']['fields'] = array(
			'type'  => 'array',
			'items' => self::object_schema(
				array(
					'name'              => $string,
					'type'              => $string,
					'label'             => $string,
					'required'          => array( 'type' => 'boolean' ),
					'choices'           => array(
						'type'  => 'array',
						'items' => $string,
					),
					'conditional_logic' => self::object_schema(
						array(
							'enabled' => array( 'type' => 'boolean' ),
							'action'  => $string,
							'match'   => $string,
							// Each item is a field rule, or a group with its own match and rules.
							'rules'   => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
						)
					),
				)
			),
		);
		$detail['required'][]           = 'fields';
		$detail['properties']['layout'] = array(
			'type'        => 'array',
			'description' => 'Rows of columns of field names, as the form builder lays them out.',
			'items'       => array(
				'type'  => 'array',
				'items' => array(
					'type'  => 'array',
					'items' => $string,
				),
			),
		);
		$detail['required'][]           = 'layout';
		$member_detail                  = $member;
		$member_detail['properties']['membership_available'] = array( 'type' => 'boolean' );
		$member_detail['properties']['subscriptions']        = array(
			'type'  => 'array',
			'items' => self::object_schema(
				array(
					'id'            => $id,
					'membership_id' => $id,
					'name'          => $string,
					'status'        => $string,
					'start_date'    => $string,
					'expiry_date'   => $string,
				)
			),
		);
		$member_detail['required'][]                         = 'membership_available';
		$member_detail['required'][]                         = 'subscriptions';
		$date            = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		);
		$stats           = self::object_schema(
			array(
				'date_from' => $date,
				'date_to'   => $date,
				'timezone'  => $string,
				'total'     => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'groups'    => array(
					'type'  => 'array',
					'items' => self::object_schema(
						array(
							'date'    => $date,
							'form_id' => $id,
							'status'  => $member['properties']['registration_status'],
							'count'   => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						)
					),
				),
			)
		);
		$nullable_string = array( 'type' => array( 'string', 'null' ) );
		$count           = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$key             = array(
			'type'      => 'string',
			'pattern'   => '^[a-z0-9_-]+$',
			'maxLength' => 32,
		);
		$plan            = self::object_schema(
			array(
				'id'               => $id,
				'name'             => $string,
				'enabled'          => array( 'type' => 'boolean' ),
				'type'             => $string,
				'amount'           => $string,
				'currency'         => $string,
				'billing_interval' => array( 'type' => array( 'integer', 'null' ) ),
				'billing_period'   => $nullable_string,
				'active_members'   => $count,
			)
		);
		$nullable_count  = array( 'type' => array( 'integer', 'null' ) );
		$plan_detail     = self::object_schema(
			array(
				'id'               => $id,
				'name'             => $string,
				'description'      => $string,
				'enabled'          => array( 'type' => 'boolean' ),
				'type'             => $string,
				'amount'           => $string,
				'currency'         => $string,
				'billing_interval' => $nullable_count,
				'billing_period'   => $nullable_string,
				'trial_interval'   => $nullable_count,
				'trial_period'     => $nullable_string,
				'role'             => $string,
				'payment_gateways' => array(
					'type'        => 'array',
					'items'       => $string,
					'description' => 'The gateways members can pay with for this plan. A new site uses the gateways set up in Settings, Payment, for every plan. A site that existed before keeps a gateway switch on each plan.',
				),
				'gateways_from'    => array(
					'type'        => 'string',
					'description' => 'site: payment_gateways are the gateways set up in Settings, Payment. plan: they are switched on for this plan. Empty for a free plan.',
				),
				'active_members'   => $count,
			)
		);
		$group_detail    = self::object_schema(
			array(
				'id'            => $id,
				'name'          => $string,
				'description'   => $string,
				'enabled'       => array( 'type' => 'boolean' ),
				'mode'          => $string,
				'plan_ids'      => array(
					'type'  => 'array',
					'items' => $id,
				),
				'upgrade_type'  => $string,
				'upgrade_order' => array(
					'type'  => 'array',
					'items' => $id,
				),
			)
		);
		$plan_period     = array(
			'type' => 'string',
			'enum' => self::PLAN_PERIODS,
		);
		$plan_fields     = array(
			'name'             => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'description'      => array(
				'type'      => 'string',
				'maxLength' => 2000,
			),
			'enabled'          => array( 'type' => 'boolean' ),
			'type'             => array(
				'type' => 'string',
				'enum' => array( 'free', 'paid', 'subscription' ),
			),
			'amount'           => array(
				'type'    => 'number',
				'minimum' => 0,
				'maximum' => 1000000,
			),
			'billing_interval' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 365,
			),
			'billing_period'   => $plan_period,
			'trial_interval'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 365,
			),
			'trial_period'     => $plan_period,
			'role'             => $key,
		);
		$group_fields    = array(
			'name'          => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'description'   => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'enabled'       => array( 'type' => 'boolean' ),
			'mode'          => array(
				'type'        => 'string',
				'enum'        => array( 'single', 'multiple', 'upgrade' ),
				'description' => 'single: a member holds one of the plans. multiple: several at once. upgrade: one at a time, and members can move up to the plans above theirs.',
			),
			'plan_ids'      => array(
				'type'     => 'array',
				'items'    => $id,
				'minItems' => 1,
				'maxItems' => 50,
			),
			'upgrade_type'  => array(
				'type'        => 'string',
				'enum'        => array( 'full', 'pro-rata' ),
				'description' => 'Only for mode upgrade. full: the member pays the full price of the new plan. pro-rata: the member pays the difference for the time left. Defaults to full.',
			),
			'upgrade_order' => array(
				'type'        => 'array',
				'items'       => $id,
				'maxItems'    => 50,
				'description' => 'Only for mode upgrade. Every plan of the group once, from the lowest plan to the highest. Members can upgrade to the plans after theirs. Leave out to order them from the cheapest to the most expensive.',
			),
		);
		$subscription    = self::object_schema(
			array(
				'id'                => $id,
				'member_id'         => $count,
				'member_email'      => $string,
				'membership_id'     => $count,
				'membership_name'   => $string,
				'status'            => $string,
				'start_date'        => $string,
				'expiry_date'       => $string,
				'next_billing_date' => $string,
				'billing_amount'    => $string,
			)
		);
		$order           = self::object_schema(
			array(
				'id'              => $id,
				'member_email'    => $string,
				'member_name'     => $string,
				'membership_id'   => $count,
				'membership_name' => $string,
				'subscription_id' => $count,
				'status'          => $string,
				'type'            => $string,
				'gateway'         => $string,
				'transaction_id'  => $string,
				'amount'          => $string,
				'currency'        => $string,
				'created_at'      => $string,
			)
		);
		$order_detail    = self::object_schema(
			$order['properties'] + array(
				'member_id'           => $count,
				'subscription_status' => $string,
				'expiry_date'         => $string,
				'next_billing_date'   => $string,
				'coupon'              => $string,
			)
		);
		$revenue_summary = self::object_schema(
			array(
				'date_from' => $date,
				'date_to'   => $date,
				'currency'  => $string,
				'orders'    => $count,
				'revenue'   => $string,
				'by_status' => array(
					'type'  => 'array',
					'items' => self::object_schema(
						array(
							'status' => $string,
							'orders' => $count,
							'amount' => $string,
						)
					),
				),
				'by_plan'   => array(
					'type'  => 'array',
					'items' => self::object_schema(
						array(
							'membership_id'   => $count,
							'membership_name' => $string,
							'orders'          => $count,
							'revenue'         => $string,
						)
					),
				),
			)
		);

		$deleted              = self::object_schema(
			array(
				'id'      => $id,
				'deleted' => array( 'type' => 'boolean' ),
				'message' => $string,
			)
		);
		$setting_id           = array(
			'type'      => 'string',
			'pattern'   => '^[a-zA-Z0-9_-]+$',
			'maxLength' => 200,
		);
		$setting              = self::object_schema(
			array(
				'id'       => $string,
				'title'    => $string,
				'location' => $string,
				'tab'      => $string,
				'type'     => $string,
				'value'    => array( 'type' => array( 'string', 'number', 'boolean', 'array', 'object', 'null' ) ),
				'is_set'   => array( 'type' => 'boolean' ),
				'secret'   => array( 'type' => 'boolean' ),
				'editable' => array( 'type' => 'boolean' ),
				'choices'  => array(
					'type'  => 'array',
					'items' => self::object_schema(
						array(
							'value' => $string,
							'label' => $string,
						)
					),
				),
			)
		);
		$module               = self::object_schema(
			array(
				'slug'          => $string,
				'name'          => $string,
				'type'          => array(
					'type' => 'string',
					'enum' => array( 'module', 'addon' ),
				),
				'status'        => array(
					'type' => 'string',
					'enum' => array( 'active', 'inactive', 'not-installed' ),
				),
				'required_plan' => $string,
				'available'     => array( 'type' => 'boolean' ),
			)
		);
		$module_slug          = array(
			'type'      => 'string',
			'pattern'   => '^[a-z0-9_-]+$',
			'maxLength' => 100,
		);
		$label                = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 200,
		);
		$field_name           = array(
			'type'      => 'string',
			'pattern'   => '^[a-zA-Z_][a-zA-Z0-9_]*$',
			'maxLength' => 100,
		);
		$invite_code          = array(
			'type'      => 'string',
			'pattern'   => '^[A-Za-z0-9_-]+$',
			'minLength' => 1,
			'maxLength' => 100,
		);
		$invite_item          = self::object_schema(
			array(
				'code'          => $string,
				'form_id'       => $count,
				'user_limit'    => $string,
				'user_count'    => $string,
				'created_date'  => $string,
				'expiry_date'   => $string,
				'override_role' => array( 'type' => 'boolean' ),
				'role'          => $string,
				'source'        => $string,
			)
		);
		$invite_limit         = array(
			'type'    => array( 'integer', 'null' ),
			'minimum' => 1,
			'maximum' => 1000000,
		);
		$invite_expiry        = array(
			'type'      => 'string',
			'maxLength' => 10,
		);
		$invite_role          = array(
			'override_role' => array( 'type' => 'boolean' ),
			'role'          => $key,
		);
		$field_changes        = array(
			'label'       => $label,
			'required'    => array( 'type' => 'boolean' ),
			'placeholder' => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'description' => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'options'     => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 50,
				'items'    => $label,
			),
		);
		$form_settings        = self::object_schema(
			array(
				'login_option'                => $key,
				'default_role'                => $key,
				'redirect_after_registration' => array(
					'type' => 'string',
					'enum' => array( 'no-redirection', 'internal-page', 'external-url', 'previous-page' ),
				),
				'redirect_page_id'            => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'redirect_url'                => array(
					'type'      => 'string',
					'maxLength' => 2000,
				),
				'redirect_delay'              => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 300,
				),
				'submit_label'                => array(
					'type'      => 'string',
					'maxLength' => 100,
				),
				'success_message_position'    => array(
					'type' => 'integer',
					'enum' => array( 0, 1, 2 ),
				),
			)
		);
		$form_settings_result = self::object_schema(
			array(
				'id'        => $id,
				'title'     => $string,
				'status'    => $string,
				'shortcode' => $string,
				// Saved values may be empty or older than the input rules, so the answer only promises their types.
				'settings'  => self::object_schema(
					array_map(
						function ( $schema ) {
							return array( 'type' => $schema['type'] );
						},
						$form_settings['properties']
					)
				),
				'choices'   => self::object_schema(
					array(
						'login_option' => array(
							'type'  => 'array',
							'items' => $string,
						),
						'default_role' => array(
							'type'  => 'array',
							'items' => $string,
						),
					)
				),
			)
		);

		$invite_page                      = self::page_schema( $invite_item );
		$invite_page['properties']['raw'] = $string;
		$invite_page['required'][]        = 'raw';

		return array(
			'forms'       => array(
				'label'       => __( 'Forms', 'user-registration' ),
				'description' => __( 'Lets AI assistants see your registration forms and their fields. The other switches let them create a draft form from a template, add, change, move and remove fields, set up invite codes, and change some form settings.', 'user-registration' ),
				'groups'      => array(
					'view'        => array( 'label' => __( 'See forms', 'user-registration' ) ),
					'create'      => array(
						'label'     => __( 'Create forms', 'user-registration' ),
						'abilities' => array( 'create-form' ),
					),
					'edit-fields' => array(
						'label'     => __( 'Edit form fields', 'user-registration' ),
						'abilities' => array( 'add-form-field', 'update-form-field', 'move-form-field', 'set-form-layout', 'remove-form-field', 'list-invite-codes', 'create-invite-code', 'generate-invite-codes', 'link-invite-code', 'update-invite-code', 'delete-invite-codes', 'import-invite-codes', 'set-field-conditional-logic' ),
					),
					'publish'     => array(
						'label'     => __( 'Publish, trash and add forms to pages', 'user-registration' ),
						'abilities' => array( 'set-form-status', 'trash-form', 'embed-form' ),
					),
					'settings'    => array(
						'label'     => __( 'Change form settings', 'user-registration' ),
						'abilities' => array( 'update-form-settings' ),
					),
				),
				'abilities'   => array(
					'list-forms'                  => array(
						'caps'        => array( 'edit_user_registrations', 'edit_others_user_registrations', 'edit_published_user_registrations', 'edit_private_user_registrations' ),
						'label'       => __( 'List registration forms', 'user-registration' ),
						'description' => __( 'List editable registration forms. Pagination follows scanned form pages; inaccessible forms are omitted.', 'user-registration' ),
						'input'       => $pagination,
						'output'      => self::page_schema( $form ),
						'permission'  => array( __CLASS__, 'forms_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_forms' ),
					),
					'get-form'                    => array(
						'label'       => __( 'Get registration form', 'user-registration' ),
						'description' => __( 'Read form identity and field definitions without raw settings or default values.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_form' ),
					),
					'set-form-status'             => array(
						'label'       => __( 'Publish or unpublish form', 'user-registration' ),
						'description' => __( 'Publish a registration form, or turn it back into a draft. Turning it into a draft asks for confirmation, and is refused for a form the site relies on, like trash-form.', 'user-registration' ),
						'level'       => 'write',
						'idempotent'  => true,
						'input'       => array(
							'form_id' => $id,
							'status'  => array(
								'type' => 'string',
								'enum' => array( 'publish', 'draft' ),
							),
						),
						'required'    => array( 'form_id', 'status' ),
						'output'      => $form,
						'confirm'     => function ( $input ) {
							return 'draft' === ( $input['status'] ?? '' );
						},
						'preview'     => array( 'UR_Abilities_Form_Actions', 'preview_set_form_status' ),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Form_Actions', 'set_form_status' ),
					),
					'trash-form'                  => array(
						'label'       => __( 'Trash registration form', 'user-registration' ),
						'description' => __( 'Move a registration form to the trash, where it can be restored. The default form, the only published form and forms shown on a page or post by shortcode or block are refused. Page builder widgets are not checked.', 'user-registration' ),
						'level'       => 'delete',
						'input'       => array( 'form_id' => $id ),
						'required'    => array( 'form_id' ),
						'output'      => $form,
						'confirm'     => true,
						'preview'     => array( 'UR_Abilities_Form_Actions', 'preview_trash_form' ),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Form_Actions', 'trash_form' ),
					),
					'list-embed-pages'            => array(
						'label'       => __( 'List pages for a form', 'user-registration' ),
						'description' => __( 'List the published pages a registration form can be added to.', 'user-registration' ),
						'input'       => $pagination,
						'output'      => self::page_schema(
							self::object_schema(
								array(
									'id'    => $id,
									'title' => $string,
									'url'   => $string,
								)
							)
						),
						'permission'  => array( __CLASS__, 'forms_permission' ),
						'execute'     => array( 'UR_Abilities_Form_Actions', 'list_embed_pages' ),
					),
					'embed-form'                  => array(
						'label'       => __( 'Add form to a page', 'user-registration' ),
						'description' => __( 'Add a published registration form to the end of a published page (page_id), or publish a new page with it (page_title). Give one of the two.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id'    => $id,
							'page_id'    => $id,
							'page_title' => $label,
						),
						'required'    => array( 'form_id' ),
						'output'      => self::object_schema(
							array(
								'id'    => $id,
								'title' => $string,
								'url'   => $string,
							)
						),
						'confirm'     => true,
						'preview'     => array( 'UR_Abilities_Form_Actions', 'preview_embed_form' ),
						'caps'        => array( 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'publish_pages' ),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Form_Actions', 'embed_form' ),
					),
					'set-field-conditional-logic' => array(
						'label'       => __( 'Set field conditional logic', 'user-registration' ),
						'description' => __( 'Show or hide a form field depending on other fields, replacing its current rules. An empty rules list turns conditional logic off. match says whether all rules or any rule must be true. For choice fields, use the exact choice text that get-form lists. Needs the Conditional Logic addon. On a published form it asks for confirmation.', 'user-registration' ),
						'level'       => 'write',
						'idempotent'  => true,
						'input'       => array(
							'form_id'    => $id,
							'field_name' => $field_name,
							'action'     => array(
								'type'    => 'string',
								'enum'    => array( 'show', 'hide' ),
								'default' => 'show',
							),
							'match'      => array(
								'type'    => 'string',
								'enum'    => array( 'all', 'any' ),
								'default' => 'all',
							),
							'rules'      => array(
								'type'     => 'array',
								'maxItems' => 10,
								'items'    => array(
									'type'                 => 'object',
									'properties'           => array(
										'field_name' => $field_name,
										'operator'   => array(
											'type' => 'string',
											'enum' => array( 'is', 'is_not', 'contains', 'empty', 'not_empty', 'greater_than', 'less_than' ),
										),
										'value'      => array(
											'type'      => 'string',
											'maxLength' => 200,
										),
									),
									'required'             => array( 'field_name', 'operator' ),
									'additionalProperties' => false,
								),
							),
						),
						'required'    => array( 'form_id', 'field_name', 'rules' ),
						'output'      => $detail,
						'confirm'     => function ( $input ) {
							return 'publish' === get_post_status( $input['form_id'] ?? 0 );
						},
						'preview'     => array( 'UR_Abilities_Forms', 'preview_set_field_conditional_logic' ),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Forms', 'set_field_conditional_logic' ),
					),
					'list-form-templates'         => array(
						'label'       => __( 'List form templates', 'user-registration' ),
						'description' => __( 'List the templates a new registration form can start from, as on the Add New form screen. Templates that need a higher plan are marked as not available. Also says whether another form may be created.', 'user-registration' ),
						'output'      => self::object_schema(
							array(
								'items'           => array(
									'type'  => 'array',
									'items' => self::object_schema(
										array(
											'slug'      => $string,
											'title'     => $string,
											'pro'       => array( 'type' => 'boolean' ),
											'plans'     => array(
												'type'  => 'array',
												'items' => $string,
											),
											'addons'    => array(
												'type'  => 'array',
												'items' => $string,
											),
											'available' => array( 'type' => 'boolean' ),
										)
									),
								),
								'can_create_form' => array( 'type' => 'boolean' ),
							)
						),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_form_templates' ),
					),
					'create-form'                 => array(
						'label'       => __( 'Create registration form', 'user-registration' ),
						'description' => __( 'Create a registration form from a template with a title, like Add New on the forms screen. The form starts as a draft for the admin to check and publish. A second form needs the Multiple Registration module.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'title'    => $label,
							'template' => array(
								'maxLength' => 100,
								'default'   => 'blank',
							) + $key,
						),
						'required'    => array( 'title' ),
						'output'      => $detail,
						'caps'        => array( 'read_private_user_registrations' ),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'create_form' ),
					),
					'add-form-field'              => array(
						'label'       => __( 'Add form field', 'user-registration' ),
						'description' => __( 'Add a field to a form and save it like the form builder. It goes after after_field, or at the end of the form. type is one of this site\'s field types, for example text, email, select or checkbox; Pro fields need Pro and password fields cannot be added. An invite_code field stays locked until a code is tied to the form: pass code to link an existing one, or create or generate codes first. list-invite-codes shows the raw list.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id'     => $id,
							'type'        => $key,
							'after_field' => $field_name,
							'code'        => $invite_code,
						) + $field_changes,
						'required'    => array( 'form_id', 'type' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'add_form_field' ),
					),
					'list-invite-codes'           => array(
						'label'       => __( 'List invite codes', 'user-registration' ),
						'description' => __( 'List invite codes, and a raw list of every matching code, like the Invite Codes screen. Pass form_id to see only the codes tied to that form. The Invite Codes addon must be active. Invite codes work like passwords, so this needs Allow Changes to be on.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array( 'form_id' => $id ) + $pagination,
						'output'      => $invite_page,
						'permission'  => array( __CLASS__, 'settings_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_invite_codes' ),
					),
					'create-invite-code'          => array(
						'label'       => __( 'Create invite code', 'user-registration' ),
						'description' => __( 'Add one invite code and tie it to a form, like Add New on the Invite Codes screen. Leave user_limit and expiry_date empty for no limit and no expiry. Set override_role and role to give people who use the code a role other than the form role. A role that can manage the site is refused. The code can use letters, numbers, hyphens and underscores. To change a code that already exists, use update-invite-code.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'code'        => $invite_code,
							'form_id'     => $id,
							'user_limit'  => $invite_limit,
							'expiry_date' => $invite_expiry,
						) + $invite_role,
						'required'    => array( 'code', 'form_id' ),
						'output'      => $invite_item,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'create_invite_code' ),
					),
					'generate-invite-codes'       => array(
						'label'       => __( 'Generate invite codes', 'user-registration' ),
						'description' => __( 'Generate random invite codes and tie them to a form, like Generate Random Codes. count is how many, from 1 to 50. prefix is optional. Each code is the prefix plus five letters. user_limit, expiry_date, override_role and role apply to every code, as on that screen.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id'     => $id,
							'count'       => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 50,
							),
							'prefix'      => $invite_code,
							'user_limit'  => $invite_limit,
							'expiry_date' => $invite_expiry,
						) + $invite_role,
						'required'    => array( 'form_id', 'count' ),
						'output'      => self::object_schema(
							array(
								'items' => array(
									'type'  => 'array',
									'items' => $invite_item,
								),
								'raw'   => $string,
							)
						),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'generate_invite_codes' ),
					),
					'link-invite-code'            => array(
						'label'       => __( 'Link invite code', 'user-registration' ),
						'description' => __( 'Tie an existing invite code to a form, like Select Form on the Invite Codes screen. A code belongs to one form, so this moves it if it was tied to another. The field on that form can then be unlocked.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'code'    => $invite_code,
							'form_id' => $id,
						),
						'required'    => array( 'code', 'form_id' ),
						'output'      => $invite_item,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'link_invite_code' ),
					),
					'update-invite-code'          => array(
						'label'       => __( 'Update invite code', 'user-registration' ),
						'description' => __( 'Change an invite code, like Edit on the Invite Codes screen. Pass code for the one to change. new_code renames it. form_id moves it to a form. user_limit null and an empty expiry_date clear the limit and the expiry. override_role false keeps the form role. Only the values you pass change, and how many people have already used the code stays.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'code'        => $invite_code,
							'new_code'    => $invite_code,
							'form_id'     => $id,
							'user_limit'  => $invite_limit,
							'expiry_date' => $invite_expiry,
						) + $invite_role,
						'required'    => array( 'code' ),
						'output'      => $invite_item,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_invite_code' ),
					),
					'delete-invite-codes'         => array(
						'label'       => __( 'Delete invite codes', 'user-registration' ),
						'description' => __( 'Delete one invite code, or several, like Delete and the bulk delete on the Invite Codes screen. People can no longer register with those codes. Shows a preview first.', 'user-registration' ),
						'level'       => 'delete',
						'confirm'     => true,
						'input'       => array(
							'codes' => array(
								'type'     => 'array',
								'minItems' => 1,
								'maxItems' => 100,
								'items'    => $invite_code,
							),
						),
						'required'    => array( 'codes' ),
						'output'      => self::object_schema(
							array(
								'deleted' => $count,
								'codes'   => array(
									'type'  => 'array',
									'items' => $string,
								),
							)
						),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_delete_invite_codes' ),
						'execute'     => array( 'UR_Abilities_Data', 'delete_invite_codes' ),
					),
					'import-invite-codes'         => array(
						'label'       => __( 'Import invite codes', 'user-registration' ),
						'description' => __( 'Add invite codes from a list and tie them to a form, like Import Invite Codes. Each item has a code and can set user_limit, expiry_date and role. A code that already exists is left as it is. Up to 200 codes.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id' => $id,
							'codes'   => array(
								'type'     => 'array',
								'minItems' => 1,
								'maxItems' => 200,
								'items'    => array(
									'type'                 => 'object',
									'properties'           => array(
										'code'        => $invite_code,
										'user_limit'  => $invite_limit,
										'expiry_date' => $invite_expiry,
										'role'        => $key,
									),
									'required'             => array( 'code' ),
									'additionalProperties' => false,
								),
							),
						),
						'required'    => array( 'form_id', 'codes' ),
						'output'      => self::object_schema(
							array(
								'items'   => array(
									'type'  => 'array',
									'items' => $invite_item,
								),
								'skipped' => array(
									'type'  => 'array',
									'items' => $string,
								),
								'raw'     => $string,
							)
						),
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'import_invite_codes' ),
					),
					'update-form-field'           => array(
						'label'       => __( 'Update form field', 'user-registration' ),
						'description' => __( 'Change a field\'s label, required setting, placeholder, description or choices, and save the form like the form builder. Nothing else about the field changes.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id'    => $id,
							'field_name' => $field_name,
						) + $field_changes,
						'required'    => array( 'form_id', 'field_name' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_form_field' ),
					),
					'move-form-field'             => array(
						'label'       => __( 'Move form field', 'user-registration' ),
						'description' => __( 'Move a field to just after after_field, or to the top of the form when after_field is left out, and save the form like the form builder.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id'     => $id,
							'field_name'  => $field_name,
							'after_field' => $field_name,
						),
						'required'    => array( 'form_id', 'field_name' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'move_form_field' ),
					),
					'set-form-layout'             => array(
						'label'       => __( 'Set form layout', 'user-registration' ),
						'description' => __( 'Lay out a form\'s fields in rows of 1 to 3 columns, like the column picker in the form builder, and save it. rows lists each row; each row lists its columns; each column lists field names from top to bottom. Every field of the form must be placed once. Read the form first to see its fields and current layout.', 'user-registration' ),
						'level'       => 'write',
						'input'       => array(
							'form_id' => $id,
							'rows'    => array(
								'type'     => 'array',
								'minItems' => 1,
								'maxItems' => 100,
								'items'    => array(
									'type'     => 'array',
									'minItems' => 1,
									'maxItems' => 3,
									'items'    => array(
										'type'     => 'array',
										'minItems' => 1,
										'maxItems' => 100,
										'items'    => $field_name,
									),
								),
							),
						),
						'required'    => array( 'form_id', 'rows' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'set_form_layout' ),
					),
					'remove-form-field'           => array(
						'label'       => __( 'Remove form field', 'user-registration' ),
						'description' => __( 'Remove a field from a form and save it like the form builder. The preview refuses the email and password fields, because a registration form needs them. A form that creates the password itself can drop the password field. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array(
							'form_id'    => $id,
							'field_name' => $field_name,
						),
						'required'    => array( 'form_id', 'field_name' ),
						'output'      => $detail,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_remove_form_field' ),
						'execute'     => array( 'UR_Abilities_Data', 'remove_form_field' ),
					),
					'get-form-settings'           => array(
						'label'       => __( 'Get form settings', 'user-registration' ),
						'description' => __( 'Read the form settings AI assistants may change, the roles and login options allowed, and the shortcode that places the form on a page.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $form_settings_result,
						'permission'  => array( __CLASS__, 'forms_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_form_settings' ),
					),
					'update-form-settings'        => array(
						'label'       => __( 'Update form settings', 'user-registration' ),
						'description' => __( 'Change some settings of a form: login option, role of new members, redirect after sign-up, submit button label and success message position. Other settings stay as they are. Admin-level roles are never allowed. Email settings are not included. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array(
							'form_id'  => $id,
							'settings' => array(
								'type'                 => 'object',
								'properties'           => $form_settings['properties'],
								'additionalProperties' => false,
								'minProperties'        => 1,
							),
						),
						'required'    => array( 'form_id', 'settings' ),
						'output'      => $form_settings_result,
						'permission'  => array( __CLASS__, 'forms_write_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_update_form_settings' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_form_settings' ),
					),
				),
			),
			'members'     => array(
				'label'       => __( 'Members', 'user-registration' ),
				'description' => __( 'Lets AI assistants see registered members, their approval status and sign-up counts. The other switches let them approve, deny and resend the verification email, and delete a member.', 'user-registration' ),
				'groups'      => array(
					'view'         => array( 'label' => __( 'See members', 'user-registration' ) ),
					'approval'     => array(
						'label'     => __( 'Approve or deny members', 'user-registration' ),
						'abilities' => array( 'approve-member', 'deny-member' ),
					),
					'verification' => array(
						'label'     => __( 'Resend verification emails', 'user-registration' ),
						'abilities' => array( 'resend-verification-email' ),
					),
					'delete'       => array(
						'label'     => __( 'Delete members', 'user-registration' ),
						'abilities' => array( 'delete-member' ),
					),
				),
				'abilities'   => array(
					'get-registration-stats'    => array(
						'label'       => __( 'Get registration statistics', 'user-registration' ),
						'description' => __( 'Count form registrations by UTC day, form and current approval status. Defaults to 30 days; maximum 93 days and 10000 registrations. These are not historical status transitions or conversion analytics.', 'user-registration' ),
						'input'       => array(
							'date_from' => $date,
							'date_to'   => $date,
							'form_id'   => $id,
						),
						'output'      => $stats,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_registration_stats' ),
					),
					'list-members'              => array(
						'label'       => __( 'List registered members', 'user-registration' ),
						'description' => __( 'List users registered through a form or the membership module on this site. Filter by approval status or email verification to find members waiting for review; filtering scans at most 10000 members.', 'user-registration' ),
						'input'       => $pagination + array(
							'form_id'        => $id,
							'status'         => array(
								'type' => 'string',
								'enum' => array( 'approved', 'pending', 'denied' ),
							),
							'email_verified' => array( 'type' => 'boolean' ),
						),
						'output'      => self::page_schema( $member ),
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_members' ),
					),
					'get-member'                => array(
						'label'       => __( 'Get registered member', 'user-registration' ),
						'description' => __( 'Read a registered member and their subscriptions. Membership availability is reported explicitly.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $member_detail,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_member' ),
					),
					'approve-member'            => array(
						'caps'        => array( 'edit_users' ),
						'label'       => __( 'Approve member', 'user-registration' ),
						'description' => __( 'Approve a member who is waiting for approval or was denied, like the Approve button on the Users screen. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $member,
						'permission'  => array( __CLASS__, 'moderate_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_approve_member' ),
						'execute'     => array( 'UR_Abilities_Data', 'approve_member' ),
					),
					'deny-member'               => array(
						'caps'        => array( 'edit_users' ),
						'label'       => __( 'Deny member', 'user-registration' ),
						'description' => __( 'Deny a member so they cannot log in, like the Deny button on the Users screen. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $member,
						'permission'  => array( __CLASS__, 'moderate_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_deny_member' ),
						'execute'     => array( 'UR_Abilities_Data', 'deny_member' ),
					),
					'resend-verification-email' => array(
						'label'       => __( 'Resend verification email', 'user-registration' ),
						'description' => __( 'Send the email confirmation link again to a member who has not confirmed their email yet.', 'user-registration' ),
						'level'       => 'write',
						'caps'        => array( 'edit_users' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $member,
						'permission'  => array( __CLASS__, 'moderate_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'resend_verification_email' ),
					),
					'delete-member'             => array(
						'label'       => __( 'Delete member', 'user-registration' ),
						'description' => __( 'Permanently delete one member, like Delete on the Users screen. If they own posts or links, set content_to to the user who gets them, or delete_content to true. You can never delete yourself. Shows a preview first.', 'user-registration' ),
						'level'       => 'delete',
						'confirm'     => true,
						'input'       => array(
							'id'             => $id,
							'content_to'     => $id,
							'delete_content' => array( 'type' => 'boolean' ),
						),
						'required'    => array( 'id' ),
						'output'      => $deleted,
						'permission'  => array( __CLASS__, 'delete_members_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_delete_member' ),
						'execute'     => array( 'UR_Abilities_Data', 'delete_member' ),
					),
				),
			),
			'memberships' => array(
				'label'       => __( 'Memberships', 'user-registration' ),
				'description' => __( 'Lets AI assistants see your membership plans, plan groups and who is subscribed to them. The other switches let them create and edit plans and plan groups, assign a plan, extend a subscription or cancel one, and delete subscriptions, plans and plan groups.', 'user-registration' ),
				'groups'      => array(
					'view'   => array( 'label' => __( 'See plans and subscriptions', 'user-registration' ) ),
					'plans'  => array(
						'label'     => __( 'Create and edit plans and plan groups', 'user-registration' ),
						'abilities' => array( 'create-membership', 'update-membership', 'create-membership-group', 'update-membership-group' ),
					),
					'manage' => array(
						'label'     => __( 'Manage subscriptions', 'user-registration' ),
						'abilities' => array( 'assign-membership', 'extend-subscription', 'cancel-subscription' ),
					),
					'delete' => array(
						'label'     => __( 'Delete subscriptions and plans', 'user-registration' ),
						'abilities' => array( 'delete-subscription', 'delete-membership', 'delete-membership-group' ),
					),
				),
				'abilities'   => array(
					'list-memberships'        => array(
						'label'       => __( 'List membership plans', 'user-registration' ),
						'description' => __( 'List membership plans with price, billing period and the number of members with an active subscription.', 'user-registration' ),
						'input'       => $pagination,
						'output'      => self::page_schema( $plan ),
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_memberships' ),
					),
					'get-membership'          => array(
						'label'       => __( 'Get membership plan', 'user-registration' ),
						'description' => __( 'Read one membership plan in full: name, description, whether it is on, type, price, billing period, free trial, the role members get, the payment gateways members can pay with for it (the ones set up in Settings, Payment on a new site, the ones switched on for the plan on an older one) and how many members it has.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $plan_detail,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_membership' ),
					),
					'list-membership-groups'  => array(
						'label'       => __( 'List plan groups', 'user-registration' ),
						'description' => __( 'List plan groups with their plans and mode, newest first.', 'user-registration' ),
						'input'       => $pagination,
						'output'      => self::page_schema( $group_detail ),
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_membership_groups' ),
					),
					'get-membership-group'    => array(
						'label'       => __( 'Get plan group', 'user-registration' ),
						'description' => __( 'Read one plan group in full: its name, description, whether it is on, its mode (single, multiple or upgrade), its plans and, for an upgrade group, the upgrade type and the order of the plans from the lowest to the highest.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $group_detail,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_membership_group' ),
					),
					'create-membership'       => array(
						'label'       => __( 'Create membership plan', 'user-registration' ),
						'description' => __( 'Create a membership plan, like Add New on the Memberships screen. type is free, paid (one payment) or subscription (billed every billing_interval billing_period, which needs Pro). A paid plan needs an amount above 0. A subscription may have a free trial. On a new site members pay through the gateways set up in Settings, Payment, so a plan needs no gateway of its own. On a site that existed before, the gateways are chosen on the plan screen. If Stripe is connected, the plan is created there too. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => $plan_fields,
						'required'    => array( 'name', 'type' ),
						'output'      => $plan_detail,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_create_membership' ),
						'execute'     => array( 'UR_Abilities_Data', 'create_membership' ),
					),
					'update-membership'       => array(
						'label'       => __( 'Change membership plan', 'user-registration' ),
						'description' => __( 'Change a membership plan, like Save on the plan screen. Send only what should change. The price, type, billing period and trial only change on a plan nobody holds: a plan with active, pending or trial subscriptions keeps them, so make a new plan for new members instead. The name, description, role and on or off can always change. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array( 'id' => $id ) + $plan_fields,
						'required'    => array( 'id' ),
						'output'      => $plan_detail,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_update_membership' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_membership' ),
					),
					'create-membership-group' => array(
						'label'       => __( 'Create plan group', 'user-registration' ),
						'description' => __( 'Create a plan group from existing plans, like Add New on the Membership Groups screen. mode is single (a member holds one of its plans) or multiple (several at once). Use mode upgrade, with upgrade_type and upgrade_order, for a group where members can move up to higher plans. Multiple and upgrade groups need Pro with a Plus or higher plan. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => $group_fields,
						'required'    => array( 'name', 'plan_ids' ),
						'output'      => $group_detail,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_create_membership_group' ),
						'execute'     => array( 'UR_Abilities_Data', 'create_membership_group' ),
					),
					'update-membership-group' => array(
						'label'       => __( 'Change plan group', 'user-registration' ),
						'description' => __( 'Change a plan group, like Save on the Membership Groups screen. Send only what should change. plan_ids replaces the whole list of plans. To make or change an upgrade group, send mode upgrade with upgrade_type and upgrade_order. Multiple and upgrade groups need Pro with a Plus or higher plan. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array( 'id' => $id ) + $group_fields,
						'required'    => array( 'id' ),
						'output'      => $group_detail,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_update_membership_group' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_membership_group' ),
					),
					'list-subscriptions'      => array(
						'label'       => __( 'List membership subscriptions', 'user-registration' ),
						'description' => __( 'List subscriptions by status, plan, member or expiry date range, for example to find memberships that expire soon.', 'user-registration' ),
						'input'       => $pagination + array(
							'status'        => $key,
							'membership_id' => $id,
							'member_id'     => $id,
							'expiry_from'   => $date,
							'expiry_to'     => $date,
						),
						'output'      => self::page_schema( $subscription ),
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_subscriptions' ),
					),
					'assign-membership'       => array(
						'label'       => __( 'Assign membership plan', 'user-registration' ),
						'description' => __( 'Give a member a plan for free, active from today, like Add Subscription on the Subscriptions screen with a manual payment. Recurring plans need Pro and end after one billing period unless expiry_date is given. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array(
							'member_id'     => $id,
							'membership_id' => $id,
							'expiry_date'   => $date,
						),
						'required'    => array( 'member_id', 'membership_id' ),
						'output'      => $subscription,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_assign_membership' ),
						'execute'     => array( 'UR_Abilities_Data', 'assign_membership' ),
					),
					'extend-subscription'     => array(
						'label'       => __( 'Extend subscription', 'user-registration' ),
						'description' => __( 'Move an active subscription\'s expiry date later, like editing it on the Subscriptions screen. Needs Pro for recurring plans, and not for subscriptions billed by a payment gateway such as Stripe or PayPal. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array(
							'id'          => $id,
							'expiry_date' => $date,
						),
						'required'    => array( 'id', 'expiry_date' ),
						'output'      => $subscription,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_extend_subscription' ),
						'execute'     => array( 'UR_Abilities_Data', 'extend_subscription' ),
					),
					'cancel-subscription'     => array(
						'label'       => __( 'Cancel subscription', 'user-registration' ),
						'description' => __( 'Cancel an active subscription the same way members cancel their own: billing stops at the payment gateway and paid access lasts until the expiry date. Recurring plans need Pro. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $subscription,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_cancel_subscription' ),
						'execute'     => array( 'UR_Abilities_Data', 'cancel_subscription' ),
					),
					'delete-subscription'     => array(
						'label'       => __( 'Delete subscription', 'user-registration' ),
						'description' => __( 'Permanently delete one subscription, like Delete on the Subscriptions screen: it is cancelled at the payment gateway right away first, without emailing the member. Recurring plans need Pro. Shows a preview first.', 'user-registration' ),
						'level'       => 'delete',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $deleted,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_delete_subscription' ),
						'execute'     => array( 'UR_Abilities_Data', 'delete_subscription' ),
					),
					'delete-membership'       => array(
						'label'       => __( 'Delete membership plan', 'user-registration' ),
						'description' => __( 'Permanently delete one plan, like Delete on the Memberships screen. Refused while any member has an active, pending or trial subscription to it. Recurring plans need Pro. Shows a preview first.', 'user-registration' ),
						'level'       => 'delete',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $deleted,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_delete_membership' ),
						'execute'     => array( 'UR_Abilities_Data', 'delete_membership' ),
					),
					'delete-membership-group' => array(
						'label'       => __( 'Delete plan group', 'user-registration' ),
						'description' => __( 'Permanently delete one plan group, like Delete on the Membership Groups screen. Refused while a registration form uses it. Shows a preview first.', 'user-registration' ),
						'level'       => 'delete',
						'confirm'     => true,
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $deleted,
						'permission'  => array( __CLASS__, 'subscriptions_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_delete_membership_group' ),
						'execute'     => array( 'UR_Abilities_Data', 'delete_membership_group' ),
					),
				),
			),
			'payments'    => array(
				'label'       => __( 'Payments', 'user-registration' ),
				'description' => __( 'Lets AI assistants see membership payments, registration form payments and revenue totals.', 'user-registration' ),
				'gate'        => 'modules',
				'groups'      => array(
					'view' => array( 'label' => __( 'See payments and revenue', 'user-registration' ) ),
				),
				'abilities'   => array(
					'list-orders'         => array(
						'label'       => __( 'List membership payments', 'user-registration' ),
						'description' => __( 'List membership payments, newest first, by status, gateway, plan or payment date range.', 'user-registration' ),
						'input'       => $pagination + array(
							'status'        => $key,
							'gateway'       => $key,
							'membership_id' => $id,
							'date_from'     => $date,
							'date_to'       => $date,
						),
						'output'      => self::page_schema( $order ),
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_orders' ),
					),
					'get-order'           => array(
						'label'       => __( 'Get membership payment', 'user-registration' ),
						'description' => __( 'Read one membership payment with its subscription status and dates.', 'user-registration' ),
						'input'       => array( 'id' => $id ),
						'required'    => array( 'id' ),
						'output'      => $order_detail,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_order' ),
					),
					'get-revenue-summary' => array(
						'label'       => __( 'Get revenue summary', 'user-registration' ),
						'description' => __( 'Add up membership payments for a date range, 30 days by default and at most 366 days. Revenue counts completed payments only, while order counts include every status. Orders are also counted and added up by status, for example failed or refunded, and by plan.', 'user-registration' ),
						'input'       => array(
							'date_from'     => $date,
							'date_to'       => $date,
							'membership_id' => $id,
						),
						'output'      => $revenue_summary,
						'permission'  => array( __CLASS__, 'members_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_revenue_summary' ),
					),
				),
			),
			'settings'    => array(
				'label'       => __( 'Global settings', 'user-registration' ),
				'description' => __( 'Lets AI assistants read the plugin\'s settings pages, with secrets only shown as set or not set. The other switches let them change a setting, but never a secret, the license or the tools.', 'user-registration' ),
				'groups'      => array(
					'view'   => array( 'label' => __( 'See settings', 'user-registration' ) ),
					'change' => array(
						'label'     => __( 'Change settings', 'user-registration' ),
						'abilities' => array( 'update-setting' ),
					),
				),
				'abilities'   => array(
					'list-settings'      => array(
						'label'       => __( 'List settings', 'user-registration' ),
						'description' => __( 'List the global settings from the plugin\'s settings pages, with where each is shown, its value and its choices. Secrets such as payment keys only say whether they are set. Filter by tab or by words.', 'user-registration' ),
						'input'       => array(
							'tab'    => $key,
							'search' => array(
								'type'      => 'string',
								'maxLength' => 100,
							),
						),
						'output'      => self::object_schema(
							array(
								'items' => array(
									'type'  => 'array',
									'items' => $setting,
								),
							)
						),
						'permission'  => array( __CLASS__, 'settings_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_settings' ),
					),
					'get-setting'        => array(
						'label'       => __( 'Get setting', 'user-registration' ),
						'description' => __( 'Read one global setting by its ID.', 'user-registration' ),
						'input'       => array( 'id' => $setting_id ),
						'required'    => array( 'id' ),
						'output'      => $setting,
						'permission'  => array( __CLASS__, 'settings_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_setting' ),
					),
					'get-site-assistant' => array(
						'label'       => __( 'Get Site Assistant checklist', 'user-registration' ),
						'description' => __( 'Read the Site Assistant checklist: the setup steps of the plugin, such as registration being switched on, a default form, the required pages, emails, a test email, spam protection and payment setup. Each step says whether it is done and what is missing. It only reads, nothing is changed, and secrets such as payment keys are never shown.', 'user-registration' ),
						'input'       => array(),
						'output'      => self::object_schema(
							array(
								'pending'  => $count,
								'all_done' => array( 'type' => 'boolean' ),
								'page_url' => $string,
								'steps'    => array(
									'type'  => 'array',
									'items' => self::object_schema(
										array(
											'id'     => $string,
											'label'  => $string,
											'done'   => array( 'type' => 'boolean' ),
											'detail' => $string,
										)
									),
								),
							)
						),
						'permission'  => array( __CLASS__, 'settings_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'get_site_assistant' ),
					),
					'update-setting'     => array(
						'label'       => __( 'Update setting', 'user-registration' ),
						'description' => __( 'Change one global setting, with the same checks and cleaning as saving the settings screen. Only change the site-wide content restriction message (user_registration_content_restriction_message) when the person asks to change that site-wide message. For a message on one content rule, use update-content-rule with action type message instead. The value must fit the setting: true or false for a switch, one of the choices for a list, a page ID for a page. Secrets, the license and tools cannot be changed. Settings that affect logging in, roles or pages show a preview first.', 'user-registration' ),
						'level'       => 'write',
						'confirm'     => array( 'UR_Abilities_Data', 'setting_needs_confirmation' ),
						'input'       => array(
							'id'    => $setting_id,
							'value' => array( 'type' => array( 'string', 'number', 'boolean', 'array' ) ),
						),
						'required'    => array( 'id', 'value' ),
						'output'      => $setting,
						'permission'  => array( __CLASS__, 'settings_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_update_setting' ),
						'execute'     => array( 'UR_Abilities_Data', 'update_setting' ),
					),
				),
			),
			'modules'     => array(
				'label'       => __( 'Modules and addons', 'user-registration' ),
				'description' => __( 'Lets AI assistants see which modules and addons the site can use, turn them on or off, and use the features of the ones that are on, such as payments, coupons and content rules.', 'user-registration' ),
				'groups'      => array(
					'view'   => array( 'label' => __( 'See modules and addons', 'user-registration' ) ),
					'switch' => array(
						'label'     => __( 'Turn modules on or off', 'user-registration' ),
						'abilities' => array( 'enable-module', 'disable-module' ),
					),
				),
				'abilities'   => array(
					'list-modules'   => array(
						'label'       => __( 'List modules and addons', 'user-registration' ),
						'description' => __( 'List the modules and addons, as on the Modules and Addons screen: whether each is active, inactive or not installed, the lowest plan that includes it, and whether this site\'s plan allows it. Filter by type or status.', 'user-registration' ),
						'input'       => $pagination + array(
							'type'   => array(
								'type' => 'string',
								'enum' => array( 'module', 'addon' ),
							),
							'status' => array(
								'type' => 'string',
								'enum' => array( 'active', 'inactive', 'not-installed' ),
							),
						),
						'output'      => self::page_schema( $module ),
						'permission'  => array( __CLASS__, 'modules_permission' ),
						'execute'     => array( 'UR_Abilities_Data', 'list_modules' ),
					),
					'enable-module'  => array(
						'label'       => __( 'Turn on a module or addon', 'user-registration' ),
						'description' => __( 'Turn on a module, or install and activate an addon, like the Modules and Addons screen. An addon that is not on the site yet is downloaded and then switched on. A module or addon the site\'s plan does not include is refused with the plan it needs.', 'user-registration' ),
						'level'       => 'write',
						'idempotent'  => true,
						// Turning on a module that is already on the site needs no preview. Downloading an addon does.
						'confirm'     => array( 'UR_Abilities_Data', 'enable_module_needs_confirmation' ),
						'input'       => array( 'slug' => $module_slug ),
						'required'    => array( 'slug' ),
						'output'      => $module,
						'permission'  => array( __CLASS__, 'enable_module_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_enable_module' ),
						'execute'     => array( 'UR_Abilities_Data', 'enable_module' ),
					),
					'disable-module' => array(
						'label'       => __( 'Turn off a module or addon', 'user-registration' ),
						'description' => __( 'Turn off a module, or deactivate an installed addon, like the Deactivate button on the Modules and Addons screen. Data stays saved, but the feature stops working until it is turned on again. Shows a preview first.', 'user-registration' ),
						'level'       => 'write',
						'idempotent'  => true,
						'confirm'     => true,
						'input'       => array( 'slug' => $module_slug ),
						'required'    => array( 'slug' ),
						'output'      => $module,
						'permission'  => array( __CLASS__, 'modules_permission' ),
						'preview'     => array( 'UR_Abilities_Data', 'preview_disable_module' ),
						'execute'     => array( 'UR_Abilities_Data', 'disable_module' ),
					),
				),
			),
		);
	}

	/**
	 * Build a closed object schema.
	 *
	 * @param array $properties Properties.
	 * @return array
	 */
	public static function object_schema( $properties ) {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Build a paginated response schema.
	 *
	 * @param array $item Item schema.
	 * @return array
	 */
	public static function page_schema( $item ) {
		return self::object_schema(
			array(
				'items'    => array(
					'type'  => 'array',
					'items' => $item,
				),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			)
		);
	}

	/**
	 * Match the form administration capability and object access.
	 *
	 * @param array $input Input.
	 * @return bool
	 */
	public static function forms_permission( $input ) {
		return current_user_can( 'manage_user_registration' ) && ( empty( $input['id'] ) || current_user_can( 'edit_post', $input['id'] ) );
	}

	/**
	 * Match the capability the settings screen asks for.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function settings_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Match the capability the form builder asks for to create or save a form.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Input.
	 * @return bool
	 */
	public static function forms_write_permission( $input ) {
		$input = is_array( $input ) ? $input : array();

		return current_user_can( 'manage_options' ) && self::forms_permission( array( 'id' => $input['form_id'] ?? ( $input['id'] ?? 0 ) ) );
	}

	/**
	 * Require both registration administration and user-list access.
	 *
	 * @return bool
	 */
	public static function members_permission() {
		return current_user_can( 'manage_user_registration' ) && current_user_can( 'list_users' );
	}

	/**
	 * Match the capability the Users screen asks for to approve, deny or resend.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function moderate_permission() {
		return self::members_permission() && current_user_can( 'promote_users' );
	}

	/**
	 * Match the capability the Subscriptions screen asks for to add or edit a subscription.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function subscriptions_permission() {
		return self::members_permission() && current_user_can( 'manage_options' );
	}

	/**
	 * Match the capability the Users screen asks for to delete members.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function delete_members_permission() {
		return self::members_permission() && current_user_can( 'delete_users' );
	}

	/**
	 * Match the capability the Modules and Addons screen asks for to turn a module or addon on or off.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function modules_permission() {
		return current_user_can( 'manage_user_registration' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Same rights as the Modules screen, and the install right when the addon still has to be downloaded.
	 *
	 * Asking for the install right here lends it to the AI user for this call only.
	 *
	 * @since 5.3.4
	 *
	 * @param array|null $input Validated input.
	 * @return bool
	 */
	public static function enable_module_permission( $input = null ) {
		if ( ! self::modules_permission() ) {
			return false;
		}

		$slug = is_array( $input ) ? sanitize_key( (string) ( $input['slug'] ?? '' ) ) : '';

		if ( '' !== $slug && UR_Abilities_Modules::addon_needs_install( $slug ) ) {
			return current_user_can( 'install_plugins' );
		}

		return true;
	}
}
