<?php
/**
 * Create a registration form from the AI gateway's response.
 *
 * @package UserRegistration\AI
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Form_Builder class.
 */
class UR_AI_Form_Builder {

	/**
	 * Field types Conditional Logic cannot read an answer from.
	 *
	 * @var string[]
	 */
	const NO_TRIGGER_TYPES = array( 'section_title', 'html', 'wysiwyg', 'billing_address_title', 'shipping_address_title' );

	/**
	 * Labels of fields a condition asked to watch but cannot.
	 *
	 * @var string[]
	 */
	private static $bad_triggers = array();

	/**
	 * Describe the form the gateway data would create, without saving anything.
	 *
	 * @since 5.3.5
	 *
	 * @param array $data Form data from the gateway.
	 * @return array|WP_Error Title and the fields that would be created.
	 */
	public static function preview( $data ) {
		self::$bad_triggers = array();

		$data      = self::tidy_layout( $data );
		$title     = isset( $data['form_title'] ) ? sanitize_text_field( $data['form_title'] ) : '';
		$left_out  = isset( $data['left_out'] ) && is_array( $data['left_out'] ) ? array_map( 'sanitize_text_field', array_filter( $data['left_out'], 'is_string' ) ) : array();
		$needs     = UR_AI_Setup_Notes::clean_needs( isset( $data['needs'] ) ? $data['needs'] : array() );
		$no_logic  = false;
		$row_data  = array();
		$new_plans = UR_AI_Memberships::clean( isset( $data['new_memberships'] ) ? $data['new_memberships'] : array() );

		if ( ! in_array( 'subscription', UR_AI_Memberships::types(), true ) && in_array( 'subscription', array_column( array_filter( isset( $data['new_memberships'] ) ? (array) $data['new_memberships'] : array(), 'is_array' ), 'type' ), true ) ) {
			$left_out[] = __( 'Subscription plans (they need User Registration Pro)', 'user-registration' );
		}

		$access = UR_AI_Content_Access::resolve(
			isset( $data['membership_access'] ) ? $data['membership_access'] : array(),
			array_merge( wp_list_pluck( $new_plans, 'name' ), array_values( UR_AI_Memberships::existing() ) )
		);

		// Content access cannot be made without the modules, and the answer must not say it was.
		if ( ! empty( $data['membership_access'] ) && ! UR_AI_Content_Access::available() ) {
			$needs[]         = array(
				'type'   => 'content_restriction',
				'detail' => '',
			);
			$data['summary'] = __( 'I could not give the membership access to content, because the Content Restriction module is not turned on. The rest of your request is done.', 'user-registration' );
		}

		// The AI may say it gave access to content this site does not have, so the answer must not claim it.
		if ( ! $access['items'] && ! empty( $data['membership_access'] ) && $access['skipped'] ) {
			$data['summary'] = implode( ' ', $access['skipped'] );
		}

		if ( $new_plans ) {
			$needs = array_values(
				array_filter(
					$needs,
					function ( $need ) {
						return 'membership' !== $need['type'];
					}
				)
			);
		}

		if ( ! empty( $data['row_conditions'] ) || array_filter( array_column( array_filter( (array) ( isset( $data['fields'] ) ? $data['fields'] : array() ), 'is_array' ), 'condition' ) ) ) {
			$needs = array_values(
				array_filter(
					$needs,
					function ( $need ) {
						return 'other' !== $need['type'] || ! preg_match( '/\b(show|hide|conditions?|conditional|depends?|based on|only when|only if)\b/i', (string) $need['detail'] );
					}
				)
			);
		}

		$skipped       = array();
		$form_settings = UR_AI_Settings::clean_form( isset( $data['form_settings'] ) ? $data['form_settings'] : array(), $skipped );

		$items = isset( $data['fields'] ) ? (array) $data['fields'] : array();

		if ( empty( $form_settings['auto_password'] ) && ! in_array( 'user_pass', array_column( array_filter( $items, 'is_array' ), 'type' ), true ) ) {
			// Without the auto password setting the form needs a password field, so put one back.
			$items[]    = array(
				'type'     => 'user_pass',
				'label'    => __( 'Password', 'user-registration' ),
				'required' => true,
			);
			$left_out[] = __( 'Passwordless registration', 'user-registration' );
		}

		$email_plan = UR_AI_Email_Tools::plan( isset( $data['email_tool'] ) ? $data['email_tool'] : array() );

		if ( $email_plan['tool'] || $email_plan['question'] ) {
			$needs = array_values(
				array_filter(
					$needs,
					function ( $need ) {
						return 'email_marketing' !== $need['type'];
					}
				)
			);

			if ( ! in_array( strtolower( $email_plan['opt_in'] ), array_map( 'strtolower', array_column( array_filter( $items, 'is_array' ), 'label' ) ), true ) ) {
				$items[] = array(
					'type'    => 'checkbox',
					'label'   => $email_plan['opt_in'],
					'options' => array( __( 'Yes, send me updates', 'user-registration' ) ),
				);
			}
		} elseif ( $email_plan['missing'] ) {
			$needs[] = array(
				'type'   => 'email_marketing',
				'detail' => $email_plan['missing'],
			);
		}

		// The AI writes its answer before the site is checked, so it can claim a connection that was not made.
		$unconnected = $email_plan['missing'] ? $email_plan['missing'] : ( $email_plan['left_out'] ? $email_plan['label'] : '' );

		if ( $unconnected ) {
			$data['summary'] = sprintf(
				/* translators: %s: email marketing tool name. */
				__( '%s is not connected. See the notice for what to set up first. The rest of your request is done.', 'user-registration' ),
				$unconnected
			);
		}

		if ( $email_plan['left_out'] ) {
			$left_out[] = $email_plan['left_out'];
		}

		$rows = self::build_rows( $items, $left_out, $no_logic, isset( $data['row_conditions'] ) ? (array) $data['row_conditions'] : array(), $row_data, ! empty( $form_settings['auto_password'] ), UR_AI_Memberships::selected_ids( isset( $data['membership_source'] ) ? $data['membership_source'] : '', isset( $data['existing_memberships'] ) ? $data['existing_memberships'] : array() ) );

		if ( self::$bad_triggers ) {
			$needs[] = array(
				'type'   => 'condition_trigger',
				'detail' => implode( ', ', array_unique( self::$bad_triggers ) ),
			);
		}

		if ( $no_logic ) {
			$needs[]         = array(
				'type'   => 'conditional_logic',
				'detail' => '',
			);
			$data['summary'] = __( 'Conditional logic is a Pro feature, so I could not add it. The rest of your request is done.', 'user-registration' );
		}

		if ( '' === $title || empty( $rows ) ) {
			return new WP_Error( 'ur_ai_invalid_form', __( 'The AI service returned a form that could not be used. Please try again.', 'user-registration' ) );
		}

		$fields              = array();
		$labels              = array();
		$field_setting_lines = array();

		$flat = array();

		foreach ( $rows as $row_index => $row ) {
			foreach ( $row as $column => $grid ) {
				foreach ( $grid as $item ) {
					$flat[] = array( $item, $column, $row_index );
				}
			}
		}

		foreach ( $flat as $pair ) {
			$labels[ $pair[0]->general_setting->field_name ] = wp_strip_all_tags( (string) $pair[0]->general_setting->label );
		}

		foreach ( $flat as $pair ) {
			$settings = $pair[0]->general_setting;
			$field    = array(
				'type'        => $pair[0]->field_key,
				'label'       => wp_strip_all_tags( (string) $settings->label ),
				'placeholder' => isset( $settings->placeholder ) ? wp_strip_all_tags( (string) $settings->placeholder ) : '',
				'description' => isset( $settings->description ) ? wp_strip_all_tags( (string) $settings->description ) : '',
				'required'    => ur_string_to_bool( $settings->required ),
			);

			if ( isset( $settings->options ) ) {
				$field['options'] = array_map( 'wp_strip_all_tags', (array) $settings->options );
			}

			$field['row']    = $pair[2] + 1;
			$field['column'] = $pair[1] + 1;

			$field_settings = UR_AI_Settings::read_field( $pair[0] );

			if ( $field_settings ) {
				$field['settings']     = $field_settings;
				$field_setting_lines[] = array(
					'label' => $field['label'],
					'value' => implode( '; ', UR_AI_Settings::describe_field( $pair[0]->field_key, $field_settings ) ),
				);
			}

			if ( 'membership' === $pair[0]->field_key ) {
				$field['plans'] = $new_plans ? wp_list_pluck( $new_plans, 'name' ) : wp_list_pluck(
					get_posts(
						array(
							'post_type'      => 'ur_membership',
							'post_status'    => 'publish',
							'posts_per_page' => 6,
						)
					),
					'post_title'
				);
			}

			$condition = self::describe_condition( $pair[0], $labels );

			if ( $condition ) {
				$field['condition'] = $condition;
				$conditional        = true;
			}

			$fields[] = $field;
		}

		if ( ! empty( $conditional ) ) {
			$needs[] = array(
				'type'   => 'conditional_logic',
				'detail' => '',
			);
		}

		$row_conditions = array();
		$in_row         = array();

		foreach ( $rows as $row_index => $row ) {
			$in_row[ $row_index ] = array();

			foreach ( $row as $grid ) {
				foreach ( $grid as $item ) {
					$in_row[ $row_index ][] = wp_strip_all_tags( (string) $item->general_setting->label );
				}
			}
		}

		foreach ( $row_data as $entry ) {
			$condition = self::describe_condition( (object) array( 'advance_setting' => (object) array( 'cl_map' => $entry['cl_map'] ) ), $labels );

			if ( $condition ) {
				$row_conditions[] = array(
					'row'       => (int) $entry['row_id'] + 1,
					'fields'    => $in_row[ (int) $entry['row_id'] ],
					'condition' => $condition,
				);
			}
		}

		$has_membership = in_array( 'membership', wp_list_pluck( $fields, 'type' ), true );
		$source         = isset( $data['membership_source'] ) && is_string( $data['membership_source'] ) ? $data['membership_source'] : '';
		$source         = $new_plans ? 'new' : ( in_array( $source, array( 'existing', 'existing_all', 'pick', 'ask', 'details' ), true ) ? $source : '' );
		$chosen         = 'existing' === $source ? UR_AI_Memberships::available() : array();
		$chosen         = array_values( array_intersect( $chosen, isset( $data['existing_memberships'] ) && is_array( $data['existing_memberships'] ) ? array_map( 'sanitize_text_field', array_filter( $data['existing_memberships'], 'is_string' ) ) : array() ) );
		$source         = 'existing' === $source && ! $chosen ? 'pick' : $source;
		$question       = $has_membership && 'ask' === $source ? UR_AI_Memberships::question() : ( $has_membership && 'details' === $source ? UR_AI_Memberships::details_question() : ( $has_membership && 'pick' === $source ? UR_AI_Memberships::pick_question() : $email_plan['question'] ) );

		return array(
			'form_title'           => $title,
			'editor'               => self::editor_document( $rows, $new_plans, $title, $has_membership && in_array( $source, array( 'ask', 'details', 'pick' ), true ) ),
			'row_conditions'       => $row_conditions,
			'new_memberships'      => $new_plans,
			'membership_source'    => $has_membership ? $source : '',
			'existing_memberships' => $has_membership ? $chosen : array(),
			'existing_ids'         => $has_membership ? UR_AI_Memberships::selected_ids( $source, $chosen ) : array(),
			'email_tool'           => UR_AI_Email_Tools::clean( isset( $data['email_tool'] ) ? $data['email_tool'] : array() ),
			'question'             => $question,
			'form_settings'        => $form_settings,
			'settings'             => array_merge( UR_AI_Settings::describe( $form_settings ), UR_AI_Email_Tools::describe( $email_plan ), $field_setting_lines, UR_AI_Memberships::describe( $new_plans ), UR_AI_Content_Access::describe( $access['items'] ) ),
			'settings_skipped'     => array_merge( $skipped, $access['skipped'] ),
			'membership_access'    => $access['items'],
			'fields'               => $fields,
			'summary'              => self::with_payment_line( isset( $data['summary'] ) && is_string( $data['summary'] ) ? mb_substr( sanitize_text_field( $data['summary'] ), 0, 200 ) : '', $has_membership ),
			'left_out'             => array_values( array_unique( $left_out ) ),
			'needs'                => $needs,
			// The question already covers the plans, so the "create a plan" note would say the same thing twice.
			'notes'                => array_merge(
				UR_AI_Setup_Notes::build( $has_membership && in_array( $source, array( 'ask', 'details', 'pick' ), true ) ? array_values( array_filter( $needs, array( __CLASS__, 'is_not_membership_need' ) ) ) : $needs ),
				$has_membership ? UR_AI_Setup_Notes::payment_gateway_notes() : array()
			),
			'pro_link'             => UR_AI_Setup_Notes::get_pro_link(),
		);
	}

	/**
	 * Whether the request is about changing a form that is already saved, which this cannot do.
	 *
	 * @since 5.3.5
	 *
	 * @param string $request  What the admin asked for.
	 * @param bool   $changing Whether a preview is being changed, so "the form" means that preview.
	 * @return bool
	 */
	public static function wants_existing_form( $request, $changing = false ) {
		$owner = $changing ? 'my' : '(my|the|an)';

		return (bool) preg_match( '/\b(edit|update|change|modify|add\b.{0,80}?\bto)\b.{0,60}?\b(form\s*(with\s+)?(id\s*|#)\s*\d+|' . $owner . '\s+existing\s+(\w+\s+){0,2}form)\b/is', $request );
	}

	/**
	 * Ask for plan details when new memberships are wanted but none were described.
	 *
	 * The AI does not always ask, and would leave an empty Membership field.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $form    Form from the gateway.
	 * @param string $request What the admin asked for.
	 * @param array  $current Form being changed, empty for a new one.
	 * @return array
	 */
	public static function ask_plan_details( $form, $request, $current = array() ) {
		// Plans already in the preview are never thrown away.
		if ( ! empty( $current['new_memberships'] ) || ! empty( $current['existing_memberships'] ) ) {
			return $form;
		}

		if ( ! preg_match( '/\b(create|make|add|set\s?up)\s+((a|an|some|the|two|three|few)\s+)*new\s+(memberships?(\s+plans?)?|plans?|tiers?)\b(?!\s+(announcement|newsletter|update|alert|checkbox|field|option|form|registration|sign[\s-]?up|page)s?\b)/i', $request ) || preg_match( '/\d|\bfree\b/i', $request ) ) {
			return $form;
		}

		$form = self::ensure_membership( $form, $request );

		unset( $form['new_memberships'], $form['existing_memberships'] );

		$form['membership_source'] = 'details';
		$form['summary']           = __( 'I need a few details before I can create the memberships.', 'user-registration' );

		return $form;
	}

	/**
	 * Make the reply match what the form really holds.
	 *
	 * The AI writes its answer before the plugin checks it, so it can claim a change that was not made.
	 *
	 * @since 5.3.5
	 *
	 * @param array      $preview Preview of the new form.
	 * @param string     $request What the admin asked for.
	 * @param array|null $before  Preview of the form before this change. Null on the first request.
	 * @return array Preview with the reply and the left out list corrected.
	 */
	public static function honest_reply( $preview, $request, $before = null ) {
		$fields = $preview['fields'];
		$types  = array_column( $fields, 'type' );
		$labels = array_map( 'strtolower', array_column( $fields, 'label' ) );
		$there  = $labels;

		foreach ( array(
			'user_email' => array( 'email', 'user_email', 'user email' ),
			'user_pass'  => array( 'password', 'user_pass', 'user password' ),
			'user_login' => array( 'username', 'user_login' ),
		) as $type => $names ) {
			if ( in_array( $type, $types, true ) ) {
				$there = array_merge( $there, $names );
			}
		}

		// A field that is in the form was not left out, and is not a Pro field.
		$left_out            = array_values(
			array_filter(
				$preview['left_out'],
				function ( $name ) use ( $there ) {
					return ! in_array( strtolower( $name ), $there, true );
				}
			)
		);
		$preview['left_out'] = $left_out;

		$failed = array();

		foreach ( $preview['needs'] as $need ) {
			if ( 'addon_failed' === $need['type'] ) {
				$failed[] = $need['detail'];
			}
		}

		// Whether the request asks to remove an email or password field that is still in the form.
		$kept = false;

		if ( preg_match( '/\b(remove|delete|drop(?![\s-]*down)|without)\s+((the|my|both|user)\s+)*(\w+\s+and\s+)?(e-?mail|password)\b(?![\s-]*(confirm|strength|hint|verification|description|placeholder|label))/i', $request, $asked ) ) {
			$kept = ( false !== stripos( $asked[0], 'mail' ) && in_array( 'user_email', $types, true ) )
				|| ( false !== stripos( $asked[0], 'password' ) && in_array( 'user_pass', $types, true ) );
		}

		// Whether the text names a field that was left out.
		$mentioned = function ( $text ) use ( $left_out ) {
			foreach ( $left_out as $name ) {
				$plain = preg_replace( '/\s+(number|field)$/i', '', $name );

				if ( preg_match( '/\b' . preg_quote( $plain, '/' ) . '\b/i', $text ) ) {
					return true;
				}
			}

			return false;
		};

		if ( $kept ) {
			$preview['summary'] = __( 'WordPress needs an email and a password to register a user, so I kept them. To skip the password, ask for passwordless registration.', 'user-registration' );
		} elseif ( preg_match( '/\b([4-9]|four|five|six)[\s-]*columns?\b/i', $request ) ) {
			/* translators: %d: number of columns used. */
			$preview['summary'] = sprintf( __( 'A row holds at most 3 columns. The form uses %d.', 'user-registration' ), max( array_merge( array( 1 ), array_column( $fields, 'column' ) ) ) );
		} elseif ( $failed ) {
			/* translators: %s: addon name and why it could not be turned on. */
			$preview['summary'] = sprintf( __( 'I could not turn on an add-on. %s', 'user-registration' ), implode( ' ', $failed ) );
		} elseif ( $left_out && null !== $before ) {
			$gained = array_diff( $labels, array_map( 'strtolower', array_column( $before['fields'], 'label' ) ) );

			$claimed = preg_match( '/\badd(ed)?\b/i', $preview['summary'] ) && $mentioned( $preview['summary'] );

			if ( ! $gained && ! preg_match( '/\b(remove|delete)\b/i', $request ) && ( $claimed || $mentioned( $request ) ) ) {
				/* translators: %s: names of the fields. */
				$preview['summary'] = sprintf( __( 'I could not add %s. See the notice for why.', 'user-registration' ), implode( ', ', $left_out ) );
			}
		} elseif ( $left_out && ( $mentioned( $preview['summary'] ) || ( preg_match( '/\b(\d+)\s+fields?\b/i', $preview['summary'], $said ) && count( $fields ) !== (int) $said[1] ) ) ) {
			/* translators: 1: number of fields, 2: names of the fields left out. */
			$preview['summary'] = sprintf( __( 'Created a form with %1$d fields. Not added: %2$s.', 'user-registration' ), count( $fields ), implode( ', ', $left_out ) );
		}

		return $preview;
	}

	/**
	 * Build a page that shows the fields the way the form builder shows them.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $rows Rows of grids of field objects.
	 * @param array  $new_plans Memberships the form will create, shown in the membership field until they exist.
	 * @param string $title     Form name, shown in the header like the form builder shows it.
	 * @param bool   $plans_pending Whether the admin still has to choose the plans, so the membership field shows grey boxes.
	 * @return string Full HTML document for an iframe.
	 */
	private static function editor_document( $rows, $new_plans = array(), $title = '', $plans_pending = false ) {
		$styles = array(
			includes_url( 'css/dashicons.min.css' ),
			admin_url( 'css/common.min.css' ),
			admin_url( 'css/forms.min.css' ),
			admin_url( 'css/nav-menus.min.css' ),
			UR()->plugin_url() . '/assets/css/admin.css',
			UR()->plugin_url() . '/assets/css/metabox.css',
			UR()->plugin_url() . '/assets/css/form-modal.css',
			UR()->plugin_url() . '/assets/css/flatpickr/flatpickr.min.css',
			UR()->plugin_url() . '/assets/css/select2/select2.css',
		);

		$own = untrailingslashit( UR()->plugin_path() );

		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			$dir = WP_PLUGIN_DIR . '/' . dirname( $plugin );

			if ( 0 !== strpos( basename( $dir ), 'user-registration-' ) ) {
				continue;
			}

			foreach ( (array) glob( $dir . '/assets/css/*admin*.css' ) as $file ) {
				if ( ! preg_match( '/(-rtl|\.min)\.css$/', $file ) && ! ( $dir === $own && 'admin.css' === basename( $file ) ) ) {
					$styles[] = plugins_url( 'assets/css/' . basename( $file ), $dir . '/index.php' );
				}
			}
		}

		$index = 0;
		$html  = '';

		UR_AI_Addons::load_builder_templates();

		$show_plans = function () use ( $new_plans ) {
			return UR_AI_Memberships::as_listing( $new_plans );
		};

		if ( $new_plans ) {
			add_filter( 'user_registration_membership_field_admin_memberships', $show_plans );
		}

		foreach ( $rows as $row ) {
			$html .= '<div class="ur-single-row"><div class="ur-grid-lists">';

			foreach ( $row as $grid ) {
				$html .= '<div class="ur-grid-list-item" style="width:' . ( 1 === count( $row ) ? '100%' : ( 2 === count( $row ) ? '48%' : '31%' ) ) . ';min-height:70px;">';

				foreach ( $grid as $field ) {
					$template = '';

					if ( $plans_pending && 'membership' === $field->field_key ) {
						$html .= '<div class="ur-selected-item" data-ai-index="' . esc_attr( $index ) . '">' . self::plans_skeleton() . '</div>';
						++$index;
						continue;
					}

					try {
						$admin = UR_Admin_Menus::get_admin_field( $field );

						if ( is_array( $admin ) && isset( $admin['template'] ) ) {
							$template = isset( $admin['settings'] ) ? str_replace( $admin['settings'], '', $admin['template'] ) : $admin['template'];
						}
					} catch ( Exception $e ) {
						$template = '';
					}

					// The builder adds the required mark with a script this page does not run.
					if ( ur_string_to_bool( $field->general_setting->required ?? false ) && false === strpos( $template, '>*</span>' ) ) {
						$template = preg_replace( '#(<div class="ur-label">\s*<label[^>]*>.*?)(</label>)#s', '$1<span style="color:red">*</span>$2', $template, 1 );
					}

					$html .= '<div class="ur-selected-item" data-ai-index="' . esc_attr( $index ) . '">' . $template . '</div>';
					++$index;
				}

				$html .= '</div>';
			}

			$html .= '</div></div>';
		}

		$head = '';

		foreach ( $styles as $style ) {
			$head .= '<link rel="stylesheet" href="' . esc_url( $style ) . '">'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		}

		$script = '(function(){var sel=[];function send(m){parent.postMessage(m,"*")}function height(){var g=document.querySelector(".ur-input-grids");send({type:"ur-ai-height",height:Math.ceil(g.getBoundingClientRect().bottom+window.scrollY)+40})}'
			. 'function mark(a){sel=a||[];document.querySelectorAll(".ur-selected-item").forEach(function(e){var on=sel.indexOf(Number(e.getAttribute("data-ai-index")))>-1;e.classList.toggle("ur-ai-selected",on);var b=e.querySelector(".ur-ai-add");if(b){b.title=on?"Added to chat. Click to remove":"Add to chat";b.setAttribute("aria-label",b.title)}});height()}'
			. 'document.querySelectorAll(".ur-selected-item").forEach(function(e){if(isNaN(Number(e.getAttribute("data-ai-index")))){return}var b=document.createElement("button");b.type="button";b.className="ur-ai-add";b.title="Add to chat";b.setAttribute("aria-label","Add to chat");b.innerHTML="<svg viewBox=\"0 0 24 24\" width=\"16\" height=\"16\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M21 11.5a8.4 8.4 0 0 1-9 8.4 8.6 8.6 0 0 1-3.6-.8L3 21l1.9-5.2A8.4 8.4 0 0 1 12 3a8.5 8.5 0 0 1 9 8.5z\"/></svg>";e.appendChild(b)});'
			. 'document.addEventListener("click",function(e){var t=e.target.closest(".ur-selected-item");if(!t){return}e.preventDefault();if(!e.target.closest(".ur-ai-add")){return}var i=Number(t.getAttribute("data-ai-index"));if(isNaN(i)){return}send({type:"ur-ai-select",indexes:sel.indexOf(i)>-1?sel.filter(function(x){return x!==i}):sel.concat([i])})},true);'
			. 'window.addEventListener("message",function(e){if(e.data&&"ur-ai-mark"===e.data.type){mark(e.data.indexes)}});window.addEventListener("load",height);new ResizeObserver(height).observe(document.body);})();';

		$css = 'html{scrollbar-width:thin;scrollbar-color:#C4C4C4 transparent}html,body{background:#fff !important;margin:0;height:auto !important;overflow:visible !important}body{padding:0}.wrap,.ur-builder-wrapper,.ur-registered-from,.menu-edit,.ur-form-subcontainer{margin:0;height:auto !important;min-height:0 !important;max-height:none !important;overflow:visible !important}.ur-builder-wrapper-content{padding:0}.ur-selected-item{position:relative;border:1px solid transparent;margin-bottom:5px}.ur-selected-item:hover{border-color:#DFDFDF}.ur-selected-item.ur-ai-selected{border-color:#A9B4E0;background:#F7F8FD;border-radius:4px}.ur-ai-add{position:absolute;top:6px;right:6px;z-index:2;display:none;cursor:pointer;border:1px solid #C7CEEA;background:#fff;color:#475BB2;border-radius:4px;width:28px;height:28px;padding:0;line-height:0;align-items:center;justify-content:center}.ur-ai-add svg{pointer-events:none}.ur-ai-add:hover{background:#475BB2;color:#fff}.ur-selected-item:hover .ur-ai-add,.ur-selected-item.ur-ai-selected .ur-ai-add{display:flex}.ur-selected-item.ur-ai-selected .ur-ai-add{background:#475BB2;color:#fff}.ur-selected-item input,.ur-selected-item select,.ur-selected-item textarea,.ur-selected-item canvas,.ur-selected-item a{pointer-events:none}.ur-selected-item *{user-select:none}.ur-single-row .ur-grid-lists{display:flex;gap:4%;align-items:flex-start}.ur-selected-item .ur-action-buttons{display:none}.ur-ai-skeleton{padding:10px 0}.ur-ai-skeleton span{display:block;border-radius:4px;background:linear-gradient(90deg,#EDEDED 25%,#F7F7F7 50%,#EDEDED 75%);background-size:200% 100%;animation:ur-ai-shimmer 1.4s infinite linear}.ur-ai-skeleton .ur-ai-skeleton-label{width:40%;height:14px;margin-bottom:12px}.ur-ai-skeleton .ur-ai-skeleton-plan{height:52px;margin-bottom:10px}@keyframes ur-ai-shimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}';

		remove_filter( 'user_registration_membership_field_admin_memberships', $show_plans );

		return '<!doctype html><html><head><meta charset="utf-8">' . $head . '<style>' . $css . '</style></head><body class="wp-admin wp-core-ui user-registration-membership_page_add-new-registration"><div class="wrap user-registration__wrap ur-form-container"><div class="ur-form-subcontainer"><div class="menu-edit"><div class="ur-registered-from"><div class="ur-builder-wrapper"><div class="ur-selected-inputs"><div class="ur-builder-wrapper-content"><div class="ur-builder-header"><div class="user-registration-editable-title ur-form-name-wrapper ur-my-4"><input type="text" class="user-registration-editable-title__input ur-form-name regular-text menu-item-textbox" value="' . esc_attr( $title ) . '" readonly tabindex="-1"></div></div><div class="ur-input-grids">' . $html . '</div></div></div></div></div></div></div></div><script>' . $script . '</script></body></html>';
	}

	/**
	 * Grey placeholder boxes for the membership field, shown until the admin picks which plans the form uses.
	 *
	 * @since 5.3.5
	 *
	 * @return string
	 */
	private static function plans_skeleton() {
		return '<div class="ur-ai-skeleton" aria-hidden="true"><span class="ur-ai-skeleton-label"></span><span class="ur-ai-skeleton-plan"></span><span class="ur-ai-skeleton-plan"></span><span class="ur-ai-skeleton-plan"></span></div>';
	}

	/**
	 * Whether the AI filled a list with placeholders like "Movie 1" instead of real names.
	 *
	 * @since 5.3.5
	 *
	 * @param array $form Form from the gateway.
	 * @return bool
	 */
	public static function has_placeholder_options( $form ) {
		if ( ! isset( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return false;
		}

		foreach ( $form['fields'] as $field ) {
			if ( empty( $field['options'] ) || ! is_array( $field['options'] ) ) {
				continue;
			}

			$fake = array_filter(
				$field['options'],
				function ( $option ) {
					return is_string( $option ) && preg_match( '/^\s*(movie|film|option|item|choice|name|title|genre|answer|value|sample|example|entry|anime|show|book|song)\s*\d{1,3}\s*$/i', $option );
				}
			);

			if ( count( $field['options'] ) >= 3 && count( $fake ) * 2 >= count( $field['options'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Make a moved field land on the side the admin asked for.
	 *
	 * The AI often puts a field on the wrong side of a row. When the request names one side and exactly
	 * one field moved to another row, that field is put at the left, middle or right of the row.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $before Form before the change.
	 * @param array  $after  Form from the gateway.
	 * @param string $change What the admin asked for.
	 * @return array Form with the moved field on the asked side.
	 */
	public static function apply_side( $before, $after, $change ) {
		$text   = strtolower( $change );
		$sides  = array(
			'left'   => (bool) preg_match( '/\bleft\b/', $text ),
			'right'  => (bool) preg_match( '/\bright\b/', $text ),
			'middle' => (bool) preg_match( '/\b(middle|centre|center)\b/', $text ),
		);
		$wanted = array_keys( array_filter( $sides ) );

		if ( 1 !== count( $wanted ) || empty( $after['fields'] ) || empty( $before['fields'] ) || ! is_array( $after['fields'] ) || ! is_array( $before['fields'] ) ) {
			return $after;
		}

		$old = array();

		foreach ( $before['fields'] as $item ) {
			if ( is_array( $item ) && isset( $item['label'], $item['row'] ) ) {
				$old[ strtolower( (string) $item['label'] ) ] = (int) $item['row'];
			}
		}

		$movers = array();

		foreach ( $after['fields'] as $i => $item ) {
			$key = is_array( $item ) && isset( $item['label'] ) ? strtolower( (string) $item['label'] ) : '';

			if ( '' !== $key && ( ! isset( $old[ $key ] ) || ( isset( $item['row'] ) && $old[ $key ] !== (int) $item['row'] ) ) ) {
				$movers[] = $i;
			}
		}

		if ( 1 !== count( $movers ) || empty( $after['fields'][ $movers[0] ]['row'] ) ) {
			return $after;
		}

		$mover = $movers[0];
		$row   = (int) $after['fields'][ $mover ]['row'];
		$mates = array();

		foreach ( $after['fields'] as $i => $item ) {
			if ( $i !== $mover && is_array( $item ) && isset( $item['row'] ) && (int) $item['row'] === $row ) {
				$mates[ $i ] = isset( $item['column'] ) ? (int) $item['column'] : 1;
			}
		}

		if ( ! $mates || count( $mates ) > 2 ) {
			return $after;
		}

		asort( $mates );

		$order = array_keys( $mates );

		if ( 'left' === $wanted[0] ) {
			array_unshift( $order, $mover );
		} elseif ( 'right' === $wanted[0] || 1 === count( $order ) ) {
			$order[] = $mover;
		} else {
			array_splice( $order, 1, 0, array( $mover ) );
		}

		foreach ( $order as $position => $i ) {
			$after['fields'][ $i ]['column'] = $position + 1;
		}

		return $after;
	}

	/**
	 * Put the rows in an order the conditions can work in.
	 *
	 * A condition can only look at fields in earlier rows. The AI often numbers rows loosely, so this
	 * gathers the fields of a row condition into one row, then moves any row that has to come after
	 * the field it depends on.
	 *
	 * @since 5.3.5
	 *
	 * @param array $form Form from the gateway.
	 * @return array Form with the row numbers fixed.
	 */
	public static function tidy_layout( $form ) {
		if ( empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return $form;
		}

		$fields = array_values( array_filter( $form['fields'], 'is_array' ) );
		$conds  = isset( $form['row_conditions'] ) && is_array( $form['row_conditions'] ) ? array_values( array_filter( $form['row_conditions'], 'is_array' ) ) : array();
		$max    = 0;

		foreach ( $fields as $i => $item ) {
			$fields[ $i ]['row'] = isset( $item['row'] ) && is_numeric( $item['row'] ) && (int) $item['row'] > 0 ? (int) $item['row'] : 0;
			$max                 = max( $max, $fields[ $i ]['row'] );
		}

		foreach ( $fields as $i => $item ) {
			if ( ! $item['row'] ) {
				$fields[ $i ]['row'] = ++$max;
			}
		}

		foreach ( $fields as $i => $item ) {
			$fields[ $i ]['row'] = $item['row'] * 2;
		}

		foreach ( $conds as $k => $cond ) {
			if ( isset( $cond['row'] ) && is_numeric( $cond['row'] ) ) {
				$conds[ $k ]['row'] = (int) $cond['row'] * 2;
			}
		}

		$find = function ( $label ) use ( &$fields ) {
			foreach ( $fields as $i => $item ) {
				if ( isset( $item['label'] ) && is_string( $label ) && 0 === strcasecmp( trim( (string) $item['label'] ), trim( $label ) ) ) {
					return $i;
				}
			}

			foreach ( $fields as $i => $item ) {
				if ( isset( $item['type'] ) && is_string( $label ) && trim( $label ) === $item['type'] ) {
					return $i;
				}
			}

			return null;
		};

		foreach ( $conds as $k => $cond ) {
			if ( empty( $cond['fields'] ) || ! is_array( $cond['fields'] ) ) {
				continue;
			}

			$found = array();

			foreach ( $cond['fields'] as $label ) {
				$index = $find( $label );

				if ( null !== $index ) {
					$found[] = $index;
				}
			}

			if ( ! $found ) {
				unset( $conds[ $k ]['row'] );
				continue;
			}

			$rows = array_unique( wp_list_pluck( array_intersect_key( $fields, array_flip( $found ) ), 'row' ) );
			$home = $fields[ $found[0] ]['row'];

			if ( count( $rows ) > 1 ) {
				foreach ( $found as $n => $index ) {
					$fields[ $index ]['row']    = $home;
					$fields[ $index ]['column'] = min( 3, $n + 1 );
				}
			}

			$conds[ $k ]['row'] = $home;
		}

		foreach ( $fields as $i => $item ) {
			if ( ! isset( $item['type'] ) || 'section_title' !== $item['type'] ) {
				continue;
			}

			$shared = false;

			foreach ( $fields as $j => $other ) {
				if ( $j !== $i && $other['row'] === $item['row'] ) {
					$shared = true;
				}
			}

			if ( ! $shared ) {
				continue;
			}

			$old                    = $item['row'];
			$fields[ $i ]['row']    = $old - 1;
			$fields[ $i ]['column'] = 1;

			foreach ( $conds as $cond ) {
				if ( isset( $cond['row'], $cond['fields'] ) && $cond['row'] === $old && in_array( $item['label'], $cond['fields'], true ) ) {
					$cond['row']    = $old - 1;
					$cond['fields'] = array( $item['label'] );
					$conds[]        = $cond;
				}
			}
		}

		$order = array_unique( wp_list_pluck( $fields, 'row' ) );
		sort( $order );

		$targets = array();

		foreach ( $fields as $item ) {
			if ( ! empty( $item['condition']['rules'] ) ) {
				$targets[] = array( $item['row'], $item['condition']['rules'] );
			}
		}

		foreach ( $conds as $cond ) {
			if ( isset( $cond['row'], $cond['condition']['rules'] ) ) {
				$targets[] = array( (int) $cond['row'], $cond['condition']['rules'] );
			}
		}

		for ( $pass = 0; $pass < 10; $pass++ ) {
			$moved = false;

			foreach ( $targets as $target ) {
				foreach ( (array) $target[1] as $rule ) {
					$trigger = is_array( $rule ) && isset( $rule['field'] ) ? $find( $rule['field'] ) : null;

					if ( null === $trigger || $fields[ $trigger ]['row'] === $target[0] ) {
						continue;
					}

					$from = array_search( $target[0], $order, true );
					$to   = array_search( $fields[ $trigger ]['row'], $order, true );

					if ( false === $from || false === $to || $from > $to ) {
						continue;
					}

					array_splice( $order, $from, 1 );
					array_splice( $order, $to, 0, array( $target[0] ) );
					$moved = true;
				}
			}

			if ( ! $moved ) {
				break;
			}
		}

		$number = array_flip( $order );

		foreach ( $fields as $i => $item ) {
			$fields[ $i ]['row'] = $number[ $item['row'] ] + 1;
		}

		foreach ( $conds as $k => $cond ) {
			if ( isset( $cond['row'], $number[ $cond['row'] ] ) ) {
				$conds[ $k ]['row'] = $number[ $cond['row'] ] + 1;
			}
		}

		$form['fields']         = $fields;
		$form['row_conditions'] = $conds;

		return $form;
	}

	/**
	 * Whether the request talks about memberships, even with a spelling mistake like "memberhsip".
	 *
	 * @since 5.3.5
	 *
	 * @param string $prompt What the admin asked for.
	 * @return bool
	 */
	public static function mentions_membership( $prompt ) {
		if ( preg_match( '/\b(member|members|membership|memberships|plans?|tiers?|subscriptions?|subscribers?)\b/i', $prompt ) ) {
			return true;
		}

		$words = array( 'membership', 'memberships', 'subscription', 'subscriptions', 'subscriber', 'subscribers' );

		foreach ( preg_split( '/[^a-z]+/', strtolower( $prompt ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			if ( strlen( $word ) < 6 ) {
				continue;
			}

			foreach ( $words as $known ) {
				if ( abs( strlen( $word ) - strlen( $known ) ) <= 2 && levenshtein( $word, $known ) <= 2 ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Make sure a request about members or memberships gets the membership field.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $form   Form from the gateway.
	 * @param string $prompt What the admin asked for.
	 * @return array
	 */
	public static function ensure_membership( $form, $prompt ) {
		if ( ! function_exists( 'ur_check_module_activation' ) || ! ur_check_module_activation( 'membership' ) || ! isset( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return $form;
		}

		if ( ! self::mentions_membership( $prompt ) ) {
			$form['fields'] = array_values(
				array_filter(
					$form['fields'],
					function ( $item ) {
						return ! is_array( $item ) || ! isset( $item['type'] ) || 'membership' !== $item['type'];
					}
				)
			);

			if ( isset( $form['needs'] ) && is_array( $form['needs'] ) ) {
				$form['needs'] = array_values(
					array_filter(
						$form['needs'],
						function ( $need ) {
							return ! is_array( $need ) || ! isset( $need['type'] ) || 'membership' !== $need['type'];
						}
					)
				);
			}

			return $form;
		}

		if ( in_array( 'membership', wp_list_pluck( array_filter( $form['fields'], 'is_array' ), 'type' ), true ) ) {
			return $form;
		}

		$form['fields'][] = array(
			'type'  => 'membership',
			'label' => __( 'Membership', 'user-registration' ),
		);

		return $form;
	}

	/**
	 * Create a draft form with the fields the AI chose.
	 *
	 * @since 5.3.5
	 *
	 * @param array $data Form data from the gateway, or a preview of it.
	 * @return int|WP_Error New form ID.
	 */
	public static function create( $data ) {
		$preview = self::preview( $data );

		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$email_plan = UR_AI_Email_Tools::plan( isset( $data['email_tool'] ) ? $data['email_tool'] : array() );
		$title      = $preview['form_title'];
		$left       = array();
		$none       = false;
		$data       = array();
		$made       = array();

		if ( ! empty( $preview['new_memberships'] ) ) {
			$made = UR_AI_Memberships::create( $preview['new_memberships'] );

			if ( is_wp_error( $made ) ) {
				return $made;
			}
		}

		$auto = ! empty( $preview['form_settings']['auto_password'] );

		$rows = self::build_rows( $preview['fields'], $left, $none, $preview['row_conditions'], $data, $auto, $made ? $made['plan_ids'] : $preview['existing_ids'] );
		$ids  = wp_json_encode( array_map( 'strval', array_keys( $rows ) ) );

		$form_id = UR()->form->create( $title, 'blank' );

		if ( ! $form_id || is_wp_error( $form_id ) ) {
			self::undo_memberships( $made );

			return new WP_Error( 'ur_ai_create_failed', __( 'Something went wrong, please try again later', 'user-registration' ) );
		}

		if ( $auto ) {
			update_post_meta( $form_id, UR_AI_Settings::FORM_SETTINGS['auto_password'], '1' );
		}

		try {
			UR_Abilities_Common::save_without_html_filter(
				function () use ( $form_id, $title, $rows, $ids, $data ) {
					UR_AJAX::save_form_data(
						array(
							'form_id'      => $form_id,
							'form_name'    => $title,
							'form_data'    => $rows,
							'row_ids'      => $data ? $ids : '',
							'row_data'     => $data ? wp_slash( wp_json_encode( $data ) ) : '',
							'setting_data' => null,
							'post_status'  => 'draft',
						)
					);
				}
			);
		} catch ( Exception $e ) {
			wp_delete_post( $form_id, true );
			self::undo_memberships( $made );

			return new WP_Error( 'ur_ai_save_failed', wp_strip_all_tags( $e->getMessage() ) );
		}

		$values = UR_AI_Settings::form_values( $preview['form_settings'] );

		if ( $values ) {
			include_once UR_ABSPATH . 'includes/admin/functions-ur-admin.php';
			ur_update_form_setting_values( $form_id, $values );
		}

		if ( isset( $values[ UR_AI_Settings::FORM_SETTINGS['social_login'] ] ) ) {
			// The Social Connect addon adds this setting outside the core list, so the core save skips it.
			update_post_meta( $form_id, UR_AI_Settings::FORM_SETTINGS['social_login'], $values[ UR_AI_Settings::FORM_SETTINGS['social_login'] ] );
		}

		UR_AI_Email_Tools::save( $form_id, $email_plan, $rows );

		update_post_meta( $form_id, UR_Abilities_Forms::AI_CREATED_META, gmdate( 'c' ) );

		// Last, so existing memberships only change once the form is saved.
		if ( ! empty( $preview['membership_access'] ) ) {
			$existing = array_change_key_case( array_flip( UR_AI_Memberships::existing() ) );
			$plan_ids = array_merge( $existing, isset( $made['plan_map'] ) ? $made['plan_map'] : array() );
			$access   = UR_AI_Content_Access::resolve( $preview['membership_access'], array_keys( $plan_ids ) );
			$applied  = UR_AI_Content_Access::apply( $access['targets'], $plan_ids );

			if ( is_wp_error( $applied ) ) {
				wp_delete_post( $form_id, true );
				self::undo_memberships( $made );

				return $applied;
			}
		}

		return $form_id;
	}

	/**
	 * Whether a field comes from a Pro addon and this site has no active licence for it.
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	private static function needs_license( $type ) {
		// A license key can stay saved after Pro is turned off.
		$licensed = defined( 'UR_PRO_ACTIVE' ) && UR_PRO_ACTIVE && function_exists( 'ur_get_license_plan' ) && ur_get_license_plan();

		foreach ( UR_AI_Addons::field_types() as $types ) {
			if ( in_array( $type, $types, true ) ) {
				return ! $licensed;
			}
		}

		return false;
	}

	/**
	 * Add the line about payments at registration to an answer once, even when the AI repeated an earlier answer.
	 *
	 * @param string $summary        Answer from the AI.
	 * @param bool   $has_membership Whether the form has a membership field.
	 * @return string
	 */
	private static function with_payment_line( $summary, $has_membership ) {
		$line = UR_AI_Setup_Notes::payment_gateway_summary();

		if ( '' !== $line ) {
			$summary = trim( str_replace( $line, '', $summary ) );
		}

		return $has_membership && '' !== $summary ? trim( $summary . ' ' . $line ) : $summary;
	}

	/**
	 * Whether a need is about something other than memberships.
	 *
	 * @param array $need Need with a type.
	 * @return bool
	 */
	private static function is_not_membership_need( $need ) {
		return 'membership' !== $need['type'];
	}

	/**
	 * Delete the memberships made for a form that could not be finished.
	 *
	 * @param array $made Result of UR_AI_Memberships::create(), empty when none were made.
	 */
	private static function undo_memberships( $made ) {
		if ( ! empty( $made['plan_ids'] ) ) {
			UR_AI_Memberships::remove( $made['plan_ids'] );
		}
	}

	/**
	 * Turn the AI's field list into form builder rows, one field per row.
	 *
	 * @since 5.3.5
	 *
	 * @param array $fields   Fields from the gateway.
	 * @param array $left_out Names of fields this site cannot show. Dropped fields are added to it.
	 * @param bool  $no_logic Set to true when conditions were asked for but the site has no conditional logic.
	 * @param array $row_conditions Show or hide rules for whole rows, each with a row number and a condition.
	 * @param array $row_data Filled with the row settings that carry a condition.
	 * @param bool  $auto_password True when the form makes the password itself, so it has no password fields.
	 * @param int[] $membership_ids Memberships the membership field lists, empty to list every membership.
	 * @return array Rows of grids of fields. Empty when email or password is missing.
	 */
	private static function build_rows( $fields, &$left_out = array(), &$no_logic = false, $row_conditions = array(), &$row_data = array(), $auto_password = false, $membership_ids = array() ) {
		$list           = array();
		$taken          = array();
		$pending        = array();
		$places         = array();
		$has_membership = false;
		$required       = $auto_password ? array_diff( ur_get_required_fields(), array( 'user_pass' ) ) : ur_get_required_fields();

		foreach ( $fields as $item ) {
			if ( ! is_array( $item ) || empty( $item['type'] ) || ( $auto_password && in_array( $item['type'], array( 'user_pass', 'user_confirm_password' ), true ) ) ) {
				continue;
			}

			$type   = sanitize_key( $item['type'] );
			$labels = ur_get_registered_form_fields_with_default_labels();

			if ( 'membership' === $type && $has_membership ) {
				continue;
			}

			// Without a licence the AI is not offered the phone field, so it asks for a text or number field with that name.
			$stand_in = in_array( $type, array( 'text', 'number' ), true ) && ! empty( $item['label'] ) && is_string( $item['label'] ) && preg_match( '/\b(phone|telephone|whats ?app|contact (number|no)\b|mobile( (number|no)\b)?$)/i', trim( $item['label'] ) ) && self::needs_license( 'phone' );

			$known = ( ! $stand_in && in_array( $type, ur_get_registered_form_fields(), true ) && ! self::needs_license( $type ) ) || ( 'membership' === $type && function_exists( 'ur_check_module_activation' ) && ur_check_module_activation( 'membership' ) );
			$field = $known ? UR_Abilities_Forms::new_field( $type, $taken ) : null;

			if ( ! $field || is_wp_error( $field ) ) {
				$left_out[] = ! empty( $item['label'] ) && is_string( $item['label'] ) ? sanitize_text_field( $item['label'] ) : ( isset( $labels[ $type ] ) ? $labels[ $type ] : $type );
				continue;
			}

			$input = array();

			foreach ( array( 'label', 'placeholder', 'description' ) as $key ) {
				if ( ! empty( $item[ $key ] ) && is_string( $item[ $key ] ) ) {
					$input[ $key ] = $item[ $key ];
				}
			}

			if ( in_array( $type, array( 'select2', 'multi_select2' ), true ) && ! isset( $field->general_setting->options ) ) {
				$field->general_setting->options = array();
			}

			if ( isset( $field->general_setting->options ) && ! empty( $item['options'] ) && is_array( $item['options'] ) ) {
				$input['options'] = array_filter( $item['options'], 'is_string' );
			}

			$name = $field->general_setting->field_name;

			if ( ! in_array( $name, $required, true ) && ! empty( $item['required'] ) ) {
				$input['required'] = true;
			}

			UR_Abilities_Forms::apply_field_changes( $field, $input );

			$settings = UR_AI_Settings::clean_field( $type, isset( $item['settings'] ) ? $item['settings'] : array() );

			if ( isset( $settings['default_value'] ) && in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$chosen = array_values( array_intersect( (array) $settings['default_value'], isset( $field->general_setting->options ) ? (array) $field->general_setting->options : array() ) );

				if ( $chosen ) {
					$settings['default_value'] = 'checkbox' === $type ? $chosen : $chosen[0];
				} else {
					unset( $settings['default_value'] );
				}
			}

			UR_AI_Settings::apply_field( $field, $settings );

			if ( in_array( $name, $required, true ) ) {
				$field->general_setting->required = '1';
			}

			if ( 'membership' === $type ) {
				$has_membership = true;

				$field->general_setting->membership_listing_option     = $membership_ids ? 'selected' : 'all';
				$field->general_setting->membership_group              = '0';
				$field->general_setting->membership_active_memberships = array_map( 'strval', $membership_ids );
			}

			$taken[] = $name;
			$list[]  = $field;

			$places[ count( $list ) - 1 ] = array(
				'row'    => isset( $item['row'] ) && is_numeric( $item['row'] ) ? (int) $item['row'] : 0,
				'column' => isset( $item['column'] ) && is_numeric( $item['column'] ) ? min( 3, max( 1, (int) $item['column'] ) ) : 1,
			);

			if ( ! empty( $item['condition'] ) && is_array( $item['condition'] ) ) {
				if ( function_exists( 'URCL' ) ) {
					$pending[ count( $list ) - 1 ] = $item['condition'];
				} else {
					$no_logic = true;
				}
			}
		}

		self::apply_conditions( $list, $pending );

		if ( ! empty( array_diff( $required, $taken ) ) ) {
			return array();
		}

		$map  = array();
		$rows = self::layout( $list, $places, $map );

		if ( $row_conditions && ! function_exists( 'URCL' ) ) {
			$no_logic = true;
		} elseif ( $row_conditions ) {
			$row_data = self::row_settings( $rows, $row_conditions, $map );
		}

		return $rows;
	}

	/**
	 * Arrange fields into rows.
	 *
	 * A form with a membership field gets one row of two columns, like the default membership form:
	 * every other field stacked on the left and the membership field alone on the right. Other forms
	 * follow the row and column the AI chose, or get one field per row.
	 *
	 * @since 5.3.5
	 *
	 * @param object[] $list   Field objects in order.
	 * @param array    $places Row and column the AI chose for each position in the list.
	 * @param array    $map    Filled with the AI row number mapped to the built row index.
	 * @return array Rows of grids of fields.
	 */
	private static function layout( $list, $places = array(), &$map = array() ) {
		$membership = null;
		$others     = array();

		foreach ( $list as $position => $field ) {
			if ( 'membership' === $field->field_key ) {
				$membership = $membership ? $membership : $field;
				continue;
			}

			$others[ $position ] = $field;
		}

		if ( $membership ) {
			return array( array( array_values( $others ), array( $membership ) ) );
		}

		$buckets = array();
		$auto    = 100000;

		foreach ( $others as $position => $field ) {
			$place = isset( $places[ $position ] ) ? $places[ $position ] : array();
			$row   = ! empty( $place['row'] ) ? $place['row'] : ++$auto;
			$col   = ! empty( $place['column'] ) ? $place['column'] : 1;

			$buckets[ $row ][ $col ][] = $field;
		}

		ksort( $buckets );

		$rows = array();

		foreach ( $buckets as $number => $columns ) {
			ksort( $columns );

			$map[ $number ] = count( $rows );
			$rows[]         = array_slice( array_values( $columns ), 0, 3 );
		}

		return $rows;
	}

	/**
	 * Build the row settings for rows that show or hide depending on earlier answers.
	 *
	 * @since 5.3.5
	 *
	 * @param array $rows           Rows of grids of field objects.
	 * @param array $row_conditions Rules from the AI, each with a row number and a condition.
	 * @param array $map            AI row number to row index.
	 * @return array Row settings in the form the builder saves.
	 */
	private static function row_settings( $rows, $row_conditions, $map ) {
		$data     = array();
		$required = ur_get_required_fields();

		foreach ( $row_conditions as $item ) {
			if ( ! is_array( $item ) || empty( $item['condition'] ) || ! is_array( $item['condition'] ) || ! isset( $item['row'] ) || ! isset( $map[ (int) $item['row'] ] ) ) {
				continue;
			}

			$index  = $map[ (int) $item['row'] ];
			$inside = array();

			foreach ( $rows[ $index ] as $grid ) {
				$inside = array_merge( $inside, $grid );
			}

			if ( array_intersect( wp_list_pluck( wp_list_pluck( $inside, 'general_setting' ), 'field_name' ), $required ) ) {
				continue;
			}

			$before = array();

			foreach ( array_slice( $rows, 0, $index ) as $earlier ) {
				foreach ( $earlier as $grid ) {
					$before = array_merge( $before, $grid );
				}
			}

			$cl_map = self::cl_map_for( $item['condition'], $before );

			if ( $cl_map ) {
				$data[] = array(
					'row_id'                    => (string) $index,
					'type'                      => 'normal',
					'conditional_logic_enabled' => true,
					'cl_map'                    => $cl_map,
				);
			}
		}

		return $data;
	}

	/**
	 * Turn the AI's show or hide rules into the Conditional Logic settings of each field.
	 *
	 * Rules that point at a missing, later or unsuitable field are dropped.
	 *
	 * @since 5.3.5
	 *
	 * @param object[] $list    Field objects in order.
	 * @param array    $pending Conditions from the AI keyed by row index.
	 * @return void
	 */
	private static function apply_conditions( $list, $pending ) {
		foreach ( $pending as $index => $condition ) {
			$field = $list[ $index ];

			if ( in_array( $field->general_setting->field_name, ur_get_required_fields(), true ) ) {
				continue;
			}

			$cl_map = self::cl_map_for( $condition, array_slice( $list, 0, $index ) );

			if ( $cl_map ) {
				$field->advance_setting->enable_conditional_logic = '1';
				$field->advance_setting->cl_map                   = $cl_map;
			}
		}
	}

	/**
	 * Turn the AI's show or hide rule into the Conditional Logic map the addon saves.
	 *
	 * Rules that point at a missing or unsuitable field, or at a choice the field does not have, are dropped.
	 *
	 * @since 5.3.5
	 *
	 * @param array    $condition Action, match and rules from the AI.
	 * @param object[] $triggers  Fields the rules may point at, all earlier than the target.
	 * @return string JSON map, or an empty string when no rule is usable.
	 */
	private static function cl_map_for( $condition, $triggers ) {
		$operators = array( 'is', 'is_not', 'contains', 'empty', 'not_empty', 'greater_than', 'less_than' );
		$no_value  = array( 'empty', 'not_empty' );

		if ( empty( $condition['rules'] ) || ! is_array( $condition['rules'] ) ) {
			return '';
		}

		$groups = array();

		foreach ( $condition['rules'] as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['field'] ) || ! is_string( $rule['field'] ) || empty( $rule['operator'] ) || ! in_array( $rule['operator'], $operators, true ) ) {
				continue;
			}

			$trigger = null;

			foreach ( $triggers as $candidate ) {
				if ( 0 === strcasecmp( (string) $candidate->general_setting->label, trim( $rule['field'] ) ) ) {
					$trigger = $candidate;
				}
			}

			if ( $trigger && in_array( $trigger->field_key, self::NO_TRIGGER_TYPES, true ) ) {
				self::$bad_triggers[] = wp_strip_all_tags( (string) $trigger->general_setting->label );
				continue;
			}

			if ( ! $trigger || in_array( $trigger->general_setting->field_name, ur_get_required_fields(), true ) ) {
				continue;
			}

			$value = '';

			if ( ! in_array( $rule['operator'], $no_value, true ) ) {
				$value = isset( $rule['value'] ) && is_scalar( $rule['value'] ) ? sanitize_text_field( (string) $rule['value'] ) : '';

				if ( isset( $trigger->general_setting->options ) ) {
					$match = array_filter(
						(array) $trigger->general_setting->options,
						function ( $option ) use ( $value ) {
							return 0 === strcasecmp( $option, $value );
						}
					);
					$value = $match ? reset( $match ) : '';
				}

				if ( '' === $value ) {
					continue;
				}
			}

			$groups[] = array(
				'type'         => 'field',
				'triggerer_id' => $trigger->general_setting->field_name,
				'operator'     => $rule['operator'],
				'value'        => $value,
			);
		}

		if ( empty( $groups ) ) {
			return '';
		}

		$nested = array();

		if ( isset( $condition['match'] ) && 'any' === $condition['match'] ) {
			foreach ( $groups as $group ) {
				$nested[] = array(
					'type'       => 'group',
					'logic_gate' => '',
					'conditions' => array( $group ),
				);
			}
		} else {
			$nested[] = array(
				'type'       => 'group',
				'logic_gate' => count( $groups ) > 1 ? 'AND' : '',
				'conditions' => $groups,
			);
		}

		return wp_json_encode(
			array(
				'action'    => isset( $condition['action'] ) && 'hide' === $condition['action'] ? 'hide' : 'show',
				'logic_map' => array(
					'type'       => 'group',
					'logic_gate' => 'OR',
					'conditions' => $nested,
				),
			)
		);
	}

	/**
	 * Read a field's saved Conditional Logic back into a short form for the preview.
	 *
	 * @since 5.3.5
	 *
	 * @param object $field  Field object.
	 * @param array  $labels Field names mapped to their labels.
	 * @return array|null Action, match and rules with the trigger label, or null.
	 */
	private static function describe_condition( $field, $labels ) {
		if ( empty( $field->advance_setting->cl_map ) ) {
			return null;
		}

		$map = json_decode( $field->advance_setting->cl_map, true );

		if ( empty( $map['logic_map']['conditions'] ) ) {
			return null;
		}

		$rules  = array();
		$groups = $map['logic_map']['conditions'];

		foreach ( $groups as $group ) {
			foreach ( $group['conditions'] as $rule ) {
				$rules[] = array(
					'field'    => isset( $labels[ $rule['triggerer_id'] ] ) ? $labels[ $rule['triggerer_id'] ] : '',
					'operator' => $rule['operator'],
					'value'    => $rule['value'],
				);
			}
		}

		return array(
			'action' => $map['action'],
			'match'  => count( $groups ) > 1 ? 'any' : 'all',
			'rules'  => $rules,
		);
	}
}
