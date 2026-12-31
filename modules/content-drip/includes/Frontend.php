<?php
/**
 *  Frontend.
 *
 * @class    Frontend
 * @package  Frontend
 * @category Frontend
 */

namespace WPEverest\URM\ContentDrip;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Frontend {

	/**
	 * Constructor – initialize hooks.
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Register all frontend hooks.
	 *
	 * @return void
	 */
	private function init_hooks() {
		// add_action( 'wp_enqueue_scripts', array( $this, 'load_scripts' ), 10, 2 );
	}
	/**
	 * Enqueue styles for the course portal page.
	 *
	 * @return void
	 */
	public function load_scripts() {
		global $post;

		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
	}

	/**
	 * Put the delay message on every post of the current query that is still waiting.
	 *
	 * @return bool True when a post was held back.
	 */
	public function apply_content_drip() {
		global $wp_query;

		$waiting = false;

		foreach ( (array) $wp_query->posts as $target_post ) {
			if ( function_exists( 'urcr_is_page_excluded' ) && urcr_is_page_excluded( (int) ( $target_post->ID ?? 0 ) ) ) {
				continue;
			}

			$drip = self::get_pending_drip( $target_post );

			if ( null !== $drip ) {
				$waiting = $this->show_content_drip_message( $drip, $target_post );
			}
		}

		return $waiting;
	}

	/**
	 * See if the given post is still waiting for its content drip to release.
	 *
	 * Decision only counterpart of apply_content_drip(), safe to call outside the
	 * template rendering flow.
	 *
	 * @param object $target_post Post to check against.
	 *
	 * @return bool
	 * @since 5.2.8
	 */
	public static function is_drip_pending( $target_post ) {
		return null !== self::get_pending_drip( $target_post );
	}

	/**
	 * Find the delay that still holds the current member back from a post.
	 *
	 * The rules that let the member in decide: one with nothing left to wait for opens the post,
	 * otherwise the earliest of their releases applies. A delay on any other rule counts only when
	 * no rule lets the member in.
	 *
	 * @param mixed $target_post Post to check against.
	 *
	 * @return array|null Drip settings with `remaining_days`, or null when nothing holds the post back.
	 * @since x.x.x
	 */
	private static function get_pending_drip( $target_post ) {
		if ( ! is_object( $target_post ) || ! get_current_user_id() ) {
			return null;
		}

		if ( ! class_exists( '\WPEverest\URMembership\Admin\Repositories\MembersRepository' ) ) {
			return null;
		}

		// Cached per user because a REST collection calls this once for every item prepared.
		static $memberships_by_user = array();

		$user_id = get_current_user_id();

		if ( ! isset( $memberships_by_user[ $user_id ] ) ) {
			$members_repository              = new \WPEverest\URMembership\Admin\Repositories\MembersRepository();
			$memberships_by_user[ $user_id ] = $members_repository->get_member_membership_by_id( $user_id );
		}

		$memberships = $memberships_by_user[ $user_id ];

		if ( empty( $memberships ) ) {
			return null;
		}

		$access_rule_posts = function_exists( 'urcr_get_published_access_rules' ) ? urcr_get_published_access_rules() : array();
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Release times are compared in site local time.
		$now          = current_time( 'timestamp' );
		$rules        = array();
		$has_delay    = false;
		$member_delay = null;
		$other_delay  = null;

		foreach ( $access_rule_posts as $access_rule_post ) {
			$access_rule = json_decode( $access_rule_post->post_content, true );

			if ( ! function_exists( 'urcr_is_access_rule_evaluable' ) || ! urcr_is_access_rule_evaluable( $access_rule ) ) {
				continue;
			}

			$delay     = self::get_rule_delay( $access_rule['target_contents'], $target_post, $memberships, $now );
			$has_delay = $has_delay || null !== $delay;
			$rules[]   = array( $access_rule, $delay );
		}

		// Nothing to wait for, so there is no need to work out which rules let the member in.
		if ( ! $has_delay ) {
			return null;
		}

		foreach ( $rules as list( $access_rule, $delay ) ) {
			$targets = $access_rule['target_contents'];
			// A restrict rule that skips the member gives them nothing, so only an access rule lets them in.
			// A whole site rule reaches a restricted post only as a plan, never as a general rule such as "logged in".
			$covers  = in_array( 'whole_site', wp_list_pluck( $targets, 'type' ), true )
				? in_array( 'membership', wp_list_pluck( $access_rule['logic_map']['conditions'], 'type' ), true )
				: urcr_is_target_post( $targets, $target_post );
			$lets_in = $covers
				&& 'restrict' !== ( $access_rule['actions'][0]['access_control'] ?? '' )
				&& urcr_is_allow_access( $access_rule['logic_map'], $target_post );

			if ( $lets_in ) {
				if ( null === $delay ) {
					return null;
				}

				if ( null === $member_delay || $delay['release'] < $member_delay['release'] ) {
					$member_delay = $delay;
				}
			} elseif ( null !== $delay && ( null === $other_delay || $delay['release'] > $other_delay['release'] ) ) {
				$other_delay = $delay;
			}
		}

		$pending = null !== $member_delay ? $member_delay : $other_delay;

		return array_merge( $pending['drip'], array( 'remaining_days' => (int) ceil( ( $pending['release'] - $now ) / DAY_IN_SECONDS ) ) );
	}

	/**
	 * Get the delay one rule still puts on a post: the latest of its targets that cover the post.
	 *
	 * @param array  $targets     Target contents of the rule.
	 * @param object $target_post Post to check against.
	 * @param array  $memberships Memberships of the current user.
	 * @param int    $now         Current timestamp.
	 *
	 * @return array|null `release` timestamp and `drip` settings, or null when the rule does not hold the post back.
	 * @since x.x.x
	 */
	private static function get_rule_delay( $targets, $target_post, $memberships, $now ) {
		$delay = null;

		foreach ( $targets as $content ) {
			// A delay belongs to its own target, not to every target of the rule.
			if ( empty( $content['drip']['activeType'] ) || empty( $content['drip']['value'] ) || ! self::is_target_post( array( $content ), $target_post ) ) {
				continue;
			}

			$release = self::get_release_timestamp( $content['drip'], $memberships );

			if ( null !== $release && $release > $now && ( null === $delay || $release > $delay['release'] ) ) {
				$delay = array(
					'release' => $release,
					'drip'    => $content['drip'],
				);
			}
		}

		return $delay;
	}

	/**
	 * Get when a delay releases, using whichever membership releases it first.
	 *
	 * @param array $drip        Drip settings of a target.
	 * @param array $memberships Memberships of the current user.
	 *
	 * @return int|null Release timestamp, or null when the settings are incomplete.
	 * @since x.x.x
	 */
	private static function get_release_timestamp( $drip, $memberships ) {
		$value    = $drip['value'];
		$earliest = null;

		foreach ( $memberships as $membership ) {
			$release = null;

			if ( 'fixed_date' === $drip['activeType'] ) {
				$date = isset( $value['fixed_date']['date'] ) ? $value['fixed_date']['date'] : '';
				$time = isset( $value['fixed_date']['time'] ) ? $value['fixed_date']['time'] : '';

				if ( ! empty( $date ) && ! empty( $time ) ) {
					$release = strtotime( $date . ' ' . $time );
				}
			} elseif ( 'days_after' === $drip['activeType'] ) {
				$days_after = isset( $value['days_after']['days'] ) ? $value['days_after']['days'] : 0;
				$release    = strtotime( "+{$days_after} days", strtotime( $membership['start_date'] ) );
			}

			if ( null !== $release && ( null === $earliest || $release < $earliest ) ) {
				$earliest = $release;
			}
		}

		return $earliest;
	}

	public static function show_content_drip_message( $drip, &$target_post = null ) {
		global $post;
		if ( ! is_object( $target_post ) ) {
			$target_post = $post;
		}

		ob_start();
		urcr_get_template(
			'../content-drip/base-content-drip-template.php',
			$drip
		);
		$styled_content = ob_get_clean();

		urcr_set_restricted_page( $target_post, $styled_content );
		$target_post->post_content = $styled_content;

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

		return true;
	}

	/**
	 * See if the post is in the provided targets list.
	 *
	 * @param array $targets Targets list.
	 * @param object|null $target_post Post to check against.
	 *
	 * @return bool
	 * @since 2.0.0
	 */
	public static function is_target_post( $targets = array(), $target_post = null ) {

		if ( is_array( $targets ) ) {
			foreach ( $targets as $target ) {
				$target = urcr_normalize_taxonomy_target( $target );

				if ( isset( $target['type'] ) && ! empty( $target['value'] ) ) {

					$result = apply_filters(
						'urmdrip_match_target_type',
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
						default:
							break;
					}
				}
			}
		}

		return false;
	}
}
