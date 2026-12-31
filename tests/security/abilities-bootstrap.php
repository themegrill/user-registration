<?php
/**
 * Shared set-up for the abilities tests: a WP_Error like the real one, and the classes every ability depends on.
 *
 * @package UserRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	/** A WP_Error that behaves like the real one for what the abilities use. */
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public $extra = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		/** The HTTP status in the error data, or 0. */
		public function status() {
			return is_array( $this->data ) && isset( $this->data['status'] ) ? $this->data['status'] : 0;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data( $code = '' ) {
			return $this->data;
		}

		public function add_data( $data, $code = '' ) {
			$this->data = $data;
		}
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return '00000000-0000-4000-8000-000000000000';
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-error.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-guard.php';

// The ability callbacks live in one class per area. The facade UR_Abilities_Data hands each call to its area.
foreach ( array( 'common', 'forms', 'form-actions', 'members', 'plans', 'subscriptions', 'modules', 'site-settings' ) as $abilities_area ) {
	require_once dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-' . $abilities_area . '.php';
}

/**
 * The source of every ability area, for the tests that read it as text.
 *
 * @return string
 */
function abilities_data_source() {
	$source = '';

	foreach ( array( 'data', 'common', 'forms', 'members', 'plans', 'subscriptions', 'modules', 'site-settings' ) as $area ) {
		$source .= file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-ur-abilities-' . $area . '.php' );
	}

	return $source;
}

function wp_cache_delete() {}

/** The database lock that guards the AI usage counts. */
class Abilities_Test_Db {
	/** @var string */
	public $dbname = 'test';
	/** @var string */
	public $prefix = 'wp_';
	/** @var string What GET_LOCK answers. */
	public $lock = '1';

	public function prepare( $query ) {
		return $query;
	}

	public function get_var() {
		return $this->lock;
	}

	public function query() {}
}

$GLOBALS['wpdb'] = new Abilities_Test_Db(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
