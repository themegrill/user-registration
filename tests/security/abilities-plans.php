<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this file.
/**
 * Regression: AI assistants can read a membership plan, create and change plans, and create and change plan groups,
 * through the same save code the screens use. A plan and a group are checked with the screens' own limits: a paid
 * plan needs a price, a subscription needs a billing period and Pro, a trial belongs to a subscription. A plan that
 * members hold keeps its price, type, billing period and trial. Groups need Pro, a Plus plan and the module, hold
 * real plans, and leave upgrade groups to the screen.
 *
 * Runs the real `UR_Abilities_Data` functions with doubles for the membership services and WordPress; no live site or
 * database is used.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Classes.OpeningBraceSameLine.BraceOnNewLine

namespace WPEverest\URMembership\Admin\Services {
	class MembershipService {
		public static function is_plan_type_available( $type ) {
			return 'subscription' !== $type || ! empty( $GLOBALS['pro'] );
		}

		public function count_delete_blocking_members( $id ) {
			return (int) ( $GLOBALS['holders'][ $id ] ?? 0 );
		}

		public function create_membership_plan( $data, $rule = null ) {
			$GLOBALS['saves'][] = array( 'create', $data );

			if ( ! empty( $GLOBALS['service_error'] ) ) {
				return array(
					'status'  => false,
					'message' => $GLOBALS['service_error'],
				);
			}

			$id = 900 + count( $GLOBALS['saves'] );
			self::store( $id, $data );

			return array(
				'status'        => true,
				'membership_id' => $id,
			);
		}

		public function update_membership_plan( $data, $rule = null ) {
			$GLOBALS['saves'][] = array( 'update', $data );
			self::store( $data['post_data']['ID'], $data );

			return array(
				'status'        => true,
				'membership_id' => $data['post_data']['ID'],
			);
		}

		private static function store( $id, $data ) {
			$GLOBALS['posts'][ $id ] = (object) array(
				'ID'           => $id,
				'post_type'    => 'ur_membership',
				'post_status'  => 'publish',
				'post_title'   => $data['post_data']['name'],
				'post_content' => json_encode(
					array(
						'type'   => $data['post_meta_data']['type'],
						'status' => $data['post_data']['status'],
					)
				),
			);
			$GLOBALS['meta'][ $id ]  = array(
				'ur_membership'             => json_encode( $data['post_meta_data'] ),
				'ur_membership_description' => $data['post_data']['description'],
			);
		}
	}

	class UpgradeMembershipService {
		/** A path for each plan to the plans after it, as the real service builds it for a given order. */
		public function fetch_upgrade_paths( $plans, $process ) {
			$GLOBALS['path_process'] = $process;
			$paths                   = array();

			foreach ( $plans as $index => $plan ) {
				$paths[ $plan['ID'] ] = array();

				foreach ( array_slice( $plans, $index + 1 ) as $next ) {
					$paths[ $plan['ID'] ][] = array( 'membership_id' => $next['ID'] );
				}
			}

			return $paths;
		}
	}

	class MembershipGroupService {
		public static function is_available() {
			return ! empty( $GLOBALS['groups_on'] );
		}

		/** Whether the plan allows the multiple and upgrade modes. */
		public static function supports_modes() {
			return ! empty( $GLOBALS['groups_on'] );
		}

		public function create_membership_groups( $json ) {
			$data                 = json_decode( stripslashes( $json ), true );
			$GLOBALS['group_in'][] = $data;

			if ( in_array( $data['post_data']['name'], $GLOBALS['taken_names'], true ) && empty( $data['post_data']['ID'] ) ) {
				return array(
					'status'  => false,
					'message' => 'Group name must be unique.',
				);
			}

			$id                      = ! empty( $data['post_data']['ID'] ) ? $data['post_data']['ID'] : 700 + count( $GLOBALS['group_in'] );
			$GLOBALS['posts'][ $id ] = (object) array(
				'ID'           => $id,
				'post_type'    => 'ur_membership_groups',
				'post_status'  => 'publish',
				'post_title'   => $data['post_data']['name'],
				'post_content' => json_encode(
					array(
						'description' => $data['post_data']['description'],
						'status'      => $data['post_data']['status'],
					)
				),
			);
			$GLOBALS['meta'][ $id ]  = array(
				'urmg_memberships' => json_encode( $data['post_meta_data']['memberships'] ),
				'urmg_mode'        => $data['post_meta_data']['mode'],
			);

			foreach ( array( 'upgrade_type', 'upgrade_path' ) as $key ) {
				if ( isset( $data['post_meta_data'][ $key ] ) ) {
					$GLOBALS['meta'][ $id ][ 'urmg_' . $key ] = $data['post_meta_data'][ $key ];
				}
			}

			return array(
				'status'              => true,
				'membership_group_id' => $id,
			);
		}
	}
}

namespace WPEverest\URMembership\Admin\MembershipGroups {
	class MembershipGroups {
		/** Records that the module was turned on, as the Add Group screen does. */
		public static function enable_module() {
			$GLOBALS['module_enabled'] = true;
		}
	}
}

namespace WPEverest\URMembership\Admin\Repositories {
	class MembersRepository {}

	class MembershipRepository {
		public function count_members_by_membership( $status ) {
			return $GLOBALS['holders'];
		}

		/** The plans in the order the database gives them, which is not the order asked for. */
		public function get_multiple_membership_by_ID( $ids, $order = true ) {
			$plans = array();

			foreach ( array_reverse( $ids ) as $id ) {
				$plans[] = array( 'ID' => (int) $id );
			}

			return $plans;
		}
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	require __DIR__ . '/abilities-bootstrap.php';

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function get_post( $id ) {
		return $GLOBALS['posts'][ $id ] ?? null;
	}
	function get_post_meta( $id, $key = '', $single = false ) {
		return $GLOBALS['meta'][ $id ][ $key ] ?? '';
	}
	function get_the_title( $id ) {
		return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_title : '';
	}
	function get_posts( $args ) {
		$all = array_values( array_filter( $GLOBALS['posts'], function ( $p ) use ( $args ) { return $args['post_type'] === $p->post_type; } ) );
		usort( $all, function ( $a, $b ) { return $b->ID - $a->ID; } );

		return array_slice( $all, $args['offset'] ?? 0, $args['posts_per_page'] );
	}
	function clean_post_cache( $id ) {}
	function wp_strip_all_tags( $s ) {
		return strip_tags( (string) $s );
	}
	function wp_slash( $value ) {
		return addslashes( $value );
	}
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
	function ur_check_module_activation( $module ) {
		return ! empty( $GLOBALS['modules'][ $module ] );
	}
	function ur_utm_url( $url ) {
		return $url;
	}
	function urm_is_payment_gateway_configured( $gateway ) {
		return ! empty( $GLOBALS['stripe_on'] ) && 'stripe' === $gateway;
	}
	function _n( $single, $plural, $number ) {
		return 1 === $number ? $single : $plural;
	}

	if ( ! function_exists( 'ur_string_to_bool' ) ) {
		function ur_string_to_bool( $value ) {
			return in_array( $value, array( true, 1, '1', 'yes', 'true' ), true );
		}
	}

	if ( ! function_exists( 'admin_url' ) ) {
		function admin_url( $path = '' ) {
			return 'https://example.com/wp-admin/' . $path;
		}
	}

	function ur_get_site_assistant_data() {
		return $GLOBALS['site_assistant'];
	}

	/** Roles with admin-level rights, and a role that does not exist, which the check refuses. */
	function ur_registration_role_is_privileged( $role ) {
		return in_array( $role, array( 'administrator', 'ghost' ), true );
	}

	/** The gateways set up in Settings, Payment, for a site that takes payment through them. */
	function urm_get_all_active_payment_gateways( $type = 'paid' ) {
		return $GLOBALS['site_gateways'];
	}

	require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities.php';
	require dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-data.php';

	function plan_post( $id, $title, $type, $meta, $extra = array() ) {
		$GLOBALS['posts'][ $id ] = (object) array(
			'ID'           => $id,
			'post_type'    => 'ur_membership',
			'post_status'  => $extra['status'] ?? 'publish',
			'post_title'   => $title,
			'post_content' => json_encode(
				array(
					'type'   => $type,
					'status' => true,
				)
			),
		);
		$GLOBALS['meta'][ $id ]  = array(
			'ur_membership'             => json_encode( array( 'type' => $type ) + $meta ),
			'ur_membership_description' => $extra['description'] ?? '',
		);
	}
	function code( $error ) {
		return is_wp_error( $error ) ? $error->get_error_code() : 'ok';
	}
	function status( $error ) {
		return is_wp_error( $error ) ? $error->get_error_data()['status'] : 200;
	}
	function fresh() {
		$GLOBALS['saves']      = array();
		$GLOBALS['group_in']   = array();
		$GLOBALS['service_error'] = '';
		$GLOBALS['path_process']  = '';
	}

	$site_gateways = array( 'stripe' => 'Stripe', 'paypal' => 'PayPal' );
	$posts        = array();
	$meta         = array();
	$saves        = array();
	$group_in     = array();
	$holders      = array( 12 => 3 );
	$modules      = array( 'membership' => true );
	$pro          = true;
	$groups_on    = true;
	$taken_names  = array( 'Tiers' );
	$service_error = '';
	$options      = array( 'user_registration_payment_currency' => 'USD' );

	plan_post( 10, 'Free', 'free', array( 'role' => 'subscriber', 'amount' => 0 ) );
	plan_post( 11, 'Gold', 'paid', array( 'role' => 'subscriber', 'amount' => '20', 'payment_gateways' => array( 'stripe' => array( 'status' => 'on', 'product_id' => 'prod_SECRET', 'price_id' => 'price_SECRET' ), 'bank' => array( 'status' => 'off' ) ) ), array( 'description' => 'The <b>gold</b> plan' ) );
	plan_post( 12, 'Monthly', 'subscription', array( 'role' => 'editor', 'amount' => '9.5', 'subscription' => array( 'value' => 1, 'duration' => 'month' ), 'trial_status' => 'on', 'trial_data' => array( 'value' => 7, 'duration' => 'day' ), 'payment_gateways' => array( 'paypal' => array( 'status' => 'on', 'email' => 'owner@example.com' ) ) ) );
	plan_post( 13, 'Old', 'free', array(), array( 'status' => 'trash' ) );
	plan_post( 15, 'Paused', 'paid', array( 'amount' => '30' ), array( 'status' => 'draft' ) );
	$posts[14] = (object) array( 'ID' => 14, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Not a plan', 'post_content' => '' );

	$posts[50] = (object) array( 'ID' => 50, 'post_type' => 'ur_membership_groups', 'post_status' => 'publish', 'post_title' => 'Tiers', 'post_content' => json_encode( array( 'description' => 'Choose one', 'status' => true ) ) );
	$meta[50]  = array( 'urmg_memberships' => json_encode( array( 10, 11 ) ), 'urmg_mode' => 'single' );
	$posts[51] = (object) array( 'ID' => 51, 'post_type' => 'ur_membership_groups', 'post_status' => 'publish', 'post_title' => 'Upgrades', 'post_content' => json_encode( array( 'description' => '', 'status' => true ) ) );
	$meta[51]  = array( 'urmg_memberships' => json_encode( array( 10, 11 ) ), 'urmg_mode' => 'upgrade' );

	// Reading one plan.
	$plan = UR_Abilities_Data::get_membership( array( 'id' => 12 ) );
	security_assert( 12 === $plan['id'] && 'Monthly' === $plan['name'] && 'subscription' === $plan['type'] && '9.5' === $plan['amount'] && 'USD' === $plan['currency'], 'A plan is read with its name, type, price and currency' );
	security_assert( 1 === $plan['billing_interval'] && 'month' === $plan['billing_period'] && 7 === $plan['trial_interval'] && 'day' === $plan['trial_period'] && 'editor' === $plan['role'] && 3 === $plan['active_members'], 'Its billing period, trial, role and member count are read' );
	security_assert( array( 'paypal' ) === $plan['payment_gateways'], 'Only the names of the gateways that are on are shown' );
	$gold = UR_Abilities_Data::get_membership( array( 'id' => 11 ) );
	security_assert( array( 'stripe' ) === $gold['payment_gateways'] && false === strpos( json_encode( $gold ), 'SECRET' ) && false === strpos( json_encode( $plan ), 'owner@example.com' ) && 'The gold plan' === $gold['description'], 'No gateway keys, product ids or emails leave the site, and the description is plain text' );
	$free = UR_Abilities_Data::get_membership( array( 'id' => 10 ) );
	security_assert( null === $free['billing_interval'] && null === $free['trial_interval'] && '0' === $free['amount'], 'A free plan has no billing period or trial' );
	security_assert( 'ur_abilities_not_found' === code( UR_Abilities_Data::get_membership( array( 'id' => 999 ) ) ) && 'ur_abilities_not_found' === code( UR_Abilities_Data::get_membership( array( 'id' => 13 ) ) ) && 'ur_abilities_not_found' === code( UR_Abilities_Data::get_membership( array( 'id' => 14 ) ) ), 'A missing plan, a trashed plan and a post that is not a plan are not found' );
	$modules['membership'] = false;
	security_assert( 'ur_abilities_membership_disabled' === code( UR_Abilities_Data::get_membership( array( 'id' => 10 ) ) ) && 'ur_abilities_membership_disabled' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'free' ) ) ), 'With Membership off, reading and creating plans say so' );
	$modules['membership'] = true;

	// Creating a plan: the limits of the plan editor.
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => '   ', 'type' => 'free' ) ) ), 'A plan needs a name' );
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'lifetime' ) ) ), 'The type must be free, paid or subscription' );
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'paid' ) ) ) && 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'paid', 'amount' => 0 ) ) ), 'A paid plan needs a price above 0' );
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'subscription', 'amount' => 5 ) ) ) && 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'subscription', 'amount' => 5, 'billing_interval' => 1, 'billing_period' => 'fortnight' ) ) ), 'A subscription needs a billing interval and a real period' );
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'subscription', 'amount' => 5, 'billing_interval' => 1, 'billing_period' => 'month', 'trial_interval' => 7 ) ) ), 'A trial needs both a length and a period' );
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'paid', 'amount' => 5, 'trial_interval' => 7, 'trial_period' => 'day' ) ) ), 'A free trial belongs to a subscription, not to a one-time plan' );
	$pro = false;
	$locked = UR_Abilities_Data::create_membership( array( 'name' => 'X', 'type' => 'subscription', 'amount' => 5, 'billing_interval' => 1, 'billing_period' => 'month' ) );
	security_assert( 'ur_ability_plan_required' === code( $locked ) && 403 === status( $locked ) && isset( $locked->get_error_data()['upgrade_url'] ), 'A subscription without Pro gets the usual needs-a-plan answer with an upgrade link' );
	security_assert( is_string( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Free forever', 'type' => 'free' ) ) ) && is_string( UR_Abilities_Data::preview_create_membership( array( 'name' => 'One off', 'type' => 'paid', 'amount' => 5 ) ) ), 'A free or one-time plan does not need Pro' );
	$pro = true;
	security_assert( array() === $saves, 'Nothing was saved by any of the refused requests' );

	// What the editor is given for a new plan.
	fresh();
	$made = UR_Abilities_Data::create_membership( array( 'name' => '  Starter  ', 'type' => 'free', 'amount' => 99, 'description' => 'Try it' ) );
	$sent = $saves[0][1];
	security_assert( 'create' === $saves[0][0] && ! isset( $sent['post_data']['ID'] ) && 'Starter' === $sent['post_data']['name'] && true === $sent['post_data']['status'] && 'Try it' === $sent['post_data']['description'], 'A new plan is sent to the shared save code as the editor would send it: trimmed name, on, no ID' );
	security_assert( 'free' === $sent['post_meta_data']['type'] && 0 === $sent['post_meta_data']['amount'] && 'subscriber' === $sent['post_meta_data']['role'] && ! isset( $sent['post_meta_data']['payment_gateways'] ) && ! isset( $sent['post_meta_data']['subscription'] ), 'A free plan ignores the price it was given, gets the default role and has no gateways or billing period' );
	security_assert( 'Starter' === $made['name'] && 'free' === $made['type'] && true === $made['enabled'] && 'Try it' === $made['description'], 'What comes back is the plan as saved' );

	fresh();
	UR_Abilities_Data::create_membership( array( 'name' => 'Gold', 'type' => 'paid', 'amount' => 20.50, 'enabled' => false, 'role' => 'author' ) );
	$sent = $saves[0][1];
	security_assert( '20.5' === $sent['post_meta_data']['amount'] && false === $sent['post_data']['status'] && 'author' === $sent['post_meta_data']['role'], 'A price is kept as a clean number, a plan can start turned off, and a role can be set' );
	security_assert( 'off' === $sent['post_meta_data']['payment_gateways']['stripe']['status'] && 'off' === $sent['post_meta_data']['payment_gateways']['bank']['status'] && 'sandbox' === $sent['post_meta_data']['payment_gateways']['paypal']['mode'], 'A new paid plan starts with every gateway off, as in the editor, so the admin chooses them' );

	fresh();
	UR_Abilities_Data::create_membership( array( 'name' => 'Club', 'type' => 'subscription', 'amount' => 12, 'billing_interval' => 3, 'billing_period' => 'month', 'trial_interval' => 14, 'trial_period' => 'day' ) );
	$sent = $saves[0][1]['post_meta_data'];
	security_assert( array( 'value' => 3, 'duration' => 'month' ) === $sent['subscription'] && 'on' === $sent['trial_status'] && array( 'value' => 14, 'duration' => 'day' ) === $sent['trial_data'], 'A subscription carries its billing period and its trial in the editor shape' );
	fresh();
	UR_Abilities_Data::create_membership( array( 'name' => 'Club 2', 'type' => 'subscription', 'amount' => 12, 'billing_interval' => 1, 'billing_period' => 'year' ) );
	security_assert( 'off' === $saves[0][1]['post_meta_data']['trial_status'] && ! isset( $saves[0][1]['post_meta_data']['trial_data'] ), 'Without a trial the trial is off' );

	// A failure in the shared save code comes back as it is.
	fresh();
	$service_error = 'Stripe does not support yearly subscription periods greater than 3 years.';
	$refused       = UR_Abilities_Data::create_membership( array( 'name' => 'Long', 'type' => 'subscription', 'amount' => 5, 'billing_interval' => 5, 'billing_period' => 'year' ) );
	security_assert( 'ur_abilities_create_failed' === code( $refused ) && 400 === status( $refused ) && false !== strpos( $refused->get_error_message(), 'Stripe does not support' ), 'When the shared code refuses a plan, the reason comes back with a 400' );
	$service_error = '';

	// The privileged-role rule lives in the shared code, so nothing here can bypass it.
	$source = abilities_data_source();
	security_assert( false === strpos( $source, 'wp_insert_post' ) && false === strpos( $source, 'add_post_meta' ) && false === strpos( $source, 'update_post_meta( $plan' ), 'The abilities never write a plan themselves: they hand it to the shared save code' );

	// Previews.
	fresh();
	$stripe_on = true;
	$preview   = UR_Abilities_Data::preview_create_membership( array( 'name' => 'Club', 'type' => 'subscription', 'amount' => 12, 'billing_interval' => 3, 'billing_period' => 'month', 'trial_interval' => 14, 'trial_period' => 'day' ) );
	security_assert( false !== strpos( $preview, '"Club"' ) && false !== strpos( $preview, '12 USD every 3 months' ) && false !== strpos( $preview, 'free trial of 14 days' ) && false !== strpos( $preview, 'Stripe is connected' ) && false !== strpos( $preview, 'turned on' ), 'The preview names the plan, the price, the billing period, the trial, Stripe and whether it is on' );
	security_assert( false !== strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Weekly', 'type' => 'subscription', 'amount' => 3, 'billing_interval' => 1, 'billing_period' => 'week', 'trial_interval' => 1, 'trial_period' => 'day' ) ), '3 USD every 1 week, with a free trial of 1 day' ), 'One of something is written in the singular'.' (every 1 week, a trial of 1 day)' );
	security_assert( false === strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Free', 'type' => 'free' ) ), 'Stripe' ), 'A free plan is never created in Stripe, so its preview does not mention Stripe' );
	$stripe_on = false;
	security_assert( false === strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Gold', 'type' => 'paid', 'amount' => 5 ) ), 'Stripe' ) && false !== strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Gold', 'type' => 'paid', 'amount' => 5 ) ), 'payment gateways for the plan are chosen on the plan screen' ), 'Without Stripe connected, a paid plan preview points to the plan screen for gateways instead' );
	security_assert( false !== strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'One off', 'type' => 'paid', 'amount' => 5 ) ), '5 USD, paid once' ) && false !== strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Free', 'type' => 'free' ) ), '(free)' ), 'The preview says paid once, or free' );
	security_assert( array() === $saves && array() === $group_in, 'Previews save nothing' );

	// Changing a plan.
	fresh();
	$none = UR_Abilities_Data::preview_update_membership( array( 'id' => 11, 'name' => 'Gold' ) );
	security_assert( 'ur_abilities_no_change' === code( $none ) && 400 === status( $none ), 'Sending the values a plan already has changes nothing, and says so' );
	$note = UR_Abilities_Data::preview_update_membership( array( 'id' => 11, 'name' => 'Gold Plus', 'amount' => 25, 'enabled' => false ) );
	security_assert( false !== strpos( $note, 'Change the plan "Gold"' ) && false !== strpos( $note, 'name from "Gold" to "Gold Plus"' ) && false !== strpos( $note, 'price from "20" to "25"' ) && false !== strpos( $note, 'turned off' ), 'The preview lists each change as from and to' );
	security_assert( array() === $saves, 'A preview of a change saves nothing' );

	// A price stored as 10.00 is the same as 10, so renaming a plan with members is not refused as a price change.
	plan_post( 17, 'Ten', 'paid', array( 'role' => 'subscriber', 'amount' => '10.00' ) );
	$holders[17] = 2;
	$saves       = array();
	$renamed     = UR_Abilities_Data::update_membership( array( 'id' => 17, 'name' => 'Ten renamed' ) );
	security_assert( ! is_wp_error( $renamed ) && 'Ten renamed' === $renamed['name'] && 1 === count( $saves ), 'Renaming a plan whose price is stored as 10.00 is not refused as a price change' );
	$really = UR_Abilities_Data::update_membership( array( 'id' => 17, 'amount' => 11 ) );
	security_assert( 'ur_abilities_in_use' === code( $really ), 'A real price change on that plan is still refused while it has members' );
	unset( $posts[17], $holders[17] );
	$saves = array();

	$changed = UR_Abilities_Data::update_membership( array( 'id' => 11, 'amount' => 25, 'description' => 'New text' ) );
	$sent    = $saves[0][1];
	security_assert( 'update' === $saves[0][0] && 11 === $sent['post_data']['ID'] && 'Gold' === $sent['post_data']['name'] && 'New text' === $sent['post_data']['description'] && '25' === $sent['post_meta_data']['amount'], 'A change sends the plan ID and keeps every value that was not sent' );
	security_assert( 'on' === $sent['post_meta_data']['payment_gateways']['stripe']['status'] && 'prod_SECRET' === $sent['post_meta_data']['payment_gateways']['stripe']['product_id'], 'The payment gateways of the plan are kept exactly as they were, including the Stripe ids the save code needs' );
	security_assert( '25' === $changed['amount'] && 'Gold' === $changed['name'], 'What comes back is the changed plan' );

	// A plan that members hold keeps its price, type, billing period and trial.
	fresh();
	$held = UR_Abilities_Data::update_membership( array( 'id' => 12, 'amount' => 15 ) );
	security_assert( 'ur_abilities_in_use' === code( $held ) && 409 === status( $held ) && false !== strpos( $held->get_error_message(), '3 members' ) && array() === $saves, 'A price change on a plan with members is refused with how many hold it, and nothing is saved' );
	foreach ( array( array( 'type' => 'paid' ), array( 'billing_period' => 'year' ), array( 'billing_interval' => 2 ), array( 'trial_interval' => 3, 'trial_period' => 'day' ) ) as $money ) {
		security_assert( 'ur_abilities_in_use' === code( UR_Abilities_Data::preview_update_membership( array( 'id' => 12 ) + $money ) ), 'The type, billing period and trial are held too: ' . key( $money ) );
	}
	$soft = UR_Abilities_Data::update_membership( array( 'id' => 12, 'name' => 'Monthly club', 'description' => 'Renamed', 'role' => 'author', 'enabled' => false ) );
	security_assert( 'Monthly club' === $soft['name'] && false === $soft['enabled'] && 'author' === $soft['role'] && 'update' === $saves[0][0], 'The name, description, role and on or off can still change for a plan with members' );
	security_assert( array( 'value' => 1, 'duration' => 'month' ) === $saves[0][1]['post_meta_data']['subscription'] && '9.5' === $saves[0][1]['post_meta_data']['amount'] && 'on' === $saves[0][1]['post_meta_data']['trial_status'], 'Those changes leave the price, billing period and trial of the plan untouched' );

	// A plan nobody holds can change type, and the old billing period and trial go with the old type.
	fresh();
	$GLOBALS['holders'] = array();
	$retyped            = UR_Abilities_Data::update_membership( array( 'id' => 12, 'type' => 'paid' ) );
	$sent               = $saves[0][1]['post_meta_data'];
	security_assert( 'paid' === $retyped['type'] && ! isset( $sent['subscription'] ) && ! isset( $sent['trial_status'] ) && ! isset( $sent['trial_data'] ) && null === $retyped['billing_period'], 'Changing a subscription to a one-time plan removes its billing period and trial' );
	$GLOBALS['holders'] = array( 12 => 3 );
	$pro                = false;
	security_assert( 'ur_ability_plan_required' === code( UR_Abilities_Data::update_membership( array( 'id' => 11, 'type' => 'subscription', 'billing_interval' => 1, 'billing_period' => 'month' ) ) ), 'Turning a plan into a subscription needs Pro' );
	$pro = true;
	security_assert( 'ur_abilities_not_found' === code( UR_Abilities_Data::update_membership( array( 'id' => 999, 'name' => 'X' ) ) ) && 'ur_abilities_not_found' === code( UR_Abilities_Data::update_membership( array( 'id' => 14, 'name' => 'X' ) ) ), 'A plan that does not exist cannot be changed' );

	// Plan groups.
	// Groups of one plan at a time work on every plan, as on the Membership Groups screen. Only the multiple and upgrade modes need Pro and a Plus plan.
	$groups_on = false;
	$list      = UR_Abilities_Data::list_membership_groups( array( 'page' => 1, 'per_page' => 20 ) );
	security_assert( ! is_wp_error( $list ) && 2 === count( $list['items'] ), 'Groups can be listed on a plan without the group modes' );
	security_assert( 50 === UR_Abilities_Data::get_membership_group( array( 'id' => 50 ) )['id'], 'A group can be read on a plan without the group modes' );
	$GLOBALS['module_enabled'] = false;
	$GLOBALS['group_in']       = array();
	$free_group                = UR_Abilities_Data::create_membership_group( array( 'name' => 'Basic', 'plan_ids' => array( 10 ), 'mode' => 'single' ) );
	security_assert( ! is_wp_error( $free_group ) && 'single' === $free_group['mode'] && true === $GLOBALS['module_enabled'], 'A group of one plan at a time can be created on any plan, and it turns the module on like the Add Group screen' );
	unset( $posts[ $free_group['id'] ] );
	foreach ( array( 'multiple', 'upgrade' ) as $mode ) {
		$GLOBALS['group_in'] = array();
		$locked              = UR_Abilities_Data::create_membership_group( array( 'name' => 'G', 'plan_ids' => array( 10, 11 ), 'mode' => $mode ) );
		security_assert( 'ur_ability_plan_required' === code( $locked ) && 403 === status( $locked ) && array() === $GLOBALS['group_in'], 'The ' . $mode . ' mode needs Pro and a Plus plan' );
		security_assert( 'ur_ability_plan_required' === code( UR_Abilities_Data::preview_create_membership_group( array( 'name' => 'G', 'plan_ids' => array( 10, 11 ), 'mode' => $mode ) ) ), 'The ' . $mode . ' mode is refused in the preview too' );
	}
	security_assert( 'ur_ability_plan_required' === code( UR_Abilities_Data::update_membership_group( array( 'id' => 50, 'mode' => 'multiple' ) ) ), 'A group cannot be moved to the multiple mode without the plan' );
	$GLOBALS['group_in'] = array();
	$renamed             = UR_Abilities_Data::update_membership_group( array( 'id' => 51, 'name' => 'Renamed upgrades' ) );
	security_assert( ! is_wp_error( $renamed ) && 'upgrade' === $renamed['mode'], 'A group already in the upgrade mode can still be renamed without the plan' );
	UR_Abilities_Data::update_membership_group( array( 'id' => 51, 'name' => 'Upgrades' ) );
	$GLOBALS['group_in'] = array();
	$groups_on           = true;

	$list = UR_Abilities_Data::list_membership_groups( array( 'page' => 1, 'per_page' => 20 ) );
	security_assert( 2 === count( $list['items'] ) && 51 === $list['items'][0]['id'] && 'upgrade' === $list['items'][0]['mode'] && array( 10, 11 ) === $list['items'][1]['plan_ids'] && 'Tiers' === $list['items'][1]['name'] && false === $list['has_more'], 'Plan groups are listed newest first with their mode and plans' );

	// Paging: every group appears once, with none skipped at a page boundary.
	$posts[52] = (object) array( 'ID' => 52, 'post_type' => 'ur_membership_groups', 'post_status' => 'publish', 'post_title' => 'Third', 'post_content' => json_encode( array( 'description' => '', 'status' => true ) ) );
	$seen      = array();
	for ( $number = 1; $number <= 3; ++$number ) {
		$one    = UR_Abilities_Data::list_membership_groups( array( 'page' => $number, 'per_page' => 1 ) );
		$seen[] = $one['items'][0]['id'];
		security_assert( 1 === count( $one['items'] ) && ( 3 === $number ? false === $one['has_more'] : true === $one['has_more'] ), 'Page ' . $number . ' of the groups has one group, and says whether another page follows' );
	}
	security_assert( array( 52, 51, 50 ) === $seen, 'Paging through the groups returns every group once, none skipped at a page boundary' );
	unset( $posts[52] );

	fresh();
	foreach ( array(
		array( 'name' => ' ', 'plan_ids' => array( 10 ) ),
		array( 'name' => 'G', 'plan_ids' => array() ),
		array( 'name' => 'G', 'plan_ids' => array( 10, 999 ) ),
		array( 'name' => 'G', 'plan_ids' => array( 10, 13 ) ),
		array( 'name' => 'G', 'plan_ids' => array( 14 ) ),
		array( 'name' => 'G', 'plan_ids' => array( 10 ), 'mode' => 'upgrade' ),
	) as $bad ) {
		security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership_group( $bad ) ), 'A group needs a name, real plans that are not trashed, and a mode of single or multiple: ' . wp_json_encode( $bad ) );
	}
	security_assert( array() === $group_in, 'Nothing was saved by a refused group' );

	$name_error = UR_Abilities_Data::create_membership_group( array( 'name' => 'Tiers', 'plan_ids' => array( 10 ) ) );
	security_assert( 'ur_abilities_group_failed' === code( $name_error ) && 409 === status( $name_error ) && 'Group name must be unique.' === $name_error->get_error_message(), 'A name already taken comes back from the shared code as a 409 with its reason' );

	fresh();
	$group = UR_Abilities_Data::create_membership_group( array( 'name' => 'He said "hi"', 'description' => 'Pick <one>', 'plan_ids' => array( 11, 10, 11 ), 'mode' => 'multiple' ) );
	$sent  = $group_in[0];
	security_assert( 'He said "hi"' === $sent['post_data']['name'] && ! isset( $sent['post_data']['ID'] ) && true === $sent['post_data']['status'] && array( 11, 10 ) === $sent['post_meta_data']['memberships'] && 'multiple' === $sent['post_meta_data']['mode'], 'A group is sent as the screen sends it: quotes survive the slashing the service undoes, repeated plans count once, and it starts on' );
	security_assert( $group['id'] >= 700 && 'multiple' === $group['mode'] && array( 11, 10 ) === $group['plan_ids'] && 'He said "hi"' === $group['name'], 'What comes back is the group as saved' );
	security_assert( false !== strpos( UR_Abilities_Data::preview_create_membership_group( array( 'name' => 'Tiers 2', 'plan_ids' => array( 10, 11 ), 'mode' => 'single' ) ), '"Free", "Gold"' ) && false !== strpos( UR_Abilities_Data::preview_create_membership_group( array( 'name' => 'Tiers 2', 'plan_ids' => array( 10, 11 ), 'mode' => 'multiple' ) ), 'several of its plans at once' ), 'The group preview names the plans and says what the mode means' );

	// Upgrade groups: the mode, the type and the order, the way the screen sends them.
	fresh();
	$up = UR_Abilities_Data::create_membership_group( array( 'name' => 'Ladder', 'plan_ids' => array( 11, 10 ), 'mode' => 'upgrade' ) );
	$sent = $group_in[0];
	security_assert( 'upgrade' === $sent['post_meta_data']['mode'] && 'full' === $sent['post_meta_data']['upgrade_type'], 'An upgrade group defaults to the full price' );
	security_assert( array( 10, 11 ) === array_keys( json_decode( $sent['post_meta_data']['upgrade_path'], true ) ) && array( 10, 11 ) === json_decode( $sent['post_meta_data']['upgrade_order'], true ), 'With no order given the plans go from the cheapest to the dearest, even if the database lists them the other way' );
	security_assert( 'upgrade' === $up['mode'] && 'full' === $up['upgrade_type'] && array( 10, 11 ) === $up['upgrade_order'], 'What comes back is the upgrade group with its type and order' );
	fresh();
	UR_Abilities_Data::create_membership_group( array( 'name' => 'Ladder 2', 'plan_ids' => array( 10, 11 ), 'mode' => 'upgrade', 'upgrade_type' => 'pro-rata', 'upgrade_order' => array( 11, 10 ) ) );
	$sent = $group_in[0];
	security_assert( 'pro-rata' === $sent['post_meta_data']['upgrade_type'] && array( 11, 10 ) === json_decode( $sent['post_meta_data']['upgrade_order'], true ), 'The order and the type that were asked for are used' );
	fresh();
	UR_Abilities_Data::create_membership_group( array( 'name' => 'One by one', 'plan_ids' => array( 10, 11 ), 'mode' => 'single' ) );
	security_assert( '' === $group_in[0]['post_meta_data']['mode'] && ! isset( $group_in[0]['post_meta_data']['upgrade_type'] ), 'A group of one plan at a time is saved with no mode, as the screen saves it, and no upgrade settings' );
	foreach ( array(
		array( 'name' => 'U', 'plan_ids' => array( 10 ), 'mode' => 'upgrade' ),
		array( 'name' => 'U', 'plan_ids' => array( 10, 11 ), 'mode' => 'upgrade', 'upgrade_order' => array( 10 ) ),
		array( 'name' => 'U', 'plan_ids' => array( 10, 11 ), 'mode' => 'upgrade', 'upgrade_order' => array( 10, 12 ) ),
		array( 'name' => 'U', 'plan_ids' => array( 10, 11 ), 'mode' => 'upgrade', 'upgrade_type' => 'partial' ),
	) as $bad ) {
		fresh();
		security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership_group( $bad ) ) && array() === $group_in, 'An upgrade group needs two plans, an order that lists each once and a known type: ' . wp_json_encode( $bad ) );
	}
	fresh();
	security_assert( 'ur_abilities_invalid_plan' === code( UR_Abilities_Data::create_membership_group( array( 'name' => 'Paused ladder', 'plan_ids' => array( 10, 15 ), 'mode' => 'upgrade' ) ) ) && array() === $group_in, 'An upgrade group refuses a plan that is turned off, which would drop out of the path without a word' );
	UR_Abilities_Data::update_membership_group( array( 'id' => 50, 'name' => 'Tiers 3' ) );
	security_assert( is_string( $group_in[0]['post_data']['ID'] ), 'The group ID is sent as text, as the screen sends it, because the service compares it with the ID read from the database' );
	UR_Abilities_Data::update_membership_group( array( 'id' => 50, 'name' => 'Tiers' ) );
	$read = UR_Abilities_Data::get_membership_group( array( 'id' => 50 ) );
	security_assert( 'single' === $read['mode'] && '' === $read['upgrade_type'] && array() === $read['upgrade_order'], 'A group saved with no mode reads as single' );

	// A plan cannot give a role with admin-level rights, whatever the request says. The plan screen is not touched.
	fresh();
	foreach ( array( 'administrator', 'ghost' ) as $bad_role ) {
		$refused = UR_Abilities_Data::create_membership( array( 'name' => 'Boss', 'type' => 'free', 'role' => $bad_role ) );
		security_assert( 'ur_abilities_role_not_allowed' === code( $refused ) && array() === $saves, 'A new plan cannot give the role ' . $bad_role );
	}
	$updated = UR_Abilities_Data::update_membership( array( 'id' => 10, 'role' => 'administrator' ) );
	security_assert( 'ur_abilities_role_not_allowed' === code( $updated ) && array() === $saves, 'A plan cannot be changed to give an admin-level role' );
	plan_post( 16, 'Staff', 'free', array( 'role' => 'administrator', 'amount' => 0 ) );
	$kept_role = UR_Abilities_Data::preview_update_membership( array( 'id' => 16, 'description' => 'Set up on the plan screen' ) );
	security_assert( ! is_wp_error( $kept_role ), 'A plan the admin already set to a privileged role can still be edited when the role is not touched' );
	$same_role = UR_Abilities_Data::preview_update_membership( array( 'id' => 16, 'role' => 'administrator', 'description' => 'Same role' ) );
	security_assert( ! is_wp_error( $same_role ), 'Sending the role it already has is not a change of role' );
	security_assert( false !== strpos( UR_Abilities_Data::preview_create_membership( array( 'name' => 'Silver', 'type' => 'free', 'role' => 'editor' ) ), 'get the editor role' ), 'The create preview says which role members get' );

	// Site Assistant: the checklist reads the same data the screen shows, step by step, and nothing secret.
	$site_assistant = array(
		'users_can_register'            => true,
		'has_default_form'              => true,
		'missing_pages'                 => array( array( 'name' => 'Login Page', 'option' => 'user_registration_login_page_id' ) ),
		'unlinked_users_handled'        => false,
		'unlinked_users_count'          => 2,
		'disabled_emails_handled'       => true,
		'test_email_sent'               => false,
		'spam_protection_handled'       => true,
		'payment_setup_handled'         => true,
		'payment_connections'           => array( 'stripe' => array( 'name' => 'Stripe', 'is_connected' => true, 'secret' => 'sk_live_SECRET' ) ),
		'membership_enabled'            => false,
		'membership_field_handled'      => true,
		'legacy_payment_fields_handled' => true,
	);
	$assistant = UR_Abilities_Data::get_site_assistant();
	$by_id     = array_column( $assistant['steps'], null, 'id' );
	security_assert( 3 === $assistant['pending'] && false === $assistant['all_done'] && ! isset( $by_id['membership_field'] ), 'The checklist counts the steps that are not done, and leaves out the membership field step while the membership module is off' );
	security_assert( false === $by_id['required_pages']['done'] && false !== strpos( $by_id['required_pages']['detail'], 'Login Page' ) && false === $by_id['test_email']['done'] && true === $by_id['registration']['done'], 'Each step says whether it is done and what is missing' );
	security_assert( false !== strpos( $by_id['payment_setup']['detail'], 'Stripe: connected' ) && false === strpos( json_encode( $assistant ), 'SECRET' ), 'Payment steps name the gateways and whether they are connected, and never show a key' );
	$site_assistant['membership_enabled'] = true;
	security_assert( isset( array_column( UR_Abilities_Data::get_site_assistant()['steps'], null, 'id' )['membership_field'] ), 'The membership field step shows while the membership module is on' );

	// Payment gateways: a new site takes them from Settings, Payment. An older site keeps a switch on each plan.
	$options['urm_is_new_installation'] = 1;
	$new_gold = UR_Abilities_Data::get_membership( array( 'id' => 11 ) );
	$new_free = UR_Abilities_Data::get_membership( array( 'id' => 10 ) );
	security_assert( array( 'stripe', 'paypal' ) === $new_gold['payment_gateways'] && 'site' === $new_gold['gateways_from'], 'On a new site a paid plan shows the gateways set up in Settings, Payment, not the empty switches of the plan' );
	security_assert( array() === $new_free['payment_gateways'] && '' === $new_free['gateways_from'], 'A free plan has no gateway' );
	$site_gateways = array();
	security_assert( array() === UR_Abilities_Data::get_membership( array( 'id' => 11 ) )['payment_gateways'], 'With no gateway set up in Settings, Payment, a new site shows none' );
	unset( $options['urm_is_new_installation'] );
	$old_gold = UR_Abilities_Data::get_membership( array( 'id' => 11 ) );
	security_assert( array( 'stripe' ) === $old_gold['payment_gateways'] && 'plan' === $old_gold['gateways_from'], 'An older site shows the gateways switched on for the plan' );
	$site_gateways = array( 'stripe' => 'Stripe', 'paypal' => 'PayPal' );

	// Changing a group.
	fresh();
	security_assert( 'ur_abilities_no_change' === code( UR_Abilities_Data::preview_update_membership_group( array( 'id' => 50, 'name' => 'Tiers', 'plan_ids' => array( 10, 11 ) ) ) ), 'A group change that changes nothing says so' );
	// A group in upgrade mode is changed like any other, and keeps its upgrade settings.
	$kept = UR_Abilities_Data::update_membership_group( array( 'id' => 51, 'name' => 'Renamed' ) );
	$sent = $group_in[0];
	security_assert( 'upgrade' === $sent['post_meta_data']['mode'] && 'full' === $sent['post_meta_data']['upgrade_type'] && 'manual' === $GLOBALS['path_process'] && 'upgrade' === $kept['mode'], 'An upgrade group is changed like any other and keeps its mode' );
	fresh();
	security_assert( 'ur_abilities_not_found' === code( UR_Abilities_Data::update_membership_group( array( 'id' => 11, 'name' => 'X' ) ) ) && 'ur_abilities_not_found' === code( UR_Abilities_Data::update_membership_group( array( 'id' => 999, 'name' => 'X' ) ) ), 'Only a plan group can be changed here' );
	$text = UR_Abilities_Data::preview_update_membership_group( array( 'id' => 50, 'plan_ids' => array( 11 ), 'mode' => 'multiple', 'enabled' => false ) );
	security_assert( false !== strpos( $text, 'Change the plan group "Tiers"' ) && false !== strpos( $text, 'mode from single to multiple' ) && false !== strpos( $text, 'plans from "Free", "Gold" to "Gold"' ) && false !== strpos( $text, 'turned off' ), 'The group preview lists each change as from and to' );
	$updated = UR_Abilities_Data::update_membership_group( array( 'id' => 50, 'plan_ids' => array( 11 ), 'enabled' => false ) );
	$sent    = $group_in[0];
	security_assert( '50' === $sent['post_data']['ID'] && 'Tiers' === $sent['post_data']['name'] && 'Choose one' === $sent['post_data']['description'] && false === $sent['post_data']['status'] && array( 11 ) === $sent['post_meta_data']['memberships'] && '' === $sent['post_meta_data']['mode'], 'A group change sends the group ID and keeps what was not sent, and a one-at-a-time group is saved with no mode like the screen does' );
	security_assert( array( 11 ) === $updated['plan_ids'] && false === $updated['enabled'], 'What comes back is the changed group' );
}
