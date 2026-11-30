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
