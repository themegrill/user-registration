<?php
/**
 * AI abilities for content access rules.
 *
 * @package UserRegistrationContentRestriction
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the Content rules area to the AI abilities. Every change goes through the Content Access Rules API that the
 * rules screen uses, and every explanation through the same access check the site applies.
 */
class URCR_Abilities {

	/** Condition types the AI may use, matched by urcr_is_allow_access(). */
	const CONDITION_TYPES = array( 'roles', 'capabilities', 'user_state', 'membership', 'email_domain', 'registration_source', 'post_count', 'profile_completeness' );

	/** Target types the AI may use, matched by urcr_is_target_post(). */
	const TARGET_TYPES = array( 'wp_pages', 'wp_posts', 'post_types', 'taxonomy', 'whole_site' );

	/** Actions the AI may set for visitors who are kept out. */
	const ACTION_TYPES = array( 'message', 'redirect', 'local_page' );

	/**
	 * Add the area. The rules engine and the restriction on the site load whether or not the Content Restriction module is
	 * on, and memberships keep a rule each, so the AI can always see the rules.
	 *
	 * @since 5.3.4
	 */
	public static function init() {
		add_filter( 'user_registration_ability_areas', array( __CLASS__, 'add_area' ) );
	}

	/**
	 * Add the Content rules area to the AI ability areas.
	 *
	 * @since 5.3.4
	 *
	 * @param array $areas Areas keyed by slug.
	 * @return array
	 */
	public static function add_area( $areas ) {
		if ( ! class_exists( 'UR_Abilities' ) ) {
			return $areas;
		}

		$id     = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$string = array( 'type' => 'string' );
		$rule   = UR_Abilities::object_schema(
			array(
				'id'              => $id,
				'title'           => $string,
				'enabled'         => array( 'type' => 'boolean' ),
				'access'          => $string,
				'condition_logic' => $string,
				'conditions'      => array( 'type' => 'array' ),
				'targets'         => array( 'type' => 'array' ),
				'action'          => array( 'type' => 'object' ),
				'rule_type'       => $string,
				'whole_site'      => array( 'type' => 'boolean' ),
			)
		);
		$fields = array(
			'title'           => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'access'          => array(
				'type'        => 'string',
				'enum'        => array( 'access', 'restrict' ),
				'description' => 'access: users who meet the conditions may see the targets. restrict: users who meet the conditions are kept out.',
			),
			'condition_logic' => array(
				'type' => 'string',
				'enum' => array( 'AND', 'OR', 'NOT' ),
			),
			'conditions'      => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 20,
				'items'    => UR_Abilities::object_schema(
					array(
						'type'  => array(
							'type' => 'string',
							'enum' => self::CONDITION_TYPES,
						),
						'value' => array(
							'type'        => array( 'string', 'integer', 'array' ),
							'maxLength'   => 500,
							'maxItems'    => 100,
							'items'       => array( 'type' => array( 'string', 'integer' ) ),
							'description' => 'roles, capabilities, membership (plan IDs) and registration_source take a list; user_state takes logged-in or logged-out; email_domain a comma separated list; post_count and profile_completeness a number.',
						),
					)
				),
			),
			'targets'         => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 20,
				'items'    => array(
					'type'                 => 'object',
					'properties'           => array(
						'type'     => array(
							'type' => 'string',
							'enum' => self::TARGET_TYPES,
						),
						'values'   => array(
							'type'        => 'array',
							'maxItems'    => 500,
							'items'       => array( 'type' => array( 'string', 'integer' ) ),
							'description' => 'Page or post IDs, post type slugs, or term IDs. Leave out for whole_site.',
						),
						'taxonomy' => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					),
					'required'             => array( 'type' ),
					'additionalProperties' => false,
				),
			),
			'action'          => array(
				'type'                 => 'object',
				'properties'           => array(
					'type'         => array(
						'type' => 'string',
						'enum' => self::ACTION_TYPES,
					),
					'message'      => array(
						'type'        => 'string',
						'maxLength'   => 5000,
						'description' => 'The rule\'s own message for visitors who are kept out, used with type message. Put any custom message here. It applies to this rule only and leaves the site-wide restriction message alone. For sign up and log in buttons use the smart tags {{sign_up}} and {{log_in}}, with the button text in text, for example {{sign_up text="Join now"}}. Do not write links or buttons as HTML for them.',
					),
					'redirect_url' => array(
						'type'      => 'string',
						'maxLength' => 2000,
					),
					'local_page'   => $id,
				),
				'required'             => array( 'type' ),
				'additionalProperties' => false,
			),
		);

		$areas['content-rules'] = array(
			'label'       => __( 'Content rules', 'user-registration' ),
			'description' => __( 'Lets AI assistants see your content access rules and explain why someone can or cannot see a page. The other switches let them create, change, switch on or off and copy rules, and delete a rule.', 'user-registration' ),
			'gate'        => 'modules',
			'groups'      => array(
				'view'   => array( 'label' => __( 'See rules and explain access', 'user-registration' ) ),
				'change' => array(
					'label'     => __( 'Create and change rules', 'user-registration' ),
					'abilities' => array( 'create-content-rule', 'update-content-rule', 'set-content-rule-status', 'duplicate-content-rule' ),
				),
				'trash'  => array(
					'label'     => __( 'Delete rules', 'user-registration' ),
					'abilities' => array( 'trash-content-rule' ),
				),
			),
			'abilities'   => array(
				'list-content-rules'      => array(
					'label'       => __( 'List content rules', 'user-registration' ),
					'description' => __( 'List the content access rules, newest first. The newest matching rule that keeps a visitor out decides what they see, and any matching rule that lets them in wins.', 'user-registration' ),
					'output'      => UR_Abilities::object_schema(
						array(
							'items' => array(
								'type'  => 'array',
								'items' => $rule,
							),
						)
					),
					'permission'  => array( __CLASS__, 'can_manage' ),
					'execute'     => array( __CLASS__, 'list_rules' ),
				),
				'get-content-rule'        => array(
					'label'       => __( 'Get content rule', 'user-registration' ),
					'description' => __( 'Read one content access rule: its conditions, targets and action.', 'user-registration' ),
					'input'       => array( 'id' => $id ),
					'required'    => array( 'id' ),
					'output'      => $rule,
					'permission'  => array( __CLASS__, 'can_manage' ),
					'execute'     => array( __CLASS__, 'get_rule' ),
				),
				'explain-content-access'  => array(
					'label'       => __( 'Explain content access', 'user-registration' ),
					'description' => __( 'Say whether a user, or a logged-out visitor when user_id is left out, can see a page or post, and which rule or setting decides it, using the same check the site applies.', 'user-registration' ),
					'input'       => array(
						'post_id' => $id,
						'user_id' => $id,
					),
					'required'    => array( 'post_id' ),
					'output'      => UR_Abilities::object_schema(
						array(
							'can_view'           => array( 'type' => 'boolean' ),
							'reason'             => $string,
							'deciding_rule_id'   => array( 'type' => 'integer' ),
							'deciding_rule'      => $string,
							'letting_in_rule_id' => array( 'type' => 'integer' ),
						)
					),
					'permission'  => array( __CLASS__, 'can_manage' ),
					'execute'     => array( __CLASS__, 'explain_access' ),
				),
				'create-content-rule'     => array(
					'label'       => __( 'Create content rule', 'user-registration' ),
					'description' => __( 'Create a content access rule, like the Content Access Rules screen. A rule that is on shows a preview first, because it changes who can see the pages it covers. For a custom message to visitors who are kept out, set the rule\'s own message: action type message with the text in message. That message belongs to this rule only. Do not change the site-wide restriction message setting for it. For sign up and log in buttons in the message use the smart tags {{sign_up}} and {{log_in}}, with the button text in text, for example {{sign_up text="Join now"}}. Do not write links for them.', 'user-registration' ),
					'level'       => 'write',
					'confirm'     => array( __CLASS__, 'needs_confirmation' ),
					'input'       => $fields,
					'required'    => array( 'title', 'access', 'conditions', 'targets', 'action' ),
					'output'      => $rule,
					'permission'  => array( __CLASS__, 'can_manage' ),
					'preview'     => array( __CLASS__, 'preview_save' ),
					'execute'     => array( __CLASS__, 'create_rule' ),
				),
				'update-content-rule'     => array(
					'label'       => __( 'Update content rule', 'user-registration' ),
					'description' => __( 'Change a content access rule, like the Content Access Rules screen. Only the given parts change. Changing a rule that is on, or leaving it on, shows a preview first. To change the message visitors see for this rule, give action type message with the new text in message. That is the rule\'s own message. Do not change the site-wide restriction message setting for it. For sign up and log in buttons use the smart tags {{sign_up}} and {{log_in}}, with the button text in text, for example {{log_in text="Sign in"}}. Do not write links for them.', 'user-registration' ),
					'level'       => 'write',
					'confirm'     => array( __CLASS__, 'needs_confirmation' ),
					'input'       => array( 'id' => $id ) + $fields,
					'required'    => array( 'id' ),
					'output'      => $rule,
					'permission'  => array( __CLASS__, 'can_manage' ),
					'preview'     => array( __CLASS__, 'preview_save' ),
					'execute'     => array( __CLASS__, 'update_rule' ),
				),
				'set-content-rule-status' => array(
					'label'       => __( 'Switch content rule on or off', 'user-registration' ),
					'description' => __( 'Switch a content access rule on or off. Switching a rule on or off changes who can see the pages it covers, so it shows a preview first.', 'user-registration' ),
					'level'       => 'write',
					'confirm'     => array( __CLASS__, 'needs_confirmation' ),
					'input'       => array(
						'id'      => $id,
						'enabled' => array( 'type' => 'boolean' ),
					),
					'required'    => array( 'id', 'enabled' ),
					'output'      => $rule,
					'permission'  => array( __CLASS__, 'can_manage' ),
					'preview'     => array( __CLASS__, 'preview_status' ),
					'execute'     => array( __CLASS__, 'set_status' ),
				),
				'duplicate-content-rule'  => array(
					'label'       => __( 'Copy content rule', 'user-registration' ),
					'description' => __( 'Make a copy of a content access rule, like Duplicate on the Content Access Rules screen. Membership rules cannot be copied.', 'user-registration' ),
					'level'       => 'write',
					'input'       => array( 'id' => $id ),
					'required'    => array( 'id' ),
					'output'      => $rule,
					'permission'  => array( __CLASS__, 'can_manage' ),
					'execute'     => array( __CLASS__, 'duplicate_rule' ),
				),
				'trash-content-rule'      => array(
					'label'       => __( 'Delete content rule', 'user-registration' ),
					'description' => __( 'Delete a content access rule, like Delete on the Content Access Rules screen. It cannot be restored from that screen, so switch a rule off instead to keep it. Membership rules cannot be deleted. Shows a preview first.', 'user-registration' ),
					'level'       => 'delete',
					'confirm'     => true,
					'input'       => array( 'id' => $id ),
					'required'    => array( 'id' ),
					'output'      => UR_Abilities::object_schema(
						array(
							'id'      => $id,
							'trashed' => array( 'type' => 'boolean' ),
						)
					),
					'permission'  => array( __CLASS__, 'can_manage' ),
					'preview'     => array( __CLASS__, 'preview_trash' ),
					'execute'     => array( __CLASS__, 'trash_rule' ),
				),
			),
		);

		return $areas;
	}

	/**
	 * Match the capability the Content Access Rules API asks for.
	 *
	 * @since 5.3.4
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * List the rules through the rules API.
	 *
	 * @since 5.3.4
	 *
	 * @return array|WP_Error
	 */
	public static function list_rules() {
		$data = self::api( 'get_rules' );

		return is_wp_error( $data ) ? $data : array( 'items' => array_map( array( __CLASS__, 'rule' ), $data['rules'] ) );
	}

	/**
	 * Read one rule through the rules API.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_rule( $input ) {
		$data = self::api( 'get_rule', array( 'id' => $input['id'] ) );

		return is_wp_error( $data ) ? $data : self::rule( $data['rule'] );
	}

	/**
	 * Say whether a user can see a post, through the same check the site applies.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function explain_access( $input ) {
		$post = get_post( $input['post_id'] );

		if ( ! $post || 'trash' === $post->post_status ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Page or post not found.', 'user-registration' ) );
		}

		$user_id = isset( $input['user_id'] ) ? (int) $input['user_id'] : 0;

		if ( $user_id && ! get_userdata( $user_id ) ) {
			return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'User not found.', 'user-registration' ) );
		}

		$asker = get_current_user_id();

		// Check as that user, then switch straight back.
		wp_set_current_user( $user_id );

		try {
			$can_view = urcr_is_content_access_granted( $post );
			$resolved = urcr_resolve_access_rules( $post );
			$override = ur_string_to_bool( get_post_meta( $post->ID, 'urcr_meta_override_global_settings', true ) );
			$editor   = is_super_admin() || current_user_can( 'edit_post', $post->ID );
		} finally {
			wp_set_current_user( $asker );
		}

		$deciding = 0;
		$letting  = $resolved['post']['granting_rule_id'] ? $resolved['post']['granting_rule_id'] : $resolved['whole_site']['granting_rule_id'];

		if ( $editor ) {
			$reason = __( 'This user can edit the content or manage the site, and such users always see it.', 'user-registration' );
		} elseif ( urcr_is_page_excluded( $post->ID ) ) {
			$reason = __( 'This page is never restricted, for example the login or registration page.', 'user-registration' );
		} elseif ( $override ) {
			$reason = $can_view ? __( 'The page uses its own restriction settings instead of the rules, and the user meets them.', 'user-registration' ) : __( 'The page uses its own restriction settings instead of the rules, and the user does not meet them.', 'user-registration' );
		} elseif ( ! $resolved['post']['granted'] && $resolved['post']['rule_id'] ) {
			$deciding = $resolved['post']['rule_id'];
			$reason   = __( 'A rule for this content keeps the user out, and no rule for it lets them in. The newest such rule decides what they see.', 'user-registration' );
		} elseif ( ! $resolved['whole_site']['granted'] && ! $resolved['post']['granted'] && $resolved['whole_site']['rule_id'] ) {
			$deciding = $resolved['whole_site']['rule_id'];
			$reason   = __( 'A whole-site rule keeps the user out, and no rule lets them in.', 'user-registration' );
		} elseif ( $can_view ) {
			$reason = $letting ? __( 'The rules for this content let the user in.', 'user-registration' ) : __( 'No rule restricts this content for the user.', 'user-registration' );
		} else {
			$reason = __( 'No rule keeps the user out, but the site-wide members-only setting or a content drip schedule does.', 'user-registration' );
		}

		return array(
			'can_view'           => (bool) $can_view,
			'reason'             => $reason,
			'deciding_rule_id'   => (int) $deciding,
			'deciding_rule'      => $deciding ? wp_strip_all_tags( get_the_title( $deciding ) ) : '',
			'letting_in_rule_id' => (int) $letting,
		);
	}

	/**
	 * Whether a create, update or switch changes the effect of a rule that is on, or leaves one on.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	public static function needs_confirmation( $input ) {
		$current = ! empty( $input['id'] ) ? (array) self::rule_content( $input['id'] ) : array();
		$enabled = array_key_exists( 'enabled', $input ) ? (bool) $input['enabled'] : ( $current ? urcr_is_access_rule_enabled( $current ) : true );

		$was_on = $current && urcr_is_access_rule_enabled( $current );

		// Confirm by effect: a rule that is on after the change, or was on before it, changes who gets in.
		return $enabled || $was_on;
	}

	/**
	 * Describe a rule that is about to be saved.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Ability input.
	 * @return string|WP_Error
	 */
	public static function preview_save( $input ) {
		$content = self::content_for( $input );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		return sprintf(
			/* translators: %s: rule title. */
			__( 'Save the rule "%s". A rule that is on changes who can see the pages it covers, and one that covers the whole site is checked on every page.', 'user-registration' ),
			$input['title'] ?? ( ! empty( $input['id'] ) ? get_the_title( $input['id'] ) : '' )
		);
	}

	/**
	 * Describe switching a rule on or off.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Ability input.
	 * @return string|WP_Error
	 */
	public static function preview_status( $input ) {
		$found = self::rule_content( $input['id'] );

		if ( ! $found ) {
			return self::not_found();
		}

		return sprintf(
			/* translators: 1: on or off, 2: rule title. */
			__( 'Switch %1$s the rule "%2$s". This changes who can see the pages it covers, and switching a rule off can open them to visitors it kept out.', 'user-registration' ),
			! empty( $input['enabled'] ) ? __( 'on', 'user-registration' ) : __( 'off', 'user-registration' ),
			get_the_title( $input['id'] )
		);
	}

	/**
	 * Describe deleting a rule.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Ability input.
	 * @return string|WP_Error
	 */
	public static function preview_trash( $input ) {
		if ( ! self::rule_content( $input['id'] ) ) {
			return self::not_found();
		}

		return sprintf(
			/* translators: %s: rule title. */
			__( 'Delete the rule "%s", like Delete on the Content Access Rules screen. Its pages are no longer checked against it, and it cannot be restored from that screen. Switching it off instead keeps it on the list.', 'user-registration' ),
			get_the_title( $input['id'] )
		);
	}

	/**
	 * Create a rule through the rules API.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function create_rule( $input ) {
		$content = self::content_for( $input );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$data = self::api(
			'create_rule',
			array(
				'title'            => $input['title'],
				'access_rule_data' => $content,
			)
		);

		return is_wp_error( $data ) ? $data : self::get_rule( array( 'id' => $data['rule']['id'] ) );
	}

	/**
	 * Give a membership's own rule more content to open up, like the Access tab of the plan does.
	 *
	 * The rule is created when the plan has none. Targets already on it are kept.
	 *
	 * @since 5.3.5
	 *
	 * @param int     $membership_id Membership post ID.
	 * @param array[] $targets       Targets with `type`, `values` and, for a taxonomy, `taxonomy`.
	 * @return int|WP_Error Rule ID.
	 */
	public static function add_membership_targets( $membership_id, $targets ) {
		if ( ! function_exists( 'urcr_create_membership_rule' ) || ! function_exists( 'urcr_get_membership_rule_data' ) || ! function_exists( 'urcr_create_or_update_membership_rule' ) ) {
			return self::invalid( __( 'Membership access rules are not available on this site.', 'user-registration' ) );
		}

		urcr_create_membership_rule( $membership_id );

		$data = urcr_get_membership_rule_data( $membership_id );

		if ( ! $data ) {
			return self::invalid( __( 'The access rule of this membership could not be read.', 'user-registration' ) );
		}

		unset( $data['id'], $data['title'] );

		$next    = self::id_maker();
		$current = isset( $data['target_contents'] ) && is_array( $data['target_contents'] ) ? $data['target_contents'] : array();

		foreach ( $targets as $target ) {
			$built = self::target( $target, $next() );

			if ( is_wp_error( $built ) ) {
				return $built;
			}

			$current[] = $built;
		}

		$data['target_contents'] = $current;
		$rule_id                 = urcr_create_or_update_membership_rule(
			$membership_id,
			array(
				'access_rule_data' => $data,
			)
		);

		return $rule_id ? (int) $rule_id : self::invalid( __( 'The access rule of this membership could not be saved.', 'user-registration' ) );
	}

	/**
	 * Update a rule through the rules API, keeping the parts that were not given.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function update_rule( $input ) {
		$content = self::content_for( $input );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$params = array(
			'id'               => $input['id'],
			'access_rule_data' => $content,
		);

		if ( isset( $input['title'] ) ) {
			$params['title'] = $input['title'];
		}

		$data = self::api( 'update_rule', $params );

		return is_wp_error( $data ) ? $data : self::get_rule( array( 'id' => $input['id'] ) );
	}

	/**
	 * Switch a rule on or off through the rules API.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function set_status( $input ) {
		$data = self::api(
			'toggle_rule_status',
			array(
				'id'      => $input['id'],
				'enabled' => $input['enabled'] ? 'true' : 'false',
			)
		);

		return is_wp_error( $data ) ? $data : self::get_rule( array( 'id' => $input['id'] ) );
	}

	/**
	 * Copy a rule through the rules API.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function duplicate_rule( $input ) {
		$data = self::api( 'duplicate_rule', array( 'id' => $input['id'] ) );

		return is_wp_error( $data ) ? $data : self::get_rule( array( 'id' => $data['rule_id'] ) );
	}

	/**
	 * Delete a rule through the rules API, the same way the Content Access Rules screen does.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function trash_rule( $input ) {
		$data = self::api(
			'delete_rule',
			array(
				'id'    => $input['id'],
				'force' => 'false',
			)
		);

		return is_wp_error( $data ) ? $data : array(
			'id'      => (int) $input['id'],
			'trashed' => true,
		);
	}

	/**
	 * Call a Content Access Rules API method the way the rules screen's requests reach it.
	 *
	 * @param string $method Method of URCR_Content_Access_Rules.
	 * @param array  $params Request parameters.
	 * @return array|WP_Error Response data, or an error when the API refused.
	 */
	private static function api( $method, $params = array() ) {
		if ( ! class_exists( 'URCR_Content_Access_Rules' ) ) {
			include_once __DIR__ . '/includes/RestApi/controllers/version1/class-urcr-content-access-rules.php';
		}

		$request = new WP_REST_Request();

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		// A rule is saved as JSON in the post content, which the HTML filter for the AI user would break. The message is
		// already cleaned with wp_kses_post() when the rule is built.
		$response = UR_Abilities_Common::save_without_html_filter(
			function () use ( $method, $request ) {
				return call_user_func( array( 'URCR_Content_Access_Rules', $method ), $request );
			}
		);

		$data = $response instanceof WP_REST_Response ? $response->get_data() : array();

		if ( empty( $data['success'] ) ) {
			$status = $response instanceof WP_REST_Response ? $response->get_status() : 500;

			return UR_Abilities_Error::make( 404 === $status ? 'ur_abilities_not_found' : 'ur_abilities_rule_failed', wp_strip_all_tags( (string) ( $data['message'] ?? __( 'The rule could not be saved.', 'user-registration' ) ) ), $status );
		}

		return $data;
	}

	/**
	 * Read a rule's stored content.
	 *
	 * @param int $id Rule ID.
	 * @return array|null An empty array when it is not a live rule, null when the rule exists but its saved content cannot be read.
	 */
	private static function rule_content( $id ) {
		$post = get_post( $id );

		if ( ! $post || 'urcr_access_rule' !== $post->post_type || 'trash' === $post->post_status ) {
			return array();
		}

		// Rules saved by some sites carry extra slashes, so the plain text and the unslashed text are both tried.
		foreach ( array( (string) $post->post_content, wp_unslash( (string) $post->post_content ) ) as $text ) {
			$content = json_decode( $text, true );

			if ( is_array( $content ) ) {
				return $content;
			}
		}

		return null;
	}

	/**
	 * Build the rule content the rules screen saves, from ability input over the current rule.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	private static function content_for( $input ) {
		$content = ! empty( $input['id'] ) ? self::rule_content( $input['id'] ) : array(
			'enabled'                   => true,
			'is_advanced_logic_enabled' => false,
		);

		// Never start from an empty rule by accident: saving it would wipe the conditions and targets and switch the rule off.
		// A rule that cannot be read can only be repaired by giving the whole rule, so nothing is lost without being asked.
		if ( null === $content ) {
			if ( ! isset( $input['access'], $input['conditions'], $input['targets'], $input['action'] ) ) {
				return self::invalid( __( 'The saved content of this rule could not be read, so nothing was changed. To repair it, give the whole rule again: access, conditions, targets and action. It comes back switched off, so switch it on after checking it. Or edit it on the Content Access Rules screen.', 'user-registration' ) );
			}

			// The old state is lost with the content, so the rule comes back switched off until it is switched on again.
			$content = array(
				'enabled'                   => false,
				'is_advanced_logic_enabled' => false,
			);
		}

		if ( ! empty( $input['id'] ) && ! $content ) {
			return self::not_found();
		}

		$next = self::id_maker();

		if ( isset( $input['access'] ) ) {
			$content['access_control'] = $input['access'];
		}

		if ( isset( $input['conditions'] ) ) {
			$conditions = array();

			foreach ( $input['conditions'] as $condition ) {
				$value = self::condition_value( $condition );

				if ( is_wp_error( $value ) ) {
					return $value;
				}

				$conditions[] = array(
					'type'  => $condition['type'],
					'id'    => $next(),
					'value' => $value,
				);
			}

			$content['logic_map'] = array(
				'type'       => 'group',
				'id'         => $content['logic_map']['id'] ?? $next(),
				'logic_gate' => $input['condition_logic'] ?? ( $content['logic_map']['logic_gate'] ?? 'OR' ),
				'conditions' => $conditions,
			);
		} elseif ( isset( $input['condition_logic'] ) && ! empty( $content['logic_map'] ) ) {
			$content['logic_map']['logic_gate'] = $input['condition_logic'];
		}

		if ( isset( $input['targets'] ) ) {
			$targets = array();

			foreach ( $input['targets'] as $target ) {
				$built = self::target( $target, $next() );

				if ( is_wp_error( $built ) ) {
					return $built;
				}

				$targets[] = $built;
			}

			$content['target_contents'] = $targets;
		}

		$access = $content['access_control'] ?? ( $content['actions'][0]['access_control'] ?? 'access' );

		if ( isset( $input['action'] ) ) {
			$action = self::action( $input['action'], $next() );

			if ( is_wp_error( $action ) ) {
				return $action;
			}

			$content['actions'] = array( $action );
		}

		if ( ! empty( $content['actions'][0] ) ) {
			$content['actions'][0]['access_control'] = $access;
		}

		return $content;
	}

	/**
	 * Check and clean a condition's value for its type.
	 *
	 * @param array $condition Condition with `type` and `value`.
	 * @return mixed|WP_Error
	 */
	private static function condition_value( $condition ) {
		$value = $condition['value'] ?? '';
		$list  = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $value ) ), 'strlen' ) );

		switch ( $condition['type'] ) {
			case 'roles':
				$unknown = array_diff( $list, array_keys( wp_roles()->roles ) );

				return $list && ! $unknown ? $list : self::invalid( __( 'Use existing role names for a roles condition.', 'user-registration' ) );
			case 'capabilities':
			case 'registration_source':
				return $list ? $list : self::invalid( __( 'Give at least one value for this condition.', 'user-registration' ) );
			case 'membership':
				$ids = array_values( array_filter( array_map( 'absint', $list ) ) );

				return $ids ? array_map( 'strval', $ids ) : self::invalid( __( 'Give membership plan IDs for a membership condition.', 'user-registration' ) );
			case 'user_state':
				return in_array( $value, array( 'logged-in', 'logged-out' ), true ) ? $value : self::invalid( __( 'user_state takes logged-in or logged-out.', 'user-registration' ) );
			case 'email_domain':
				return is_string( $value ) && '' !== trim( $value ) ? sanitize_text_field( $value ) : self::invalid( __( 'Give the email domains as a comma separated list.', 'user-registration' ) );
			default:
				return is_numeric( $value ) && $value >= 0 ? (int) $value : self::invalid( __( 'Give a number that is not negative.', 'user-registration' ) );
		}
	}

	/**
	 * Build a rule target the way the rules screen stores it.
	 *
	 * @param array  $target Target with `type`, `values` and, for a taxonomy, `taxonomy`.
	 * @param string $id     Generated ID.
	 * @return array|WP_Error
	 */
	private static function target( $target, $id ) {
		$built = array(
			'id'   => $id,
			'type' => $target['type'],
			'drip' => array(
				'activeType' => 'fixed_date',
				'value'      => array(
					'fixed_date' => array(
						'date' => '',
						'time' => '',
					),
					'days_after' => array( 'days' => 0 ),
				),
			),
		);

		if ( 'whole_site' === $target['type'] ) {
			return $built;
		}

		$values = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $target['values'] ?? array() ) ) ), 'strlen' ) );

		if ( ! $values ) {
			return self::invalid( __( 'Give the pages, posts, post types or terms this target covers.', 'user-registration' ) );
		}

		if ( 'taxonomy' === $target['type'] ) {
			if ( empty( $target['taxonomy'] ) || ! taxonomy_exists( $target['taxonomy'] ) ) {
				return self::invalid( __( 'A taxonomy target needs an existing taxonomy name.', 'user-registration' ) );
			}

			$built['taxonomy'] = sanitize_key( $target['taxonomy'] );
		}

		// Page and post IDs are matched as text, so they are stored as text like the rules screen does.
		$built['value'] = in_array( $target['type'], array( 'wp_pages', 'wp_posts' ), true ) ? array_map( 'strval', array_map( 'absint', $values ) ) : $values;

		return $built;
	}

	/**
	 * Build a rule action the way the rules screen stores it.
	 *
	 * @param array  $action Action with `type` and its detail.
	 * @param string $id     Generated ID.
	 * @return array|WP_Error
	 */
	private static function action( $action, $id ) {
		$labels = array(
			'message'    => __( 'Show Message', 'user-registration' ),
			'redirect'   => __( 'Redirect', 'user-registration' ),
			'local_page' => __( 'Redirect to a Local Page', 'user-registration' ),
		);

		if ( 'redirect' === $action['type'] && ! wp_http_validate_url( $action['redirect_url'] ?? '' ) ) {
			return self::invalid( __( 'A redirect needs a full web address.', 'user-registration' ) );
		}

		if ( 'local_page' === $action['type'] && 'publish' !== get_post_status( $action['local_page'] ?? 0 ) ) {
			return self::invalid( __( 'A local page redirect needs a published page.', 'user-registration' ) );
		}

		return array(
			'id'           => $id,
			'type'         => $action['type'],
			'label'        => $labels[ $action['type'] ],
			'message'      => 'message' === $action['type'] ? wp_kses_post( $action['message'] ?? '' ) : '',
			'redirect_url' => 'redirect' === $action['type'] ? esc_url_raw( $action['redirect_url'] ) : '',
			'local_page'   => 'local_page' === $action['type'] ? (string) absint( $action['local_page'] ) : '',
			'ur_form'      => '',
			'shortcode'    => array(
				'tag'  => '',
				'args' => '',
			),
		);
	}

	/**
	 * Return a function that hands out rule part IDs in the `x` + milliseconds style of the rules screen.
	 *
	 * @return callable
	 */
	private static function id_maker() {
		$base  = (int) ( microtime( true ) * 1000 );
		$count = 0;

		return function () use ( $base, &$count ) {
			++$count;

			return 'x' . ( $base + $count );
		};
	}

	/**
	 * Serialize only documented rule fields from a rules API rule.
	 *
	 * @param array $data Rule from the rules API.
	 * @return array
	 */
	private static function rule( $data ) {
		$content    = is_array( $data['content'] ?? null ) ? $data['content'] : array();
		$targets    = is_array( $content['target_contents'] ?? null ) ? $content['target_contents'] : array();
		$action     = $content['actions'][0] ?? array();
		$conditions = array();

		foreach ( (array) ( $content['logic_map']['conditions'] ?? array() ) as $condition ) {
			$conditions[] = array(
				'type'  => (string) ( $condition['type'] ?? '' ),
				'value' => $condition['value'] ?? null,
			);
		}

		return array(
			'id'              => (int) $data['id'],
			'title'           => wp_strip_all_tags( (string) $data['title'] ),
			'enabled'         => (bool) $data['enabled'],
			'access'          => (string) ( $data['access_control'] ?? 'access' ),
			'condition_logic' => (string) ( $content['logic_map']['logic_gate'] ?? 'OR' ),
			'conditions'      => $conditions,
			'targets'         => array_map(
				function ( $target ) {
					$target = urcr_normalize_taxonomy_target( $target );

					return array_filter(
						array(
							'type'     => (string) ( $target['type'] ?? '' ),
							'values'   => array_values( (array) ( $target['value'] ?? array() ) ),
							'taxonomy' => (string) ( $target['taxonomy'] ?? '' ),
						),
						function ( $part ) {
							return array() !== $part && '' !== $part;
						}
					);
				},
				$targets
			),
			'action'          => array_filter(
				array(
					'type'         => (string) ( $action['type'] ?? '' ),
					'message'      => (string) ( $action['message'] ?? '' ),
					'redirect_url' => (string) ( $action['redirect_url'] ?? '' ),
					'local_page'   => (int) ( $action['local_page'] ?? 0 ),
				)
			),
			'rule_type'       => (string) ( get_post_meta( $data['id'], 'urcr_rule_type', true ) ? get_post_meta( $data['id'], 'urcr_rule_type', true ) : 'custom' ),
			'whole_site'      => in_array( 'whole_site', wp_list_pluck( $targets, 'type' ), true ),
		);
	}

	/**
	 * Return a uniform bad-input error.
	 *
	 * @param string $message Problem.
	 * @return WP_Error
	 */
	private static function invalid( $message ) {
		return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', $message );
	}

	/**
	 * Return a uniform missing-rule error.
	 *
	 * @return WP_Error
	 */
	private static function not_found() {
		return UR_Abilities_Error::not_found( 'ur_abilities_not_found', __( 'Content rule not found.', 'user-registration' ) );
	}
}

URCR_Abilities::init();
