<?php
/**
 * Abstract UR Log Handler Class.
 *
 * @since           1.0.5
 * @package         UserRegistration/Abstracts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * UR_Log_Handler Class.
 */
abstract class UR_Log_Handler implements UR_Log_Handler_Interface {

	/**
	 * Formats a timestamp for use in log messages.
	 *
	 * @param int $timestamp Log timestamp.
	 *
	 * @return string Formatted time for use in log entry.
	 */
	protected static function format_time( $timestamp ) {
		return date_i18n( 'c', $timestamp );
	}

	/**
	 * Builds a log entry text from level, timestamp and message.
	 *
	 * @param int    $timestamp Log timestamp.
	 * @param string $level     emergency|alert|critical|error|warning|notice|info|debug.
	 * @param string $message   Log message.
	 * @param array  $context   Additional information for log handlers.
	 *
	 * @return string Formatted log entry.
	 */
	protected static function format_entry( $timestamp, $level, $message, $context ) {
		$time_string   = self::format_time( $timestamp );
		$level_string  = strtoupper( $level );
		$entry_message = is_array( $message ) ? json_encode( $message ) : $message; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- json_encode() is left unchanged because wp_json_encode() can change the stored JSON.
		$entry         = "{$time_string} {$level_string} {$entry_message}";
		/**
		 * Filter the format log entry.
		 *
		 * @param array $entry The entry.
		 */
		return apply_filters(
			'user_registration_format_log_entry',
			$entry,
			array(
				'timestamp' => $timestamp,
				'level'     => $level,
				'message'   => $message,
				'context'   => $context,
			)
		);
	}
}
