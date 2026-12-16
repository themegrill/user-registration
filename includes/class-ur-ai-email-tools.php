<?php
/**
 * Connects a generated form to an email marketing addon.
 *
 * @package UserRegistration
 * @since   5.3.5
 */

defined( 'ABSPATH' ) || exit;

/**
 * UR_AI_Email_Tools Class.
 */
class UR_AI_Email_Tools {

	/**
	 * Email marketing addons the AI knows by name.
	 *
	 * Each addon keeps its connected accounts in an option and its settings of a form in a meta entry.
	 *
	 * @since 5.3.5
	 *
	 * @return array Tool slug mapped to its name, accounts option and form meta key.
	 */
	public static function tools() {
		return array(
			'brevo'          => array(
				'label'  => 'Brevo',
				'option' => 'ur_brevo_accounts',
				'meta'   => 'user_registration_brevo_integration',
			),
			'mailchimp'      => array(
				'label'  => 'Mailchimp',
				'option' => 'ur_mailchimp_accounts',
				'meta'   => 'user_registration_mailchimp_integration',
			),
			'klaviyo'        => array(
				'label'  => 'Klaviyo',
				'option' => 'ur_klaviyo_accounts',
				'meta'   => 'user_registration_klaviyo_integration',
			),
			'activecampaign' => array(
				'label'  => 'ActiveCampaign',
				'option' => 'ur_activecampaign_accounts',
				'meta'   => 'user_registration_activecampaign_integration',
			),
		);
	}

	/**
	 * Whether the addon is active, so its code can be used.
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug Tool slug.
	 * @return bool
	 */
	public static function can_connect( $slug ) {
		switch ( $slug ) {
			case 'brevo':
				return class_exists( '\WPEverest\URBrevo\Admin\Api' ) && function_exists( 'ur_brevo_fetch_map_fields_attribute' );
			case 'mailchimp':
				return function_exists( 'ur_mailchimp_get_lists' );
			case 'klaviyo':
				return defined( 'UR_KLAVIYO_PLUGIN_FILE' ) && file_exists( dirname( UR_KLAVIYO_PLUGIN_FILE ) . '/vendor/autoload.php' );
			case 'activecampaign':
				return function_exists( 'ur_activecampaign_get_lists' );
		}

		return false;
	}

	/**
	 * Whether the tool sends a confirmation email when it can (double opt-in).
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug Tool slug.
	 * @return bool
	 */
	private static function has_double_optin( $slug ) {
		return in_array( $slug, array( 'brevo', 'mailchimp' ), true );
	}

	/**
	 * Accounts of a tool the admin has connected.
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug Tool slug.
	 * @return array Accounts with a label and an API key.
	 */
	private static function accounts( $slug ) {
		$tools = self::tools();

		if ( ! isset( $tools[ $slug ] ) ) {
			return array();
		}

		$accounts = get_option( $tools[ $slug ]['option'], array() );

		return is_array( $accounts ) ? array_values( array_filter( $accounts, 'is_array' ) ) : array();
	}

	/**
	 * Lists of one account, kept for a few minutes so a request does not call the tool every time.
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug    Tool slug.
	 * @param string $api_key Account API key.
	 * @return array Lists with an id and a name.
	 */
	private static function lists( $slug, $api_key ) {
		if ( ! self::can_connect( $slug ) || '' === (string) $api_key ) {
			return array();
		}

		$key    = 'ur_ai_email_lists_' . md5( $slug . $api_key );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$lists = self::fetch_lists( $slug, trim( $api_key ) );

		if ( $lists ) {
			set_transient( $key, $lists, 10 * MINUTE_IN_SECONDS );
		}

		return $lists;
	}

	/**
	 * Ask the addon for the lists of an account.
	 *
	 * @since 5.3.5
	 *
	 * @param string $slug    Tool slug.
	 * @param string $api_key Account API key.
	 * @return array Lists with an id and a name.
	 */
	private static function fetch_lists( $slug, $api_key ) {
		$raw = array();

		switch ( $slug ) {
			case 'brevo':
				$data = ( new \WPEverest\URBrevo\Admin\Api( $api_key ) )->get_lists();
				$raw  = is_array( $data ) && ! empty( $data['lists'] ) ? $data['lists'] : array();
				break;
			case 'mailchimp':
				$found = ur_mailchimp_get_lists( $api_key );

				foreach ( is_array( $found ) ? $found : array() as $list ) {
					if ( isset( $list['list_id'], $list['list_title'] ) ) {
						$raw[] = array(
							'id'   => $list['list_id'],
							'name' => $list['list_title'],
						);
					}
				}
				break;
			case 'klaviyo':
				$raw = self::klaviyo_lists( $api_key );
				break;
			case 'activecampaign':
				$found = ur_activecampaign_get_lists( $api_key );
				$raw   = is_array( $found ) ? $found : array();
				break;
		}

		$lists = array();

		foreach ( $raw as $list ) {
			if ( isset( $list['id'], $list['name'] ) ) {
				$lists[] = array(
					'id'   => (string) $list['id'],
					'name' => sanitize_text_field( $list['name'] ),
				);
			}
		}

		return $lists;
	}

	/**
	 * Lists of a Klaviyo account, asked the way the Klaviyo addon asks.
	 *
	 * @since 5.3.5
	 *
	 * @param string $api_key Account API key.
	 * @return array Lists with an id and a name.
	 */
	private static function klaviyo_lists( $api_key ) {
		$raw = array();

		try {
			require_once dirname( UR_KLAVIYO_PLUGIN_FILE ) . '/vendor/autoload.php';

			$api  = new KlaviyoAPI( $api_key );
			$data = $api->Lists->getLists(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName

			foreach ( is_array( $data ) && ! empty( $data['data'] ) ? $data['data'] : array() as $list ) {
				if ( isset( $list['id'], $list['attributes']['name'] ) ) {
					$raw[] = array(
						'id'   => $list['id'],
						'name' => $list['attributes']['name'],
					);
				}
			}
		} catch ( \Exception $e ) {
			$raw = array();
		}

		return $raw;
	}

	/**
	 * Email templates of one Brevo account, used to send the double opt-in email.
	 *
	 * @since 5.3.5
	 *
	 * @param string $api_key Account API key.
	 * @return array Templates with an id and a name.
	 */
	private static function templates( $api_key ) {
		$data      = ( new \WPEverest\URBrevo\Admin\Api( trim( $api_key ) ) )->get_smtp_templates();
		$templates = array();

		if ( is_array( $data ) && ! empty( $data['templates'] ) && is_array( $data['templates'] ) ) {
			foreach ( $data['templates'] as $template ) {
				if ( isset( $template['id'], $template['name'] ) && ( ! isset( $template['isActive'] ) || $template['isActive'] ) ) {
					$templates[] = array(
						'id'   => (string) $template['id'],
						'name' => sanitize_text_field( $template['name'] ),
					);
				}
			}
		}

		return $templates;
	}

	/**
	 * The connected tools and their lists, in the form the gateway reads. No keys are sent.
	 *
	 * @since 5.3.5
	 *
	 * @return array Tool slug mapped to its name and accounts, each with the names of its lists.
	 */
	public static function catalog() {
		$catalog = array();

		foreach ( self::tools() as $slug => $tool ) {
			$accounts = self::accounts( $slug );

			if ( ! $accounts || ! self::can_connect( $slug ) ) {
				continue;
			}

			$entry = array(
				'label'    => $tool['label'],
				'accounts' => array(),
			);

			foreach ( $accounts as $account ) {
				$entry['accounts'][] = array(
					'name'  => isset( $account['label'] ) ? sanitize_text_field( $account['label'] ) : '',
					'lists' => wp_list_pluck( self::lists( $slug, isset( $account['api_key'] ) ? $account['api_key'] : '' ), 'name' ),
				);
			}

			$catalog[ $slug ] = $entry;
		}

		return $catalog;
	}

	/**
	 * Keep what the AI asked for as plain text, so it can go back to the gateway with the form.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $ask What the AI returned in email_tool.
	 * @return array
	 */
	public static function clean( $ask ) {
		$clean = array();

		if ( ! is_array( $ask ) || empty( $ask['tool'] ) || ! is_string( $ask['tool'] ) ) {
			return $clean;
		}

		foreach ( array( 'tool', 'account', 'list', 'opt_in', 'template' ) as $key ) {
			if ( isset( $ask[ $key ] ) && is_string( $ask[ $key ] ) ) {
				$clean[ $key ] = sanitize_text_field( $ask[ $key ] );
			}
		}

		$clean['double_optin'] = ! empty( $ask['double_optin'] );
		$clean['tags']         = self::tags( $ask );

		return $clean;
	}

	/**
	 * Tags the AI wants on the contact, as short plain names.
	 *
	 * @since 5.3.5
	 *
	 * @param array $ask What the AI returned in email_tool.
	 * @return array
	 */
	private static function tags( $ask ) {
		if ( empty( $ask['tags'] ) || ! is_array( $ask['tags'] ) ) {
			return array();
		}

		$tags = array_filter( array_map( 'sanitize_text_field', array_filter( $ask['tags'], 'is_string' ) ) );

		return array_slice( array_values( array_unique( array_map( 'trim', $tags ) ) ), 0, 5 );
	}

	/**
	 * Work out what to connect from what the AI asked for.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $ask What the AI returned in email_tool.
	 * @return array Plan with the tool, account, list and opt in, a question to put to the admin, or a note when the tool cannot be connected.
	 */
	public static function plan( $ask ) {
		$plan = array(
			'tool'     => '',
			'label'    => '',
			'question' => array(),
			'missing'  => '',
			'left_out' => '',
			'opt_in'   => '',
		);

		if ( ! is_array( $ask ) || empty( $ask['tool'] ) || ! is_string( $ask['tool'] ) ) {
			return $plan;
		}

		$tools = self::tools();
		$slug  = sanitize_key( $ask['tool'] );

		if ( ! isset( $tools[ $slug ] ) ) {
			return $plan;
		}

		$plan['label']  = $tools[ $slug ]['label'];
		$plan['opt_in'] = isset( $ask['opt_in'] ) && is_string( $ask['opt_in'] ) && '' !== trim( $ask['opt_in'] ) ? sanitize_text_field( $ask['opt_in'] ) : __( 'Subscribe to our newsletter', 'user-registration' );
		$accounts       = self::accounts( $slug );

		if ( ! $accounts || ! self::can_connect( $slug ) ) {
			$plan['missing'] = $plan['label'];

			return $plan;
		}

		$account = self::pick( $accounts, isset( $ask['account'] ) ? $ask['account'] : '', 'label' );

		if ( ! $account ) {
			$plan['question'] = self::question(
				/* translators: %s: email marketing tool name. */
				sprintf( __( 'Which %s account should this form use?', 'user-registration' ), $plan['label'] ),
				$accounts,
				'label',
				/* translators: 1: tool name, 2: account name. */
				__( 'Use the %1$s account %2$s for the email marketing connection.', 'user-registration' ),
				$plan['label']
			);

			return $plan;
		}

		$lists = self::lists( $slug, isset( $account['api_key'] ) ? $account['api_key'] : '' );
		$list  = self::pick( $lists, isset( $ask['list'] ) ? $ask['list'] : '', 'name' );

		if ( ! $lists ) {
			$plan['left_out'] = sprintf(
				/* translators: %s: email marketing tool name. */
				__( '%s connection (it has no list yet)', 'user-registration' ),
				$plan['label']
			);

			return $plan;
		}

		if ( ! $list ) {
			$plan['question'] = self::question(
				/* translators: %s: email marketing tool name. */
				sprintf( __( 'Which %s list should people be added to?', 'user-registration' ), $plan['label'] ),
				$lists,
				'name',
				/* translators: 1: tool name, 2: list name. */
				__( 'Add people to the %1$s list %2$s.', 'user-registration' ),
				$plan['label']
			);

			return $plan;
		}

		$plan['tool']    = $slug;
		$plan['account'] = $account;
		$plan['list']    = $list;
		$plan['tags']    = 'mailchimp' === $slug ? self::tags( $ask ) : array();

		if ( ! empty( $ask['double_optin'] ) && self::has_double_optin( $slug ) ) {
			if ( 'brevo' === $slug ) {
				self::plan_brevo_template( $plan, $ask, $account );
			} else {
				$plan['double_optin'] = true;
			}
		}

		return $plan;
	}

	/**
	 * Brevo sends the confirmation email from a template of the account, so one must be chosen.
	 *
	 * @since 5.3.5
	 *
	 * @param array $plan    Plan being made.
	 * @param array $ask     What the AI returned in email_tool.
	 * @param array $account Brevo account.
	 * @return void
	 */
	private static function plan_brevo_template( &$plan, $ask, $account ) {
		$templates = self::templates( isset( $account['api_key'] ) ? $account['api_key'] : '' );
		$template  = self::pick( $templates, isset( $ask['template'] ) ? $ask['template'] : '', 'name' );

		if ( ! $templates ) {
			$plan['left_out'] = __( 'Double opt-in (this Brevo account has no email template yet)', 'user-registration' );
		} elseif ( ! $template ) {
			$plan['question'] = self::question(
				__( 'Which Brevo email template should the double opt-in email use?', 'user-registration' ),
				$templates,
				'name',
				/* translators: 1: tool name, 2: template name. */
				__( 'Use the %1$s template %2$s for the double opt-in email.', 'user-registration' ),
				$plan['label']
			);
		} else {
			$plan['template']     = $template;
			$plan['double_optin'] = true;
		}
	}

	/**
	 * Preview lines that say what the form will connect to.
	 *
	 * @since 5.3.5
	 *
	 * @param array $plan Plan from plan().
	 * @return array Lines with a label and a value.
	 */
	public static function describe( $plan ) {
		if ( empty( $plan['tool'] ) ) {
			return array();
		}

		$lines = array(
			array(
				'label' => $plan['label'],
				/* translators: 1: opt in checkbox label, 2: list name. */
				'value' => sprintf( __( 'People who tick "%1$s" are added to the list %2$s', 'user-registration' ), $plan['opt_in'], $plan['list']['name'] ),
			),
		);

		if ( ! empty( $plan['double_optin'] ) ) {
			$lines[] = array(
				'label' => __( 'Double opt-in', 'user-registration' ),
				'value' => ! empty( $plan['template'] )
					/* translators: %s: email template name. */
					? sprintf( __( 'Confirmation email from the template %s', 'user-registration' ), $plan['template']['name'] )
					: __( 'People confirm by email before they are added', 'user-registration' ),
			);
		}

		if ( ! empty( $plan['tags'] ) ) {
			$lines[] = array(
				'label' => __( 'Tags', 'user-registration' ),
				'value' => implode( ', ', $plan['tags'] ),
			);
		}

		return $lines;
	}

	/**
	 * Save the connection on a form, mapping the email and name fields.
	 *
	 * The addons save their form settings from one hook that runs for all of them, and firing it would blank the
	 * settings of the other addons, so the entry is written in the shape each addon stores.
	 *
	 * @since 5.3.5
	 *
	 * @param int   $form_id Form ID.
	 * @param array $plan    Plan from plan().
	 * @param array $rows    Rows of the form, to find the opt in checkbox and the name fields.
	 * @return void
	 */
	public static function save( $form_id, $plan, $rows ) {
		if ( empty( $plan['tool'] ) ) {
			return;
		}

		$names    = array();
		$opt_in   = null;
		$wanted   = strtolower( $plan['opt_in'] );
		$existing = array();

		self::collect( $rows, $existing );

		foreach ( $existing as $field ) {
			$names[ $field->field_key ] = $field->general_setting->field_name;

			if ( 'checkbox' === $field->field_key && ! $opt_in && strtolower( wp_strip_all_tags( (string) $field->general_setting->label ) ) === $wanted ) {
				$opt_in = $field;
			}
		}

		if ( ! $opt_in ) {
			return;
		}

		$options    = (array) $opt_in->general_setting->options;
		$connection = array(
			'connection_id'            => 'connection_' . round( microtime( true ) * 1000 ),
			'name'                     => __( 'AI connection', 'user-registration' ),
			'api_key'                  => $plan['account']['api_key'],
			'list_id'                  => $plan['list']['id'],
			'enable_conditional_logic' => 'true',
			'conditional_logic_data'   => array(
				'conditional_field'    => $opt_in->general_setting->field_name,
				'conditional_operator' => 'is',
				'conditional_value'    => (string) reset( $options ),
			),
		);

		$method = 'connection_' . $plan['tool'];

		self::$method( $connection, $plan, $names );

		$tools = self::tools();

		update_post_meta( $form_id, $tools[ $plan['tool'] ]['meta'], array( $connection ) );
	}

	/**
	 * Brevo: map the contact, first and last name, and set the confirmation email.
	 *
	 * @since 5.3.5
	 *
	 * @param array $connection Entry being made.
	 * @param array $plan       Plan from plan().
	 * @param array $names      Form field names by field type.
	 * @return void
	 */
	private static function connection_brevo( &$connection, $plan, $names ) {
		$api     = new \WPEverest\URBrevo\Admin\Api( trim( $plan['account']['api_key'] ) );
		$exclude = function_exists( 'ur_brevo_exclude_attributes' ) ? ur_brevo_exclude_attributes() : array();
		$mapping = array();

		foreach ( (array) ur_brevo_fetch_map_fields_attribute( $api, $plan['list']['id'] ) as $attribute ) {
			if ( in_array( $attribute['name'], $exclude, true ) ) {
				continue;
			}

			$key                         = strtolower( $attribute['name'] );
			$mapping[ 'fields.' . $key ] = self::mapped( $key, array( 'contact' => 'user_email' ), $names );
		}

		$connection['list_fields']  = wp_json_encode( $mapping );
		$connection['double_optin'] = empty( $plan['template'] ) ? 'false' : 'true';

		if ( ! empty( $plan['template'] ) ) {
			$connection['double_optin_template_id']  = $plan['template']['id'];
			$connection['double_optin_redirect_url'] = home_url( '/' );
		}
	}

	/**
	 * Mailchimp: map the merge fields, add tags and set double opt-in.
	 *
	 * @since 5.3.5
	 *
	 * @param array $connection Entry being made.
	 * @param array $plan       Plan from plan().
	 * @param array $names      Form field names by field type.
	 * @return void
	 */
	private static function connection_mailchimp( &$connection, $plan, $names ) {
		$mapping = array( 'email_address' => isset( $names['user_email'] ) ? $names['user_email'] : '' );

		foreach ( (array) ur_mailchimp_get_lists( $plan['account']['api_key'] ) as $list ) {
			if ( isset( $list['list_id'], $list['list_fields'] ) && (string) $list['list_id'] === $plan['list']['id'] ) {
				foreach ( (array) json_decode( $list['list_fields'], true ) as $merge ) {
					if ( isset( $merge['tag'] ) && in_array( $merge['tag'], array( 'FNAME', 'LNAME' ), true ) ) {
						$mapping[ $merge['tag'] ] = self::mapped( 'FNAME' === $merge['tag'] ? 'first' : 'last', array(), $names );
					}
				}
			}
		}

		$connection['list_fields']  = wp_json_encode( $mapping );
		$connection['list_group']   = wp_json_encode( array() );
		$connection['list_tags']    = wp_json_encode( array_values( $plan['tags'] ) );
		$connection['double_optin'] = empty( $plan['double_optin'] ) ? '0' : '1';
		$connection['notes']        = '';
	}

	/**
	 * Klaviyo: map the profile properties.
	 *
	 * @since 5.3.5
	 *
	 * @param array $connection Entry being made.
	 * @param array $plan       Plan from plan().
	 * @param array $names      Form field names by field type.
	 * @return void
	 */
	private static function connection_klaviyo( &$connection, $plan, $names ) {
		$connection['list_fields'] = wp_json_encode(
			array(
				'fields.email'      => isset( $names['user_email'] ) ? $names['user_email'] : '',
				'fields.first_name' => self::mapped( 'first', array(), $names ),
				'fields.last_name'  => self::mapped( 'last', array(), $names ),
			)
		);
	}

	/**
	 * ActiveCampaign: map the contact fields and keep the account address the addon needs.
	 *
	 * @since 5.3.5
	 *
	 * @param array $connection Entry being made.
	 * @param array $plan       Plan from plan().
	 * @param array $names      Form field names by field type.
	 * @return void
	 */
	private static function connection_activecampaign( &$connection, $plan, $names ) {
		$connection['campaign_url'] = isset( $plan['account']['campaign_url'] ) ? $plan['account']['campaign_url'] : '';
		$connection['list_fields']  = wp_json_encode(
			array(
				'email'     => isset( $names['user_email'] ) ? $names['user_email'] : '',
				'firstName' => self::mapped( 'first', array(), $names ),
				'lastName'  => self::mapped( 'last', array(), $names ),
			)
		);
	}

	/**
	 * The form field that fills a tool's field: the email, or the first or last name field when the form has one.
	 *
	 * @since 5.3.5
	 *
	 * @param string $key   Name of the tool's field, lowercase, or "first" or "last".
	 * @param array  $fixed Tool field mapped to a form field type for this tool.
	 * @param array  $names Form field names by field type.
	 * @return string Form field name, or an empty string.
	 */
	private static function mapped( $key, $fixed, $names ) {
		if ( isset( $fixed[ $key ], $names[ $fixed[ $key ] ] ) ) {
			return $names[ $fixed[ $key ] ];
		}

		if ( in_array( $key, array( 'firstname', 'first' ), true ) && isset( $names['first_name'] ) ) {
			return $names['first_name'];
		}

		if ( in_array( $key, array( 'lastname', 'last' ), true ) && isset( $names['last_name'] ) ) {
			return $names['last_name'];
		}

		return '';
	}

	/**
	 * Gather every field object in the form rows.
	 *
	 * @since 5.3.5
	 *
	 * @param mixed $node   Rows, grids or a field.
	 * @param array $fields Collected fields.
	 * @return void
	 */
	private static function collect( $node, &$fields ) {
		if ( is_object( $node ) && isset( $node->field_key, $node->general_setting->field_name ) ) {
			$fields[] = $node;

			return;
		}

		if ( is_array( $node ) || is_object( $node ) ) {
			foreach ( (array) $node as $child ) {
				self::collect( $child, $fields );
			}
		}
	}

	/**
	 * Find the entry the AI named, or the only one there is.
	 *
	 * @since 5.3.5
	 *
	 * @param array  $items Entries.
	 * @param mixed  $named Name the AI gave.
	 * @param string $key   Entry key that holds the name.
	 * @return array Entry, or an empty array when none is named and there are several.
	 */
	private static function pick( $items, $named, $key ) {
		if ( is_string( $named ) && '' !== trim( $named ) ) {
			foreach ( $items as $item ) {
				if ( isset( $item[ $key ] ) && 0 === strcasecmp( trim( $item[ $key ] ), trim( $named ) ) ) {
					return $item;
				}
			}
		}

		return 1 === count( $items ) ? reset( $items ) : array();
	}

	/**
	 * A question with one answer per entry, in the shape the chat shows.
	 *
	 * @since 5.3.5
	 *
	 * @param string $text    Question.
	 * @param array  $items   Entries to choose from.
	 * @param string $key     Entry key that holds the name.
	 * @param string $message Message an answer sends, with the tool name and the entry name.
	 * @param string $label   Tool name.
	 * @return array
	 */
	private static function question( $text, $items, $key, $message, $label ) {
		$answers = array();

		foreach ( array_slice( $items, 0, 6 ) as $item ) {
			$name      = isset( $item[ $key ] ) ? $item[ $key ] : '';
			$answers[] = array(
				'label'   => $name,
				'message' => sprintf( $message, $label, $name ),
			);
		}

		return array(
			'text'    => $text,
			'answers' => $answers,
		);
	}
}
