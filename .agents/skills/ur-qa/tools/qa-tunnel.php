<?php
/**
 * Makes the QA site answer on its tunnel address while qa-tunnel.txt exists, and notes the PayPal subscriptions the
 * site creates so that they can be cancelled later. QA site only.
 *
 * @package UserRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

add_filter(
	'http_response',
	static function ( $response, $args, $url ) {
		if ( 'POST' === $args['method'] && preg_match( '#sandbox\.paypal\.com/v1/billing/subscriptions/?$#', $url ) ) {
			$created = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $created['id'] ) ) {
				// One option each, so requests running together cannot overwrite each other's ID.
				add_option( 'ur_qa_created_' . md5( $created['id'] ), $created['id'], '', false );
			}
		}
		return $response;
	},
	10,
	3
);

$qa_tunnel_file = __DIR__ . '/qa-tunnel.txt';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
$qa_tunnel = file_exists( $qa_tunnel_file ) ? trim( file_get_contents( $qa_tunnel_file ) ) : '';

if ( preg_match( '#^https://[a-z0-9-]+\.trycloudflare\.com$#', $qa_tunnel ) ) {
	$qa_tunnel_address = static function () use ( $qa_tunnel ) {
		return is_multisite() ? untrailingslashit( $qa_tunnel . get_site()->path ) : $qa_tunnel;
	};
	add_filter( 'pre_option_home', $qa_tunnel_address );
	add_filter( 'pre_option_siteurl', $qa_tunnel_address );

	// WordPress sets WP_CONTENT_URL before this file loads, so asset addresses need changing separately.
	$qa_tunnel_host  = wp_parse_url( WP_CONTENT_URL, PHP_URL_HOST );
	$qa_tunnel_port  = wp_parse_url( WP_CONTENT_URL, PHP_URL_PORT );
	$qa_tunnel_own   = '#^https?://' . preg_quote( $qa_tunnel_host . ( $qa_tunnel_port ? ':' . $qa_tunnel_port : '' ), '#' ) . '(?=/|$)#';
	$qa_tunnel_asset = static function ( $url ) use ( $qa_tunnel, $qa_tunnel_own ) {
		return preg_replace( $qa_tunnel_own, $qa_tunnel, $url );
	};
	foreach ( array( 'plugins_url', 'content_url', 'theme_root_uri' ) as $qa_tunnel_filter ) {
		add_filter( $qa_tunnel_filter, $qa_tunnel_asset );
	}
	add_filter(
		'upload_dir',
		static function ( $dirs ) use ( $qa_tunnel_asset ) {
			$dirs['url']     = $qa_tunnel_asset( $dirs['url'] );
			$dirs['baseurl'] = $qa_tunnel_asset( $dirs['baseurl'] );
			return $dirs;
		}
	);
	if ( isset( $_SERVER['HTTP_CF_RAY'] ) ) {
		$_SERVER['HTTPS']     = 'on';
		$_SERVER['HTTP_HOST'] = substr( $qa_tunnel, strlen( 'https://' ) );
	}
}
