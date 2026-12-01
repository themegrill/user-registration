<?php
/**
 * User Registration - ThemeGrill SDK deactivation feedback
 *
 * @package UserRegistration\Admin
 * @since   2.3.2
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'UR_SDK_Deactivation_Feedback', false ) ) {

	/**
	 * UR_SDK_Deactivation_Feedback Class
	 */
	class UR_SDK_Deactivation_Feedback {

		/**
		 * ThemeGrill SDK product key (folder slug with underscores).
		 *
		 * Free folder `user-registration` → `user_registration`.
		 * Pro folder `user-registration-pro` → `user_registration_pro`.
		 *
		 * @var string
		 */
		private $product_key;

		/**
		 * Plugin directory slug (folder name under wp-content/plugins).
		 *
		 * @var string
		 */
		private $plugin_slug;

		/**
		 * Snapshot of shared ThemeGrill SDK uninstall labels while URM's popup renders.
		 *
		 * @since x.x.x
		 * @var array|null
		 */
		private $original_sdk_labels = null;

		/**
		 * Registers filters to customize the ThemeGrill SDK deactivation popup for User Registration.
		 */
		public function __construct() {
			$this->plugin_slug = defined( 'UR_PLUGIN_BASENAME' ) ? dirname( UR_PLUGIN_BASENAME ) : 'user-registration';
			$this->product_key = str_replace( '-', '_', strtolower( $this->plugin_slug ) );

			add_filter( $this->product_key . '_feedback_deactivate_button_submit', array( $this, 'button_submit_label' ) );
			add_filter( $this->product_key . '_feedback_deactivate_button_cancel', array( $this, 'button_cancel_label' ) );
			add_filter( $this->product_key . '_feedback_deactivate_options', array( $this, 'deactivate_options' ) );
			add_filter( $this->product_key . '_feedback_deactivate_options_skip_randomize', '__return_true' );
			add_filter( $this->plugin_slug . '_themeGrill_sdk_disclosure_content_labels', array( $this, 'restore_sdk_labels' ) );
			add_action( 'admin_head', array( $this, 'restore_sdk_labels_fallback' ), PHP_INT_MAX );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_popup_assets' ), 20 );
		}

		/**
		 * Submit button label.
		 *
		 * @param string $label Default label.
		 * @return string
		 */
		public function button_submit_label( $label ) {
			return __( 'Submit & Deactivate', 'user-registration' );
		}

		/**
		 * Cancel / Skip button label.
		 *
		 * @param string $label Default label.
		 * @return string
		 */
		public function button_cancel_label( $label ) {
			return __( 'Skip & Deactivate', 'user-registration' );
		}

		/**
		 * Deactivation feedback options for URM's popup.
		 *
		 * Temporarily applies URM's heading and option labels to the shared SDK
		 * static right before URM renders its popup; restored in restore_sdk_labels().
		 *
		 * @param array $options Default plugin options (id3–id6).
		 * @return array
		 */
		public function deactivate_options( $options ) {
			$this->apply_urm_sdk_labels();

			return array(
				'id3'   => array(
					'id'   => 'Found_bugs_or_errors',
					'type' => 'textarea',
				),
				'id4'   => array(
					'id'   => 'Too_complex_or_confusing_to_use',
					'type' => 'textarea',
				),
				'id5'   => array(
					'id'   => 'no_longer_needed',
					'type' => 'textarea',
				),
				'id999' => array(
					'id'   => 'Other',
					'type' => 'textarea',
				),
			);
		}

		/**
		 * Enqueue CSS and JS for URM deactivation popup design (plugins screen only).
		 */
		public function enqueue_popup_assets() {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
				return;
			}
			$base = ur()->plugin_url() . '/assets/';
			wp_enqueue_style(
				'urm-deactivation-popup',
				$base . 'css/urm-deactivation-popup.css',
				array(),
				UR_VERSION
			);
			wp_enqueue_script(
				'urm-deactivation-popup',
				$base . 'js/admin/urm-deactivation-popup.js',
				array( 'jquery' ),
				UR_VERSION,
				true
			);
			wp_localize_script(
				'urm-deactivation-popup',
				'urmDeactivationPopup',
				array(
					'pluginUrl'     => ur()->plugin_url() . '/',
					'logoUrl'       => ur()->plugin_url() . '/assets/images/logo.png',
					'quickFeedback' => __( 'Quick Feedback', 'user-registration' ),
					'disclaimer'    => __( '* By submitting this form, you will send us non-sensitive diagnostic data, site URL and email.', 'user-registration' ),
					'popupId'       => $this->plugin_slug . '_uninstall_feedback_popup',
				)
			);
		}

		/**
		 * Snapshot shared SDK labels and apply URM's heading and option labels for URM's popup.
		 *
		 * ThemeGrillSDK\Loader::$labels is shared across every ThemeGrill SDK product on the site.
		 * Scoping the override to URM's render prevents leaking URM's heading and reasons into
		 * other plugins' deactivation popups (e.g. Everest Forms, Magazine Blocks).
		 *
		 * @since x.x.x
		 * @return void
		 */
		private function apply_urm_sdk_labels() {
			if ( ! class_exists( 'ThemeGrillSDK\Loader' ) || ! isset( \ThemeGrillSDK\Loader::$labels['uninstall'] ) || ! is_array( \ThemeGrillSDK\Loader::$labels['uninstall'] ) ) {
				return;
			}

			if ( null === $this->original_sdk_labels ) {
				$uninstall_labels          = \ThemeGrillSDK\Loader::$labels['uninstall'];
				$this->original_sdk_labels = array(
					'has_heading_plugin' => array_key_exists( 'heading_plugin', $uninstall_labels ),
					'heading_plugin'     => array_key_exists( 'heading_plugin', $uninstall_labels ) ? $uninstall_labels['heading_plugin'] : null,
					'has_options'        => array_key_exists( 'options', $uninstall_labels ),
					'options'            => array_key_exists( 'options', $uninstall_labels ) ? $uninstall_labels['options'] : null,
				);
			}

			\ThemeGrillSDK\Loader::$labels['uninstall']['heading_plugin'] = __( 'Why are you parting ways with the URM plugin?', 'user-registration' );
			$our_options = array(
				'id3'   => array(
					'title'       => __( 'Found bugs or errors', 'user-registration' ),
					'placeholder' => __( 'What bugs did you run into?', 'user-registration' ),
				),
				'id4'   => array(
					'title'       => __( 'Too complex or confusing to use', 'user-registration' ),
					'placeholder' => __( 'What feature felt confusing?', 'user-registration' ),
				),
				'id5'   => array(
					'title'       => __( 'I no longer need the plugin', 'user-registration' ),
					'placeholder' => __( 'Anything we can improve on our end?', 'user-registration' ),
				),
				'id999' => array(
					'title'       => __( 'Other', 'user-registration' ),
					'placeholder' => __( 'Tell us your reason', 'user-registration' ),
				),
			);

			if ( isset( \ThemeGrillSDK\Loader::$labels['uninstall']['options'] ) && is_array( \ThemeGrillSDK\Loader::$labels['uninstall']['options'] ) ) {
				// Merge, not replace: preserve keys used by other SDK products while URM renders.
				\ThemeGrillSDK\Loader::$labels['uninstall']['options'] = array_merge(
					\ThemeGrillSDK\Loader::$labels['uninstall']['options'],
					$our_options
				);
			}
		}

		/**
		 * Restore shared SDK labels immediately after URM's popup heading and options render.
		 *
		 * Hooked to `{slug}_themeGrill_sdk_disclosure_content_labels`, which runs inside
		 * UninstallFeedback::render_plugin_feedback_popup() right after render_options_list().
		 *
		 * @since x.x.x
		 * @param array $disclosure_labels Disclosure labels passed through the filter.
		 * @return array
		 */
		public function restore_sdk_labels( $disclosure_labels ) {
			$this->restore_sdk_labels_fallback();

			return $disclosure_labels;
		}

		/**
		 * Restore shared SDK labels if they were patched and not yet restored.
		 *
		 * @since x.x.x
		 * @return void
		 */
		public function restore_sdk_labels_fallback() {
			if ( null === $this->original_sdk_labels || ! class_exists( 'ThemeGrillSDK\Loader' ) || ! isset( \ThemeGrillSDK\Loader::$labels['uninstall'] ) || ! is_array( \ThemeGrillSDK\Loader::$labels['uninstall'] ) ) {
				$this->original_sdk_labels = null;
				return;
			}

			if ( $this->original_sdk_labels['has_heading_plugin'] ) {
				\ThemeGrillSDK\Loader::$labels['uninstall']['heading_plugin'] = $this->original_sdk_labels['heading_plugin'];
			} else {
				unset( \ThemeGrillSDK\Loader::$labels['uninstall']['heading_plugin'] );
			}

			if ( $this->original_sdk_labels['has_options'] ) {
				\ThemeGrillSDK\Loader::$labels['uninstall']['options'] = $this->original_sdk_labels['options'];
			} else {
				unset( \ThemeGrillSDK\Loader::$labels['uninstall']['options'] );
			}

			$this->original_sdk_labels = null;
		}
	}

	new UR_SDK_Deactivation_Feedback();
}
