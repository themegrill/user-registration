<?php
/**
 * Run with wp eval-file on a disposable WordPress install: AI usage counts under parallel calls and opt-out.
 *
 * Pass "count" to record 25 calls; the main run starts several of those at once.
 *
 * @package UserRegistration/Tests
 */

if ( '1' !== getenv( 'UR_SECURITY_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Disposable install required.' );
}

// Nothing leaves the site while consent is switched around.
add_filter( 'pre_http_request', '__return_true' );

$consent = 'user_registration_allow_usage_tracking';
$option  = 'user_registration_ai_usage';
$record  = function () {
	UR_Abilities_Activity::record( array( 'ability' => 'fixture-ability' ) );
};

if ( 'count' === ( $args[0] ?? '' ) ) {
	for ( $i = 0; $i < 25; $i++ ) {
		$record();
	}
	return;
}

$before_consent = get_option( $consent, null );
$before_usage   = get_option( $option, null );

try {
	update_option( $consent, 'yes' );
	delete_option( $option );

	$workers = array();
	for ( $i = 0; $i < 4; $i++ ) {
		$workers[] = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			'wp eval-file ' . escapeshellarg( __FILE__ ) . ' count --path=' . escapeshellarg( untrailingslashit( ABSPATH ) ),
			array(),
			$pipes
		);
	}
	foreach ( $workers as $worker ) {
		proc_close( $worker );
	}

	// This process remembers the option as missing.
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( $option, 'options' );
	$usage = get_option( $option );
	$total = (int) ( $usage['calls']['fixture-ability'] ?? 0 );

	if ( 100 !== $total ) {
		throw new RuntimeException( 'Expected 100 calls, got ' . (int) $total );
	}

	// Opting out deletes the counts, and a call that still remembers consent cannot write them back.
	update_option( $consent, 'no' );
	wp_cache_set( $consent, 'yes', 'options' );
	$record();
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( $option, 'options' );

	if ( false !== get_option( $option ) ) {
		throw new RuntimeException( 'Counts came back after opting out.' );
	}
} finally {
	null === $before_consent ? delete_option( $consent ) : update_option( $consent, $before_consent );
	null === $before_usage ? delete_option( $option ) : update_option( $option, $before_usage, false );
}

echo "2 assertions passed\n";
