<?php
/**
 * The one place errors of AI abilities are made.
 *
 * Every error carries its code and its HTTP status together, so a caller cannot forget the status and the activity log can
 * tell a mistake of the AI (4xx) from a fault of the site (5xx).
 *
 * @package UserRegistration
 */

defined( 'ABSPATH' ) || exit;

/** Builds WP_Error objects with a code and an HTTP status. */
class UR_Abilities_Error {
	/**
	 * Make an error.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message shown to the AI.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	public static function make( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	/**
	 * The request is not valid: a missing, wrong or out of range value.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	public static function invalid( $code, $message ) {
		return self::make( $code, $message, 400 );
	}

	/**
	 * The user or the site is not allowed to do this.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	public static function forbidden( $code, $message ) {
		return self::make( $code, $message, 403 );
	}

	/**
	 * The thing asked about does not exist.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	public static function not_found( $code, $message ) {
		return self::make( $code, $message, 404 );
	}

	/**
	 * The request is fine but clashes with the current state, for example nothing would change.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	public static function conflict( $code, $message ) {
		return self::make( $code, $message, 409 );
	}

	/**
	 * The site failed to do it. A fault of the site, not a mistake of the AI.
	 *
	 * @since xx.xx.xx
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	public static function failed( $code, $message ) {
		return self::make( $code, $message, 500 );
	}
}
