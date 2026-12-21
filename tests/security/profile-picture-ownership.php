<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this fixture.
/**
 * Isolated regression: deleting a user must never remove a profile picture file the user does not own.
 *
 * Runs the real ownership helper and both delete functions; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions, WordPress.DB.SlowDBQuery, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing

require __DIR__ . '/bootstrap.php';

$base = sys_get_temp_dir() . '/ur-pic-owner-' . getmypid();
mkdir( $base . '/profile-pictures', 0777, true );
define( 'UR_UPLOAD_PATH', $base . '/' );

const OWNER   = 5;
const ADMIN   = 1;
const SOMEONE = 9;

/** Fixture map of id to array( author, file ). */
$GLOBALS['attachments'] = array(
	10 => array( OWNER, $base . '/profile-pictures/own.png' ),
	11 => array( ADMIN, $base . '/admin-media.png' ),
	12 => array( 0, $base . '/profile-pictures/registration.png' ),
	13 => array( 0, $base . '/profile-pictures/shared.png' ),
	14 => array( 0, $base . '/library-no-author.png' ),
);
foreach ( $GLOBALS['attachments'] as $row ) {
	file_put_contents( $row[1], 'x' );
}
$GLOBALS['usermeta'] = array(
	OWNER   => array( 'user_registration_profile_pic_url' => 10 ),
	SOMEONE => array( 'user_registration_profile_pic_url' => 13 ),
);

function get_post_type( $id ) {
	return isset( $GLOBALS['attachments'][ $id ] ) ? 'attachment' : false; }
function get_post_field( $field, $id ) {
	return $GLOBALS['attachments'][ $id ][0]; }
function get_attached_file( $id ) {
	return isset( $GLOBALS['attachments'][ $id ] ) ? $GLOBALS['attachments'][ $id ][1] : false; }
function wp_normalize_path( $p ) {
	return str_replace( '\\', '/', $p ); }
function trailingslashit( $p ) {
	return rtrim( $p, '/\\' ) . '/'; }
function get_user_meta( $user_id, $key, $single = false ) {
	return isset( $GLOBALS['usermeta'][ $user_id ][ $key ] ) ? $GLOBALS['usermeta'][ $user_id ][ $key ] : ''; }
function get_users( $args ) {
	$found = array();
	foreach ( $GLOBALS['usermeta'] as $uid => $meta ) {
		if ( ! in_array( $uid, $args['exclude'], true ) && isset( $meta[ $args['meta_key'] ] ) && (int) $meta[ $args['meta_key'] ] === (int) $args['meta_value'] ) {
			$found[] = $uid;
		}
	}
	return $found; }
function get_post_meta( $id, $key ) {
	return isset( $GLOBALS['attachments'][ $id ] ) ? array( array( 'file' => basename( $GLOBALS['attachments'][ $id ][1] ) ) ) : array(); }
function wp_upload_dir() {
	return array( 'basedir' => dirname( UR_UPLOAD_PATH . 'x' ) ); }
function delete_post_meta( $id, $key ) {
	return true; }
function apply_filters( $hook, $value ) {
	return $value; }
function ur_get_user_table_fields() {
	return array(); }
function ur_get_fields_without_prefix() {
	return array(); }
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['saved_meta'][ $key ] = $value; }
function ur_get_current_language() {
	return 'en'; }
function ur_get_ip_address() {
	return '127.0.0.1'; }
function ur_get_user_login_option() {
	return 'default'; }
function wp_delete_attachment( $id, $force ) {
	$GLOBALS['deleted_attachments'][] = $id; }

eval( security_function( 'includes/functions-ur-core.php', 'ur_user_owns_profile_picture' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_delete_user_files_on_user_delete' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_unlink_user_profile_pictures' ) );

/** Point a user at an attachment, run both delete paths, and report whether the file survived. */
function survives( $user_id, $attachment_id ) {
	$GLOBALS['usermeta'][ $user_id ]['user_registration_profile_pic_url'] = $attachment_id;
	$GLOBALS['deleted_attachments']                                       = array();
	$file = $GLOBALS['attachments'][ $attachment_id ][1];
	ur_delete_user_files_on_user_delete( $user_id, null, null );
	$after_first = file_exists( $file );
	ur_unlink_user_profile_pictures( $user_id );
	return $after_first && file_exists( $file ) && empty( $GLOBALS['deleted_attachments'] );
}

security_assert( ur_user_owns_profile_picture( 10, OWNER ), 'Own attachment is owned.' );
security_assert( ! ur_user_owns_profile_picture( 11, OWNER ), "Another user's attachment is not owned." );
security_assert( ! ur_user_owns_profile_picture( 14, OWNER ), 'Author-less attachment outside the profile-pictures directory is not owned.' );
security_assert( ! ur_user_owns_profile_picture( 13, OWNER ), 'Author-less picture referenced by another user is not owned.' );
security_assert( ur_user_owns_profile_picture( 12, OWNER ), 'Author-less registration picture nobody else references is owned.' );
security_assert( ! ur_user_owns_profile_picture( 'abc', OWNER ) && ! ur_user_owns_profile_picture( 999, OWNER ) && ! ur_user_owns_profile_picture( 10, 0 ), 'Non-numeric, unknown and anonymous inputs are rejected.' );

foreach ( array( 11, 13, 14 ) as $foreign ) {
	security_assert( survives( OWNER, $foreign ), "Deleting a user pointing at attachment {$foreign} keeps the file and the attachment." );
}

security_assert( ! survives( OWNER, 10 ), 'Deleting a user still removes their own picture.' );
file_put_contents( $GLOBALS['attachments'][12][1], 'x' );
security_assert( ! survives( OWNER, 12 ), 'Deleting a user still removes their own registration-time picture.' );

file_put_contents( $GLOBALS['attachments'][12][1], 'x' );
security_assert( ! ur_user_owns_profile_picture( 12, OWNER, true ), 'Strict mode rejects an author-less picture even when nobody references it.' );
security_assert( ur_user_owns_profile_picture( 10, OWNER, true ), 'Strict mode still accepts a picture the user authored.' );

$GLOBALS['attachments'][15] = array( 0, $base . '/profile-pictures/../library-no-author.png' );
security_assert( ! ur_user_owns_profile_picture( 15, OWNER ), 'A path that climbs out of the profile-pictures directory is not owned.' );

/** Run the registration meta save and return the picture meta it stored for the new user. */
function registered_picture_meta( $submitted ) {
	$GLOBALS['saved_meta'] = array();
	$GLOBALS['usermeta']   = array( SOMEONE => array( 'user_registration_profile_pic_url' => 13 ) );
	$field                 = (object) array(
		'field_name'   => 'profile_pic_url',
		'value'        => $submitted,
		'extra_params' => array( 'field_key' => 'profile_picture' ),
	);
	UR_Frontend_Form_Handler::ur_update_user_meta( 77, array( $field ), 1 );
	return isset( $GLOBALS['saved_meta']['user_registration_profile_pic_url'] ) ? $GLOBALS['saved_meta']['user_registration_profile_pic_url'] : null;
}

eval( 'class UR_Frontend_Form_Handler { public static ' . security_function( 'includes/frontend/class-ur-frontend-form-handler.php', 'ur_update_user_meta' ) . ' }' );

file_put_contents( $GLOBALS['attachments'][12][1], 'x' );
security_assert( null === registered_picture_meta( '11' ), "Registration does not store another user's attachment ID." );
security_assert( null === registered_picture_meta( '12' ), 'Registration does not store an unreferenced author-less attachment ID.' );
security_assert( 'token' === registered_picture_meta( 'token' ), 'Registration still stores a non-numeric upload token for the upload step.' );


function wp_mkdir_p() {
	return true; }
function ur_protect_public_upload_directory() {
	return true; }
eval( security_function( 'includes/functions-ur-core.php', 'ur_upload_profile_pic' ) );

/** Submit a numeric picture ID on Edit Profile for OWNER and return the stored picture meta. */
function edit_profile_picture( $submitted ) {
	$GLOBALS['saved_meta'] = array();
	$GLOBALS['usermeta']   = array( OWNER => array( 'user_registration_profile_pic_url' => 10 ) );
	$data                  = array( 'profile_pic_url' => (object) array( 'value' => $submitted ) );
	ur_upload_profile_pic( $data, OWNER );
	return isset( $GLOBALS['saved_meta']['user_registration_profile_pic_url'] ) ? $GLOBALS['saved_meta']['user_registration_profile_pic_url'] : null;
}

file_put_contents( $GLOBALS['attachments'][12][1], 'x' );
security_assert( null === edit_profile_picture( '12' ), 'Edit Profile does not adopt an unreferenced author-less picture the user has not stored.' );
security_assert( null === edit_profile_picture( '11' ), "Edit Profile does not adopt another user's attachment." );
security_assert( '10' === (string) edit_profile_picture( '10' ), 'Edit Profile keeps their own picture.' );

$GLOBALS['attachments'][16] = array( 0, $base . '/profile-pictures/legacy.png' );
file_put_contents( $GLOBALS['attachments'][16][1], 'x' );
$GLOBALS['usermeta'][ OWNER ]['user_registration_profile_pic_url'] = 16;
$GLOBALS['saved_meta'] = array();
ur_upload_profile_pic( array( 'profile_pic_url' => (object) array( 'value' => '16' ) ), OWNER );
security_assert( '16' === (string) $GLOBALS['saved_meta']['user_registration_profile_pic_url'], 'Edit Profile keeps a stored legacy author-less picture.' );

foreach ( glob( $base . '/{,profile-pictures/}*.png', GLOB_BRACE ) as $leftover ) {
	unlink( $leftover );
}
rmdir( $base . '/profile-pictures' );
rmdir( $base );
