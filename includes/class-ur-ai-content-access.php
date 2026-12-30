<?php
/**
 * Content that the memberships of a form made with AI give access to.
 *
 * Content restriction is only supported through memberships. The AI names the content, the plan gets it on its own
 * access rule, and nothing else restricts content.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Content_Access Class.
 */
class UR_AI_Content_Access {

	/**
	 * Target types the AI may use.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'taxonomy', 'wp_pages', 'wp_posts', 'post_types', 'whole_site' );

	/**
	 * Whether membership access rules can be made on this site.
	 *
	 * @since 5.3.5
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'URCR_Abilities' ) && function_exists( 'ur_check_module_activation' ) && ur_check_module_activation( 'membership' ) && ur_check_module_activation( 'content-restriction' );
	}

	/**
	 * The content the AI may give a plan access to, for the gateway.
	 *
	 * @since 5.3.5
	 *
	 * @return array Taxonomies with their terms, page and post titles, and post types. Empty when not available.
	 */
	public static function catalog() {
		if ( ! self::available() ) {
			return array( 'unavailable' => true );
		}

		$taxonomies = array();

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => false,
					'number'     => 40,
					'fields'     => 'names',
				)
			);

			$taxonomies[] = array(
				'taxonomy' => $taxonomy->name,
				'terms'    => is_array( $terms ) ? array_values( $terms ) : array(),
			);
		}

		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );

		return array(
			'taxonomies' => $taxonomies,
			'pages'      => wp_list_pluck( get_posts( self::titles_query( 'page' ) ), 'post_title' ),
			'posts'      => wp_list_pluck( get_posts( self::titles_query( 'post' ) ), 'post_title' ),
			'post_types' => $types,
		);
	}

	/**
	 * Query for the titles of the published content of a type.
	 *
	 * @param string $type Post type.
	 * @return array
	 */
	private static function titles_query( $type ) {
		return array(
			'post_type'      => $type,
			'post_status'    => 'publish',
			'posts_per_page' => 40,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);
	}

	/**
	 * Turn the access the AI listed into rule targets, and list what could not be found.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed    $items Items from the gateway, each with a plan name and targets with names.
	 * @param string[] $plans Names of the plans that exist or will be made.
	 * @return array Clean items to give back to the gateway, the rule targets by plan name, and messages for what was left out.
	 */
	public static function resolve( $items, $plans ) {
		$result = array(
			'items'   => array(),
			'targets' => array(),
			'skipped' => array(),
		);

		if ( ! is_array( $items ) || ! self::available() ) {
			return $result;
		}

		$known = array_map( 'strtolower', $plans );

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['plan'] ) || ! is_string( $item['plan'] ) || ! in_array( strtolower( $item['plan'] ), $known, true ) || empty( $item['targets'] ) || ! is_array( $item['targets'] ) ) {
				continue;
			}

			$plan  = sanitize_text_field( $item['plan'] );
			$clean = array();
			$built = array();

			foreach ( $item['targets'] as $target ) {
				if ( ! is_array( $target ) || empty( $target['type'] ) || ! in_array( $target['type'], self::TYPES, true ) ) {
					continue;
				}

				$names = isset( $target['names'] ) && is_array( $target['names'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', array_filter( $target['names'], 'is_string' ) ) ) ) : array();

				if ( 'whole_site' === $target['type'] ) {
					$clean[] = array( 'type' => 'whole_site' );
					$built[] = array( 'type' => 'whole_site' );
					continue;
				}

				$values = array();

				foreach ( $names as $name ) {
					$value = self::find( $target, $name );

					if ( '' === $value ) {
						/* translators: 1: plan name, 2: content name. */
						$result['skipped'][] = sprintf( __( 'Access for %1$s: "%2$s" was not found on this site, so it was left out.', 'user-registration' ), $plan, $name );
						continue;
					}

					$values[] = $value;
				}

				if ( ! $values ) {
					continue;
				}

				$entry = array(
					'type'  => $target['type'],
					'names' => $names,
				);
				$rule  = array(
					'type'   => $target['type'],
					'values' => $values,
				);

				if ( 'taxonomy' === $target['type'] ) {
					$entry['taxonomy'] = sanitize_key( $target['taxonomy'] );
					$rule['taxonomy']  = $entry['taxonomy'];
				}

				$clean[] = $entry;
				$built[] = $rule;
			}

			if ( $built ) {
				$result['items'][]                        = array(
					'plan'    => $plan,
					'targets' => $clean,
				);
				$result['targets'][ strtolower( $plan ) ] = $built;
			}
		}

		return $result;
	}

	/**
	 * Find one named piece of content.
	 *
	 * @param array  $target Target with a type and, for a taxonomy, its name.
	 * @param string $name   Name the AI gave.
	 * @return string ID or slug the access rule stores, empty when it does not exist.
	 */
	private static function find( $target, $name ) {
		switch ( $target['type'] ) {
			case 'taxonomy':
				if ( empty( $target['taxonomy'] ) || ! taxonomy_exists( $target['taxonomy'] ) ) {
					return '';
				}

				$term = get_term_by( 'name', $name, $target['taxonomy'] );

				return $term ? (string) $term->term_id : '';
			case 'wp_pages':
			case 'wp_posts':
				$found = get_posts(
					array(
						'post_type'      => 'wp_pages' === $target['type'] ? 'page' : 'post',
						'post_status'    => 'publish',
						'title'          => $name,
						'posts_per_page' => 1,
						'fields'         => 'ids',
					)
				);

				return $found ? (string) $found[0] : '';
			case 'post_types':
				$types = get_post_types( array( 'public' => true ), 'objects' );

				foreach ( $types as $slug => $type ) {
					if ( 'attachment' !== $slug && ( strtolower( $slug ) === strtolower( $name ) || strtolower( $type->labels->name ) === strtolower( $name ) ) ) {
						return $slug;
					}
				}

				return '';
		}

		return '';
	}

	/**
	 * Settings lines for the preview: what each plan gives access to.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $items Clean items from resolve().
	 * @return array[] Lines with a label and a value.
	 */
	public static function describe( $items ) {
		$lines = array();

		foreach ( $items as $item ) {
			$parts = array();

			foreach ( $item['targets'] as $target ) {
				$parts[] = 'whole_site' === $target['type']
					? __( 'the whole site', 'user-registration' )
					: self::type_label( $target ) . ': ' . implode( ', ', $target['names'] );
			}

			$lines[] = array(
				/* translators: %s: plan name. */
				'label' => sprintf( __( 'Access for %s', 'user-registration' ), $item['plan'] ),
				'value' => implode( '; ', $parts ),
			);
		}

		return $lines;
	}

	/**
	 * Name of a kind of content, for the preview.
	 *
	 * @param array $target Clean target.
	 * @return string
	 */
	private static function type_label( $target ) {
		switch ( $target['type'] ) {
			case 'wp_pages':
				return __( 'Pages', 'user-registration' );
			case 'wp_posts':
				return __( 'Posts', 'user-registration' );
			case 'post_types':
				return __( 'Post types', 'user-registration' );
		}

		$taxonomy = get_taxonomy( isset( $target['taxonomy'] ) ? $target['taxonomy'] : '' );

		return $taxonomy ? $taxonomy->labels->name : __( 'Terms', 'user-registration' );
	}

	/**
	 * Give the plans access to their content, on the rule each plan keeps.
	 *
	 * @since 5.3.5
	 *
	 * @param array[] $targets  Rule targets by lowercase plan name, from resolve().
	 * @param int[]   $plan_ids Plan IDs by lowercase plan name.
	 * @return true|WP_Error
	 */
	public static function apply( $targets, $plan_ids ) {
		$before = array();

		foreach ( $targets as $plan => $list ) {
			if ( empty( $plan_ids[ $plan ] ) ) {
				continue;
			}

			$plan_id = (int) $plan_ids[ $plan ];
			$old     = urcr_get_membership_rule_data( $plan_id );
			$result  = URCR_Abilities::add_membership_targets( $plan_id, $list );

			if ( is_wp_error( $result ) ) {
				// Put back the rules already changed, so a failed form leaves no access behind.
				foreach ( $before as $done_id => $rule ) {
					urcr_create_or_update_membership_rule(
						$done_id,
						array(
							'access_rule_data' => $rule,
							'keep_enabled'     => true,
						)
					);
				}

				return $result;
			}

			// A plan with no rule yet gets an empty one, so there is nothing to give it back.
			$old = $old ? $old : array_merge( (array) urcr_get_membership_rule_data( $plan_id ), array( 'target_contents' => array() ) );

			unset( $old['id'], $old['title'] );
			$before[ $plan_id ] = $old;
		}

		return true;
	}
}
