<?php
/**
 * Connect an AI assistant: the AI user, its application password, the connection steps and the health check.
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Makes the AI user and its password in one step, builds what each AI app needs, and checks the connection is ready. */
class UR_Abilities_Connect {
	/** Name of the nonce the Connect card sends with every request. */
	const NONCE = 'ur_ai_connect';

	/** Option that keeps the last AI call, so the page can show when an AI app last connected. */
	const LAST_CALL_OPTION = 'user_registration_ai_last_call';

	/** Route of the MCP Adapter's default server. */
	const ROUTE = 'mcp/mcp-adapter-default-server';

	/** Main file of the MCP Adapter plugin, inside the plugins folder. */
	const ADAPTER_FILE = 'mcp-adapter/mcp-adapter.php';

	/** The release of the MCP Adapter plugin, by the WordPress project, that is installed from here. */
	const ADAPTER_VERSION = '0.7.2';

	/** Where that release is downloaded from. A fixed version, not the newest one, so what is installed is known. */
	const ADAPTER_ZIP = 'https://github.com/WordPress/mcp-adapter/releases/download/v0.7.2/mcp-adapter.zip';

	/** The SHA-256 of that release's zip file, which GitHub also lists for it. The download is checked against it. */
	const ADAPTER_SHA256 = 'baab734f26bd347a87947d141bb0728a8594ab7f17af03d2ae2e95e31d828b5b';

	/** Hook the Connect card and its requests. */
	
	public static function init() {
		add_filter( 'user_registration_settings_advanced_ai_integration', array( __CLASS__, 'add_settings' ), 15 );
		add_filter( 'user_registration_admin_field_ur_ai_connect', array( __CLASS__, 'render' ), 10, 2 );
		add_action( 'wp_ajax_ur_ai_connect_create', array( __CLASS__, 'ajax_create' ) );
		add_action( 'wp_ajax_ur_ai_connect_check', array( __CLASS__, 'ajax_check' ) );
		add_action( 'wp_ajax_ur_ai_connect_revoke', array( __CLASS__, 'ajax_revoke' ) );
		add_action( 'wp_ajax_ur_ai_connect_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_ur_ai_connect_adapter', array( __CLASS__, 'ajax_adapter' ) );
		add_action( 'wp_ajax_ur_ai_connect_log', array( __CLASS__, 'ajax_log' ) );
	}

	/**
	 * Get the AI user, if one was made.
	 *
	 * @since 5.3.4
	 *
	 * @return WP_User|null
	 */
	
	public static function ai_user() {
		$users = get_users(
			array(
				'role'   => UR_Abilities_Role::ROLE,
				'number' => 1,
			)
		);

		return $users ? $users[0] : null;
	}

	/**
	 * Build the list of apps already connected, so a reload shows what exists instead of asking to start over.
	 *
	 * @since 5.3.4
	 *
	 * @return string Escaped markup, empty while there is no AI user.
	 */
	
	private static function connections_html() {
		$user = self::ai_user();

		if ( ! $user ) {
			return '';
		}

		$items = WP_Application_Passwords::get_user_application_passwords( $user->ID );
		// The name of the AI user opens that user's profile page, where its details and role are.
		$login = '<a class="ur-ai-conn__user" href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( $user->user_login ) . '</a>';
		$title = '<h4 class="ur-ai-conn__title">' . esc_html__( 'Generated passwords', 'user-registration' ) . '</h4>';

		if ( ! $items ) {
			/* translators: %s: login of the AI user. */
			return $title . '<p class="ur-ai-conn__empty">' . sprintf( esc_html__( 'No passwords generated yet. The AI user %s is ready.', 'user-registration' ), $login ) . '</p>';
		}

		/* translators: %s: login of the AI user. */
		$html = $title . '<p class="ur-ai-conn__lead">' . sprintf( esc_html__( 'These passwords sign in as the AI user %s.', 'user-registration' ), $login ) . '</p><ul class="ur-ai-conn">';

		foreach ( $items as $item ) {
			/* translators: 1: how long ago the password was made, 2: when it was last used. */
			$meta  = sprintf( __( 'Added %1$s ago. %2$s', 'user-registration' ), human_time_diff( (int) $item['created'], time() ), empty( $item['last_used'] ) ? __( 'Never used.', 'user-registration' ) : sprintf( /* translators: %s: how long ago. */ __( 'Last used %s ago.', 'user-registration' ), human_time_diff( (int) $item['last_used'], time() ) ) );
			$html .= '<li><span><strong>' . esc_html( $item['name'] ) . '</strong><em>' . esc_html( $meta ) . '</em></span><button type="button" class="ur-ai-link ur-ai-remove-one" data-uuid="' . esc_attr( $item['uuid'] ) . '">' . esc_html__( 'Remove', 'user-registration' ) . '</button></li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Make the AI user if there is none, and an application password for it.
	 *
	 * @since 5.3.4
	 *
	 * @param string $app_name Name of the AI app. It is the name of the application password, so it shows in the activity log.
	 * @return array|WP_Error login, password (shown once), code (the login for the connection), endpoint and snippets.
	 */
	
	public static function create_connection( $app_name ) {
		if ( ! wp_is_application_passwords_available() ) {
			return UR_Abilities_Error::make( 'ur_ai_app_passwords_off', __( 'Application passwords are turned off on this site. Your host or a security plugin may have turned them off.', 'user-registration' ), 400 );
		}

		UR_Abilities_Role::ensure_role();

		$user = self::ai_user();

		if ( ! $user ) {
			$user = self::create_user();

			if ( is_wp_error( $user ) ) {
				return $user;
			}
		}

		$app_name = substr( sanitize_text_field( $app_name ), 0, 100 );
		$created  = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => '' === $app_name ? __( 'AI assistant', 'user-registration' ) : $app_name ) );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$code     = base64_encode( $user->user_login . ':' . $created[0] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Builds the Basic login header, not hidden code.
		$endpoint = rest_url( self::ROUTE );

		return array(
			'login'    => $user->user_login,
			'password' => WP_Application_Passwords::chunk_password( $created[0] ),
			'code'     => $code,
			'endpoint' => $endpoint,
			'snippets' => self::snippets( $endpoint, $code ),
		);
	}

	/**
	 * Make the AI user. It gets a long random password nobody sees, and it cannot sign in with a password anyway.
	 *
	 * @return WP_User|WP_Error
	 */
	
	private static function create_user() {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$login = 'ur-ai-assistant';
		$count = 1;

		while ( username_exists( $login ) ) {
			++$count;
			$login = 'ur-ai-assistant-' . $count;
		}

		$id = wp_insert_user(
			array(
				'user_login'           => $login,
				'user_pass'            => wp_generate_password( 64 ),
				'user_email'           => $login . '@' . ( false !== strpos( $host, '.' ) ? $host : 'example.invalid' ),
				'display_name'         => __( 'User Registration AI', 'user-registration' ),
				'role'                 => UR_Abilities_Role::ROLE,
				'show_admin_bar_front' => 'false',
			)
		);

		return is_wp_error( $id ) ? $id : get_userdata( $id );
	}

	/**
	 * Remove every application password of the AI user, which cuts every AI app off at once.
	 *
	 * @since 5.3.4
	 *
	 * @return int How many passwords were removed.
	 */
	
	public static function revoke_connections() {
		$user  = self::ai_user();
		$count = 0;

		if ( $user ) {
			foreach ( WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $item ) {
				$count += WP_Application_Passwords::delete_application_password( $user->ID, $item['uuid'] ) ? 1 : 0;
			}
		}

		return $count;
	}

	/**
	 * Build what each AI app needs to connect.
	 *
	 * @since 5.3.4
	 *
	 * @param string $endpoint Address of the connection.
	 * @param string $code     The login, as one code.
	 * @return array claude, cursor, codex and prompt.
	 */
	
	public static function snippets( $endpoint, $code ) {
		$name = sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$name = '' === $name ? 'my-site' : $name;

		$cursor_entry = wp_json_encode(
			array(
				'url'     => $endpoint,
				'headers' => array( 'Authorization' => 'Basic ' . $code ),
			),
			JSON_UNESCAPED_SLASHES
		);

		return array(
			'desktop'     => wp_json_encode(
				array(
					'mcpServers' => array(
						$name => array(
							'command' => 'npx',
							'args'    => array( '-y', 'mcp-remote', $endpoint, '--header', 'Authorization:${UR_AI_AUTH}' ),
							'env'     => array( 'UR_AI_AUTH' => 'Basic ' . $code ),
						),
					),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			),
			'claude'      => 'claude mcp add --transport http --scope user ' . $name . ' "' . $endpoint . '" --header "Authorization: Basic ' . $code . '"',
			'cursor'      => wp_json_encode(
				array(
					'mcpServers' => array(
						$name => array(
							'url'     => $endpoint,
							'headers' => array( 'Authorization' => 'Basic ' . $code ),
						),
					),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			),
			'cursor_link' => 'cursor://anysphere.cursor-deeplink/mcp/install?name=' . rawurlencode( $name ) . '&config=' . rawurlencode( base64_encode( $cursor_entry ) ),
			'codex'       => "[mcp_servers.{$name}]\nurl = \"{$endpoint}\"\nhttp_headers = { Authorization = \"Basic {$code}\" }",
			'prompt'      => 'Add an MCP server to your own configuration. Name: ' . $name . '. Type: HTTP. URL: ' . $endpoint . '. Header: Authorization: Basic ' . $code . '. Then list my registration forms to check it works.',
		);
	}

	/**
	 * The AI apps the Connect tab offers, in tab order.
	 *
	 * @since 5.3.4
	 *
	 * @return array Key => label, snippet (key in snippets()) and intro.
	 */
	
	public static function apps() {
		return array(
			'claude' => array(
				'label'    => 'Claude',
				'intro'    => __( 'Choose Claude Code or Claude Desktop. The same password works for both.', 'user-registration' ),
				'snippets' => array(
					array(
						'key'   => 'claude',
						'label' => 'Claude Code',
						'tag'   => __( 'Terminal', 'user-registration' ),
						'hint'  => __( 'Paste this command into your terminal. It saves the connection for every folder.', 'user-registration' ),
					),
					array(
						'key'   => 'desktop',
						'label' => 'Claude Desktop',
						'tag'   => __( 'Desktop app', 'user-registration' ),
						'hint'  => __( 'Add this to claude_desktop_config.json (Settings, Developer, Edit Config), then restart Claude Desktop. It needs Node.js installed.', 'user-registration' ),
					),
				),
			),
			'codex'  => array(
				'label'    => 'Codex',
				'intro'    => __( 'Add this to ~/.codex/config.toml, then restart Codex.', 'user-registration' ),
				'snippets' => array( array( 'key' => 'codex' ) ),
			),
			'cursor' => array(
				'label'    => 'Cursor',
				'intro'    => __( 'Add this to ~/.cursor/mcp.json, or to Settings, MCP, then reload Cursor.', 'user-registration' ),
				'snippets' => array(
					array(
						'key'  => 'cursor',
						'link' => 'cursor_link',
					),
				),
			),
			'other'  => array(
				'label'    => __( 'Other', 'user-registration' ),
				'intro'    => __( 'Paste this into any AI app that can add an MCP server. It asks the app to set itself up.', 'user-registration' ),
				'snippets' => array( array( 'key' => 'prompt' ) ),
			),
		);
	}

	/**
	 * Check the site is ready for an AI app to connect.
	 *
	 * @since 5.3.4
	 *
	 * @return array Checks, each with id, label, ok and fix.
	 */
	
	public static function checks() {
		// Start the REST server before reading abilities. MCP Adapter 0.6.1 hooks its own abilities on rest_api_init; reading them first logs a notice for each.
		$routes    = rest_get_server()->get_routes();
		$user      = self::ai_user();
		$has_pass  = $user && ! empty( WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
		$abilities = function_exists( 'wp_get_abilities' ) ? array_filter(
			array_keys( wp_get_abilities() ),
			function ( $name ) {
				return 0 === strpos( $name, 'user-registration/' );
			}
		) : array();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$secure  = is_ssl() || in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		$adapter = is_plugin_active( self::ADAPTER_FILE ) && isset( $routes[ '/' . self::ROUTE ] );

		return array(
			array(
				'id'    => 'wordpress',
				'label' => __( 'WordPress 6.9 or newer', 'user-registration' ),
				'ok'    => function_exists( 'wp_register_ability' ),
				'fix'   => __( 'Update WordPress. Version 6.9 adds the Abilities API.', 'user-registration' ),
			),
			array(
				'id'    => 'adapter',
				'label' => __( 'MCP Adapter plugin is active and answering', 'user-registration' ),
				'ok'    => $adapter,
				'fix'   => __( 'Install and activate the MCP Adapter plugin.', 'user-registration' ),
				'do'    => $adapter ? '' : self::adapter_step(),
			),
			array(
				'id'    => 'secure',
				'label' => __( 'The site address is secure', 'user-registration' ),
				'ok'    => $secure,
				'fix'   => __( 'Use https. Application passwords need it on a live site.', 'user-registration' ),
			),
			array(
				'id'    => 'passwords',
				'label' => __( 'Application passwords are available', 'user-registration' ),
				'ok'    => wp_is_application_passwords_available(),
				'fix'   => __( 'Your host or a security plugin has turned application passwords off. Turn them back on.', 'user-registration' ),
			),
			array(
				'id'    => 'enabled',
				'label' => __( 'AI abilities are switched on', 'user-registration' ),
				'ok'    => ur_option_checked( 'user_registration_enable_abilities', false ),
				'fix'   => __( 'Switch on Enable AI Abilities.', 'user-registration' ),
			),
			array(
				'id'    => 'visible',
				'label' => __( 'The AI can see at least one ability', 'user-registration' ),
				'ok'    => ! empty( $abilities ),
				'fix'   => __( 'Choose at least one module in Enabled Abilities.', 'user-registration' ),
			),
			array(
				'id'    => 'user',
				'label' => __( 'A user for the AI exists, with a password', 'user-registration' ),
				'ok'    => (bool) $has_pass,
				'fix'   => __( 'Generate a password in the Connect MCP tab.', 'user-registration' ),
				// The button takes you to the Connect MCP tab, which only opens while the master switch is on.
				'do'    => $has_pass || ! ur_option_checked( 'user_registration_enable_abilities', false ) ? '' : 'connect',
			),
			array(
				'id'    => 'log',
				'label' => __( 'AI actions are recorded in the log', 'user-registration' ),
				'ok'    => ur_option_checked( 'user_registration_enable_log', false ),
				'fix'   => __( 'The AI works without it, but nothing is recorded. Switch on Enable Log to keep a record of what it reads, changes and deletes.', 'user-registration' ),
				'do'    => 'log',
				// A warning, not a failure: the site is ready either way.
				'warn'  => true,
			),
			array(
				'id'    => 'admin-password',
				'label' => __( 'AI activity is not using an administrator password', 'user-registration' ),
				'ok'    => ! self::caller_is_admin(),
				'fix'   => __( 'That password belongs to an administrator, so it can reach the whole site. Generate a password for the AI user and connect with that instead.', 'user-registration' ),
				// The call still works. The check only suggests the AI user.
				'warn'  => true,
			),
		);
	}

	/**
	 * Say what can be done about a missing MCP Adapter from this screen.
	 *
	 * @since 5.3.4
	 *
	 * @return string install, activate, or an empty string when nothing can be done here.
	 */
	
	private static function adapter_step() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return '';
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! array_key_exists( self::ADAPTER_FILE, get_plugins() ) ) {
			return current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' ) && wp_is_file_mod_allowed( 'ur_ai_install_adapter' ) ? 'install' : '';
		}

		return ! is_plugin_active( self::ADAPTER_FILE ) && current_user_can( 'activate_plugins' ) ? 'activate' : '';
	}

	/**
	 * Install the latest MCP Adapter plugin when it is missing, and activate it.
	 *
	 * @since 5.3.4
	 *
	 * @return true|WP_Error
	 */
	
	public static function install_adapter() {
		if ( 'install' === self::adapter_step() ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

			// Only a plugin that can be written without asking for FTP details is installed from here.
			if ( 'direct' !== get_filesystem_method() ) {
				return new WP_Error( 'ur_ai_adapter_filesystem', __( 'This site cannot install plugins by itself. Install the MCP Adapter plugin from the Plugins screen.', 'user-registration' ) );
			}

			$skin     = new WP_Ajax_Upgrader_Skin();
			$upgrader = new Plugin_Upgrader( $skin );

			add_filter( 'upgrader_pre_download', array( __CLASS__, 'verify_adapter_download' ), 10, 2 );

			try {
				$result = $upgrader->install( self::ADAPTER_ZIP );
			} finally {
				remove_filter( 'upgrader_pre_download', array( __CLASS__, 'verify_adapter_download' ), 10 );
			}

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $skin->get_errors()->has_errors() ) {
				return $skin->get_errors();
			}

			if ( ! $result ) {
				return new WP_Error( 'ur_ai_adapter_install', __( 'The MCP Adapter plugin could not be installed. Install it from the Plugins screen.', 'user-registration' ) );
			}

			wp_clean_plugins_cache();
		}

		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return new WP_Error( 'ur_ai_adapter_permission', __( 'You do not have permission to activate plugins.', 'user-registration' ) );
		}

		return is_plugin_active( self::ADAPTER_FILE ) ? true : self::activate_adapter();
	}

	/**
	 * Download the pinned MCP Adapter zip and check its SHA-256 before WordPress unpacks it.
	 *
	 * Hooked to upgrader_pre_download for this one install and for no other package.
	 *
	 * @since 5.3.4
	 *
	 * @param bool|string|WP_Error $reply   What the upgrader would do, false to download it itself.
	 * @param string               $package Address of the package.
	 * @return string|WP_Error|bool The downloaded and checked file, an error, or the reply of another package untouched.
	 */
	
	public static function verify_adapter_download( $reply, $package ) {
		if ( self::ADAPTER_ZIP !== $package ) {
			return $reply;
		}

		$file = download_url( $package );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		if ( ! hash_equals( self::ADAPTER_SHA256, (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );

			return new WP_Error( 'ur_ai_adapter_checksum', __( 'The MCP Adapter download did not match the expected file, so it was not installed. Install the plugin from the Plugins screen.', 'user-registration' ) );
		}

		return $file;
	}

	/**
	 * Activate the MCP Adapter plugin.
	 *
	 * @since 5.3.4
	 *
	 * @return true|WP_Error
	 */
	
	private static function activate_adapter() {
		$activated = activate_plugin( self::ADAPTER_FILE );

		return is_wp_error( $activated ) ? $activated : true;
	}

	/**
	 * Get the last time an AI app made a call.
	 *
	 * @since 5.3.4
	 *
	 * @return array|null time (Unix), app and user_id, or null when there has been none.
	 */
	
	public static function last_call() {
		$call = get_option( self::LAST_CALL_OPTION );

		return is_array( $call ) && ! empty( $call['time'] ) ? $call : null;
	}

	/**
	 * Whether the last AI call signed in with an administrator's application password.
	 *
	 * The role is read from the user, not from the rights of the current request. The AI user is lent admin rights
	 * only while an ability runs, and that must not look like an administrator password.
	 *
	 * @since 5.3.4
	 *
	 * @param array|null $call Last call, or null to read the saved one.
	 * @return bool
	 */
	
	public static function caller_is_admin( $call = null ) {
		$call = null === $call ? self::last_call() : $call;

		// A cookie or WP-CLI call by an administrator is not an AI app using their password.
		if ( empty( $call['user_id'] ) || empty( $call['by_password'] ) ) {
			return false;
		}

		$user = get_userdata( (int) $call['user_id'] );

		return $user && in_array( 'administrator', (array) $user->roles, true );
	}

	/**
	 * Questions to try once connected, for each kind of action. Reads only look. Writes and deletes change the site,
	 * so the matching ability has to be allowed under Allow changes in AI Abilities Access first.
	 *
	 * @since 5.3.4
	 *
	 * @return array Level (read, write, delete) => label and questions.
	 */
	
	public static function prompts() {
		return array(
			'read'   => array(
				'label'     => __( 'Read', 'user-registration' ),
				'questions' => array(
					__( 'Give me a quick summary of my site: how many forms, members and membership plans I have.', 'user-registration' ),
					__( 'Who registered in the last 7 days, and which form did they use?', 'user-registration' ),
					__( 'Which members are still waiting for approval?', 'user-registration' ),
					__( 'How much did my memberships earn this month compared to last month?', 'user-registration' ),
					__( 'Which membership plans do I have, and how many members are on each?', 'user-registration' ),
				),
			),
			'write'  => array(
				'label'     => __( 'Write', 'user-registration' ),
				'questions' => array(
					__( 'Create a registration form called Newsletter Signup with name and email fields.', 'user-registration' ),
					__( 'Approve the newest member who is waiting for approval.', 'user-registration' ),
					__( 'Extend the subscription of my newest member by 30 days.', 'user-registration' ),
					__( 'Resend the verification email to my latest member who has not verified yet.', 'user-registration' ),
				),
			),
			'delete' => array(
				'label'     => __( 'Delete', 'user-registration' ),
				'questions' => array(
					__( 'Delete the member with the email test@example.com.', 'user-registration' ),
					__( 'Delete the membership plan called Test Plan.', 'user-registration' ),
					__( 'Delete the cancelled subscription of the member test@example.com.', 'user-registration' ),
				),
			),
		);
	}

	/**
	 * Add the Connect part to the AI Integration card, under the master switch.
	 *
	 * @since 5.3.4
	 *
	 * @param array $settings Settings of the AI Integration section.
	 * @return array
	 */
	
	public static function add_settings( $settings ) {
		if ( ! is_array( $settings ) || empty( $settings['sections'] ) ) {
			return $settings;
		}

		// The Connect part lives inside the AI Integration card, under the master switch.
		if ( isset( $settings['sections']['ai_integration']['settings'] ) ) {
			$settings['sections']['ai_integration']['settings'][] = array(
				'type'              => 'ur_ai_connect',
				// Shown only while the master switch is on, and the page shows or hides it as the switch is flipped.
				'display_condition' => array(
					'field'    => 'user_registration_enable_abilities',
					'operator' => 'equals',
					'value'    => 'yes',
					'case'     => 'insensitive',
				),
			);
		}

		return $settings;
	}

	/**
	 * Draw the Connect card.
	 *
	 * @since 5.3.4
	 *
	 * @param string $html  Markup so far.
	 * @param array  $field The field.
	 * @return string
	 */
	
	public static function render( $html, $field = array() ) {
		self::enqueue();

		ob_start();
		?>
		<p class="ur-ai-tutorial"><button type="button" class="ur-ai-watch"><?php esc_html_e( 'Watch the tutorial', 'user-registration' ); ?></button></p>
		<style>.user-registration-options-container:not(.ur-ai-tabs-ready) .ur-ai-connect-content{display:none !important}</style>
		<div class="ur-ai-connect-content ur-ai-connect">
			<div class="ur-ai-topbar">
					<div class="ur-ai-apps ur-ai-apps--center" role="tablist">
						<?php foreach ( self::apps() as $key => $app ) : ?>
							<button type="button" role="tab" class="ur-ai-apps__tab<?php echo 'claude' === $key ? ' is-active' : ''; ?>" data-app="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $app['label'] ); ?></button>
						<?php endforeach; ?>
					</div>
				<div class="ur-ai-ready" id="ur-ai-ready">
					<?php
					$checks  = self::checks();
					$summary = self::checks_summary( $checks );
					?>
					<button type="button" class="ur-ai-ready__status <?php echo $summary['ok'] ? ( ! empty( $summary['warn'] ) ? 'is-warn' : 'is-ok' ) : 'is-bad'; ?>" id="ur-ai-ready-status" aria-haspopup="true" aria-expanded="false" aria-controls="ur-ai-ready-pop"><?php echo esc_html( $summary['text'] ); ?></button>
					<div class="ur-ai-ready__pop" id="ur-ai-ready-pop" role="dialog" aria-label="<?php esc_attr_e( 'Site checks', 'user-registration' ); ?>" hidden>
						<div class="ur-ai-ready__pophead"><strong><?php esc_html_e( 'Site checks', 'user-registration' ); ?></strong><span class="ur-ai-ready__popactions"><button type="button" class="button button-small" id="ur-ai-check"><?php esc_html_e( 'Check again', 'user-registration' ); ?></button><button type="button" class="ur-ai-ready__close" id="ur-ai-ready-close" aria-label="<?php esc_attr_e( 'Close', 'user-registration' ); ?>">&times;</button></span></div>
						<ul class="ur-ai-connect__checks" id="ur-ai-checks"><?php echo self::checks_html( $checks ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in checks_html(). ?></ul>
						<p class="ur-ai-connect__last<?php echo self::caller_is_admin() ? ' is-warn' : ''; ?>" id="ur-ai-last"><?php echo esc_html( self::last_call_text() ); ?></p>
					</div>
				</div>
			</div>

			<section class="ur-ai-connect-main">
				<div class="ur-ai-panel">
					<h5 id="ur-ai-panel-title"></h5>
					<p id="ur-ai-panel-intro"></p>
					<label class="ur-ai-consent">
						<input type="checkbox" id="ur-ai-consent" />
						<span id="ur-ai-consent-text" data-alt="<?php echo esc_attr( self::consent_text( __( 'Generate', 'user-registration' ) ) ); ?>"><?php echo wp_kses( self::consent_text( __( 'Generate', 'user-registration' ) ), array( 'strong' => array() ) ); ?></span>
					</label>
					<div class="ur-ai-panel__actions">
						<button type="button" class="button button-primary" id="ur-ai-create" data-alt="<?php esc_attr_e( 'Generate', 'user-registration' ); ?>" disabled><?php esc_html_e( 'Generate', 'user-registration' ); ?></button>
						<button type="button" class="ur-ai-link" id="ur-ai-manual-toggle" data-alt="<?php esc_attr_e( 'Back to the prompt', 'user-registration' ); ?>"><?php esc_html_e( 'Prefer manual configuration?', 'user-registration' ); ?></button>
					</div>
					<p class="description" id="ur-ai-once" hidden><?php esc_html_e( 'The password is shown once. Copy it now. The app name shows in the activity log.', 'user-registration' ); ?></p>
					<div id="ur-ai-prompts" data-empty="<?php esc_attr_e( 'Your setup prompt will appear here after you generate it.', 'user-registration' ); ?>"></div>
					<dl class="ur-ai-manual" id="ur-ai-manual" hidden>
						<dt><?php esc_html_e( 'Server address', 'user-registration' ); ?></dt>
						<dd><code id="ur-ai-m-endpoint"><?php echo esc_html( rest_url( self::ROUTE ) ); ?></code></dd>
						<dt><?php esc_html_e( 'User', 'user-registration' ); ?></dt>
						<dd><code id="ur-ai-m-user">-</code></dd>
						<dt><?php esc_html_e( 'Application password', 'user-registration' ); ?></dt>
						<dd><code id="ur-ai-m-pass">-</code> <button type="button" class="ur-ai-iconbtn" id="ur-ai-copy-pass" aria-label="<?php esc_attr_e( 'Copy', 'user-registration' ); ?>" title="<?php esc_attr_e( 'Copy', 'user-registration' ); ?>" hidden><?php echo self::copy_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?></button></dd>
						<dt><?php esc_html_e( 'How it signs in', 'user-registration' ); ?></dt>
						<dd><?php esc_html_e( 'HTTP header Authorization: Basic, with the user and the application password.', 'user-registration' ); ?></dd>
					</dl>
				</div>
			</section>

			<section class="ur-ai-active">
				<div id="ur-ai-connections"><?php echo self::connections_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in connections_html(). ?></div>
				<p class="ur-ai-connect__remove"><button type="button" class="ur-ai-link" id="ur-ai-revoke"><?php esc_html_e( 'Remove all AI passwords', 'user-registration' ); ?></button></p>
				<p class="ur-ai-connect__notice" id="ur-ai-result" role="status" hidden></p>
			</section>

			<section class="ur-ai-tryasking">
				<?php $asks = self::prompts(); ?>
				<p class="ur-ai-try"><span class="ur-ai-try__label"><?php esc_html_e( 'Try asking', 'user-registration' ); ?></span> <span class="ur-ai-try__text" id="ur-ai-ask-text"><?php echo esc_html( $asks['read']['questions'][0] ); ?></span><span class="ur-ai-try__actions"><button type="button" class="ur-ai-iconbtn" id="ur-ai-ask-next" aria-label="<?php esc_attr_e( 'Show a different question', 'user-registration' ); ?>" title="<?php esc_attr_e( 'Show a different question', 'user-registration' ); ?>"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="16 3 21 3 21 8"/><line x1="4" y1="20" x2="21" y2="3"/><polyline points="21 16 21 21 16 21"/><line x1="15" y1="15" x2="21" y2="21"/><line x1="4" y1="4" x2="9" y2="9"/></svg></button><button type="button" class="ur-ai-iconbtn" id="ur-ai-ask-copy" aria-label="<?php esc_attr_e( 'Copy', 'user-registration' ); ?>" title="<?php esc_attr_e( 'Copy', 'user-registration' ); ?>"><?php echo self::copy_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?></button></span></p>
			</section>
			<p class="ur-ai-connect__docs">
				<button type="button" class="ur-ai-watch"><?php esc_html_e( 'Watch the tutorial', 'user-registration' ); ?></button>
				<a href="<?php echo esc_url( 'https://docs.wpuserregistration.com/global-settings/ai-abilities/' ); ?>" rel="noreferrer noopener" target="_blank"><?php esc_html_e( 'Learn more', 'user-registration' ); ?></a>
			</p>
			</div>
		<?php

		return $html . ob_get_clean();
	}

	/**
	 * The icon for the download buttons: a tray with an arrow.
	 *
	 * @since 5.3.4
	 *
	 * @return string Two inline SVG elements, fixed markup with nothing from the outside in it.
	 */
	
	private static function download_icon() {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
	}

	/**
	 * The icon for the copy buttons: a copy symbol, and a check mark that shows for a moment after copying.
	 *
	 * @since 5.3.4
	 *
	 * @return string Two inline SVG elements, fixed markup with nothing from the outside in it.
	 */
	
	private static function copy_icon() {
		return '<svg class="ur-ai-iconbtn__copy" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>'
			. '<svg class="ur-ai-iconbtn__done" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
	}

	/**
	 * The words next to the agreement box. Once the AI user exists, only a new password is made.
	 *
	 * @param string $button Label of the button the sentence names.
	 * @return string
	 */
	
	private static function consent_text( $button ) {
		if ( self::ai_user() ) {
			/* translators: %s: label of the button. */
			return sprintf( __( 'I understand that clicking <strong>%s</strong> will create a new application password for the existing AI user.', 'user-registration' ), esc_html( $button ) );
		}

		/* translators: %s: label of the button. */
		return sprintf( __( 'I understand that clicking <strong>%s</strong> will create a user and an application password for this site, just for the AI.', 'user-registration' ), esc_html( $button ) );
	}

	/**
	 * Say in one line how the checks went, so the list itself can stay folded away while everything passes.
	 *
	 * @since 5.3.4
	 *
	 * @param array $checks Checks from self::checks().
	 * @return array ok (whether everything passed) and text.
	 */
	
	public static function checks_summary( $checks ) {
		$missing = array_filter(
			$checks,
			function ( $check ) {
				return empty( $check['ok'] );
			}
		);
		$warned  = count( array_filter( $missing, array( __CLASS__, 'is_warning' ) ) );
		$failed  = count( $missing ) - $warned;

		if ( 0 === $failed ) {
			return array(
				'ok'   => true,
				'warn' => $warned > 0,
				'text' => $warned > 0 ? __( 'Your site is ready, with a warning', 'user-registration' ) : __( 'Your site is ready', 'user-registration' ),
			);
		}

		return array(
			'ok'   => false,
			/* translators: %d: number of checks that did not pass. */
			'text' => sprintf( _n( '%d thing needs attention', '%d things need attention', $failed, 'user-registration' ), $failed ),
		);
	}

	/**
	 * Build the list of checks.
	 *
	 * @param array $checks Checks from self::checks().
	 * @return string
	 */
	
	private static function checks_html( $checks ) {
		$html = '';

		foreach ( $checks as $check ) {
			$state = $check['ok'] ? 'is-ok' : ( self::is_warning( $check ) ? 'is-warn' : 'is-bad' );
			$mark  = $check['ok'] ? '&#10003;' : ( 'is-warn' === $state ? '!' : '&#10005;' );
			$html .= '<li class="' . $state . '"><span class="ur-ai-connect__mark" aria-hidden="true">' . $mark . '</span><span>' . esc_html( $check['label'] ) . ( $check['ok'] ? '' : ' <em>' . esc_html( $check['fix'] ) . '</em>' . self::fix_button( $check ) ) . '</span></li>';
		}

		return $html;
	}

	/**
	 * Tell whether a check is only a warning: the site is ready even while it does not pass.
	 *
	 * @since 5.3.4
	 *
	 * @param array $check A check.
	 * @return bool
	 */
	
	private static function is_warning( $check ) {
		return ! empty( $check['warn'] );
	}

	/**
	 * Make the button that fixes a check from this screen, when it has a fix.
	 *
	 * @since 5.3.4
	 *
	 * @param array $check A check.
	 * @return string Escaped markup, empty when there is nothing to press.
	 */
	
	private static function fix_button( $check ) {
		if ( empty( $check['do'] ) ) {
			return '';
		}

		$labels = array(
			'activate' => __( 'Activate', 'user-registration' ),
			'install'  => __( 'Install and activate', 'user-registration' ),
			'connect'  => __( 'Go to Connect MCP', 'user-registration' ),
			'log'      => __( 'Turn on logging', 'user-registration' ),
		);
		$label  = $labels[ $check['do'] ] ?? '';

		return '<button type="button" class="button button-small ur-ai-fix" data-do="' . esc_attr( $check['do'] ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Say when an AI app last made a call.
	 *
	 * @return string
	 */
	
	private static function last_call_text() {
		$call = self::last_call();

		if ( ! $call ) {
			return __( 'No MCP client has connected yet.', 'user-registration' );
		}

		/* translators: 1: name of the AI app, 2: how long ago, for example 2 minutes. */
		$text = sprintf( __( 'Last AI activity: %1$s, %2$s ago.', 'user-registration' ), '' === (string) $call['app'] ? __( 'an AI app', 'user-registration' ) : $call['app'], human_time_diff( (int) $call['time'], time() ) );

		if ( self::caller_is_admin( $call ) ) {
			$text .= ' ' . __( 'This password belongs to an administrator. Use the AI user instead.', 'user-registration' );
		}

		return $text;
	}

	/** Add the script and styles of the card. */
	
	private static function enqueue() {
		$css = ''
			. ''
			. ''
			. '.ur-ai-tutorial{margin:4px 0 12px}.user-registration button.ur-ai-watch{margin:0;padding:0;border:0;border-radius:0;box-shadow:none;background:none;color:#475bb2;font-size:13px;line-height:1.5;min-height:0;cursor:pointer;text-decoration:none}.user-registration button.ur-ai-watch:hover,.user-registration button.ur-ai-watch:focus,.user-registration button.ur-ai-watch:active{color:#2d3f94;outline:0;box-shadow:none;border:0}.ur-ai-connect__docs{display:flex;gap:16px;margin:18px 0 0;font-size:13px;line-height:1.5}.ur-ai-connect__docs a{color:#475bb2;text-decoration:none}.ur-ai-connect__docs a:hover{color:#2d3f94}.ur-ai-video-pop{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;padding:24px;background:rgba(15,18,32,.72)}.ur-ai-video-pop[hidden]{display:none !important}.ur-ai-video-pop__frame{position:relative;width:min(960px,100%);aspect-ratio:16/9;background:#000}.ur-ai-video-pop__frame iframe{position:absolute;inset:0;width:100%;height:100%;border:0}.ur-ai-video-pop__close{position:absolute;top:-40px;right:0;width:32px;height:32px;border:0;border-radius:50%;background:#fff;color:#2d3559;font-size:22px;line-height:1;cursor:pointer}.ur-ai-video-pop__close:focus{outline:2px solid #475bb2;outline-offset:2px}.ur-ai-connect-main{margin:0 0 24px}.ur-ai-apps--center{margin:0 auto 22px}.ur-ai-active{margin:0 0 24px}.ur-ai-tryasking{margin:0;padding:14px 0 0;border-top:1px solid #f0f2f7;color:#646a7a;font-size:13px;line-height:1.5}.ur-ai-tryasking p{margin:0}.ur-ai-tryasking .ur-ai-try{display:flex;align-items:flex-start;gap:14px}.ur-ai-try__label{flex:none;line-height:1.6}.ur-ai-try__text{flex:1 1 auto;min-width:0;line-height:1.6}.ur-ai-try__actions{flex:none;display:flex;align-items:center;gap:10px;margin-left:auto;min-width:58px;justify-content:flex-end;line-height:1.6}.ur-ai-try__label{margin-right:6px;font-weight:600;color:#8a90a2}.ur-ai-try__text::before{content:"\201C"}.ur-ai-try__text::after{content:"\201D"}.ur-ai-iconbtn{margin:0;padding:2px 4px;border:0;border-radius:4px;background:none;color:#475bb2;cursor:pointer;line-height:1}.ur-ai-iconbtn:hover{background:#eef1fb}.ur-ai-iconbtn svg{display:block;width:15px;height:15px}.ur-ai-iconbtn__done{display:none !important}.ur-ai-iconbtn.is-copied .ur-ai-iconbtn__copy{display:none !important}.ur-ai-iconbtn.is-copied .ur-ai-iconbtn__done{display:block !important}.ur-ai-iconbtn.is-copied{color:#2e7d32}.ur-ai-manual dd .ur-ai-iconbtn{vertical-align:middle;margin-left:6px}.ur-ai-iconbtn:focus{outline:0;box-shadow:0 0 0 2px #cfd6f3}.ur-ai-tryasking .ur-ai-link{font-size:12px}.ur-ai-connect .ur-ai-conn__title{margin:0 0 6px;font-size:15px;font-weight:600;color:#2d3559}'
			. '.ur-ai-topbar{position:relative;display:flex;align-items:center;justify-content:center;margin:0 0 22px}.ur-ai-topbar .ur-ai-apps--center{margin:0}.ur-ai-ready{position:absolute;top:50%;right:0;transform:translateY(-50%);z-index:5}.ur-ai-ready__status{display:inline-flex;align-items:center;margin:0;padding:6px 14px;border:1px solid #e1e4ed;border-radius:999px;background:#fff;font-size:13px;font-weight:600;cursor:pointer;line-height:1.4}.ur-ai-ready__status:hover{border-color:#c5cbe0}.ur-ai-ready__status.is-ok{color:#2e7d32}.ur-ai-ready__status.is-ok::before{content:"\2713";margin-right:8px}.ur-ai-ready__status.is-bad{color:#c62828;border-color:#f1c4c4;background:#fff8f8}.ur-ai-ready__status.is-bad::before{content:"\2715";margin-right:8px}.ur-ai-ready__status.is-loading{color:#646a7a}.ur-ai-ready__status.is-loading::before{content:"";display:inline-block;width:12px;height:12px;margin-right:8px;border:2px solid #e1e4ed;border-top-color:#475bb2;border-radius:50%;animation:urAiSpin .7s linear infinite}'
			. '.ur-ai-ready__pop{position:absolute;top:calc(100% + 8px);right:0;width:340px;max-width:80vw;padding:14px 16px;border:1px solid #e1e4ed;border-radius:8px;background:#fff;box-shadow:0 8px 28px rgba(45,53,89,.16)}.ur-ai-ready__pop[hidden]{display:none}.ur-ai-ready__pophead{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 8px;padding:0 0 10px;border-bottom:1px solid #f0f2f7;color:#2d3559}.ur-ai-ready__popactions{display:flex;align-items:center;gap:8px}.ur-ai-ready__close{margin:0;padding:0 2px;border:0;background:transparent;color:#646a7a;font-size:20px;line-height:1;cursor:pointer}.ur-ai-ready__close:hover,.ur-ai-ready__close:focus{color:#2d3559;outline:0}.ur-ai-ready__pop .ur-ai-connect__checks li{padding:4px 0;font-size:13px}@media (max-width:760px){.ur-ai-topbar{flex-direction:column;gap:12px}.ur-ai-ready{position:static;transform:none}.ur-ai-ready__pop{left:50%;right:auto;transform:translateX(-50%)}}'
			. ''
			. '.ur-ai-connect h4{display:flex;align-items:center;gap:10px;margin:24px 0 10px;font-size:15px;font-weight:600;color:#2d3559}'
			. ''
			. '.ur-ai-connect__label{display:block;margin-bottom:4px;font-weight:500}.ur-ai-connect input[type=text]{width:100%;margin:0;box-sizing:border-box}'
			. '.ur-ai-connect__checks{margin:0;padding:0;list-style:none}'
			. '.ur-ai-connect__checks li{display:flex;gap:10px;align-items:baseline;padding:3px 0}.ur-ai-connect__checks .is-ok .ur-ai-connect__mark{color:#4cc741;font-weight:700}.ur-ai-connect__checks .is-bad .ur-ai-connect__mark{color:#ff4f55;font-weight:700}'
			. '.ur-ai-connect__checks .is-warn .ur-ai-connect__mark{color:#dba617;font-weight:700}.ur-ai-ready__status.is-warn{color:#8a6100;border-color:#f0dca0;background:#fffaf0}.ur-ai-ready__status.is-warn::before{content:"!";margin-right:8px;font-weight:700}'
			. '.ur-ai-connect__checks .ur-ai-fix{margin:6px 0 0;display:table}.ur-ai-connect__checks em{display:block;font-style:normal;color:#646a7a;font-size:12px}.ur-ai-connect__last{margin:8px 0 0;color:#646a7a;font-size:12px}.ur-ai-connect__last.is-warn{color:#8a6100}'
			. '.ur-ai-connect h4 .ur-ai-connect__recheck{margin:0 0 0 auto;font-weight:400}'
			. '.ur-ai-busy{pointer-events:none}.ur-ai-busy::before{content:"";display:inline-block;width:12px;height:12px;margin-right:8px;border:2px solid currentColor;border-top-color:transparent;border-radius:50%;animation:urAiSpin .7s linear infinite;vertical-align:-2px;box-sizing:border-box}.ur-ai-conn li.is-removing{opacity:.55;pointer-events:none}'
			. '@keyframes urAiSpin{to{transform:rotate(360deg)}}.ur-ai-connect__checks .is-loading .ur-ai-connect__mark{position:relative;color:transparent;width:12px;height:12px;flex:none}'
			. '.ur-ai-connect__checks .is-loading .ur-ai-connect__mark::after{content:"";position:absolute;inset:0;border:2px solid #e1e4ed;border-top-color:#475bb2;border-radius:50%;animation:urAiSpin .7s linear infinite}.ur-ai-connect__checks .is-loading em{display:none}'
			. '.ur-ai-conn{margin:0 0 8px;padding:0;list-style:none;border:1px solid #e1e4ed;border-radius:4px}.ur-ai-conn li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 14px;border-bottom:1px solid #f0f2f7}.ur-ai-conn li:last-child{border-bottom:0}'
			. '.ur-ai-conn em{display:block;font-style:normal;font-size:12px;color:#646a7a}.ur-ai-conn__user{color:#475bb2;font-weight:600;text-decoration:none}.ur-ai-conn__user:hover,.ur-ai-conn__user:focus{color:#2d3f94;text-decoration:none}.ur-ai-conn__lead,.ur-ai-conn__empty{margin:0 0 8px;color:#2d3559}.ur-ai-conn__empty{margin-bottom:8px;color:#646a7a}'
			. '.ur-ai-apps{display:flex;gap:4px;flex-wrap:wrap;padding:4px;border:1px solid #e1e4ed;border-radius:999px;width:fit-content;max-width:100%}'
			. '.ur-ai-apps__tab{border:0;background:none;padding:6px 14px;border-radius:999px;color:#646a7a;font-size:13px;cursor:pointer}.ur-ai-apps__tab:hover{color:#2d3559}.ur-ai-apps__tab.is-active{background:#eef1fb;color:#475bb2;font-weight:600}'
			. '.ur-ai-panel{margin-top:6px}.ur-ai-panel h5{margin:0 0 4px;font-size:18px;line-height:1.3;font-weight:600;color:#2d3559}.ur-ai-panel p{margin:0 0 12px}.ur-ai-panel #ur-ai-panel-intro{margin-bottom:20px;color:#646a7a}'
			. '.ur-ai-consent{display:flex;gap:10px;align-items:flex-start;margin:0 0 12px;font-size:13px;line-height:1.5;color:#646a7a}.ur-ai-consent strong{font-weight:600;color:#2d3559}.ur-ai-consent input{margin:3px 0 0;flex:none}'
			. '.ur-ai-panel__actions{display:flex;align-items:center;gap:20px;margin-bottom:28px;padding-bottom:28px;border-bottom:1px solid #e1e4ed}.ur-ai-panel__actions .button{height:38px;line-height:36px;padding:0 22px;margin:0;font-size:14px}'
			. '.ur-ai-link{border:0;background:none;padding:0;color:#475bb2;text-decoration:none;cursor:pointer;font-size:13px}.ur-ai-link:hover{color:#2d3f94}.ur-ai-connect__remove{margin:18px 0 0}.ur-ai-connect__notice{margin:8px 0 0;color:#646a7a}'
			. '.ur-ai-prompt{position:relative}.ur-ai-cursor-add,.ur-ai-cursor-add:visited{display:inline-block;margin:0 0 12px;padding:10px 22px;border:1px solid #475bb2;border-radius:4px;background:#475bb2;color:#fff;font-size:14px;font-weight:600;line-height:1.3;text-decoration:none;box-shadow:0 2px 6px rgba(71,91,178,.35)}.ur-ai-cursor-add:hover,.ur-ai-cursor-add:focus{background:#2d3f94;border-color:#2d3f94;color:#fff}.ur-ai-prompt .ur-ai-iconbtn.ur-ai-download-prompt{right:52px}#ur-ai-prompts[hidden]{display:none}.ur-ai-prompt{margin-bottom:14px}.ur-ai-panel .ur-ai-prompt p.ur-ai-prompt__label{display:flex;align-items:center;gap:8px;margin:0 0 2px;font-size:15px;font-weight:600;color:#2d3559}.ur-ai-prompt__tag{padding:1px 8px;border-radius:999px;background:#eef1fb;color:#475bb2;font-size:11px;font-weight:500}.ur-ai-prompt--titled + .ur-ai-prompt--titled{margin-top:20px;padding-top:20px;border-top:1px solid #e1e4ed}.ur-ai-panel .ur-ai-prompt p.ur-ai-prompt__hint{margin:0 0 10px;font-size:13px;color:#646a7a}.ur-ai-prompt pre{margin:0;min-height:52px;max-height:220px;overflow:auto;padding:14px 98px 14px 14px;border:1px solid #e1e4ed;border-radius:4px;background:#f8f9fb;white-space:pre-wrap;word-break:break-all;font-size:12px;color:#2d3559}'
			. '.ur-ai-prompt pre:empty{min-height:80px}.ur-ai-prompt pre:empty:before{content:attr(data-empty);color:#8a90a2}.ur-ai-panel #ur-ai-once{margin:0 0 20px;padding:10px 14px;border-radius:6px;background:#fff6e0;color:#6b4a00;font-size:13px}.ur-ai-panel #ur-ai-once[hidden]{display:none}.ur-ai-prompt .ur-ai-iconbtn{position:absolute;right:10px;top:10px;bottom:auto;padding:7px;border:1px solid #d9def2;background:#fff}.ur-ai-prompt .ur-ai-iconbtn:hover{background:#eef1fb}.ur-ai-prompt__code{position:relative}'
			. '.ur-ai-manual{margin:12px 0 0;padding:12px 14px;border:1px solid #e1e4ed;border-radius:4px}.ur-ai-manual dt{margin-top:8px;font-weight:600}.ur-ai-manual dt:first-child{margin-top:0}.ur-ai-manual dd{margin:2px 0 0;word-break:break-all}'
			. ''
			. ''
			. '';

		wp_register_style( 'user-registration-ai-connect', false, array(), UR_VERSION );
		wp_enqueue_style( 'user-registration-ai-connect' );
		wp_add_inline_style( 'user-registration-ai-connect', $css );
		wp_enqueue_script( 'user-registration-ai-connect', UR()->plugin_url() . '/assets/js/admin/ai-connect.js', array( 'jquery' ), UR_VERSION, true );
		wp_localize_script(
			'user-registration-ai-connect',
			'urAiConnect',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE ),
				'apps'         => self::apps(),
				'asks'         => self::prompts(),
				'copyIcon'     => self::copy_icon(),
				'downloadIcon' => self::download_icon(),
				'i18n'         => array(
					'copied'          => __( 'Copied', 'user-registration' ),
					'copy'            => __( 'Copy', 'user-registration' ),
					'download'        => __( 'Download as a text file', 'user-registration' ),
					'addToCursor'     => __( 'Add to Cursor', 'user-registration' ),
					'failed'          => __( 'Something went wrong. Try again.', 'user-registration' ),
					/* translators: %s: version of the MCP Adapter plugin. */
					'confirmInstall'  => sprintf( __( 'Install the MCP Adapter plugin, version %s, and activate it? It is made by the WordPress project and is downloaded from github.com/WordPress/mcp-adapter to your site.', 'user-registration' ), self::ADAPTER_VERSION ),
					'confirmActivate' => __( 'Activate the MCP Adapter plugin?', 'user-registration' ),
					'readyWarn'       => __( 'Your site is ready, with a warning', 'user-registration' ),
					'confirmLog'      => __( 'Switch on Enable Log? Plugin logs are then written, including the AI actions.', 'user-registration' ),
					/* translators: %s: name of the AI app. */
					'title'           => __( 'Connect %s through MCP', 'user-registration' ),
					'confirm'         => __( 'Remove every AI password? Apps already connected stop working until you make a new one.', 'user-registration' ),
					'confirmOne'      => __( 'Remove this password? The app using it stops working until you make a new one.', 'user-registration' ),
					'ready'           => __( 'Your site is ready', 'user-registration' ),
					'tutorial'        => __( 'Connect MCP tutorial', 'user-registration' ),
					'close'           => __( 'Close', 'user-registration' ),
					/* translators: %d: number of checks that did not pass. */
					'attention1'      => __( '1 thing needs attention', 'user-registration' ),
					/* translators: %d: number of checks that did not pass. */
					'attentionN'      => __( '%d things need attention', 'user-registration' ),
					'checking'        => __( 'Checking...', 'user-registration' ),
					'removed'         => __( 'Removed.', 'user-registration' ),
				),
			)
		);
	}

	/**
	 * Check a request from the card: the nonce and the rights to manage the site.
	 *
	 * @param bool $create Whether the request makes a user.
	 */
	
	private static function guard( $create = false ) {
		check_ajax_referer( self::NONCE, 'security' );

		if ( ! current_user_can( 'manage_options' ) || ( $create && ! current_user_can( 'create_users' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'user-registration' ) ), 403 );
		}
	}

	/** Make the AI user and password, and answer with what the AI app needs. */
	
	public static function ajax_create() {
		self::guard( true );

		$app    = isset( $_POST['app'] ) ? sanitize_text_field( wp_unslash( $_POST['app'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in self::guard().
		$result = self::create_connection( $app );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success(
			$result + array(
				'checks'      => self::checks_html( self::checks() ),
				'connections' => self::connections_html(),
				'consent'     => array(
					'prompt'   => self::consent_text( __( 'Generate', 'user-registration' ) ),
					'password' => self::consent_text( __( 'Generate', 'user-registration' ) ),
				),
			)
		);
	}

	/** Run the checks again. */
	
	public static function ajax_check() {
		self::guard();

		wp_send_json_success(
			array(
				'checks' => self::checks_html( self::checks() ),
				'last'   => self::last_call_text(),
				'admin'  => self::caller_is_admin(),
			)
		);
	}

	/** Install and activate the MCP Adapter plugin, and say it is done. */
	
	public static function ajax_adapter() {
		self::guard();

		$result = self::install_adapter();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $result->get_error_message() ) ), 400 );
		}

		wp_send_json_success( array( 'message' => __( 'The MCP Adapter plugin is installed and active.', 'user-registration' ) ) );
	}

	/** Switch on the general Enable Log setting, so the AI log is written, and run the checks again. */
	
	public static function ajax_log() {
		self::guard();

		update_option( 'user_registration_enable_log', 'yes' );

		wp_send_json_success(
			array(
				'checks' => self::checks_html( self::checks() ),
				'last'   => self::last_call_text(),
				'admin'  => self::caller_is_admin(),
			)
		);
	}

	/** Remove every AI password. */
	
	public static function ajax_revoke() {
		self::guard();

		wp_send_json_success(
			array(
				'removed'     => self::revoke_connections(),
				'checks'      => self::checks_html( self::checks() ),
				'connections' => self::connections_html(),
			)
		);
	}

	/** Remove the password of one AI app, and only of the AI user. */
	
	public static function ajax_remove() {
		self::guard();

		$uuid = isset( $_POST['uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in self::guard().
		$user = self::ai_user();

		if ( ! $user || '' === $uuid || ! WP_Application_Passwords::delete_application_password( $user->ID, $uuid ) ) {
			wp_send_json_error( array( 'message' => __( 'That connection was not found.', 'user-registration' ) ), 404 );
		}

		wp_send_json_success(
			array(
				'checks'      => self::checks_html( self::checks() ),
				'connections' => self::connections_html(),
			)
		);
	}
}
