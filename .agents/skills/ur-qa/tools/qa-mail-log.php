<?php
/**
 * Records outgoing mail beside this file instead of sending it. Disposable test sites only.
 *
 * @package UserRegistration
 */

add_filter(
	'pre_wp_mail',
	function ( $sent, $mail ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem cannot append.
		return false !== file_put_contents( __DIR__ . '/qa-mail.jsonl', wp_json_encode( $mail ) . "\n", FILE_APPEND );
	},
	10,
	2
);
