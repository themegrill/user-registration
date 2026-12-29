<?php
/**
 * Ability callbacks that put a registration form to use: publish it, trash it, or add it to a page.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Ability callbacks that publish, trash and embed registration forms. */
class UR_Abilities_Form_Actions {
	/**
	 * Publish a form, or turn it back into a draft.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function set_form_status( $input ) {
		$post = self::form( $input['form_id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $post->post_status !== $input['status'] ) {
			if ( 'draft' === $input['status'] ) {
				$unused = self::unused_form( $post );

				if ( is_wp_error( $unused ) ) {
					return $unused;
				}
			}

			// The fields are JSON in the post content, which the HTML filter for the AI user would break.
			UR_Abilities_Common::save_without_html_filter(
				function () use ( $post, $input ) {
					wp_update_post(
						array(
							'ID'          => $post->ID,
							'post_status' => $input['status'],
						)
					);
				}
			);
		}

		return self::summary( get_post( $post->ID ) );
	}

	/**
	 * Say what turning a form into a draft would do.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_set_form_status( $input ) {
		$post = self::form( $input['form_id'] );
		$post = is_wp_error( $post ) ? $post : self::unused_form( $post );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return sprintf(
			/* translators: %s: form title. */
			__( 'Turn the %s form into a draft. Pages that show it stop accepting new sign-ups until it is published again.', 'user-registration' ),
			$post->post_title
		);
	}

	/**
	 * Say what trashing a form would do.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_trash_form( $input ) {
		$post = self::trashable_form( $input['form_id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return sprintf(
			/* translators: 1: form title, 2: number of days. */
			__( 'Move the %1$s form to the trash. It can be restored from the forms screen for %2$d days, then WordPress deletes it for good. Members who signed up with it are kept, but lose the form\'s profile fields once it is deleted.', 'user-registration' ),
			$post->post_title,
			defined( 'EMPTY_TRASH_DAYS' ) ? EMPTY_TRASH_DAYS : 30
		);
	}

	/**
	 * Move a form to the trash. It is never deleted for good.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function trash_form( $input ) {
		$post = self::trashable_form( $input['form_id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$trashed = false;

		UR_Abilities_Common::save_without_html_filter(
			function () use ( $post, &$trashed ) {
				$trashed = wp_trash_post( $post->ID );
			}
		);

		$after = get_post( $post->ID );

		return $trashed && $after && 'trash' === $after->post_status ? self::summary( $after ) : UR_Abilities_Error::failed( 'ur_abilities_update_failed', __( 'Something went wrong, please try again later', 'user-registration' ) );
	}

	/**
	 * List published pages a form can be added to.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function list_embed_pages( $input ) {
		$page             = UR_Abilities_Common::page( $input );
		$query            = new WP_Query(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => $page['per_page'] + 1,
				'offset'         => ( $page['page'] - 1 ) * $page['per_page'],
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$page['has_more'] = count( $query->posts ) > $page['per_page'];

		foreach ( array_slice( $query->posts, 0, $page['per_page'] ) as $post ) {
			$page['items'][] = self::page_item( $post );
		}

		return $page;
	}

	/**
	 * Say which page would change.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return string|WP_Error
	 */
	public static function preview_embed_form( $input ) {
		$target = self::embed_target( $input );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		return $target['page']
			/* translators: 1: form title, 2: page title. */
			? sprintf( __( 'Add the %1$s form to the end of the published page %2$s. Visitors see it at once.', 'user-registration' ), $target['form']->post_title, $target['page']->post_title )
			/* translators: 1: page title, 2: form title. */
			: sprintf( __( 'Publish a new page called %1$s with the %2$s form on it.', 'user-registration' ), $target['title'], $target['form']->post_title );
	}

	/**
	 * Add a form to an existing page, or to a new page.
	 *
	 * @since x.x.x
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function embed_form( $input ) {
		$target = self::embed_target( $input );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$page      = $target['page'];
		$content   = $page ? $page->post_content : '';
		$shortcode = sprintf( '[user_registration_form id="%d"]', $target['form']->ID );

		if ( ! $page || has_blocks( $content ) ) {
			$shortcode = "<!-- wp:shortcode -->\n" . $shortcode . "\n<!-- /wp:shortcode -->";
		}

		$data    = array(
			'post_content' => wp_slash( '' === $content ? $shortcode : $content . "\n\n" . $shortcode ),
		);
		$page_id = 0;

		// Only the shortcode is new. Filtering the save for the AI user would rewrite what was already on the page.
		UR_Abilities_Common::save_without_html_filter(
			function () use ( $page, $target, $data, &$page_id ) {
				$page_id = $page
					? wp_update_post( array( 'ID' => $page->ID ) + $data )
					: wp_insert_post(
						array(
							'post_type'   => 'page',
							'post_status' => 'publish',
							'post_title'  => wp_slash( $target['title'] ),
						) + $data
					);
			}
		);

		return $page_id ? self::page_item( get_post( $page_id ) ) : UR_Abilities_Error::failed( 'ur_abilities_update_failed', __( 'Something went wrong, please try again later', 'user-registration' ) );
	}

	/**
	 * Check an embed request.
	 *
	 * @param array $input Validated input.
	 * @return array|WP_Error form, page (null for a new one) and title.
	 */
	private static function embed_target( $input ) {
		$form = self::form( $input['form_id'] );

		if ( is_wp_error( $form ) ) {
			return $form;
		}

		if ( 'publish' !== $form->post_status ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_invalid_form', __( 'Publish the form first, with set-form-status.', 'user-registration' ) );
		}

		$title = sanitize_text_field( $input['page_title'] ?? '' );

		if ( empty( $input['page_id'] ) === ( '' === $title ) ) {
			return UR_Abilities_Error::invalid( 'ur_abilities_invalid_input', __( 'Give either page_id for an existing page, or page_title for a new page.', 'user-registration' ) );
		}

		if ( empty( $input['page_id'] ) ) {
			return current_user_can( 'publish_pages' )
				? array(
					'form'  => $form,
					'page'  => null,
					'title' => $title,
				)
				: UR_Abilities_Error::forbidden( 'ur_abilities_forbidden', __( 'You do not have permission to create pages.', 'user-registration' ) );
		}

		$page = get_post( $input['page_id'] );

		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || ! current_user_can( 'edit_post', $page->ID ) ) {
			return UR_Abilities_Common::not_found();
		}

		// WordPress and WooCommerce draw these pages from lists, so their own content is never shown.
		$is_posts_page = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $page->ID;

		if ( $is_posts_page || (int) get_option( 'woocommerce_shop_page_id' ) === $page->ID ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_invalid_input', __( 'This page does not show its own content. Choose another page, or create a new one.', 'user-registration' ) );
		}

		// These builders draw the page from their own data, so a shortcode added to the content would never show.
		if ( 'builder' === get_post_meta( $page->ID, '_elementor_edit_mode', true ) || 'bricks' === get_post_meta( $page->ID, '_bricks_editor_mode', true ) || get_post_meta( $page->ID, '_fl_builder_enabled', true ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_page_builder', __( 'This page is built with a page builder. Add the form in the builder, or create a new page instead.', 'user-registration' ) );
		}

		if ( self::shows_form( $page->post_content, $form->ID ) ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_no_change', __( 'This page already shows that form.', 'user-registration' ) );
		}

		return array(
			'form'  => $form,
			'page'  => $page,
			'title' => $page->post_title,
		);
	}

	/**
	 * Find a form that can be moved to the trash and restored.
	 *
	 * @param int $id Form ID.
	 * @return WP_Post|WP_Error
	 */
	private static function trashable_form( $id ) {
		$post = self::form( $id );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		// With the trash turned off, WordPress deletes for good instead.
		if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_trash_disabled', __( 'The trash is turned off on this site, so the form would be deleted for good. Delete it on the forms screen instead.', 'user-registration' ) );
		}

		return self::unused_form( $post );
	}

	/**
	 * Check that the site does not rely on a form: it is not the default one, not the only published one and not shown on a page or post.
	 *
	 * Page builder widgets are not checked.
	 *
	 * @param WP_Post $post Form.
	 * @return WP_Post|WP_Error
	 */
	private static function unused_form( $post ) {
		global $wpdb;

		if ( (int) get_option( 'user_registration_default_form_page_id' ) === $post->ID || (int) get_option( 'user_registration_registration_form' ) === $post->ID ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', __( 'This is the default registration form, so it has to stay published.', 'user-registration' ) );
		}

		$others = get_posts(
			array(
				'post_type'   => 'user_registration',
				'post_status' => 'publish',
				'exclude'     => array( $post->ID ),
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);

		if ( ! $others ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', __( 'The site needs at least one published registration form.', 'user-registration' ) );
		}

		if ( (int) get_option( 'user_registration_woocommerce_settings_form' ) === $post->ID ) {
			return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', __( 'This form is used on the WooCommerce checkout. Choose another form there first.', 'user-registration' ) );
		}

		$rules = get_posts(
			array(
				'post_type'   => 'urcr_access_rule',
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		);

		foreach ( $rules as $rule ) {
			$data = json_decode( $rule->post_content, true );

			foreach ( (array) ( $data['actions'] ?? array() ) as $action ) {
				if ( 'ur-form' === ( $action['type'] ?? '' ) && (int) ( $action['ur_form'] ?? 0 ) === $post->ID ) {
					/* translators: %s: content rule title. */
					return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', sprintf( __( 'This form is shown by the content rule "%s". Change that rule first.', 'user-registration' ), $rule->post_title ) );
				}
			}
		}

		// The LIKE only narrows the list; shows_form() decides.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_title, post_content FROM {$wpdb->posts} WHERE post_status IN ( 'publish', 'private', 'future' ) AND post_type <> 'revision' AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s )",
				'%' . $wpdb->esc_like( 'user_registration_form' ) . '%',
				'%' . $wpdb->esc_like( 'user-registration/registration-form' ) . '%',
				'%' . $wpdb->esc_like( 'user-registration/form-selector' ) . '%',
				'%' . $wpdb->esc_like( 'urm-registration-form' ) . '%',
				'%' . $wpdb->esc_like( 'urm/registration-form' ) . '%'
			)
		);

		foreach ( $rows as $row ) {
			if ( self::shows_form( $row->post_content, $post->ID ) ) {
				/* translators: %s: page title. */
				return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', sprintf( __( 'This form is shown on "%s". Take it off that page first.', 'user-registration' ), $row->post_title ) );
			}
		}

		foreach ( array( 'widget_block', 'widget_text', 'widget_custom_html' ) as $option ) {
			foreach ( (array) get_option( $option, array() ) as $widget ) {
				$content = is_array( $widget ) ? (string) ( $widget['content'] ?? $widget['text'] ?? '' ) : '';

				if ( self::shows_form( $content, $post->ID ) ) {
					return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', __( 'This form is shown in a widget. Remove that widget first.', 'user-registration' ) );
				}
			}
		}

		// A popup keeps the form ID as data and builds the shortcode when the page renders.
		$popups = get_posts(
			array(
				'post_type'   => 'ur_pro_popup',
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		);

		foreach ( $popups as $popup ) {
			$data = json_decode( $popup->post_content );

			if ( isset( $data->popup_type, $data->popup_status, $data->form ) && 'registration' === $data->popup_type && ur_string_to_bool( $data->popup_status ) && (int) $data->form === $post->ID ) {
				/* translators: %s: popup title. */
				return UR_Abilities_Error::conflict( 'ur_abilities_form_in_use', sprintf( __( 'This form is used by the popup "%s". Turn that popup off first.', 'user-registration' ), $popup->post_title ) );
			}
		}

		return $post;
	}

	/**
	 * Whether content shows a form, by shortcode or by the form block.
	 *
	 * @param string $content Post content.
	 * @param int    $id      Form ID.
	 * @return bool
	 */
	private static function shows_form( $content, $id ) {
		preg_match_all( '/' . get_shortcode_regex( array( 'user_registration_form' ) ) . '/', $content, $found );

		foreach ( $found[3] as $text ) {
			$atts = (array) shortcode_parse_atts( $text );

			// Without an id the shortcode shows the form saved in this option.
			if ( (int) ( ! empty( $atts['id'] ) ? $atts['id'] : get_option( 'user_registration_registration_form' ) ) === (int) $id ) {
				return true;
			}
		}

		// The Divi 4 module.
		preg_match_all( '/' . get_shortcode_regex( array( 'urm-registration-form' ) ) . '/', $content, $divi );

		foreach ( $divi[3] as $text ) {
			$atts = (array) shortcode_parse_atts( $text );

			if ( (int) ( $atts['form_id'] ?? 0 ) === (int) $id ) {
				return true;
			}
		}

		return has_blocks( $content ) && self::has_form_block( parse_blocks( $content ), $id );
	}

	/**
	 * Whether a list of blocks, or any block inside them, is the form block for a form.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param int   $id     Form ID.
	 * @return bool
	 */
	private static function has_form_block( $blocks, $id ) {
		foreach ( $blocks as $block ) {
			// The second name is the older Form Selector block.
			$match = ( in_array( $block['blockName'], array( 'user-registration/registration-form', 'user-registration/form-selector' ), true ) && (int) ( $block['attrs']['formId'] ?? 0 ) === (int) $id )
				// The Divi 5 module.
				|| ( 'urm/registration-form' === $block['blockName'] && (int) ( $block['attrs']['content']['innerContent']['desktop']['value']['formId'] ?? 0 ) === (int) $id );

			if ( $match || self::has_form_block( $block['innerBlocks'], $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find a registration form that is not in the trash.
	 *
	 * @param int $id Form ID.
	 * @return WP_Post|WP_Error
	 */
	private static function form( $id ) {
		$post = get_post( $id );

		return $post && 'user_registration' === $post->post_type && 'trash' !== $post->post_status ? $post : UR_Abilities_Common::not_found();
	}

	/**
	 * Form identity.
	 *
	 * @param WP_Post $post Form.
	 * @return array
	 */
	private static function summary( $post ) {
		return array(
			'id'     => (int) $post->ID,
			'title'  => wp_strip_all_tags( $post->post_title ),
			'status' => $post->post_status,
		);
	}

	/**
	 * Page identity.
	 *
	 * @param WP_Post $post Page.
	 * @return array
	 */
	private static function page_item( $post ) {
		return array(
			'id'    => (int) $post->ID,
			'title' => wp_strip_all_tags( $post->post_title ),
			'url'   => (string) get_permalink( $post ),
		);
	}
}
