<?php
/**
 * Run with wp eval-file on a disposable WordPress install: form abilities, called as the AI user.
 *
 * @package UserRegistration/Tests
 */

if ( '1' !== getenv( 'UR_SECURITY_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Disposable install required.' );
}

require_once ABSPATH . 'wp-admin/includes/user.php';

$count = 0;
$check = function ( $value, $message ) use ( &$count ) {
	if ( ! $value ) {
		throw new RuntimeException( esc_html( $message ) );
	}
	++$count;
};
$code  = function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : '';
};

UR_Abilities_Role::ensure_role();

$user_id  = wp_insert_user(
	array(
		'user_login' => 'urai' . wp_generate_password( 8, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => UR_Abilities_Role::ROLE,
	)
);
$fixtures = array();
$add      = function ( $type, $content ) use ( &$fixtures ) {
	$fixture_id = wp_insert_post(
		array(
			'post_type'    => $type,
			'post_status'  => 'publish',
			'post_title'   => 'Ability fixture',
			'post_content' => $content,
		)
	);
	$fixtures[] = $fixture_id;
	return $fixture_id;
};

try {
	$form = $add( 'user_registration', '[]' );
	$add( 'user_registration', '[]' );
	$target = $add( 'page', 'Hello' );

	wp_set_current_user( $user_id );

	// The same wrapping the ability registry applies, with the rights embed-form declares.
	$caps    = array( 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'publish_pages' );
	$may     = UR_Abilities_Role::wrap_permission( 'fixture/embed', array( 'UR_Abilities', 'forms_write_permission' ), $caps );
	$embed   = UR_Abilities_Role::wrap_execute( 'fixture/embed', array( 'UR_Abilities_Form_Actions', 'embed_form' ) );
	$allowed = $may( array( 'form_id' => $form ) );
	$check( true === $allowed, 'The AI user may manage forms.' );

	$result = $embed(
		array(
			'form_id' => $form,
			'page_id' => $target,
		)
	);
	$check( ! is_wp_error( $result ), 'The AI user can add a form to an existing page: ' . $code( $result ) );

	$may( array( 'form_id' => $form ) );
	$result = $embed(
		array(
			'form_id'    => $form,
			'page_title' => 'Ability fixture new',
		)
	);
	$check( ! is_wp_error( $result ), 'The AI user can publish a new page with a form: ' . $code( $result ) );
	$fixtures[] = $result['id'];

	$check( ! current_user_can( 'edit_pages' ), 'Page rights are not kept after the call.' );

	wp_set_current_user( 0 );

	$draft = array(
		'form_id' => $form,
		'status'  => 'draft',
	);
	$check( 'ur_abilities_form_in_use' === $code( UR_Abilities_Form_Actions::set_form_status( $draft ) ), 'A form shown on a page stays published.' );
	$check( 'ur_abilities_form_in_use' === $code( UR_Abilities_Form_Actions::trash_form( $draft ) ), 'A form shown on a page is not trashed.' );

	foreach ( $fixtures as $fixture_id ) {
		if ( 'page' === get_post_type( $fixture_id ) ) {
			wp_delete_post( $fixture_id, true );
		}
	}

	$add( 'page', '<!-- wp:group --><!-- wp:user-registration/registration-form {"formId":"' . $form . '"} /--><!-- /wp:group -->' );
	$check( 'ur_abilities_form_in_use' === $code( UR_Abilities_Form_Actions::trash_form( $draft ) ), 'A block inside another block is found.' );

	$spaced = $add( 'user_registration', '[]' );
	$add( 'page', '[user_registration_form   id = "' . $spaced . '" ]' );
	$check( 'ur_abilities_form_in_use' === $code( UR_Abilities_Form_Actions::trash_form( array( 'form_id' => $spaced ) ) ), 'A shortcode with spaces is found.' );

	$free   = $add( 'user_registration', '[]' );
	$result = UR_Abilities_Form_Actions::trash_form( array( 'form_id' => $free ) );
	$check( ! is_wp_error( $result ) && 'trash' === $result['status'], 'An unused form is trashed.' );
} finally {
	wp_set_current_user( 0 );
	foreach ( $fixtures as $fixture_id ) {
		wp_delete_post( $fixture_id, true );
	}
	wp_delete_user( $user_id );
}

echo (int) $count . " assertions passed\n";
