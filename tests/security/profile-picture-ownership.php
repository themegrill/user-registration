<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Test doubles share this fixture.
/**
 * Isolated regression: deleting a user removes all of their own uploads and nothing they do not own.
 *
 * Runs the real ownership helpers and both delete functions; no site or database is loaded.
 *
 * @package UserRegistration/Tests
 */

// Test doubles and fixture inputs intentionally bypass production-only conventions.
// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.PHP.Eval.Discouraged, WordPress.Files.FileName.InvalidClassFileName, WordPress.WP.AlternativeFunctions, WordPress.DB.SlowDBQuery, Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.ClassComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.CodeAnalysis.UnusedFunctionParameter

require __DIR__ . '/bootstrap.php';

$base = sys_get_temp_dir() . '/ur-pic-owner-' . uniqid( getmypid() . '-' );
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
	$value = isset( $GLOBALS['usermeta'][ $user_id ][ $key ] ) ? $GLOBALS['usermeta'][ $user_id ][ $key ] : '';
	return $single ? $value : array( $value ); }
function get_post_meta( $id, $key, $single ) {
	return isset( $GLOBALS['attachments'][ $id ][2] ) ? $GLOBALS['attachments'][ $id ][2] : ''; }
function untrailingslashit( $p ) {
	return rtrim( $p, '/\\' ); }
function wp_basename( $p ) {
	return basename( $p ); }
function wp_delete_file( $file ) {
	if ( is_file( $file ) ) {
		unlink( $file );
	} }
function ur_get_logger() {
	return new class() {
		public function warning( $message ) {
			$GLOBALS['logged'][] = $message; }
	}; }
function user_can( $user_id, $cap ) {
	return ADMIN === $user_id && 'edit_users' === $cap; }
function apply_filters( $hook, $value ) {
	return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ] : $value; }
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
	$GLOBALS['deleted_attachments'][] = (int) $id;
	if ( ! empty( $GLOBALS['forget_deleted'] ) ) {
		unset( $GLOBALS['attachments'][ $id ] );
	}
	return true; }

$GLOBALS['wpdb'] = new UR_Test_WPDB();

eval( security_function( 'includes/functions-ur-core.php', 'ur_is_unattributed_member_upload' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_get_form_data_by_key' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_is_upload_used_by_other_user' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_user_owns_uploaded_file' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_user_owns_profile_picture' ) );
eval( security_function( 'includes/functions-ur-core.php', 'ur_delete_attachment_with_files' ) );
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

/** Create a picture with its smaller size and original image; returns every file on disk. */
function picture_files( $id, $author, $dir ) {
	$files = array( "{$dir}/pic{$id}.png", "{$dir}/pic{$id}-150x150.png", "{$dir}/pic{$id}-original.png" );
	array_map( 'file_put_contents', $files, array( 'x', 'x', 'x' ) );
	$GLOBALS['attachments'][ $id ]  = array(
		$author,
		$files[0],
		array(
			'sizes'          => array( 'thumbnail' => array( 'file' => basename( $files[1] ) ) ),
			'original_image' => basename( $files[2] ),
		),
	);
	$GLOBALS['usermeta']            = array( OWNER => array( 'user_registration_profile_pic_url' => $id ) );
	$GLOBALS['deleted_attachments'] = array();
	return $files;
}

// The delete_user hook alone must finish the job: UR_Admin is not loaded when a user is deleted outside wp-admin.
$GLOBALS['forget_deleted'] = true;
mkdir( $base . '/custom' );
$picture_cases = array(
	'authored by the member'       => array( 20, OWNER, $base . '/profile-pictures', array() ),
	'without an author'            => array( 21, 0, $base . '/profile-pictures', array() ),
	'uploaded by an administrator' => array( 22, ADMIN, $base . '/profile-pictures', array() ),
	'stored in a custom directory' => array( 23, 0, $base . '/custom', array( 'user_registration_profile_pic_upload_url' => $base . '/custom' ) ),
	'older than a custom folder'   => array( 25, 0, $base . '/profile-pictures', array( 'user_registration_profile_pic_upload_url' => $base . '/custom' ) ),
);
foreach ( $picture_cases as $label => $case ) {
	$files              = picture_files( $case[0], $case[1], $case[2] );
	$GLOBALS['filters'] = $case[3];
	ur_delete_user_files_on_user_delete( OWNER, null, null );
	security_assert( array() === array_filter( $files, 'file_exists' ), "A picture {$label} leaves no file behind." );
	security_assert( array( $case[0] ) === $GLOBALS['deleted_attachments'], "A picture {$label} leaves no media entry behind." );
}

$GLOBALS['filters'] = array( 'user_registration_profile_pic_upload_url' => $base . '/custom' );
$files              = picture_files( 24, ADMIN, $base . '/custom' );
ur_delete_user_files_on_user_delete( OWNER, null, null );
security_assert( array_filter( $files, 'file_exists' ) === $files && array() === $GLOBALS['deleted_attachments'], 'Administrator media in a custom directory is kept.' );
$GLOBALS['filters'] = array();

class WP_Post {
	public $post_content = '[]';
}
class URFU_Uploaded_Data {
	public static function get_file_field( $form ) {
		return array( array( 'key' => 'file_1' ) ); }
}
function get_post( $id ) {
	return 1 === $id || isset( $GLOBALS['attachments'][ $id ] ) ? new WP_Post() : null; }
function ur_get_form_id_by_userid( $id ) {
	return 1; }
function get_post_stati() {
	return array( 'publish' => 'publish' ); }
function get_posts( $args ) {
	$form               = new WP_Post();
	$form->post_content = '[[[{"field_key":"file","general_setting":{"field_name":"other_form_file"}},{"field_key":"number","general_setting":{"field_name":"age"}},{"field_key":"profile_picture","general_setting":{"field_name":"profile_pic_url"}}]]]';
	return array( $form ); }
/** Answers the one query ur_is_upload_used_by_other_user() runs from the usermeta fixture. */
class UR_Test_WPDB {
	public $usermeta   = 'usermeta';
	public $last_error = '';
	public $args;
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		$this->args = $args;
		return $sql; }
	public function get_col( $sql ) {
		list( $user_id, $like, $id, $quoted, $integer ) = $this->args;
		$id     = trim( $id, '%,' );
		$prefix = stripslashes( rtrim( $like, '%' ) );
		$found  = array();
		foreach ( $GLOBALS['usermeta'] as $uid => $meta ) {
			foreach ( $meta as $key => $value ) {
				if ( $uid !== $user_id && 0 === strpos( $key, $prefix ) && ( in_array( $id, explode( ',', $value ), true ) || false !== strpos( $value, trim( $quoted, '%' ) ) || false !== strpos( $value, trim( $integer, '%' ) ) ) ) {
					$found[] = $key;
				}
			}
		}
		return $found; }
}

mkdir( $base . '/file-uploads' );
$documents = array(
	30 => array( OWNER, $base . '/file-uploads/own.pdf', true, 'their own document' ),
	31 => array( 0, $base . '/file-uploads/registration.pdf', true, 'a document they uploaded at registration' ),
	32 => array( ADMIN, $base . '/file-uploads/by-admin.pdf', true, 'a document an administrator uploaded for them' ),
	33 => array( ADMIN, $base . '/media.pdf', false, 'administrator media' ),
	34 => array( SOMEONE, $base . '/file-uploads/other-member.pdf', false, "another member's document" ),
	35 => array( 0, $base . '/file-uploads/claimed.pdf', false, 'an author-less document another member lists' ),
	36 => array( 0, $base . '/no-author.pdf', false, 'author-less media outside the upload directory' ),
	37 => array( 0, $base . '/file-uploads/age.pdf', true, 'a document whose ID is a number in another field' ),
	39 => array( 0, $base . '/file-uploads/serialized.pdf', false, 'a document another member lists in a serialized value' ),
	40 => array( 0, $base . '/file-uploads/serialized-int.pdf', false, 'a document another member lists as a serialized number' ),
	38 => array( 0, $base . '/file-uploads/deleted-form.pdf', false, 'a document another member lists in a field of a deleted form' ),
);
foreach ( $documents as $id => $document ) {
	file_put_contents( $document[1], 'x' );
	$GLOBALS['attachments'][ $id ] = $document;
	unset( $GLOBALS['attachments'][ $id ][2], $GLOBALS['attachments'][ $id ][3] );
}
$GLOBALS['usermeta']            = array(
	OWNER   => array( 'user_registration_file_1' => implode( ',', array_keys( $documents ) ) . ',,abc,999' ),
	SOMEONE => array(
		'user_registration_other_form_file'   => '99,35',
		'user_registration_age'               => '37',
		'user_registration_deleted_form_file' => '38',
		'user_registration_serialized_file'   => serialize( array( '39', 40 ) ),
	),
);
$GLOBALS['deleted_attachments'] = array();
ur_delete_user_files_on_user_delete( OWNER, 1, null );
security_assert( array() === $GLOBALS['deleted_attachments'], 'Reassigning content keeps every document.' );

$GLOBALS['wpdb']->last_error = 'lost connection';
security_assert( ! ur_user_owns_uploaded_file( 31, OWNER ), 'A failed lookup keeps the document.' );
$GLOBALS['wpdb']->last_error = '';

ur_delete_user_files_on_user_delete( OWNER, null, null );
foreach ( $documents as $id => $document ) {
	security_assert( file_exists( $document[1] ) !== $document[2] && in_array( $id, $GLOBALS['deleted_attachments'], true ) === $document[2], 'Deleting a user ' . ( $document[2] ? 'removes ' : 'keeps ' ) . $document[3] . '.' );
}

$GLOBALS['filters'] = array( 'user_registration_file_upload_url' => $base . '/profile-pictures' );
picture_files( 41, 0, $base . '/profile-pictures' );
$GLOBALS['usermeta'][ SOMEONE ] = array( 'user_registration_other_form_file' => '41' );
security_assert( ! ur_user_owns_profile_picture( 41, OWNER ), "A picture that is another member's document is not owned." );
$GLOBALS['usermeta'] = array(
	OWNER   => array( 'user_registration_file_1' => '41' ),
	SOMEONE => array( 'user_registration_profile_pic_url' => '41' ),
);
security_assert( ! ur_user_owns_uploaded_file( 41, OWNER ), "A document that is another member's picture is not owned." );
$GLOBALS['filters'] = array();

$GLOBALS['usermeta'] = array();
$GLOBALS['filters']  = array( 'user_registration_file_upload_url' => $base );
security_assert( ! ur_user_owns_uploaded_file( 36, OWNER ), 'Author-less media is not owned when uploads go to the general uploads folder.' );
security_assert( ur_user_owns_uploaded_file( 39, OWNER ), 'A document in the plugin directory is still owned with that folder set.' );
$GLOBALS['filters'] = array();

$files = picture_files( 44, 0, $base . '/profile-pictures' );
array_map( 'unlink', $files );
ur_delete_user_files_on_user_delete( OWNER, null, null );
security_assert( array( 44 ) === $GLOBALS['deleted_attachments'], 'A picture whose file is already gone leaves no media entry behind.' );
$GLOBALS['attachments'][45] = array( 0, $base . '/profile-pictures/../gone.png' );
security_assert( ! ur_user_owns_profile_picture( 45, OWNER ), 'A missing file is not owned when its path climbs out of the directory.' );

$files = picture_files( 46, 0, $base . '/profile-pictures' );
unlink( $files[2] );
mkdir( $files[2] );
ur_delete_user_files_on_user_delete( OWNER, null, null );
security_assert( array() === $GLOBALS['deleted_attachments'] && 1 === count( $GLOBALS['logged'] ), 'The media entry is kept and logged when a file cannot be removed.' );
rmdir( $files[2] );

function is_wp_error( $value ) {
	return false; }
function is_user_logged_in() {
	return true; }
function get_current_user_id() {
	return OWNER; }
function esc_html__( $text ) {
	return $text; }
eval( 'class UR_Test_Ajax { public static ' . security_function( 'includes/class-ur-ajax.php', 'profile_pic_remove' ) . ' }' );

/** Ask to remove picture $id while $stored is the picture meta, and report success. */
function remove_picture( $id, $stored ) {
	$GLOBALS['usermeta'] = array( OWNER => array( 'user_registration_profile_pic_url' => $stored ) );
	$_POST               = array(
		'security'      => 'valid',
		'attachment_id' => (string) $id,
	);
	$_REQUEST            = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	return security_response( array( 'UR_Test_Ajax', 'profile_pic_remove' ) )->success;
}

$files = picture_files( 42, 0, $base . '/profile-pictures' );
security_assert( ! remove_picture( 42, '42abc' ) && file_exists( $files[0] ), 'A stored value that is not an ID never matches a picture.' );
security_assert( remove_picture( 42, '42' ) && array() === array_filter( $files, 'file_exists' ), 'Removing a picture removes every file.' );
$files = picture_files( 43, SOMEONE, $base . '/profile-pictures' );
security_assert( ! remove_picture( 43, '43' ) && array_filter( $files, 'file_exists' ) === $files, "Removing another user's picture is refused." );

function ur_option_checked() {
	return ! empty( $GLOBALS['pictures_disabled'] ); }
function ur_is_valid_url( $url ) {
	return 0 === strpos( $url, 'http' ); }
eval( 'class UR_Test_Frontend { public ' . security_function( 'includes/frontend/class-ur-frontend.php', 'user_registration_before_save_profile_details' ) . ' }' );

/** Save Edit Profile replacing $stored with $submitted; returns what is left for the caller to save as submitted. */
function save_profile( $stored, $submitted ) {
	$GLOBALS['saved_meta']          = array();
	$GLOBALS['deleted_attachments'] = array();
	$GLOBALS['usermeta']            = array( OWNER => array( 'user_registration_profile_pic_url' => $stored ) );
	$_POST                          = array(
		'profile_pic_url'        => $submitted,
		'ur_removed_profile_pic' => wp_json_encode( array( $stored ) ),
	);
	return ( new UR_Test_Frontend() )->user_registration_before_save_profile_details( array( 'user_registration_profile_pic_url' => 'field' ), OWNER, 1 );
}
function wp_json_encode( $value ) {
	return json_encode( $value ); }

security_assert( array() === save_profile( '43', '12' ) && array() === $GLOBALS['saved_meta'], 'A picture ID the member may not use is never left for the caller to save.' );
security_assert( array() === save_profile( '43', '' ) && array( 'user_registration_profile_pic_url' => '' ) === $GLOBALS['saved_meta'] && array() === $GLOBALS['deleted_attachments'] && file_exists( $files[0] ), "Clearing another user's picture from a profile keeps the file." );
$GLOBALS['pictures_disabled'] = true;
security_assert( array() === save_profile( '43', '12' ) && array() === $GLOBALS['saved_meta'], 'Nothing is saved while profile pictures are disabled.' );

foreach ( glob( $base . '/{,profile-pictures/,custom/,file-uploads/}*.{png,pdf}', GLOB_BRACE ) as $leftover ) {
	unlink( $leftover );
}
rmdir( $base . '/custom' );
rmdir( $base . '/file-uploads' );
rmdir( $base . '/profile-pictures' );
rmdir( $base );
