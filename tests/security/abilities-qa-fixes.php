<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test file shares the bootstrap doubles.
/**
 * Regression: the newest whole-site rule decides, every listed template can be created, and create-form declares its rights.
 *
 * Reads the source, so taking one of the fixes out fails here. No live site or database is used.
 *
 * @package UserRegistration/Tests
 */

require __DIR__ . '/bootstrap.php';

$root     = dirname( __DIR__, 2 );
$frontend = file_get_contents( $root . '/modules/content-restriction/class-urcr-frontend.php' );
$registry = file_get_contents( $root . '/includes/class-ur-abilities.php' );

// Rules come newest first, so for a whole-site rule the first one that keeps the visitor out decides, as for a page.
$start = strpos( $frontend, 'function restrict_whole_site' );
$body  = substr( $frontend, $start, 6000 );
security_assert( false !== $start && 1 === substr_count( $body, 'null === $restriction_rule && ( ( true === $should_allow_access' ), 'A whole-site rule only decides when no newer rule has decided already' );
security_assert( false === strpos( $body, "} elseif ( ( true === \$should_allow_access && 'restrict' === \$access_control )" ), 'A later, older whole-site rule never replaces the newest one' );

// A template slug can be longer than 32 characters; create-form must accept every slug list-form-templates returns.
security_assert( 1 === preg_match( "/'template'\s*=>\s*array\(\s*'maxLength'\s*=>\s*100,/", $registry ), 'The template of create-form may be up to 100 characters' );
security_assert( 1 === preg_match_all( "/'maxLength'\s*=>\s*32,/", $registry ), 'Other keys such as a role keep their 32 character limit' );

// create-form reads private forms while it works, so it declares that right and the log stays quiet.
preg_match( "/'create-form'\s*=>\s*array\(/", $registry, $found, PREG_OFFSET_CAPTURE );
security_assert( ! empty( $found ), 'create-form is registered' );
$create = substr( $registry, $found[0][1], 1500 );
security_assert( 1 === preg_match( "/'caps'\s*=>\s*array\( 'read_private_user_registrations' \)/", $create ), 'create-form declares the right to read private forms' );
