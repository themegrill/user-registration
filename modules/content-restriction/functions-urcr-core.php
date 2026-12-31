<?php
/**
 * UserRegistrationContentRestriction Functions.
 *
 * General core functions available on both the front-end and admin.
 *
 * @author   WPEverest
 * @category Core
 * @package  UserRegistrationContentRestriction/Functions
 * @version  1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register legacy restriction metadata on every request, including core AJAX.
 */
function urcr_register_restriction_meta() {
	foreach ( array( 'urcr_meta_content', 'urcr_meta_override_global_settings' ) as $key ) {
		register_meta(
			'post',
			$key,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'urcr_meta_content' === $key ? 'wp_kses_post' : 'urcr_sanitize_override_meta',
				'auth_callback'     => 'urcr_authorize_restriction_meta',
			)
		);
	}
}
add_action( 'init', 'urcr_register_restriction_meta' );

/**
 * Normalize the legacy per-post override toggle.
 *
 * @param mixed $value Submitted value.
 * @return string
 */
function urcr_sanitize_override_meta( $value ) {
	return is_scalar( $value ) && ur_string_to_bool( $value ) ? 'on' : '';
}

/**
 * Restriction writes require the settings capability and access to the post.
 *
 * @param bool   $allowed Default authorization.
 * @param string $key Meta key.
 * @param int    $post_id Post ID.
 * @param int    $user_id Acting user ID.
 * @return bool
 */
function urcr_authorize_restriction_meta( $allowed, $key, $post_id, $user_id ) {
	return user_can( $user_id, 'manage_options' ) && user_can( $user_id, 'edit_post', $post_id );
}

function urcr_get_allow_options() {
	global $wp_roles;

	if ( ! class_exists( 'WP_Roles' ) ) {
		return array();
	}

	if ( ! isset( $wp_roles ) ) {
		$wp_roles = new WP_Roles();
	}

	$roles     = isset( $wp_roles->roles ) ? $wp_roles->roles : array();
	$all_roles = array();

	foreach ( $roles as $role_key => $role ) {
		$all_roles[ $role_key ] = $role['name'];
	}

	return apply_filters( 'user_registration_content_restriction_to_roles', $all_roles );
}

/**
 * Clean variables using sanitize_text_field. Arrays are cleaned recursively.
 * Non-scalar values are ignored.
 *
 * @param string|array $var Data to sanitize.
 *
 * @return string|array
 */
function urcr_clean( $var ) {
	if ( is_array( $var ) ) {
		return array_map( 'urcr_clean', $var );
	} else {
		return is_scalar( $var ) ? sanitize_text_field( $var ) : $var;
	}
}

/**
 * Get a list containing all available capabilities.
 *
 * @return array List of capabilities.
 * @since 2.0.0
 */
function urcr_get_all_capabilities() {
	global $wp_roles;

	$wp_capabilities = array();

	foreach ( $wp_roles->roles as $role ) {
		$role_cap_slugs    = array_keys( $role['capabilities'] );
		$role_capabilities = array_combine( $role_cap_slugs, $role_cap_slugs );
		$wp_capabilities   = array_merge( $wp_capabilities, $role_capabilities );
	}

	return apply_filters( 'urcr_capabilities_list', $wp_capabilities );
}

/**
 * Get list of page IDs that should be excluded from whole site content restriction.
 * This function retrieves page IDs from various options and allows filtering for extensibility.
 *
 * @return array Array of page IDs to exclude from restriction.
 * @since 4.0.0
 */
function urcr_get_excluded_page_ids() {
	$option_names = array(
		'user_registration_login_page_id',
		'user_registration_login_options_login_redirect_url',
		'user_registration_myaccount_page_id',
		'user_registration_member_registration_page_id',
		'user_registration_thank_you_page_id',
		'user_registration_lost_password_page_id',
		'user_registration_membership_pricing_page_id',
	);

	/**
	 * Filter the list of option names to check for excluded page IDs.
	 *
	 * @param array $option_names Array of option names to check.
	 *
	 * @since 4.0.0
	 */
	$option_names = apply_filters( 'urcr_excluded_page_ids_option_names', $option_names );

	$excluded_page_ids = array();

	foreach ( $option_names as $option_name ) {
		$page_id = get_option( $option_name );
		if ( ! empty( $page_id ) && is_numeric( $page_id ) ) {
			$excluded_page_ids[] = absint( $page_id );
		}
	}

	$excluded_page_ids = array_values( array_unique( $excluded_page_ids ) );

	/**
	 * Filter the list of excluded page IDs from whole site content restriction.
	 *
	 * @param array $excluded_page_ids Array of page IDs to exclude.
	 *
	 * @since 4.0.0
	 */
	return apply_filters( 'urcr_excluded_page_ids', $excluded_page_ids );
}

/**
 * Check if a page ID should be excluded from whole site content restriction.
 *
 * @param int $page_id The page ID to check.
 *
 * @return bool True if the page should be excluded, false otherwise.
 * @since 4.0.0
 */
function urcr_is_page_excluded( $page_id ) {
	if ( empty( $page_id ) ) {
		return false;
	}

	$excluded_page_ids = urcr_get_excluded_page_ids();

	return in_array( absint( $page_id ), $excluded_page_ids, true );
}

/**
 * Get the published content access rules, newest first, the order of the Content Access Rules list.
 *
 * @since 5.3.4
 *
 * @return array Rule posts.
 */
function urcr_get_access_rule_posts() {
	global $wpdb;

	return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Same query the frontend always ran, now with a fixed order.
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s ORDER BY post_date DESC, ID DESC",
			'urcr_access_rule',
			'publish'
		)
	);
}

/**
 * Work out which content access rule decides whether the current user sees a post.
 *
 * A matching rule that lets the user in always wins. Otherwise the newest matching rule that keeps them out decides
 * what they see, the same rule that is on top in the Content Access Rules list.
 *
 * Shared by the frontend and the AI abilities, so an explanation matches what visitors really get.
 *
 * @since 5.3.4
 *
 * @param array   $access_rule_posts Rule posts from urcr_get_access_rule_posts().
 * @param WP_Post $post              Post being viewed.
 * @return array `access_granted`, `granting_rule_id`, `restriction_rule` (the rule data or null) and `restriction_rule_id`.
 */
function urcr_find_deciding_rule( $access_rule_posts, $post ) {
	$result = array(
		'access_granted'      => false,
		'granting_rule_id'    => 0,
		'restriction_rule'    => null,
		'restriction_rule_id' => 0,
	);

	foreach ( $access_rule_posts as $access_rule_post ) {
		$access_rule = json_decode( $access_rule_post->post_content, true );

		// Skip rules without the parts a rule needs.
		if ( empty( $access_rule['logic_map'] ) || empty( $access_rule['target_contents'] ) || empty( $access_rule['actions'] ) || ! is_array( $access_rule['logic_map'] ) || empty( $access_rule['logic_map']['conditions'] ) ) {
			continue;
		}

		if ( ! urcr_is_access_rule_enabled( $access_rule ) || ! urcr_is_action_specified( $access_rule ) || true !== urcr_is_target_post( $access_rule['target_contents'], $post ) ) {
			continue;
		}

		$should_allow_access = urcr_is_allow_access( $access_rule['logic_map'], $post );
		$access_control      = ! empty( $access_rule['actions'][0]['access_control'] ) ? $access_rule['actions'][0]['access_control'] : 'access';

		if ( ( true === $should_allow_access && 'access' === $access_control ) || ( false == $should_allow_access && 'restrict' === $access_control ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same check as before; the logic can return a falsy non-boolean.
			$result['access_granted'] = true;

			if ( ! $result['granting_rule_id'] ) {
				$result['granting_rule_id'] = (int) $access_rule_post->ID;
			}
		} elseif ( null === $result['restriction_rule'] && ( ( true === $should_allow_access && 'restrict' === $access_control ) || ( false == $should_allow_access && 'access' === $access_control ) ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same check as before.
			// Rules come newest first, so the first one that keeps the user out decides the action.
			$result['restriction_rule']    = $access_rule;
			$result['restriction_rule_id'] = (int) $access_rule_post->ID;
		}
	}

	return $result;
}

/**
 * See if the given access rule is enabled.
 *
 * @param array $access_rule Acess Rule.
 *
 * @return bool
 * @since 2.0.0
 */
function urcr_is_access_rule_enabled( $access_rule = array() ) {
	$access_rule = (array) $access_rule;

	if ( isset( $access_rule['enabled'] ) && true === $access_rule['enabled'] ) {
		return true;
	}

	return false;
}

/**
 * See if any action has been specified for a content acess rule.
 *
 * @param array $access_rule Access Rule.
 *
 * @return bool
 * @since 2.0.0
 */
function urcr_is_action_specified( $access_rule = array() ) {
	$access_rule = (array) $access_rule;

	if ( ! empty( $access_rule['actions'] ) ) {
		$actions = (array) $access_rule['actions'];

		foreach ( $actions as $action ) {
			if ( ! empty( $action['type'] ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * See if the post is in the provided targets list.
 *
 * @param array       $targets Targets list.
 * @param object|null $target_post Post to check against.
 *
 * @return bool
 * @since 2.0.0
 */
function urcr_is_target_post( $targets = array(), $target_post = null ) {

	if ( is_array( $targets ) ) {
		foreach ( $targets as $target ) {
			if ( isset( $target['type'] ) && ! empty( $target['value'] ) ) {

				$result = apply_filters(
					'urcr_match_target_type',
					null,
					$target,
					$target_post
				);

				if ( true === $result ) {
					return true;
				}

				if ( false === $result ) {
					continue;
				}

				switch ( $target['type'] ) {
					case 'wp_posts':
						$post_id         = ( 'object' === gettype( $target_post ) && $target_post->ID ) ? strval( $target_post->ID ) : '0';
						$target_post_ids = (array) $target['value'];

						if ( in_array( $post_id, $target_post_ids, true ) ) {
							return true;
						}
						break;

					case 'wp_pages':
						$page_id         = ( 'object' === gettype( $target_post ) && $target_post->ID ) ? strval( $target_post->ID ) : '0';
						$target_page_ids = (array) $target['value'];

						if ( in_array( $page_id, $target_page_ids, true ) ) {
							return true;
						}
						break;

					case 'post_types':
						$post_type         = ( 'object' === gettype( $target_post ) && $target_post->post_type ) ? strval( $target_post->post_type ) : '';
						$post_type         = ( is_singular( 'product' ) && is_array( $target_post ) ) ? $target_post[0]->post_type : $post_type;
						$target_post_types = (array) $target['value'];

						if ( in_array( $post_type, $target_post_types, true ) ) {
							return true;
						}
						$products_page_id = intval( get_option( 'woocommerce_shop_page_id' ) );
						if ( is_object( $target_post ) && (int) $products_page_id === $target_post->ID ) {
							return true;
						}

						break;

					case 'taxonomy':
						if ( ! empty( $target['taxonomy'] ) && ! empty( $target['value'] ) ) {
							$products_page_id = intval( get_option( 'woocommerce_shop_page_id' ) );
							$post_taxonomies  = get_post_taxonomies( $target_post );
							if ( is_numeric( $target_post ) && $target_post == $products_page_id ) {
								return true;
							}

							if ( ! in_array( $target['taxonomy'], (array) $post_taxonomies ) ) {
								break;
							}

							/**
							 * Filter to modify the post taxonomy status.
							 *
							 * @since xx.xx.xx
							 */
							$post_status = apply_filters( 'user_registration_membership_post_taxonomy_status', '' );

							if ( ! empty( $post_status ) && isset( $target_post->post_status ) && $target_post->post_status === $post_status ) {
								break;
							}

							$terms = get_the_terms( $target_post, $target['taxonomy'] );

							if ( empty( $terms ) || is_wp_error( $terms ) ) {
								break;
							}

							foreach ( $terms as $term ) {
								if ( in_array( $term->term_id, $target['value'] ) ) {
									return true;
								}
							}
						}
						break;
					case 'whole_site':
						return true;
						break;

					default:
						break;
				}
			}
		}
	}

	return false;
}

/**
 * See if the required conditions are met by the given logic map to be resolved as true.
 *
 * @param array $targets Targets list.
 *
 * @return bool
 * @deprecated 1.1.2
 */
function urcr_is_current_target( $targets = array() ) {
	if ( function_exists( 'ur_deprecated_function' ) ) {
		ur_deprecated_function( 'urcr_is_current_target', '1.1.2', 'urcr_is_target_post' );
	}

	return urcr_is_target_post( $targets, null );
}

/**
 * See if the required conditions are met by the given logic map to be resolved as true.
 *
 * @param array       $logic_map Logic Map.
 * @param object|null $target_post Post to check against.
 *
 * @return bool
 * @since 2.0.0
 */
function urcr_is_allow_access( $logic_map = array(), $target_post = null ) {
	global $post;

	if ( ! is_object( $target_post ) ) {
		$target_post = $post;
	}

	$logic_map = (array) $logic_map;

	if ( ! empty( $logic_map ) ) {
		$type = $logic_map['type'];

		if ( 'group' === $type ) {
			$gate = ! empty( $logic_map['logic_gate'] ) ? $logic_map['logic_gate'] : 'OR';

			foreach ( $logic_map['conditions'] as $sub_logic_map ) {
				$is_allow_access = urcr_is_allow_access( $sub_logic_map, $target_post );

				if ( 'AND' === $gate && false === $is_allow_access ) {
					return false;
				} elseif ( 'NOT' === $gate && true === $is_allow_access ) {
					return false;
				} elseif ( 'OR' === $gate && true === $is_allow_access ) {
					return true;
				}
			}
			if ( 'AND' === $gate || 'NOT' === $gate ) {
				return true;
			}
			if ( 'OR' === $gate ) {
				return false;
			}
		} else {
			$user = wp_get_current_user();

			switch ( $type ) {
				case 'roles':
					if ( $user->ID && count( array_intersect( (array) $user->roles, $logic_map['value'] ) ) ) {
						return true;
					}
					break;

				case 'capabilities':
					if ( $user->ID ) {
						$allowed_caps = isset( $logic_map['value'] ) ? (array) $logic_map['value'] : array();

						foreach ( $allowed_caps as $cap ) {
							if ( current_user_can( $cap, $target_post->ID ) ) {
								return true;
							}
						}
					}
					break;

				case 'user_registered_date':
					if ( $user->ID ) {
						$registered_date = ! empty( $user->data->user_registered ) ? $user->data->user_registered : '';

						$date_value = '';
						$date_type  = 'range';

						if ( ! empty( $logic_map['value'] ) ) {
							if ( is_array( $logic_map['value'] ) && isset( $logic_map['value']['value'] ) && isset( $logic_map['value']['type'] ) ) {
								$date_value = $logic_map['value']['value'];
								$date_type  = $logic_map['value']['type'];
							} else {
								$date_value = (string) $logic_map['value'];
								$date_type  = 'range';
							}
						}

						if ( empty( $date_value ) || empty( $registered_date ) ) {
							break;
						}

						$registered_timestamp = strtotime( $registered_date );

						if ( 'before' === $date_type ) {
							$target_timestamp = strtotime( $date_value );
							if ( $registered_timestamp < $target_timestamp ) {
								return true;
							}
						} elseif ( 'after' === $date_type ) {
							$target_timestamp = strtotime( $date_value );
							if ( $registered_timestamp > $target_timestamp ) {
								return true;
							}
						} else {
							$date_range = explode( ' to ', $date_value );
							$start_date = ! empty( $date_range[0] ) ? trim( $date_range[0] ) : '';
							$end_date   = ! empty( $date_range[1] ) ? trim( $date_range[1] ) : $start_date;

							if ( ! empty( $start_date ) && ! empty( $end_date ) && ur_falls_in_date_range( $registered_date, $start_date, $end_date ) ) {
								return true;
							}
						}
					}
					break;

				case 'access_period':
					if ( $user->ID ) {
						$registered_date = ! empty( $user->data->user_registered ) ? $user->data->user_registered : '';
						$access_period   = ! empty( $logic_map['value'] ) ? $logic_map['value'] : '';

						$now             = time();
						$registered_time = strtotime( $registered_date );
						$datediff        = $now - $registered_time;

						$actual_days = round( $datediff / ( 60 * 60 * 24 ) );

						if ( ! empty( $access_period['input'] ) ) {
							if ( 'During' === $access_period['select'] && $actual_days <= $access_period['input'] ) {
								return true;
							} elseif ( 'After' === $access_period['select'] && $actual_days > 0 && $actual_days > $access_period['input'] ) {
								return true;
							}
						}
					}
					break;

				case 'ur_form_field':
					if ( $user->ID ) {
						$registered_date = ! empty( $user->data->user_registered ) ? $user->data->user_registered : '';
						$form_field_data = ! empty( $logic_map['value'] ) ? $logic_map['value'] : '';
						$user_form_id    = ur_get_form_id_by_userid( $user->ID );

						if ( isset( $form_field_data['form_id'] ) && $form_field_data['form_id'] == $user_form_id ) {
							$flag = array();

							foreach ( $form_field_data['form_fields'] as $key => $data ) {
								$field_name = str_replace( 'user_registration_', '', $data['field_name'] );
								$field_name = ur_get_field_name_with_prefix_usermeta( $field_name );

								switch ( $field_name ) {
									case 'user_login':
										$user_field_value = $user->user_login;
										break;
									case 'user_nicename':
										$user_field_value = $user->user_nicename;
										break;
									case 'user_email':
										$user_field_value = $user->user_email;
										break;
									case 'user_url':
										$user_field_value = $user->user_url;
										break;
									case 'display_name':
										$user_field_value = $user->display_name;
										break;

									default:
										$user_field_value = get_user_meta( $user->ID, $field_name, true );
										break;
								}

								$user_field_value = is_array( $user_field_value ) ? implode( ',', $user_field_value ) : strval( $user_field_value );

								if ( 'is' == $data['operator'] && $user_field_value === $data['value'] ) {
									array_push( $flag, true );
								} elseif ( 'is not' == $data['operator'] && $user_field_value !== $data['value'] ) {
									array_push( $flag, true );
								} elseif ( 'empty' === $data['operator'] && empty( $user_field_value ) ) {
									array_push( $flag, true );
								} elseif ( 'not empty' === $data['operator'] && ! empty( $user_field_value ) ) {
									array_push( $flag, true );
								}
							}

							if ( count( $flag ) === count( $form_field_data['form_fields'] ) ) {
								return true;
							}
						}
					}
					break;

				case 'user_state':
					$should_be_logged_in = ( isset( $logic_map['value'] ) && 'logged-in' === $logic_map['value'] ) ? true : false;

					if ( $should_be_logged_in ) {
						return is_user_logged_in();
					} else {
						return ! is_user_logged_in();
					}
					break;

				case 'profile_completeness':
					if ( $user->ID ) {
						// A missing value means the profile was never scored, so it counts as 0.
						$completeness_level = (int) get_user_meta( $user->ID, 'user_registration_profile_completeness_completed_profile_percentage', true );

						$threshold = ! empty( $logic_map['value'] ) ? (int) $logic_map['value'] : 0;

						if ( $completeness_level > $threshold ) {
							return true;
						}
					}

					break;

				case 'post_count':
					if ( $user->ID ) {
						$public_posts_by_user_count   = (int) count_user_posts( $user->ID, 'post', true );
						$minimum_required_posts_count = ! empty( $logic_map['value'] ) ? (int) $logic_map['value'] : 0;

						if ( $public_posts_by_user_count >= $minimum_required_posts_count ) {
							return true;
						}
					}
					break;

				case 'email_domain':
					if ( $user->ID ) {
						$domains           = ! empty( $logic_map['value'] ) ? explode( ',', (string) $logic_map['value'] ) : array();
						$domains           = array_map( 'trim', $domains );
						$user_email        = explode( '@', $user->data->user_email );
						$user_email_domain = isset( $user_email[1] ) ? trim( $user_email[1] ) : '';

						if ( in_array( $user_email_domain, $domains, true ) ) {
							return true;
						}
					}
					break;

				case 'registration_source':
					if ( $user->ID ) {
						$registered_source = ur_get_registration_source_id( $user->ID );
						$sources           = ! empty( $logic_map['value'] ) ? $logic_map['value'] : array();
						$sources           = is_array( $sources ) ? $sources : ( ! empty( $sources ) ? array( $sources ) : array() );

						if ( ! empty( $registered_source ) && in_array( $registered_source, $sources, true ) ) {
							return true;
						}
					}
					break;

				case 'membership':
					if ( ur_check_module_activation( 'membership' ) ) {
						// Plan status is not checked here: unpublishing a plan must never open its content to everyone.
						$sources = ! empty( $logic_map['value'] ) ? $logic_map['value'] : array();
						$sources = is_array( $sources ) ? $sources : array( $sources );

						if ( ! $user->ID ) {
							break;
						}

						$members_repository = new \WPEverest\URMembership\Admin\Repositories\MembersRepository();
						$user_membership    = $members_repository->get_member_membership_by_id( $user->ID );

						$team_ids = get_user_meta( $user->ID, 'urm_team_ids', true );

						if ( ! empty( $team_ids ) ) {
							if ( ! is_array( $team_ids ) ) {
								$team_ids = array( $team_ids );
							}

							foreach ( $team_ids as $team_id ) {
								$team_membership_id = get_post_meta( $team_id, 'urm_membership_id', true );
								$team_members_ids   = get_post_meta( $team_id, 'urm_member_ids', true );

								if ( ! empty( $team_membership_id ) && ! empty( $team_members_ids ) && is_array( $team_members_ids ) && in_array( $user->ID, $team_members_ids, true ) ) {
									$lead_id = get_post_meta( $team_id, 'urm_team_leader_id', true );

									if ( ! empty( $lead_id ) ) {
										$leader_membership = $members_repository->get_member_membership_by_id( $lead_id );

										if ( ! empty( $leader_membership ) && is_array( $leader_membership ) ) {
											foreach ( $leader_membership as $membership ) {
												if (
													! empty( $membership['post_id'] ) &&
													(int) $membership['post_id'] === (int) $team_membership_id &&
													! empty( $membership['status'] ) &&
													in_array( $membership['status'], array( 'active', 'trial' ), true ) &&
													in_array( $membership['post_id'], $sources, true )
												) {
													return true;
												}
											}
										}
									}
								}
							}
						}

						if ( ! empty( $user_membership ) && is_array( $user_membership ) ) {
							foreach ( $user_membership as $membership ) {
								if ( ! empty( $membership['status'] ) && in_array( $membership['status'], array( 'active', 'trial' ), true ) ) {
									if ( ! empty( $membership['post_id'] ) && in_array( $membership['post_id'], $sources, true ) ) {
										return true;
									}
								}
							}
						}
					}
			}

			return false;
		}
	}

	return true;
}

/**
 * See if the required conditions are met by the given logic map to be resolved as true.
 *
 * @param array $logic_map Logic Map.
 *
 * @return bool
 * @deprecated 1.1.2
 */
function urcr_resolve_logic_map( $logic_map = array() ) {
	if ( function_exists( 'ur_deprecated_function' ) ) {
		ur_deprecated_function( 'urcr_resolve_logic_map', '1.1.2', 'urcr_is_allow_access' );
	}

	return urcr_is_allow_access( $logic_map, null );
}

/**
 * See if a elementor content have been restricted and shown a message.
 *
 * @return boolean
 * @since 1.1.3
 */
function urcr_is_elementor_content_restricted() {
	return isset( $GLOBALS['urcr_ecr_flag'] ) && $GLOBALS['urcr_ecr_flag'] === true;
}

/**
 * Set a flag to indicate that a elementor content have been restricted and shown a message.
 *
 * @since 1.1.3
 */
function urcr_set_elementor_content_restricted() {
	$GLOBALS['urcr_ecr_flag'] = true;
}

/**
 * Remember what the restricted page should show, so the template can be replaced if it never prints post_content.
 *
 * Must run before post_content is overwritten.
 *
 * @since 5.3.6
 *
 * @param object $target_post Post being restricted.
 * @param string $content     Restriction output.
 */
function urcr_set_restricted_page( $target_post, $content ) {
	if ( ! is_singular() || get_queried_object_id() !== (int) $target_post->ID ) {
		return;
	}

	// Keep the first answer: a second rule would see the already replaced content.
	$is_empty = $GLOBALS['urcr_restricted_page']['is_empty'] ?? ! strlen( trim( (string) $target_post->post_content ) );

	$GLOBALS['urcr_restricted_page'] = array(
		'post_id'  => (int) $target_post->ID,
		'content'  => $content,
		'is_empty' => $is_empty,
	);
}

/**
 * Restriction output of the current page, formatted the way the_content would.
 *
 * @since 5.3.6
 *
 * @return string
 */
function urcr_get_restricted_page_content() {
	return do_shortcode( shortcode_unautop( wpautop( $GLOBALS['urcr_restricted_page']['content'] ) ) );
}

/**
 * Whether Bricks or the Divi Theme Builder draws the page with a layout that skips the replaced post_content.
 *
 * @since 5.3.6
 *
 * @param int $post_id Restricted post ID.
 * @return bool
 */
function urcr_builder_layout_skips_post_content( $post_id ) {
	if ( is_callable( array( 'Bricks\Helpers', 'get_bricks_data' ) ) ) {
		// Its Post Content element loads the post again, so it never prints the replaced content.
		return (bool) \Bricks\Helpers::get_bricks_data( $post_id, 'content' );
	}

	if ( function_exists( 'et_theme_builder_get_template_layouts' ) ) {
		$layouts = et_theme_builder_get_template_layouts();
		$body    = $layouts['et_body_layout'] ?? array();

		if ( ! empty( $body['override'] ) && ! empty( $body['id'] ) ) {
			return ! preg_match( '/et_pb_post_content|divi\/post-content/', (string) get_post_field( 'post_content', $body['id'] ) );
		}
	}

	return false;
}

/**
 * Whether the page has a Flex Block design, which Flo themes print outside post_content.
 *
 * @since 5.3.6
 *
 * @param int $post_id Restricted post ID.
 * @return bool
 */
function urcr_has_flex_block( $post_id ) {
	if ( ! defined( 'Flo_Flex_Builder_Version' ) ) {
		return false;
	}

	foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
		// ACF names it after its row, like layout_0_flo_flex_builder_obj. A leading underscore is only the field reference.
		if ( preg_match( '/^[^_].*flo_flex_builder_obj$/', $key ) && ! empty( $values[0] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether the theme or builder will print something other than the replaced post_content.
 *
 * @since 5.3.6
 *
 * @param array $page Data from urcr_set_restricted_page().
 * @return bool
 */
function urcr_should_replace_page_template( $page ) {
	$post_id = $page['post_id'];

	// These have their own handling, and people who can edit the page must be able to open its builder.
	if ( is_singular( 'product' ) || current_user_can( 'edit_post', $post_id ) ) {
		return false;
	}

	if ( class_exists( 'Elementor\\Plugin' ) && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
		return false;
	}

	$replace = $page['is_empty']
		|| ( class_exists( 'FLBuilder' ) && get_post_meta( $post_id, '_fl_builder_enabled', true ) )
		|| ( defined( 'SITEORIGIN_PANELS_VERSION' ) && get_post_meta( $post_id, 'panels_data', true ) )
		|| ( defined( 'BREAKDANCE_MODE' ) && get_post_meta( $post_id, '_' . BREAKDANCE_MODE . '_data', true ) )
		|| urcr_has_flex_block( $post_id )
		|| urcr_builder_layout_skips_post_content( $post_id );

	/**
	 * Filters whether a restricted page gets its template replaced. Return true for a builder that ignores post_content.
	 *
	 * @since 5.3.6
	 *
	 * @param bool $replace Whether to replace the template.
	 * @param int  $post_id Restricted post ID.
	 */
	return (bool) apply_filters( 'urcr_replace_restricted_page_template', $replace, $post_id );
}

/**
 * Sanitise a restriction message before its shortcodes render.
 *
 * Shortcodes inside HTML tags render first, kses would mangle their arguments. Core encodes any brackets
 * left in those tags, so their output is not run again.
 *
 * @param string $message Restriction message.
 *
 * @return string
 * @since x.x.x
 */
function urcr_sanitize_restriction_message( $message ) {
	global $shortcode_tags;

	$tags    = array_keys( $shortcode_tags );
	$message = wp_kses_post( do_shortcodes_in_html_tags( $message, false, $tags ) );

	// Kses in WordPress 7.0 and 7.1 decodes those brackets, so encode them again.
	return do_shortcodes_in_html_tags( $message, true, $tags );
}

/**
 * Apply content restriction to the current content.
 *
 * @param array       $actions Sequence of actions to run.
 * @param object|null $target_post Post to check against.
 *
 * @return bool
 * @since 2.0.0
 */
function urcr_apply_content_restriction( $actions, &$target_post = null ) {
	global $post;

	if ( ! is_object( $target_post ) ) {
		$target_post = $post;
	}

	$actions = (array) $actions;
	$action  = $actions[0];

	$run_rule = apply_filters( 'urcr_pre_confirm_access_rules_implementation', true, $target_post );

	if ( false === $run_rule ) {
		return false;
	}

	if ( isset( $target_post->ID ) && $target_post->ID && ! empty( $action['type'] ) ) {
		if ( 'message' === $action['type'] ) {
			$paywall = urcr_get_paywall_settings( $action );

			if ( urcr_paywall_meter_allows( $paywall, $target_post->ID ) ) {
				return false;
			}

			$message = ! empty( $action['message'] ) ? urldecode( $action['message'] ) : get_option( 'user_registration_content_restriction_message', '' );
			$message = apply_filters( 'user_registration_process_smart_tags', $message );
			$message = urcr_sanitize_restriction_message( $message ); // Before shortcodes render, their markup is trusted.
			if ( function_exists( 'apply_shortcodes' ) ) {
				$message = apply_shortcodes( $message );
			} else {
				$message = do_shortcode( $message );
			}

			$login_page_id        = get_option( 'user_registration_login_page_id' );
			$registration_page_id = get_option( 'user_registration_member_registration_page_id' );

			$login_url  = $login_page_id ? get_permalink( $login_page_id ) : wp_login_url();
			$signup_url = $registration_page_id ? get_permalink( $registration_page_id ) : ( $login_page_id ? get_permalink( $login_page_id ) : wp_registration_url() );

			if ( ! $registration_page_id ) {
				$default_form_page_id = get_option( 'user_registration_default_form_page_id' );
				if ( $default_form_page_id ) {
					$signup_url = get_permalink( $default_form_page_id );
				}
			}

			$is_whole_site_restriction = urcr_is_whole_site_restricted();

			// Restriction settings saved on the post itself replace the rules, and those have no preview. A placeholder that stands in for a list has no text to preview.
			$has_preview = 'preview' === $paywall['style'] && $target_post instanceof WP_Post && ! ur_string_to_bool( get_post_meta( $target_post->ID, 'urcr_meta_override_global_settings', true ) );

			$preview = '';
			if ( $has_preview && ! $is_whole_site_restriction ) {
				if ( ! urcr_is_main_singular( $target_post->ID ) ) {
					$target_post->post_content = urcr_build_paywall_teaser( $target_post );
					$target_post->post_excerpt = '';
					urcr_paywall_teaser_posts( $target_post->ID, $target_post->post_content );

					return true;
				}

				$preview = urcr_get_paywall_preview( $target_post, $paywall['preview_paragraphs'] );
			}

			ob_start();
			urcr_get_template(
				'base-restriction-template.php',
				array(
					'message'           => $message,
					'message_sanitized' => true,
					'login_url'         => $login_url,
					'signup_url'        => $signup_url,
					'teaser'            => $preview,
				)
			);
			$styled_content = ob_get_clean();

			urcr_set_restricted_page( $target_post, $styled_content );
			$target_post->post_content = $styled_content;

			add_filter( 'comments_open', '__return_false', PHP_INT_MAX );
			add_filter( 'pings_open', '__return_false', PHP_INT_MAX );
			add_filter( 'get_comments_number', '__return_zero', PHP_INT_MAX );
			add_filter( 'the_post_navigation', '__return_empty_string', PHP_INT_MAX );
			add_filter( 'get_next_post', '__return_null', PHP_INT_MAX );
			add_filter( 'get_previous_post', '__return_null', PHP_INT_MAX );
			
			$is_elementor_page = class_exists( 'Elementor\Plugin' )
				&& 'builder' === get_post_meta( $target_post->ID, '_elementor_edit_mode', true );

			if ( $is_elementor_page ) {
				add_filter(
					'elementor/frontend/the_content',
					function () use ( $styled_content ) {
						if ( ! urcr_is_elementor_content_restricted() ) {
							urcr_set_elementor_content_restricted();

							return $styled_content;
						}

						return '';
					}
				);

				if ( $is_whole_site_restriction ) {
					$target_post->post_content = '';
				}
			}

			return true;
		} elseif ( 'redirect' === $action['type'] ) {
			$redirect_url = trim( ! empty( $action['redirect_url'] ) ? $action['redirect_url'] : admin_url() );
			$redirect_url = urldecode( $redirect_url );

			if ( strpos( $redirect_url, 'http' ) !== 0 ) {
				$redirect_url = 'http://' . $redirect_url;
			}
			wp_redirect( $redirect_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		} elseif ( 'redirect_to_local_page' === $action['type'] ) {

			$page_id = ! empty( $action['local_page'] ) ? $action['local_page'] : null;

			if ( $target_post->ID && strval( $page_id ) === strval( $target_post->ID ) ) {
				wp_die( esc_html__( 'URCR: Cannot redirect to same page. The target page was selected as redirection target for content restriction.', 'user-registration' ) );
			}
			if ( $page_id ) {
				$page_url = get_page_link( $page_id );
				wp_redirect( $page_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				exit;
			}
		} elseif ( 'ur-form' === $action['type'] ) {
			$ur_form_id                = ! empty( $action['ur_form'] ) ? $action['ur_form'] : '';
			$shortcode                 = sprintf( '[user_registration_form id="%s"]', $ur_form_id );
			urcr_set_restricted_page( $target_post, $shortcode );
			$target_post->post_content = $shortcode;

			// Add filter for elementor content.
			add_filter(
				'elementor/frontend/the_content',
				function () use ( $shortcode ) {
					if ( ! urcr_is_elementor_content_restricted() ) {
						urcr_set_elementor_content_restricted();

						return $shortcode;
					}

					return '';
				}
			);

			return true;
		} elseif ( 'shortcode' === $action['type'] && ! empty( $action['shortcode'] ) ) {
			$shortcode_tag  = ! empty( $action['shortcode']['tag'] ) ? $action['shortcode']['tag'] : '';
			$shortcode_args = ! empty( $action['shortcode']['args'] ) ? urldecode( $action['shortcode']['args'] ) : '';

			if ( ! preg_match( '/id=["\']?(\d+)["\']?/', $shortcode_args, $matches ) ) {
				$shortcode_id = trim( $shortcode_args );

				if ( is_numeric( $shortcode_id ) ) {
					$shortcode_args = 'id="' . $shortcode_id . '"';
				} else {
					$shortcode_args = 'id=' . $shortcode_id;
				}
			}

			$shortcode = sprintf( '[%s %s]', $shortcode_tag, $shortcode_args );

			urcr_set_restricted_page( $target_post, $shortcode );
			$target_post->post_content = $shortcode;

			// Add filter for elementor content.
			add_filter(
				'elementor/frontend/the_content',
				function () use ( $shortcode ) {
					if ( ! urcr_is_elementor_content_restricted() ) {
						urcr_set_elementor_content_restricted();

						return $shortcode;
					}

					return '';
				}
			);

			return true;
		}
	}

	return false;
}

/**
 * Get other templates (e.g. my account) passing attributes and including the file.
 *
 * @param string $template_name Template Name.
 * @param array  $args Extra arguments(default: array()).
 * @param string $template_path Path of template provided (default: '').
 * @param string $default_path Default path of template provided(default: '').
 */
function urcr_get_template( $template_name, $args = array(), $template_path = '', $default_path = '' ) {
	if ( ! empty( $args ) && is_array( $args ) ) {
		extract( $args ); // phpcs:ignore
	}

	$located = urcr_locate_template( $template_name, $template_path, $default_path );

	$located = apply_filters( 'urcr_get_template', $located, $template_name, $args, $template_path, $default_path );

	if ( ! file_exists( $located ) ) {
		_doing_it_wrong( __FUNCTION__, sprintf( '<code>%s</code> does not exist.', esc_html( $located ) ), '1.0' );

		return;
	}

	do_action( 'user_registration_content_restriction_before_template_part', $template_name, $template_path, $located, $args );

	include $located;

	do_action( 'user_registration_content_restriction_after_template_part', $template_name, $template_path, $located, $args );
}

/**
 * Locate a template and return the path for inclusion.
 *
 * This is the load order:
 *
 *        yourtheme        /    $template_path    /    $template_name
 *        yourtheme        /    $template_name
 *        $default_path    /    $template_name
 *
 * @param string $template_name Template Name.
 * @param string $template_path Path of template provided (default: '').
 * @param string $default_path Default path of template provided(default: '').
 *
 * @return string
 */
function urcr_locate_template( $template_name, $template_path = '', $default_path = '' ) {
	if ( ! $template_path ) {
		$template_path = UR()->plugin_path() . '/templates/modules/content-restriction/';
	}

	if ( ! $default_path ) {
		$default_path = UR()->plugin_path() . '/templates/modules/content-restriction/';
	}

	$template = locate_template(
		array(
			trailingslashit( $template_path ) . $template_name,
			$template_name,
		)
	);

	if ( ! $template || UR_TEMPLATE_DEBUG_MODE ) {
		$template = $default_path . $template_name;
	}

	return apply_filters( 'user_registration_content_restriction_locate_template', $template, $template_name, $template_path );
}

/**
 * Common function for template access actions
 *
 * @param mixed $target_post Post.
 * @param mixed $action Action.
 */
function urcr_advanced_access_actions( $target_post, $action ) {
	if ( $target_post->ID && ! empty( $action['type'] ) ) {
		if ( 'message' === $action['type'] ) {
			$message = ! empty( $action['message'] ) ? urldecode( $action['message'] ) : '';
			$message = apply_filters( 'user_registration_process_smart_tags', $message );
			if ( function_exists( 'apply_shortcodes' ) ) {
				echo apply_shortcodes( $message );
			} else {
				echo do_shortcode( $message );
			}
		} elseif ( 'redirect' === $action['type'] ) {
			$redirect_url = trim( ! empty( $action['redirect_url'] ) ? $action['redirect_url'] : admin_url() );
			$redirect_url = urldecode( $redirect_url );

			if ( strpos( $redirect_url, 'http' ) !== 0 ) {
				$redirect_url = 'http://' . $redirect_url;
			}
			echo "<script>window.location.href = '" . esc_url( $redirect_url ) . "';</script>";

			wp_redirect( $redirect_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		} elseif ( 'redirect_to_local_page' === $action['type'] ) {
			$page_id = ! empty( $action['local_page'] ) ? $action['local_page'] : null;

			if ( $target_post->ID && strval( $page_id ) === strval( $target_post->ID ) ) {
				wp_die( esc_html__( 'URCR: Cannot redirect to same page. The target page was selected as redirection target for content restriction.', 'user-registration' ) );
			}
			if ( $page_id ) {
				$page_url = get_page_link( $page_id );
				echo "<script>window.location.href = '" . esc_url( $page_url ) . "';</script>";
				wp_redirect( $page_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				exit;
			}
		} elseif ( 'ur-form' === $action['type'] ) {
			$ur_form_id = ! empty( $action['ur_form'] ) ? $action['ur_form'] : '';
			$shortcode  = sprintf( '[user_registration_form id="%s"]', $ur_form_id );
			if ( function_exists( 'apply_shortcodes' ) ) {
				echo apply_shortcodes( $shortcode );
			} else {
				echo do_shortcode( $shortcode );
			}
		} elseif ( 'shortcode' === $action['type'] && ! empty( $action['shortcode'] ) ) {
			$shortcode_tag  = ! empty( $action['shortcode']['tag'] ) ? $action['shortcode']['tag'] : '';
			$shortcode_args = ! empty( $action['shortcode']['args'] ) ? urldecode( $action['shortcode']['args'] ) : '';
			$shortcode      = sprintf( '[%s %s]', $shortcode_tag, $shortcode_args );
			if ( function_exists( 'apply_shortcodes' ) ) {
				echo apply_shortcodes( $shortcode );
			} else {
				echo do_shortcode( $shortcode );
			}
		}
	}
}

function ur_restrict_files( $file, $restriction_conditions, $restricted_files ) {
	$restriction_conditions  = json_decode( $restriction_conditions, true );
	$restrict_logout_user    = isset( $restriction_conditions['is_logout'] ) ? $restriction_conditions['is_logout'] : false;
	$restrict_based_on_role  = isset( $restriction_conditions['role'] ) ? $restriction_conditions['role'] : array();
	$restriction_redirection = isset( $restriction_conditions['redirect'] ) ? $restriction_conditions['redirect'] : false;
	$restriction_message     = isset( $restriction_conditions['message'] ) ? $restriction_conditions['message'] : false;
	$default_message         = __( "You don't have permission to access this file.", 'user-registration' );

	$pattern   = '/' . basename( WP_CONTENT_DIR ) . '\/(.+)/';
	$file_name = preg_match( $pattern, $file, $matches ) ? $matches[1] : '';
	if ( in_array( $file_name, $restricted_files ) ) {

		$is_user_logged_in = is_user_logged_in();
		if ( $restrict_logout_user && ! $is_user_logged_in ) {
			if ( $restriction_redirection ) {
				wp_redirect( $restriction_redirection );
				exit;
			} else {
				echo $restriction_message ? $restriction_message : $default_message;
				exit;
			}
		} else {
			$fp = fopen( $file, 'r' );
			header( 'Content-type: ' . mime_content_type( $file ) );
			fpassthru( $fp );
			fclose( $fp );
			exit;
		}

		if ( is_array( $restrict_based_on_role ) && ! empty( $restrict_based_on_role ) ) {
			$user = wp_get_current_user();
			foreach ( $restrict_based_on_role as $role ) {
				if ( in_array( $role, $user->roles ) ) {
					if ( $restriction_redirection ) {
						wp_redirect( $restriction_redirection );
						exit;
					} else {
						echo $restriction_message ? $restriction_message : $default_message;
						exit;
					}
				}
			}
		} else {
			$fp = fopen( $file, 'r' );
			header( 'Content-type: ' . mime_content_type( $file ) );
			fpassthru( $fp );
			fclose( $fp );
			exit;
		}

		$current_user = wp_get_current_user();
		if ( ! empty( $current_user->roles ) && in_array( 'administrator', $current_user->roles ) ) {
			$fp = fopen( $file, 'r' );
			header( 'Content-type: ' . mime_content_type( $file ) );
			fpassthru( $fp );
			fclose( $fp );
			exit;
		}
		header( 'HTTP/1.0 403 Forbidden' );
		exit;

	} else {
		$fp = fopen( $file, 'r' );
		header( 'Content-type: ' . mime_content_type( $file ) );
		fpassthru( $fp );
		fclose( $fp );
		exit;
	}
}

/**
 * Build conditions array based on allow_to option value.
 * This is a reusable function for migration.
 *
 * @param int $allow_to_value The allow_to option value (0, 1, 2, or 3).
 *
 * @return array Array of conditions.
 */
function urcr_build_migration_conditions( $allow_to_value ) {
	$conditions = array();
	$timestamp  = time() * 1000; // JavaScript timestamp format

	switch ( $allow_to_value ) {
		case 0: // All logged in users
			$conditions[] = array(
				'type'  => 'user_state',
				'id'    => 'x' . ( $timestamp + 1 ),
				'value' => 'logged-in',
			);
			break;

		case 1: // Choose specific roles
			$allowed_roles = get_option( 'user_registration_content_restriction_allow_to_roles', 'administrator' );
			$roles_array   = array();

			if ( ! empty( $allowed_roles ) ) {
				if ( is_string( $allowed_roles ) ) {
					$decoded     = json_decode( $allowed_roles, true );
					$roles_array = is_array( $decoded ) ? $decoded : array( $allowed_roles );
				} elseif ( is_array( $allowed_roles ) ) {
					$roles_array = $allowed_roles;
				}
			}

			if ( ! empty( $roles_array ) ) {
				$conditions[] = array(
					'type'  => 'roles',
					'id'    => 'x' . ( $timestamp + 2 ),
					'value' => $roles_array,
				);
			}
			break;

		case 2: // Guest users
			$conditions[] = array(
				'type'  => 'user_state',
				'id'    => 'x' . ( $timestamp + 3 ),
				'value' => 'logged-out',
			);
			break;

		case 3: // Memberships
			$allowed_memberships = get_option( 'user_registration_content_restriction_allow_to_memberships', '' );
			$memberships_array   = array();

			if ( ! empty( $allowed_memberships ) ) {
				if ( is_string( $allowed_memberships ) ) {
					$decoded           = json_decode( $allowed_memberships, true );
					$memberships_array = is_array( $decoded ) ? $decoded : array( $allowed_memberships );
				} elseif ( is_array( $allowed_memberships ) ) {
					$memberships_array = $allowed_memberships;
				}
			}

			if ( ! empty( $memberships_array ) ) {
				$conditions[] = array(
					'type'  => 'membership',
					'id'    => 'x' . ( $timestamp + 4 ),
					'value' => array_map( 'strval', $memberships_array ), // Ensure string values
				);
			}
			break;
	}

	return $conditions;
}

/**
 * Create a migrated rule post.
 *
 * @param string $title Rule title.
 * @param array  $rule_data Rule data array.
 *
 * @return int|false Rule ID on success, false on failure.
 */
function urcr_create_migrated_rule( $title, $rule_data ) {
	$rule_data    = wp_unslash( $rule_data );
	$rule_content = wp_json_encode( $rule_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$rule_content = wp_slash( $rule_content );

	$rule_post = array(
		'post_title'   => $title,
		'post_content' => $rule_content,
		'post_type'    => 'urcr_access_rule',
		'post_status'  => 'publish',
	);

	$rule_id = wp_insert_post( $rule_post );

	if ( $rule_id && ! is_wp_error( $rule_id ) ) {
		update_post_meta( $rule_id, 'urcr_is_migrated', true );

		return $rule_id;
	}

	return false;
}

/**
 * Migrate global restriction settings to content access rules.
 *
 * @return int|false Rule ID on success, false on failure.
 */
function urcr_migrate_global_restriction_settings() {
	$migration_done = get_option( 'urcr_global_restriction_migrated', false );
	if ( $migration_done ) {
		return false;
	}

	$whole_site_access = get_option( 'user_registration_content_restriction_whole_site_access', false );

	$allow_to = get_option( 'user_registration_content_restriction_allow_access_to', 0 );
	$allow_to = absint( $allow_to );

	$conditions = urcr_build_migration_conditions( $allow_to );

	$timestamp = time() * 1000;

	$logic_map = array(
		'type'       => 'group',
		'id'         => 'x' . $timestamp,
		'conditions' => $conditions,
		'logic_gate' => 'AND',
	);

	$target_contents = array(
		array(
			'id'   => 'x' . ( $timestamp + 100 ),
			'type' => 'whole_site',
		),
	);

	$rule_data = array(
		'enabled'         => true,
		'access_control'  => 'access',
		'logic_map'       => $logic_map,
		'target_contents' => ur_string_to_bool( $whole_site_access ) ? $target_contents : array(),
		'actions'         => urcr_build_migration_actions( 'content', $timestamp ),
	);

	$rule_id = urcr_create_migrated_rule( __( 'Legacy: Global Site Rule', 'user-registration' ), $rule_data );

	if ( $rule_id ) {
		update_option( 'urcr_global_restriction_migrated', true );
		// To track it is global.
		update_post_meta( $rule_id, 'urcr_is_global', true );
		update_option( 'urcr_is_global', $rule_id );
		delete_option( 'user_registration_content_restriction_whole_site_access' );

		return $rule_id;
	}

	return false;
}

/**
 * Migrate post/page specific restrictions to content access rules.
 *
 * @return array Array of migrated rule IDs and post/page IDs.
 */
function urcr_migrate_post_page_restrictions() {
	$migration_done = get_option( 'urcr_post_page_restrictions_migrated', false );
	if ( $migration_done ) {
		return array(); // Already migrated
	}

	global $wpdb;

	$query = $wpdb->prepare(
		"SELECT DISTINCT p.ID, p.post_type
		FROM {$wpdb->posts} p
		INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
		LEFT JOIN {$wpdb->postmeta} pm_override
			ON pm_override.post_id = p.ID
				AND pm_override.meta_key = %s
		WHERE pm.meta_key = %s
			AND pm.meta_value = %s
			AND p.post_type IN ('post', 'page')
			AND p.post_status = 'publish'
			AND (
				pm_override.post_id IS NULL
				OR pm_override.meta_value = ''
			)",
		'urcr_meta_override_global_settings',
		'urcr_meta_checkbox',
		'on'
	);

	$results = $wpdb->get_results( $query );

	$posts = array();
	foreach ( $results as $result ) {
		$post            = new stdClass();
		$post->ID        = (int) $result->ID;
		$post->post_type = $result->post_type;
		$posts[]         = $post;
	}

	$total_posts_count = count( $posts );

	if ( empty( $posts ) ) {
		update_option( 'urcr_post_page_restrictions_migrated', true );

		return array();
	}

	// Get already migrated IDs
	$migrated_ids = get_option( 'urcr_migrated_post_page_ids', array() );

	if ( ! is_array( $migrated_ids ) ) {
		$migrated_ids = array();
	}

	// Filter out already migrated posts
	$posts_to_migrate = array();
	foreach ( $posts as $post ) {
		if ( ! in_array( $post->ID, $migrated_ids, true ) ) {
			$posts_to_migrate[] = $post;
		}
	}

	if ( empty( $posts_to_migrate ) ) {
		// All posts migrated, mark as done
		update_option( 'urcr_post_page_restrictions_migrated', true );

		return array();
	}

	// Group posts by post_type
	$posts_by_type = array(
		'wp_posts' => array(),
		'wp_pages' => array(),
	);

	foreach ( $posts_to_migrate as $post ) {
		if ( 'post' === $post->post_type ) {
			$posts_by_type['wp_posts'][] = $post->ID;
		} elseif ( 'page' === $post->post_type ) {
			$posts_by_type['wp_pages'][] = $post->ID;
		}
	}

	// Get allow_to option value (use global setting)
	$allow_to = get_option( 'user_registration_content_restriction_allow_access_to', 0 );
	$allow_to = absint( $allow_to );

	// Build conditions
	$conditions = urcr_build_migration_conditions( $allow_to );

	if ( empty( $conditions ) ) {
		return array(); // No conditions to migrate
	}

	$timestamp = time() * 1001;

	// Build logic_map
	$logic_map = array(
		'type'       => 'group',
		'id'         => 'x' . $timestamp,
		'conditions' => $conditions,
		'logic_gate' => 'AND',
	);

	// Build target_contents
	$target_contents   = array();
	$target_id_counter = $timestamp + 101;
	$new_migrated_ids  = array();

	if ( ! empty( $posts_by_type['wp_posts'] ) ) {
		$target_contents[] = array(
			'id'    => 'x' . $target_id_counter++,
			'type'  => 'wp_posts',
			'value' => array_map( 'strval', $posts_by_type['wp_posts'] ),
		);
		$new_migrated_ids  = array_merge( $new_migrated_ids, $posts_by_type['wp_posts'] );
	}

	if ( ! empty( $posts_by_type['wp_pages'] ) ) {
		$target_contents[] = array(
			'id'    => 'x' . $target_id_counter++,
			'type'  => 'wp_pages',
			'value' => array_map( 'strval', $posts_by_type['wp_pages'] ),
		);
		$new_migrated_ids  = array_merge( $new_migrated_ids, $posts_by_type['wp_pages'] );
	}

	if ( empty( $target_contents ) ) {
		return array(); // No posts/pages to migrate
	}

	// Build rule data
	$rule_data = array(
		'enabled'         => true,
		'access_control'  => 'access',
		'logic_map'       => $logic_map,
		'target_contents' => $target_contents,
		'actions'         => urcr_build_migration_actions( 'content', $timestamp ),
	);

	// Create the rule post
	$rule_id = urcr_create_migrated_rule( __( 'Legacy: Post/Page Rule', 'user-registration' ), $rule_data );

	if ( $rule_id ) {
		// Delete urcr_meta_checkbox meta for each migrated post/page
		foreach ( $new_migrated_ids as $post_id ) {
			delete_post_meta( $post_id, 'urcr_meta_checkbox' );
			update_post_meta( $post_id, 'urcr_migrated_rule_id', $rule_id );
		}

		// Update migrated IDs
		$all_migrated_ids = array_unique( array_merge( $migrated_ids, $new_migrated_ids ) );
		update_option( 'urcr_migrated_post_page_ids', $all_migrated_ids );

		// Mark migration as done only if all posts are migrated
		if ( count( $all_migrated_ids ) >= $total_posts_count ) {
			update_option( 'urcr_post_page_restrictions_migrated', true );
		}
		update_option( 'urcr_is_global', $rule_id );
		return array(
			'rule_id'  => $rule_id,
			'post_ids' => $new_migrated_ids,
		);
	}

	return array();
}

/**
 * Recursively check if a logic map has advanced logic (nested groups or logic gates other than AND).
 *
 * @param array $logic_map Logic map to check.
 *
 * @return bool True if logic map has advanced logic (nested groups or non-AND gates), false otherwise.
 */
function urcr_logic_map_has_advanced_logic( $logic_map ) {

	if ( empty( $logic_map ) || ! is_array( $logic_map ) ) {
		return false;
	}

	if ( isset( $logic_map['type'] ) ) {
		// Check for nested groups in conditions recursively
		if ( ! empty( $logic_map['conditions'] ) && is_array( $logic_map['conditions'] ) ) {
			$conditions_count = count( $logic_map['conditions'] );

			if ( 1 === $conditions_count ) {
				$condition = $logic_map['conditions'][0];
				if ( ! isset( $condition['type'] ) || 'group' !== $condition['type'] ) {
					return false;
				}

				// If it is a group, recursively check it for advanced logic
				return urcr_logic_map_has_advanced_logic( $condition );
			}

			// If multiple conditions exist, check logic gate
			if ( $conditions_count > 1 ) {
				$logic_gate = isset( $logic_map['logic_gate'] ) ? $logic_map['logic_gate'] : 'AND';

				// If logic gate is OR or NOT, it's advanced logic
				if ( 'AND' !== $logic_gate ) {
					return true;
				}
			}

			// Check for nested groups in any condition
			foreach ( $logic_map['conditions'] as $condition ) {
				// Check if any condition is itself a group (nested group)
				if ( isset( $condition['type'] ) && 'group' === $condition['type'] ) {
					return true;
				}
				// Recursively check nested conditions (will detect nested groups)
				if ( urcr_logic_map_has_advanced_logic( $condition ) ) {
					return true;
				}
			}
		}
	}

	return false;
}

/**
 * Check if any existing rules have advanced logic.
 *
 * @return bool True if any rule has advanced logic.
 */
function urcr_has_rules_with_advanced_logic() {
	$access_rule_posts = get_posts(
		array(
			'numberposts' => - 1,
			'post_status' => 'publish',
			'post_type'   => 'urcr_access_rule',
		)
	);

	$has_advanced_logic = false;

	foreach ( $access_rule_posts as $rule_post ) {
		$rule_content = json_decode( $rule_post->post_content, true );

		if ( empty( $rule_content ) || ! is_array( $rule_content ) ) {
			continue;
		}

		$logic_map = isset( $rule_content['logic_map'] ) ? $rule_content['logic_map'] : array();

		if ( urcr_logic_map_has_advanced_logic( $logic_map ) ) {
			$has_advanced_logic                        = true;
			$rule_content['is_advanced_logic_enabled'] = true;

			$updated_content = wp_json_encode( $rule_content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$updated_content = wp_slash( $updated_content );

			wp_update_post(
				array(
					'ID'           => $rule_post->ID,
					'post_content' => $updated_content,
				)
			);
		}
	}

	return $has_advanced_logic;
}




/**
 * Migrate memberships to individual content access rules.
 * Creates one rule per active membership.
 *
 * @return array Array of migrated rule IDs.
 */
function urcr_migrate_memberships() {
	// Check if migration already done
	$migration_done = get_option( 'urcr_memberships_migrated', false );

	if ( $migration_done ) {
		return array(); // Already migrated
	}

	// Check if membership module is active
	if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) ) {
		// Mark as done even if module not active, so we don't check again
		update_option( 'urcr_memberships_migrated', true );

		return array();
	}

	// Get active memberships
	$membership_service = new \WPEverest\URMembership\Admin\Services\MembershipService();
	$memberships        = $membership_service->list_active_memberships();

	if ( empty( $memberships ) || ! is_array( $memberships ) ) {
		// No memberships to migrate, mark as done
		update_option( 'urcr_memberships_migrated', true );

		return array();
	}

	// Get already migrated membership IDs
	$migrated_membership_ids = get_option( 'urcr_migrated_membership_ids', array() );

	if ( ! is_array( $migrated_membership_ids ) ) {
		$migrated_membership_ids = array();
	}

	$migrated_rule_ids = array();
	$base_timestamp    = time() * 1000;
	$timestamp_counter = 0;

	foreach ( $memberships as $membership ) {

		$membership_id = isset( $membership['ID'] ) ? $membership['ID'] : 0;

		$membership_title = isset( $membership['title'] ) ? $membership['title'] : '';

		if ( empty( $membership_id ) || empty( $membership_title ) ) {
			continue;
		}

		// Skip if already migrated
		if ( in_array( $membership_id, $migrated_membership_ids, true ) ) {
			continue;
		}

		// Use the reusable function to create the rule
		$rule_id = urcr_create_membership_rule( $membership_id, $membership_title );

		if ( $rule_id ) {
			$migrated_rule_ids[]       = $rule_id;
			$migrated_membership_ids[] = $membership_id;
		}
	}

	// Update migrated membership IDs
	if ( ! empty( $migrated_membership_ids ) ) {
		update_option( 'urcr_migrated_membership_ids', $migrated_membership_ids );
	}

	// Mark migration as done only if all memberships are migrated
	if ( count( $migrated_membership_ids ) >= count( $memberships ) ) {
		update_option( 'urcr_memberships_migrated', true );
	}

	return $migrated_rule_ids;
}

/**
 * Check if there are unmigrated memberships.
 *
 * @return bool True if there are unmigrated memberships, false otherwise.
 */
function urcr_has_unmigrated_memberships() {
	// Check if membership module is active
	if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) ) {
		return false;
	}

	// Check if there are active memberships that haven't been migrated
	$migrated_membership_ids = get_option( 'urcr_migrated_membership_ids', array() );
	if ( ! is_array( $migrated_membership_ids ) ) {
		$migrated_membership_ids = array();
	}

	if ( ! class_exists( '\WPEverest\URMembership\Admin\Services\MembershipService' ) ) {
		return false;
	}

	$membership_service = new \WPEverest\URMembership\Admin\Services\MembershipService();
	$memberships        = $membership_service->list_active_memberships();

	if ( empty( $memberships ) || ! is_array( $memberships ) ) {
		return false;
	}

	// Check if any membership hasn't been migrated
	foreach ( $memberships as $membership ) {
		$membership_id = isset( $membership['ID'] ) ? $membership['ID'] : 0;
		if ( ! empty( $membership_id ) && ! in_array( $membership_id, $migrated_membership_ids, true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Run the migration script.
 * This function should be called from admin class.
 * Each step only runs if not already completed.
 *
 * @return array Migration results.
 */
function urcr_run_migration() {

	$results = array(
		'global_rule_id'      => false,
		'post_page_rule_id'   => false,
		'migrated_post_ids'   => array(),
		'membership_rule_ids' => array(),
	);

	// Step 1: Migrate global restriction settings
	$global_rule_id = urcr_migrate_global_restriction_settings();
	if ( $global_rule_id ) {
		$results['global_rule_id'] = $global_rule_id;
	}

	// Step 2: Migrate post/page specific restrictions
	$post_page_migration = urcr_migrate_post_page_restrictions();
	if ( ! empty( $post_page_migration ) && isset( $post_page_migration['rule_id'] ) ) {
		$results['post_page_rule_id'] = $post_page_migration['rule_id'];
		$results['migrated_post_ids'] = $post_page_migration['post_ids'];
	}

	// Step 3: Migrate memberships (one rule per membership)
	$membership_rule_ids = urcr_migrate_memberships();

	if ( ! empty( $membership_rule_ids ) ) {
		$results['membership_rule_ids'] = $membership_rule_ids;
	}

	// Check if any existing rules have advanced logic and add advance logic enabled flag.
	urcr_has_rules_with_advanced_logic();

	return $results;
}

/**
 * Get membership rule data for a given membership ID.
 *
 * @param int $membership_id The membership ID.
 *
 * @return array|null Rule data array with id, title, enabled, and content, or null if not found.
 * @since 1.0.0
 */
function urcr_get_membership_rule_data( $membership_id ) {
	if ( ! $membership_id || ! is_numeric( $membership_id ) ) {
		return null;
	}

	// Check if content restriction module is active
	if ( ! function_exists( 'ur_check_module_activation' ) ) {
		return null;
	}

	// Find existing rule for this membership
	$existing_rules = get_posts(
		array(
			'post_type'      => 'urcr_access_rule',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'meta_query'     => array(
				array(
					'key'   => 'urcr_membership_id',
					'value' => $membership_id,
				),
			),
		)
	);

	if ( empty( $existing_rules ) ) {
		return null;
	}

	$rule_post    = $existing_rules[0];
	$rule_content = json_decode( $rule_post->post_content, true );

	if ( ! $rule_content ) {
		return null;
	}

	// Add rule ID and other metadata
	$rule_content['id']    = $rule_post->ID;
	$rule_content['title'] = $rule_post->post_title;

	// Default to true if not set (matches default for new rules)
	if ( ! isset( $rule_content['enabled'] ) ) {
		$rule_content['enabled'] = true;
	}

	return $rule_content;
}

function urcr_migrated_global_rule() {
	$posts = get_posts(
		array(
			'post_type'      => 'urcr_access_rule',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'meta_query'     => array(
				array(
					'key'   => 'urcr_is_global',
					'value' => '1',
				),
			),
		)
	);

	return ! empty( $posts ) ? json_decode( $posts[0]->post_content, true ) : array();
}

/**
 * Get every published access rule.
 *
 * @return array List of access rule posts.
 * @since 5.2.8
 */
function urcr_get_published_access_rules() {
	static $access_rules = null;

	if ( null === $access_rules ) {
		// Same rules, in the same newest first order, as URCR_Frontend; cached for the rest of the request.
		$access_rules = urcr_get_access_rule_posts();
	}

	return $access_rules;
}

/**
 * See if the given access rule holds the minimum data required to be evaluated.
 *
 * @param mixed $access_rule Decoded access rule.
 *
 * @return bool
 * @since 5.2.8
 */
function urcr_is_access_rule_evaluable( $access_rule ) {
	if ( ! is_array( $access_rule ) ) {
		return false;
	}

	if ( empty( $access_rule['logic_map'] ) || empty( $access_rule['target_contents'] ) || empty( $access_rule['actions'] ) ) {
		return false;
	}

	if ( ! is_array( $access_rule['logic_map'] ) || empty( $access_rule['logic_map']['conditions'] ) ) {
		return false;
	}

	return urcr_is_access_rule_enabled( $access_rule ) && urcr_is_action_specified( $access_rule );
}

/**
 * See if any published access rule targets the whole site.
 *
 * @return bool
 * @since 5.2.8
 */
function urcr_has_whole_site_access_rule() {
	static $has_whole_site_rule = null;

	if ( null !== $has_whole_site_rule ) {
		return $has_whole_site_rule;
	}

	$has_whole_site_rule = false;

	foreach ( urcr_get_published_access_rules() as $access_rule_post ) {
		$access_rule = json_decode( $access_rule_post->post_content, true );

		if ( ! is_array( $access_rule ) || empty( $access_rule['enabled'] ) || empty( $access_rule['target_contents'] ) ) {
			continue;
		}

		if ( ! ur_string_to_bool( $access_rule['enabled'] ) || ! is_array( $access_rule['target_contents'] ) ) {
			continue;
		}

		if ( in_array( 'whole_site', wp_list_pluck( $access_rule['target_contents'], 'type' ), true ) ) {
			$has_whole_site_rule = true;
			break;
		}
	}

	return $has_whole_site_rule;
}

/**
 * Resolve the access rules that apply to the given post.
 *
 * Whole site rules and post targeted rules are resolved as two independent passes,
 * because the front end enforces them through two independent hooks:
 * URCR_Frontend::advanced_restriction_with_access_rules() only ever sees post targeted
 * rules, while URCR_Frontend::restrict_whole_site() handles the whole site ones. A
 * restriction from either pass wins, so a grant in one pass must never cancel a
 * restriction found by the other. Nothing is applied here, this only decides.
 *
 * @param object $target_post Post to check against.
 *
 * @return array {
 *     Resolution of each pass, keyed 'whole_site' and 'post'.
 *
 *     @type array $... {
 *         @type bool       $granted Whether a rule in this pass explicitly granted access.
 *         @type array|null $rule    The rule that restricts access, when one matched.
 *         @type bool       $matched Whether any rule in this pass targeted the post at all.
 *         @type int        $rule_id          ID of the newest rule that restricts access, 0 when none.
 *         @type int        $granting_rule_id ID of the newest rule that grants access, 0 when none.
 *     }
 * }
 * @since 5.2.8
 */
function urcr_resolve_access_rules( $target_post ) {
	$resolved = array(
		'whole_site' => array(
			'granted'          => false,
			'rule'             => null,
			'matched'          => false,
			'rule_id'          => 0,
			'granting_rule_id' => 0,
		),
		'post'       => array(
			'granted'          => false,
			'rule'             => null,
			'matched'          => false,
			'rule_id'          => 0,
			'granting_rule_id' => 0,
		),
	);

	foreach ( urcr_get_published_access_rules() as $access_rule_post ) {
		$access_rule = json_decode( $access_rule_post->post_content, true );

		if ( ! urcr_is_access_rule_evaluable( $access_rule ) ) {
			continue;
		}

		/*
		 * Whole site targets are matched by type, exactly as
		 * URCR_Frontend::restrict_whole_site() does. urcr_is_target_post() skips any target
		 * without a non-empty 'value', and both the legacy migration and the membership rule
		 * save path build whole site targets with no 'value' at all.
		 */
		if ( in_array( 'whole_site', wp_list_pluck( $access_rule['target_contents'], 'type' ), true ) ) {
			$pass = 'whole_site';
		} elseif ( true === urcr_is_target_post( $access_rule['target_contents'], $target_post ) ) {
			$pass = 'post';
		} else {
			continue;
		}

		$resolved[ $pass ]['matched'] = true;

		$should_allow_access = urcr_is_allow_access( $access_rule['logic_map'], $target_post );
		$access_control      = ! empty( $access_rule['actions'][0]['access_control'] ) ? $access_rule['actions'][0]['access_control'] : 'access';

		if ( ( $should_allow_access && 'access' === $access_control ) || ( ! $should_allow_access && 'restrict' === $access_control ) ) {
			$resolved[ $pass ]['granted'] = true;

			if ( ! $resolved[ $pass ]['granting_rule_id'] ) {
				$resolved[ $pass ]['granting_rule_id'] = (int) $access_rule_post->ID;
			}
		} elseif ( null === $resolved[ $pass ]['rule'] ) {
			// Rules come newest first, so the newest restricting rule decides, as on the front end.
			$resolved[ $pass ]['rule']    = $access_rule;
			$resolved[ $pass ]['rule_id'] = (int) $access_rule_post->ID;
		}
	}

	return $resolved;
}

/**
 * See if the current user satisfies a basic restriction mode.
 *
 * @param string $allow_access_to      Allow access mode. 0: logged in users, 1: roles, 2: guests, 3: memberships.
 * @param array  $allowed_roles        Roles allowed by the mode.
 * @param array  $allowed_memberships  Memberships allowed by the mode.
 *
 * @return bool
 * @since 5.2.8
 */
function urcr_is_basic_access_granted( $allow_access_to, $allowed_roles, $allowed_memberships ) {
	$current_user_roles = ( is_user_logged_in() && ! empty( wp_get_current_user()->roles ) ) ? (array) wp_get_current_user()->roles : array();

	switch ( (string) $allow_access_to ) {
		case '0':
			return is_user_logged_in();

		case '1':
			if ( ! is_array( $allowed_roles ) ) {
				return false;
			}

			return ! empty( array_intersect( $current_user_roles, $allowed_roles ) );

		case '2':
			return ! is_user_logged_in();

		case '3':
			if ( ! ur_check_module_activation( 'membership' ) || ! is_array( $allowed_memberships ) ) {
				return false;
			}

			return urm_check_user_membership_has_access( $allowed_memberships );
	}

	return true;
}

/**
 * See if the current user is allowed to read the given post.
 *
 * Authorization gate for the WordPress core REST API. It mirrors the decisions taken by
 * the template based restriction flow, which still evaluates access inline in
 * URCR_Frontend, and it only decides, it never applies a restriction. Keep both in step
 * until the template flow is consolidated onto this function. Anything that can make this
 * return false must also be reported by urcr_has_restriction_source(), which lets the REST
 * API skip checking every post on a site where nothing can restrict content.
 *
 * @param int|object $target_post Post ID or post object to check against.
 *
 * @return bool True when the content may be read, false when it is restricted.
 * @since 5.2.8
 */
function urcr_is_content_access_granted( $target_post ) {
	if ( ! ur_string_to_bool( get_option( 'user_registration_content_restriction_enable', true ) ) ) {
		return true;
	}

	$target_post = is_object( $target_post ) ? $target_post : get_post( $target_post );

	if ( ! $target_post instanceof WP_Post ) {
		return true;
	}

	$post_id = absint( $target_post->ID );

	if ( ! $post_id || is_super_admin() || current_user_can( 'edit_post', $post_id ) ) {
		return true;
	}

	if ( urcr_is_page_excluded( $post_id ) ) {
		return true;
	}

	$override_global_settings = get_post_meta( $post_id, 'urcr_meta_override_global_settings', true );

	// Per post restriction replaces the global settings entirely.
	if ( ur_string_to_bool( $override_global_settings ) ) {
		$allow_to = get_post_meta( $post_id, 'urcr_allow_to', true );

		// A role restriction without any selected role never restricts on the front end.
		if ( '1' === (string) $allow_to && empty( get_post_meta( $post_id, 'urcr_meta_roles', true ) ) ) {
			return true;
		}

		return urcr_is_basic_access_granted(
			$allow_to,
			get_post_meta( $post_id, 'urcr_meta_roles', true ),
			get_post_meta( $post_id, 'urcr_meta_memberships', true )
		);
	}

	$resolved_rules = urcr_resolve_access_rules( $target_post );
	$whole_site     = $resolved_rules['whole_site'];
	$post_targeted  = $resolved_rules['post'];

	/*
	 * Post targeted rules, as enforced by
	 * URCR_Frontend::advanced_restriction_with_access_rules(). Within this pass a granting
	 * rule wins over a restricting one, but a whole site grant does not reach it.
	 */
	if ( ! $post_targeted['granted'] && null !== $post_targeted['rule'] ) {
		return false;
	}

	/*
	 * Whole site rules, as enforced separately by URCR_Frontend::restrict_whole_site().
	 * That method returns early for a whole site grant and then, before applying the
	 * restriction, walks the post targeted rules once more and bails out on a grant there
	 * too, so either grant lifts a whole site restriction.
	 */
	if ( ! $whole_site['granted'] && ! $post_targeted['granted'] && null !== $whole_site['rule'] ) {
		return false;
	}

	$rules_granted_access = $whole_site['granted'] || $post_targeted['granted'];

	// Whole site members only, applied when no access rule covers the whole site.
	if ( ! $rules_granted_access
		&& ur_string_to_bool( get_option( 'user_registration_content_restriction_whole_site_access', false ) )
		&& ! urcr_has_whole_site_access_rule() ) {

		$basic_access_granted = urcr_is_basic_access_granted(
			get_option( 'user_registration_content_restriction_allow_access_to', '0' ),
			get_option( 'user_registration_content_restriction_allow_to_roles', 'administrator' ),
			get_option( 'user_registration_content_restriction_allow_to_memberships' )
		);

		if ( ! $basic_access_granted ) {
			return false;
		}
	}

	// Content drip delays content that no rule has restricted outright.
	if ( urcr_is_content_drip_pending( $target_post ) ) {
		return false;
	}

	return true;
}

/**
 * See if any Elementor element in the given tree is switched to "Restrict This Section".
 *
 * @param array $elements Decoded Elementor elements, as stored in the _elementor_data meta.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_elementor_has_restricted_section( $elements ) {
	foreach ( (array) $elements as $element ) {
		if ( ! is_array( $element ) ) {
			continue;
		}

		if ( ! empty( $element['settings']['urcr_restrict_section'] ) && ur_string_to_bool( $element['settings']['urcr_restrict_section'] ) ) {
			return true;
		}

		if ( ! empty( $element['elements'] ) && urcr_elementor_has_restricted_section( $element['elements'] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Drop every Elementor element switched to "Restrict This Section", with everything inside it.
 *
 * @param array $elements Decoded Elementor elements, as stored in the _elementor_data meta.
 *
 * @return array Elements without the restricted ones.
 * @since 5.3.4
 */
function urcr_elementor_without_restricted_sections( $elements ) {
	$kept = array();

	foreach ( (array) $elements as $element ) {
		if ( is_array( $element ) && ! empty( $element['settings']['urcr_restrict_section'] ) && ur_string_to_bool( $element['settings']['urcr_restrict_section'] ) ) {
			continue;
		}

		if ( is_array( $element ) && ! empty( $element['elements'] ) ) {
			$element['elements'] = urcr_elementor_without_restricted_sections( $element['elements'] );
		}

		$kept[] = $element;
	}

	return $kept;
}

/**
 * See if the current visitor is denied a restricted Elementor section of the given post.
 *
 * Elementor also stores a plain copy of every section in post_content, which the render time
 * section restriction never touches, so anything derived from post_content needs this check.
 *
 * @param int|WP_Post $post Post ID or object.
 *
 * @return bool True when the post has a restricted section the visitor cannot read.
 * @since 5.3.4
 */
function urcr_is_elementor_section_denied( $post ) {
	static $denials  = array();
	static $checking = false;

	$post = get_post( $post );

	if ( ! $post instanceof WP_Post ) {
		return false;
	}

	$data = get_post_meta( $post->ID, '_elementor_data', true );
	// Most posts never use the setting, so skip decoding their large builder data.
	$elements = is_string( $data ) && false !== strpos( $data, 'urcr_restrict_section' ) ? json_decode( $data, true ) : $data;

	if ( ! is_array( $elements ) || ! urcr_elementor_has_restricted_section( $elements ) ) {
		return false;
	}

	// Without a per post override the shortcode decides from global settings alone, so one answer serves every such post.
	$scope = 'on' === get_post_meta( $post->ID, 'urcr_meta_override_global_settings', true ) ? $post->ID : 'global';
	$key   = get_current_blog_id() . ':' . get_current_user_id() . ':' . $scope;

	if ( isset( $denials[ $key ] ) ) {
		return $denials[ $key ];
	}

	// A denial message that asks for an excerpt mid-check must neither recurse nor have its guess cached.
	if ( $checking ) {
		return true;
	}

	$checking = true;

	try {
		$denials[ $key ] = urcr_is_restrict_shortcode_denied( $post );
	} finally {
		$checking = false;
	}

	return $denials[ $key ];
}

/**
 * Ask the [urcr_restrict] shortcode, as a restricted Elementor section does, whether it hides its content.
 *
 * @param WP_Post $post Post the section belongs to; the shortcode reads it from the global.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_is_restrict_shortcode_denied( $post ) {
	$previous_post   = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
	$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

	try {
		$rendered = do_shortcode( '[urcr_restrict]granted[/urcr_restrict]' );
	} finally {
		$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the caller's post.
	}

	return 'granted' !== $rendered;
}

/**
 * See if the given post is still waiting for its content drip to release.
 *
 * @param object $target_post Post to check against.
 *
 * @return bool
 * @since 5.2.8
 */
function urcr_is_content_drip_pending( $target_post ) {
	if ( ! urcr_is_content_drip_enabled() ) {
		return false;
	}

	if ( ! class_exists( '\WPEverest\URM\ContentDrip\Frontend' ) ) {
		return false;
	}

	return \WPEverest\URM\ContentDrip\Frontend::is_drip_pending( $target_post );
}

/**
 * Read the paywall options saved on a "message" rule action.
 *
 * @param array $action Rule action.
 *
 * @return array
 * @since x.x.x
 */
function urcr_get_paywall_settings( $action ) {
	$paywall = isset( $action['paywall'] ) && is_array( $action['paywall'] ) ? $action['paywall'] : array();
	$period  = isset( $paywall['meter_period'] ) ? $paywall['meter_period'] : 'month';

	return array(
		'style'              => isset( $paywall['style'] ) && 'preview' === $paywall['style'] ? 'preview' : 'card',
		'preview_paragraphs' => isset( $paywall['preview_paragraphs'] ) ? min( 20, max( 1, absint( $paywall['preview_paragraphs'] ) ) ) : 3,
		'meter_limit'        => isset( $paywall['meter_limit'] ) ? absint( $paywall['meter_limit'] ) : 0,
		'meter_period'       => in_array( $period, array( 'day', 'week', 'month' ), true ) ? $period : 'month',
		'meter_audience'     => isset( $paywall['meter_audience'] ) && 'everyone' === $paywall['meter_audience'] ? 'everyone' : 'members',
	);
}

/**
 * Remember the list teaser of a restricted post, or read the teasers kept so far in this request.
 *
 * Another block or loop on the same page can load its own copy of the post with the full text, so lists must
 * output the teaser kept here and never the text they were given.
 *
 * @param int         $post_id Post ID to remember. Leave empty to only read.
 * @param string|null $teaser  Teaser markup, or null when the post has none.
 *
 * @return array Teasers, keyed by blog and post ID.
 * @since x.x.x
 */
function urcr_paywall_teaser_posts( $post_id = 0, $teaser = '' ) {
	static $teasers = array();

	if ( $post_id ) {
		$teasers[ get_current_blog_id() . ':' . absint( $post_id ) ] = $teaser;
	}

	return $teasers;
}

/**
 * Get the list teaser of a restricted post, whichever list on the page shows it.
 *
 * Feeds and REST responses never get it, so the syndication restriction keeps blanking those.
 * A post viewed on its own page has the full paywall instead, and a password protected post shows nothing.
 *
 * @param int $post_id Post ID.
 *
 * @return string|null Teaser markup, or null when the post has none in this page.
 * @since x.x.x
 */
function urcr_get_paywall_teaser( $post_id ) {
	$post_id = absint( $post_id );

	if ( ! $post_id || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || urcr_is_main_singular( $post_id ) || post_password_required( $post_id ) ) {
		return null;
	}

	$key     = get_current_blog_id() . ':' . $post_id;
	$teasers = urcr_paywall_teaser_posts();

	if ( ! array_key_exists( $key, $teasers ) ) {
		// Saved as "none" first, so a block inside the teaser that asks for the same post cannot loop.
		urcr_paywall_teaser_posts( $post_id, null );
		$teasers = urcr_paywall_teaser_posts( $post_id, urcr_find_paywall_teaser( $post_id ) );
	}

	return $teasers[ $key ];
}

/**
 * Work out the list teaser of a post that is not part of the main query, such as a post list on a normal page.
 *
 * @param int $post_id Post ID.
 *
 * @return string|null Teaser markup, or null when no rule shows this visitor a preview of the post.
 * @since x.x.x
 */
function urcr_find_paywall_teaser( $post_id ) {
	$post = get_post( $post_id );

	// Restriction settings saved on the post itself replace the rules, and those have no preview.
	if ( ! $post instanceof WP_Post || ur_string_to_bool( get_post_meta( $post_id, 'urcr_meta_override_global_settings', true ) ) ) {
		return null;
	}

	$decision = urcr_find_deciding_rule( urcr_get_published_access_rules(), $post );

	if ( $decision['access_granted'] || null === $decision['restriction_rule'] ) {
		return null;
	}

	$action  = $decision['restriction_rule']['actions'][0];
	$paywall = urcr_get_paywall_settings( $action );

	if ( empty( $action['type'] ) || 'message' !== $action['type'] || 'preview' !== $paywall['style'] || urcr_is_whole_site_restricted() || urcr_is_content_access_granted( $post ) ) {
		return null;
	}

	return urcr_build_paywall_teaser( $post );
}

/**
 * Build the list teaser of a restricted post: its first paragraph.
 *
 * @param WP_Post $post Restricted post.
 *
 * @return string
 * @since x.x.x
 */
function urcr_build_paywall_teaser( $post ) {
	ob_start();
	urcr_get_template(
		'paywall-list-teaser.php',
		array(
			'teaser' => urcr_get_paywall_preview( $post, 1 ),
		)
	);

	return ob_get_clean();
}

/**
 * Whether the whole site is restricted, by the global setting or by a rule. Previews are off then.
 *
 * @return bool
 * @since x.x.x
 */
function urcr_is_whole_site_restricted() {
	return ur_string_to_bool( get_option( 'user_registration_content_restriction_whole_site_access', false ) ) || urcr_has_whole_site_access_rule();
}

/**
 * Turn a list teaser into a plain text excerpt, as long as the theme wants excerpts to be.
 *
 * @param string $teaser Teaser markup.
 *
 * @return string
 * @since x.x.x
 */
function urcr_get_paywall_teaser_excerpt( $teaser ) {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filters, so theme settings apply.
	$length = (int) apply_filters( 'excerpt_length', 55 );
	$more   = apply_filters( 'excerpt_more', ' [&hellip;]' );
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

	return wp_trim_words( str_replace( '<', ' <', $teaser ), $length, $more );
}

/**
 * Whether the post is the one being viewed on its own page.
 *
 * @param int $post_id Post ID.
 *
 * @return bool
 * @since x.x.x
 */
function urcr_is_main_singular( $post_id ) {
	return is_singular() && (int) get_queried_object_id() === (int) $post_id;
}

/**
 * Build the teaser shown above the paywall: the first few blocks or paragraphs of the post.
 *
 * Only the teaser is sent to the browser, never the hidden rest of the post. It stops at the first
 * block that is not plain text or media, since a group, columns or dynamic block can hold the whole post.
 * A post that fits inside the preview keeps its last part hidden, so the teaser is never the whole post.
 *
 * @param WP_Post $post       Restricted post.
 * @param int     $paragraphs How many blocks or paragraphs to show.
 *
 * @return string
 * @since x.x.x
 */
function urcr_get_paywall_preview( $post, $paragraphs ) {
	$content = strip_shortcodes( $post->post_content );

	if ( has_blocks( $content ) ) {
		$safe_blocks = apply_filters(
			'urcr_paywall_preview_blocks',
			array( 'core/paragraph', 'core/heading', 'core/image', 'core/list', 'core/separator', 'core/spacer' )
		);

		$parts      = array();
		$all_blocks = parse_blocks( $content );
		foreach ( $all_blocks as $index => $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( ! in_array( $block['blockName'], $safe_blocks, true ) ) {
				// Dynamic blocks save no text of their own, and a button or script hides nothing worth paying for.
				if ( urcr_preview_part_has_content( serialize_blocks( array_slice( $all_blocks, $index ) ) ) ) {
					$parts[] = false;
				}
				break;
			}
			$part    = render_block( $block );
			$parts[] = $part;
			if ( count( $parts ) > $paragraphs && urcr_preview_part_has_content( $part ) ) {
				break;
			}
		}
	} else {
		$parts = urcr_split_preview_paragraphs( $content );
	}

	$shown = array_filter( array_slice( $parts, 0, $paragraphs ) );

	if ( ! in_array( false, $parts, true ) && ! array_filter( array_slice( $parts, $paragraphs ), 'urcr_preview_part_has_content' ) ) {
		do {
			$last = array_pop( $shown );
		} while ( null !== $last && ! urcr_preview_part_has_content( $last ) );

		if ( ! array_filter( $shown, 'urcr_preview_part_has_content' ) ) {
			$shown = array( urcr_shorten_preview_part( (string) $last ) );
		}
	}

	$html = implode( '', $shown );

	return wp_kses_post( force_balance_tags( $html ) );
}

/**
 * Split classic editor content into the paragraphs, headings, lists and images a preview may show.
 *
 * Stops at the first piece it cannot split safely, so a preview shows too little instead of paid text.
 *
 * @param string $content Post content without shortcodes.
 *
 * @return array Markup of each piece. Ends with false when the post goes on with something a preview cannot show.
 * @since x.x.x
 */
function urcr_split_preview_paragraphs( $content ) {
	$html = (string) preg_replace( '/<!--.*?(?:-->|$)/s', '', $content );
	// Page wrappers would hide the paragraphs inside them, so each wrapper tag becomes a paragraph break.
	$html = (string) preg_replace( '#</?(?:div|section|article|main)(?=[\s>/])[^>]*>#i', "\n\n", $html );
	$html = wpautop( $html );

	preg_match_all( '#\G\s*(<(p|h[1-6]|ul|ol|figure)(?=[\s>])[^>]*>.*?</\2\s*>|<(?:img|hr)(?=[\s>/])[^>]*>)#is', $html, $matches );

	$parts = array();
	$rest  = $html;
	foreach ( (array) $matches[1] as $part ) {
		// A block inside another one means a missing closing tag, which can pull in the rest of the post.
		if ( preg_match( '#<(?:p|h[1-6]|blockquote|table|pre|script|style)(?=[\s>/])#i', substr( $part, 1 ) ) ) {
			break;
		}
		$parts[] = $part;
		$rest    = substr( ltrim( $rest ), strlen( $part ) );
	}

	if ( urcr_preview_part_has_content( $rest ) ) {
		$parts[] = false;
	}

	return $parts;
}

/**
 * Whether a piece of a post holds text or media. Empty paragraphs, spacers, buttons and scripts do not count.
 *
 * @param string|false $part Markup, or false for something a preview cannot show.
 *
 * @return bool
 * @since x.x.x
 */
function urcr_preview_part_has_content( $part ) {
	$html = preg_replace(
		array(
			'#<(script|style|noscript|button)(?=[\s>])[^>]*>.*?</\1\s*>#is',
			'#<a\s[^>]*class=["\'][^"\']*(?:button|btn)[^>]*>.*?</a\s*>#is',
		),
		'',
		(string) $part
	);
	$text = strip_tags( (string) $html, '<img><video><audio><iframe><embed><object>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- media tags must stay.

	return false === $part || '' !== trim( str_replace( array( '&nbsp;', '&#160;', "\xC2\xA0" ), ' ', $text ) );
}

/**
 * Shorten the only piece of a post to its first words: 55 at most, and never more than half.
 *
 * @param string $part Markup.
 *
 * @return string Empty when there is not enough text to hold some back.
 * @since x.x.x
 */
function urcr_shorten_preview_part( $part ) {
	$text  = trim( wp_strip_all_tags( str_replace( '<', ' <', $part ) ) );
	$words = min( 55, (int) floor( count( preg_split( '/[\n\r\t ]+/', $text ) ) / 2 ) );

	return $words > 0 ? '<p>' . wp_trim_words( $text, $words ) . '</p>' : '';
}

/**
 * Metered paywall: let a visitor read a few restricted posts in full each period.
 *
 * Counts each post once. Members are tracked in user meta, guests in a cookie.
 *
 * @param array $paywall Paywall settings from urcr_get_paywall_settings().
 * @param int   $post_id Restricted post ID.
 *
 * @return bool True when the visitor still has free reads left and gets the full post.
 * @since x.x.x
 */
function urcr_paywall_meter_allows( $paywall, $post_id ) {
	$limit = $paywall['meter_limit'];

	if ( $limit < 1 || ! urcr_is_main_singular( $post_id ) ) {
		return false;
	}

	// By default only logged-in users get free reads: a guest count lives in a cookie that scrapers simply never send.
	if ( 'members' === $paywall['meter_audience'] && ! is_user_logged_in() ) {
		return false;
	}

	// The page differs per visitor from here on, so page caches must not store one visitor's free read and serve it to everyone.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	if ( ! headers_sent() ) {
		nocache_headers();
	}

	$formats = array(
		'day'   => 'Y-m-d',
		'week'  => 'o-\WW',
		'month' => 'Y-m',
	);
	$current = array_map( 'gmdate', $formats );
	$period  = $current[ $paywall['meter_period'] ];
	$user_id = get_current_user_id();
	$meter   = array();

	if ( $user_id ) {
		$meter = (array) get_user_meta( $user_id, 'urcr_paywall_meter', true );
	} elseif ( isset( $_COOKIE['urcr_paywall_meter'] ) ) {
		foreach ( explode( '|', sanitize_text_field( wp_unslash( $_COOKIE['urcr_paywall_meter'] ) ) ) as $count ) {
			$bits              = explode( ':', $count, 2 );
			$meter[ $bits[0] ] = isset( $bits[1] ) ? explode( ',', $bits[1] ) : array();
		}
	}

	// Rules can use different periods, so each period keeps its own count. Past periods are dropped.
	$meter = array_intersect_key( $meter, array_flip( $current ) );
	foreach ( $meter as $key => $counted ) {
		$meter[ $key ] = array_values( array_filter( array_map( 'absint', (array) $counted ) ) );
	}

	$ids = isset( $meter[ $period ] ) ? $meter[ $period ] : array();

	if ( ! in_array( (int) $post_id, $ids, true ) ) {
		if ( count( $ids ) >= $limit ) {
			return false;
		}

		$ids[]            = (int) $post_id;
		$meter[ $period ] = $ids;

		if ( $user_id ) {
			update_user_meta( $user_id, 'urcr_paywall_meter', $meter );
		} elseif ( ! headers_sent() ) {
			$counts = array();
			foreach ( $meter as $key => $counted ) {
				$counts[] = $key . ':' . implode( ',', $counted );
			}
			setcookie( 'urcr_paywall_meter', implode( '|', $counts ), time() + MONTH_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		}
	}

	static $noticed = array();

	if ( isset( $noticed[ $post_id ] ) ) {
		return true;
	}
	$noticed[ $post_id ] = true;

	$left = $limit - count( $ids );

	add_filter(
		'the_content',
		function ( $content ) use ( $post_id, $left, $paywall ) {
			if ( ! in_the_loop() || (int) get_the_ID() !== (int) $post_id ) {
				return $content;
			}

			ob_start();
			urcr_get_template(
				'paywall-meter-notice.php',
				array(
					'left'   => $left,
					'period' => $paywall['meter_period'],
				)
			);

			return ob_get_clean() . $content;
		},
		PHP_INT_MAX
	);

	return true;
}

/**
 * Lock icon shown next to the date of a restricted post in a list.
 *
 * Icon only, so it needs no translated text beyond its accessible name.
 *
 * @return string Escaped markup, with the styles printed once per page.
 * @since x.x.x
 */
function urcr_get_locked_icon() {
	// The markup can be built for a place the theme never prints, so the styles are not part of it.
	if ( ! wp_style_is( 'urcr-locked-icon', 'enqueued' ) ) {
		wp_register_style( 'urcr-locked-icon', false, array(), UR_VERSION );
		wp_enqueue_style( 'urcr-locked-icon' );
		wp_add_inline_style( 'urcr-locked-icon', '.urcr-locked-icon{display:inline-block;width:1em;height:1em;margin-inline-start:.5em;vertical-align:-.125em;background:currentColor;-webkit-mask:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Cpath d=%27M7 10V7a5 5 0 0 1 10 0v3h1a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h1zm2 0h6V7a3 3 0 0 0-6 0v3z%27/%3E%3C/svg%3E") center/contain no-repeat;mask:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Cpath d=%27M7 10V7a5 5 0 0 1 10 0v3h1a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h1zm2 0h6V7a3 3 0 0 0-6 0v3z%27/%3E%3C/svg%3E") center/contain no-repeat}p>.urcr-locked-icon:first-child{margin-inline:0 .5em}' );
	}

	$label = esc_attr__( 'Members only', 'user-registration' );

	return '<span class="urcr-locked-icon" role="img" aria-label="' . $label . '" title="' . $label . '"></span>';
}

/**
 * Put the lock icon at the start of a teaser, inside its first paragraph when it has one.
 *
 * @param string $html Teaser or excerpt markup.
 *
 * @return string
 * @since x.x.x
 */
function urcr_prepend_locked_icon( $html ) {
	return preg_replace( '/^(\s*<p(?:\s[^>]*)?>)?/i', '$1' . urcr_get_locked_icon(), $html, 1 );
}

/**
 * Show the lock icon in themes that list posts by excerpt. Block themes get it next to the post date.
 *
 * @param string $excerpt Excerpt about to be printed.
 *
 * @return string
 * @since x.x.x
 */
function urcr_add_locked_icon_to_excerpt( $excerpt ) {
	if ( ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) || null === urcr_get_paywall_teaser( get_the_ID() ) ) {
		return $excerpt;
	}

	return urcr_prepend_locked_icon( $excerpt );
}
add_filter( 'the_excerpt', 'urcr_add_locked_icon_to_excerpt', 20 );

/**
 * Add the lock icon at the end of the date of a restricted post in a list (block themes).
 *
 * @param string        $content  Date block markup.
 * @param array         $block    Parsed block.
 * @param WP_Block|null $instance Block instance, which holds the post it renders.
 *
 * @return string
 * @since x.x.x
 */
function urcr_add_locked_icon_to_post_date( $content, $block = array(), $instance = null ) {
	$post_id = $instance instanceof WP_Block && ! empty( $instance->context['postId'] ) ? $instance->context['postId'] : 0;

	if ( ! $post_id || null === urcr_get_paywall_teaser( $post_id ) ) {
		return $content;
	}

	// Inside the date block, so the icon sits on the date line and not as a block of its own.
	$end = strrpos( $content, '</div>' );

	return false === $end ? $content . urcr_get_locked_icon() : substr_replace( $content, urcr_get_locked_icon(), $end, 0 );
}
add_filter( 'render_block_core/post-date', 'urcr_add_locked_icon_to_post_date', 10, 3 );

/**
 * Whether the Social Connect addon is active with social sign-in turned on.
 *
 * @return bool
 * @since x.x.x
 */
function urcr_paywall_social_available() {
	return defined( 'URSC_ABSPATH' ) && function_exists( 'URSC' ) && ur_string_to_bool( get_option( 'user_registration_social_setting_enable_social_registration', false ) );
}

/**
 * Build the Social Connect sign-in buttons for the {{social_login}} smart tag.
 *
 * Uses the addon's own template, so button style and enabled providers follow its settings.
 *
 * @param array $providers Optional provider keys (google, facebook...) to keep. Empty keeps all enabled ones.
 *
 * @return string
 * @since x.x.x
 */
function urcr_get_social_login_buttons( $providers = array() ) {
	if ( ! urcr_paywall_social_available() ) {
		return '';
	}

	wp_enqueue_style( 'user-registration-social-connect-style', URSC()->plugin_url() . '/assets/css/user-registration-social-connect-style.css', array(), URSC_VERSION );

	$form_id = 0;
	ob_start();
	include URSC_ABSPATH . 'includes/views/social-login-template.php';

	// Restriction messages go through the_content, whose auto-paragraphs break the template's multi-line markup.
	$html = preg_replace( '/>\s+</', '><', preg_replace( '/\s+/', ' ', ob_get_clean() ) );

	if ( $providers ) {
		$html = preg_replace_callback(
			'/<li class="ursc-login-media ursc-login-media--([a-z]+)">.*?<\/li>/',
			function ( $item ) use ( $providers ) {
				return in_array( $item[1], $providers, true ) ? $item[0] : '';
			},
			$html
		);
	}

	return false === strpos( $html, '<li ' ) ? '' : urcr_send_social_buttons_to_login_page( $html );
}

/**
 * Point the Social Connect buttons at the login page, with the current page as the place to return to.
 *
 * Networks only accept return addresses the site owner registered. The buttons use the page they are on,
 * so on a restricted post every post would need registering.
 *
 * @param string $html Social Connect buttons.
 *
 * @return string Unchanged when the site has no login or account page.
 * @since x.x.x
 */
function urcr_send_social_buttons_to_login_page( $html ) {
	$page_id   = absint( get_option( 'user_registration_login_page_id' ) );
	$page_id   = $page_id ? $page_id : (int) ur_get_page_id( 'myaccount' );
	$login_url = $page_id > 0 ? get_permalink( $page_id ) : '';

	if ( ! $login_url ) {
		return $html;
	}

	return preg_replace_callback(
		'/href=(["\'])([^"\']*user_registration_social_login=([a-z]+)[^"\']*)\1/',
		function ( $link ) use ( $login_url ) {
			$return_to = is_singular() ? get_permalink( get_queried_object_id() ) : strtok( $link[2], '?' );

			return 'href="' . esc_url(
				add_query_arg(
					array(
						'user_registration_social_login' => $link[3],
						'ursc_action'                    => 'login',
						'ursc_redirect_to'               => rawurlencode( $return_to ),
					),
					$login_url
				)
			) . '"';
		},
		$html
	);
}

/**
 * See if the content drip module is running.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_is_content_drip_enabled() {
	return defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE && ur_check_module_activation( 'content-drip' );
}

/**
 * See if any published access rule can be evaluated.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_has_evaluable_access_rule() {
	foreach ( urcr_get_published_access_rules() as $access_rule_post ) {
		if ( urcr_is_access_rule_evaluable( json_decode( $access_rule_post->post_content, true ) ) ) {
			return true;
		}
	}

	return false;
}

/**
 * See if any post replaces the global restriction settings with its own.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_has_post_override() {
	global $wpdb;

	// Only values that are clearly off are ignored, so an unfamiliar value errs towards checking the posts.
	$disabled_values = array( '', '0', 'no', 'off', 'false' );
	$placeholders    = implode( ', ', array_fill( 0, count( $disabled_values ), '%s' ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Existence check on one meta key; the placeholders are generated above.
	$override_id = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value NOT IN ( {$placeholders} ) LIMIT 1", array_merge( array( 'urcr_meta_override_global_settings' ), $disabled_values ) ) );

	return null !== $override_id;
}

/**
 * See if anything on this site can restrict a post, so callers can skip per post access checks.
 *
 * @return bool
 * @since 5.3.4
 */
function urcr_has_restriction_source() {
	return ur_string_to_bool( get_option( 'user_registration_content_restriction_whole_site_access', false ) )
		|| urcr_is_content_drip_enabled()
		|| urcr_has_evaluable_access_rule()
		|| urcr_has_post_override();
}
