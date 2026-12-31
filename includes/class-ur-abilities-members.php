<?php
/**
 * Ability callbacks for members: reading, approving, denying, deleting and registration statistics.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks for members: reading, approving, denying, deleting and registration statistics. */
class UR_Abilities_Members {
	/**
	 * List members on this site only, including registration-only members.
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function list_members( $input ) {
		$page = UR_Abilities_Common::page( $input );
		if ( isset( $input['status'] ) || isset( $input['email_verified'] ) ) {
			return self::filter_members( $input, $page );
		}
		$query            = new WP_User_Query(
			self::member_query( $input ) + array(
				'number' => $page['per_page'] + 1,
				'offset' => ( $page['page'] - 1 ) * $page['per_page'],
			)
		);
		$users            = $query->get_results();
		$page['has_more'] = count( $users ) > $page['per_page'];
		foreach ( array_slice( $users, 0, $page['per_page'] ) as $user ) {
			$page['items'][] = self::member( $user );
		}
		return $page;
	}

	/**
	 * Page through members matching a status filter.
	 *
	 * Status spans several user meta keys, so members are filtered with the same
	 * resolver the output uses instead of a meta query that could disagree with it.
	 *
	 * @param array $input Validated input.
	 * @param array $page  Page response.
	 * @return array|WP_Error
	 */
	private static function filter_members( $input, $page ) {
		$filters = array();
		if ( isset( $input['status'] ) ) {
			$filters['registration_status'] = $input['status'];
		}
		if ( isset( $input['email_verified'] ) ) {
			// GET requests on WordPress 6.9 pass booleans as strings.
			$filters['email_verified'] = rest_sanitize_boolean( $input['email_verified'] );
		}
		$skip = ( $page['page'] - 1 ) * $page['per_page'];
		$args = self::member_query( $input ) + array(
			'number' => 200,
			'fields' => 'all_with_meta',
		);
		for ( $offset = 0; $offset < 10000; $offset += 200 ) {
			$args['offset'] = $offset;
			$query          = new WP_User_Query( $args );
			$users          = $query->get_results();
			foreach ( $users as $user ) {
				$member = self::member( $user );
				foreach ( $filters as $key => $value ) {
					if ( $value !== $member[ $key ] ) {
						continue 2;
					}
				}
				if ( $skip > 0 ) {
					--$skip;
					continue;
				}
				if ( count( $page['items'] ) === $page['per_page'] ) {
					$page['has_more'] = true;
					return $page;
				}
				$page['items'][] = $member;
			}
			if ( count( $users ) < 200 ) {
				return $page;
			}
		}
		$args['offset'] = 10000;
		$args['number'] = 1;
		$args['fields'] = 'ID';
		$query          = new WP_User_Query( $args );
		if ( ! $query->get_results() ) {
			return $page;
		}
		return UR_Abilities_Error::invalid( 'ur_abilities_member_limit', __( 'More than 10000 members to filter. Add a form_id to narrow the list.', 'user-registration' ) );
	}

	/**
	 * Read a member's identity and membership subscriptions.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_member( $input ) {
		$query = new WP_User_Query(
			self::member_query( array() ) + array(
				'include' => array( $input['id'] ),
				'number'  => 1,
			)
		);
		$users = $query->get_results();
		if ( ! $users ) {
			return UR_Abilities_Common::not_found();
		}
		$result                         = self::member( $users[0] );
		$result['membership_available'] = UR_Abilities_Common::membership_ready();
		$result['subscriptions']        = array();
		if ( $result['membership_available'] ) {
			$repository    = new \WPEverest\URMembership\Admin\Repositories\MembersRepository();
			$subscriptions = $repository->get_member_membership_by_id( $users[0]->ID );
			foreach ( (array) $subscriptions as $subscription ) {
				$result['subscriptions'][] = array(
					'id'            => (int) $subscription['subscription_id'],
					'membership_id' => (int) $subscription['post_id'],
					'name'          => wp_strip_all_tags( $subscription['post_title'] ),
					'status'        => (string) $subscription['status'],
					'start_date'    => (string) $subscription['start_date'],
					'expiry_date'   => (string) $subscription['expiry_date'],
				);
			}
		}
		return $result;
	}

	/**
	 * Describe what approving a member would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_approve_member( $input ) {
		$user = self::moderated_member( $input['id'], 'approved' );

		return is_wp_error( $user ) ? $user : sprintf(
			/* translators: 1: username, 2: email address. */
			__( 'Approve %1$s (%2$s). They will be able to log in, and the approval email is sent if it is turned on.', 'user-registration' ),
			$user->user_login,
			$user->user_email
		);
	}

	/**
	 * Approve a member the same way the Users screen does.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function approve_member( $input ) {
		return self::moderate( $input['id'], true );
	}

	/**
	 * Describe what denying a member would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_deny_member( $input ) {
		$user = self::moderated_member( $input['id'], 'denied' );

		return is_wp_error( $user ) ? $user : sprintf(
			/* translators: 1: username, 2: email address. */
			__( 'Deny %1$s (%2$s). They will not be able to log in, and the denial email is sent if it is turned on.', 'user-registration' ),
			$user->user_login,
			$user->user_email
		);
	}

	/**
	 * Deny a member the same way the Users screen does.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function deny_member( $input ) {
		return self::moderate( $input['id'], false );
	}

	/**
	 * Send the email confirmation link again to a member who has not confirmed yet.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function resend_verification_email( $input ) {
		$user = self::moderated_member( $input['id'] );

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$manager = new UR_Admin_User_Manager( $user );

		if ( ! $manager->is_email_pending() ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_not_email_pending', __( 'This member is not waiting for email confirmation.', 'user-registration' ) );
		}

		if ( ! ur_can_send_email_confirmation() ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_email_confirmation_unavailable', ur_get_email_confirmation_unavailable_admin_message() );
		}

		ur_resend_verification_email( $user->ID );

		return self::member( $user );
	}

	/**
	 * Find a registered member whose status the current user may change, like the Users screen allows.
	 *
	 * @param int    $id     Member ID.
	 * @param string $target Status the change would set, to stop a change that does nothing.
	 * @return WP_User|WP_Error
	 */
	private static function moderated_member( $id, $target = '' ) {
		$query = new WP_User_Query(
			self::member_query( array() ) + array(
				'include' => array( $id ),
				'number'  => 1,
			)
		);
		$users = $query->get_results();

		if ( ! $users ) {
			return UR_Abilities_Common::not_found();
		}

		$allowed = UR_Abilities_Guard::assert_not_protected_user( $users[0], 'status' );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( '' !== $target && self::status( $users[0] ) === $target ) {
			/* translators: %s: approved or denied. */
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', sprintf( __( 'This member is already %s.', 'user-registration' ), $target ) );
		}

		return $users[0];
	}

	/**
	 * Approve or deny a member and update the email confirmation the same way the Users screen does.
	 *
	 * @param int  $id      Member ID.
	 * @param bool $approve True to approve, false to deny.
	 * @return array|WP_Error
	 */
	private static function moderate( $id, $approve ) {
		$user = self::moderated_member( $id, $approve ? 'approved' : 'denied' );

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		( new UR_Admin_User_Manager( $user ) )->set_approval( $approve );

		return self::member( $user );
	}

	/**
	 * Count registrations using the same status resolver as member administration.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function get_registration_stats( $input ) {
		$from  = isset( $input['date_from'] ) ? $input['date_from'] : gmdate( 'Y-m-d', strtotime( '-29 days' ) );
		$to    = isset( $input['date_to'] ) ? $input['date_to'] : gmdate( 'Y-m-d' );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, new DateTimeZone( 'UTC' ) );
		$end   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, new DateTimeZone( 'UTC' ) );
		if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $from || $end->format( 'Y-m-d' ) !== $to || $end < $start || $start->diff( $end )->days > 92 ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_date_range', __( 'Use valid dates in ascending order spanning at most 93 days.', 'user-registration' ) );
		}
		$args = self::member_query( $input );
		// Statistics count form registrations, excluding membership-only accounts.
		$args['meta_query']  = array(
			array(
				'key'     => 'ur_form_id',
				'value'   => isset( $input['form_id'] ) ? $input['form_id'] : 0,
				'compare' => isset( $input['form_id'] ) ? '=' : '>',
				'type'    => 'NUMERIC',
			),
		);
		$args['date_query']  = array(
			array(
				'after'     => $from . ' 00:00:00',
				'before'    => $to . ' 23:59:59',
				'inclusive' => true,
			),
		);
		$args['number']      = 1;
		$args['count_total'] = true;
		$query               = new WP_User_Query( $args );
		$total               = (int) $query->get_total();
		if ( $total > 10000 ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_stats_limit', __( 'More than 10000 registrations match. Narrow the dates or specify a form.', 'user-registration' ) );
		}
		$groups              = array();
		$args['number']      = 500;
		$args['count_total'] = false;
		for ( $offset = 0; $offset < $total; $offset += 500 ) {
			$args['offset'] = $offset;
			$query          = new WP_User_Query( $args );
			foreach ( $query->get_results() as $user ) {
				$form_id = (int) get_user_meta( $user->ID, 'ur_form_id', true );
				$status  = self::status( $user );
				$date    = substr( $user->user_registered, 0, 10 );
				$key     = $date . ':' . $form_id . ':' . $status;
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'date'    => $date,
						'form_id' => $form_id,
						'status'  => $status,
						'count'   => 0,
					);
				}
				++$groups[ $key ]['count'];
			}
		}
		ksort( $groups );
		return array(
			'date_from' => $from,
			'date_to'   => $to,
			'timezone'  => 'UTC',
			'total'     => array_sum( array_column( $groups, 'count' ) ),
			'groups'    => array_values( $groups ),
		);
	}

	/**
	 * Restrict user reads to registration members on the current site.
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	private static function member_query( $input ) {
		$forms = array(
			'key'     => 'ur_form_id',
			'value'   => isset( $input['form_id'] ) ? $input['form_id'] : 0,
			'compare' => isset( $input['form_id'] ) ? '=' : '>',
			'type'    => 'NUMERIC',
		);
		return array(
			'blog_id'     => get_current_blog_id(),
			'orderby'     => 'ID',
			'order'       => 'ASC',
			'count_total' => false,
			'meta_query'  => isset( $input['form_id'] ) ? array( $forms ) : array(
				'relation' => 'OR',
				$forms,
				array(
					'key'   => 'ur_registration_source',
					'value' => 'membership',
				),
			),
		);
	}

	/**
	 * Serialize only documented member fields.
	 *
	 * @param WP_User $user Member.
	 * @return array
	 */
	private static function member( $user ) {
		$email_status = get_user_meta( $user->ID, 'ur_confirm_email', true );
		return array(
			'id'                  => (int) $user->ID,
			'username'            => $user->user_login,
			'email'               => $user->user_email,
			'display_name'        => $user->display_name,
			'registered_at'       => str_replace( ' ', 'T', $user->user_registered ) . 'Z',
			'form_id'             => (int) get_user_meta( $user->ID, 'ur_form_id', true ),
			'registration_status' => self::status( $user ),
			'email_verified'      => '' === $email_status ? null : '1' === (string) $email_status,
		);
	}

	/**
	 * Resolve current status without changing approval or triggering emails.
	 *
	 * @param WP_User $user Member.
	 * @return string
	 */
	private static function status( $user ) {
		$manager = new UR_Admin_User_Manager( $user );
		$result  = $manager->get_user_status();
		$value   = is_array( $result ) ? $result['user_status'] : $result;
		$labels  = array(
			'1'  => 'approved',
			'0'  => 'pending',
			'-1' => 'denied',
		);
		return isset( $labels[ (string) $value ] ) ? $labels[ (string) $value ] : 'unknown';
	}

	/**
	 * Describe what deleting a member would do.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_delete_member( $input ) {
		$request = self::member_deletion( $input );

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		if ( ! $request['has_content'] ) {
			$content = __( 'They own no posts or links.', 'user-registration' );
		} elseif ( $request['reassign'] ) {
			/* translators: %s: username. */
			$content = sprintf( __( 'Their posts and links go to %s.', 'user-registration' ), get_userdata( $request['reassign'] )->user_login );
		} else {
			$content = __( 'Their posts and links are deleted too.', 'user-registration' );
		}

		return sprintf(
			/* translators: 1: username, 2: email address, 3: what happens to their content. */
			__( 'Permanently delete %1$s (%2$s), like Delete on the Users screen. %3$s On a multisite network they are only removed from this site. This cannot be undone.', 'user-registration' ),
			$request['user']->user_login,
			$request['user']->user_email,
			$content
		);
	}

	/**
	 * Delete a member through the same code as the Users screen.
	 *
	 * @since 5.3.4
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function delete_member( $input ) {
		$request = self::member_deletion( $input );

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$deleted = ( new UR_Admin_User_Manager( $request['user'] ) )->delete( $request['reassign'] );

		return is_wp_error( $deleted ) ? $deleted : UR_Abilities_Subscriptions::deleted( $input['id'], __( 'Member deleted.', 'user-registration' ) );
	}

	/**
	 * Check a member delete request: who, whether the current user may, and what happens to their content.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error User, whether they own content, and who gets it.
	 */
	private static function member_deletion( $input ) {
		$query = new WP_User_Query(
			self::member_query( array() ) + array(
				'include' => array( $input['id'] ),
				'number'  => 1,
			)
		);
		$users = $query->get_results();

		if ( ! $users ) {
			return UR_Abilities_Common::not_found();
		}

		$allowed = UR_Abilities_Guard::assert_not_protected_user( $users[0], 'delete' );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Refused here as well, so the preview never promises a delete that would be refused.
		if ( UR_Admin_User_Manager::users_created_orders_for_others( $users[0]->ID ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_user_created_orders', __( 'This member created orders for other members, so they cannot be deleted.', 'user-registration' ) );
		}

		$has_content = UR_Admin_User_Manager::users_have_content( array( $users[0]->ID ) );
		$reassign    = $has_content && ! empty( $input['content_to'] ) ? (int) $input['content_to'] : null;

		if ( $has_content && ! $reassign && empty( $input['delete_content'] ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_content_choice', __( 'This member owns posts or links. Give them to another user with content_to, or set delete_content to true to delete them.', 'user-registration' ) );
		}

		if ( $reassign && ( $reassign === $users[0]->ID || ! get_userdata( $reassign ) ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_user', __( 'content_to must be another existing user.', 'user-registration' ) );
		}

		return array(
			'user'        => $users[0],
			'has_content' => $has_content,
			'reassign'    => $reassign,
		);
	}
}
