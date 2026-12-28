<?php
/**
 * Show error messages
 *
 * This template can be overridden by copying it to yourtheme/user-registration/myaccount/form-login.php.
 *
 * HOWEVER, on occasion UserRegistration will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see     https://docs.wpuserregistration.com/docs/how-to-edit-user-registration-template-files-such-as-login-form/
 * @package UserRegistration/Templates
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! $messages ) {
	return;
}

// No class or data-* attributes, so a notice can never carry markup that front-end scripts such as Tooltipster act on.
$allowed_notice_html = array(
	'a'      => array(
		'href'   => true,
		'title'  => true,
		'target' => true,
		'rel'    => true,
	),
	'strong' => array(),
	'em'     => array(),
	'br'     => array(),
	'p'      => array(),
	'code'   => array(),
);
?>
<ul class="user-registration-error">
	<?php foreach ( $messages as $message ) : ?>
		<li><?php echo wp_kses( $message, $allowed_notice_html ); ?></li>
	<?php endforeach; ?>
</ul>
