<?php
/**
 * A compatibility layer for some of the most popular plugins.
 *
 * @package Two_Factor
 */

/**
 * A compatibility layer for some of the most popular plugins.
 *
 * Should be used with care because ideally we wouldn't need
 * any integration specific code for this plugin. Everything should
 * be handled through clever use of hooks and best practices.
 *
 * @since 0.5.0
 */
class Two_Factor_Compat {
	/**
	 * Initialize all the custom hooks as necessary.
	 *
	 * @since 0.5.0
	 *
	 * @return void
	 */
	public function init() {
		/**
		 * Jetpack
		 *
		 * @see https://wordpress.org/plugins/jetpack/
		 */
		add_filter( 'two_factor_rememberme', array( $this, 'jetpack_rememberme' ) );

		/**
		 * WP Consent API
		 *
		 * Two Factor only uses cookies that are needed to log in, so there is nothing to ask consent for.
		 *
		 * @see https://wordpress.org/plugins/wp-consent-api/
		 */
		add_filter( 'wp_consent_api_registered_' . plugin_basename( TWO_FACTOR_DIR . 'two-factor.php' ), '__return_true' );
	}

	/**
	 * Jetpack single sign-on wants long-lived sessions for users.
	 *
	 * @since 0.5.0
	 *
	 * @param boolean $rememberme Current state of the "remember me" toggle.
	 *
	 * @return boolean
	 */
	public function jetpack_rememberme( $rememberme ) {
		$action = filter_input( INPUT_GET, 'action', FILTER_CALLBACK, array( 'options' => 'sanitize_key' ) );

		if ( 'jetpack-sso' === $action && $this->jetpack_is_sso_active() ) {
			return true;
		}

		return $rememberme;
	}

	/**
	 * Helper to detect the presence of the active SSO module.
	 *
	 * @since 0.5.0
	 *
	 * @return boolean
	 */
	public function jetpack_is_sso_active() {
		if ( ! class_exists( 'Jetpack' ) ) {
			return false;
		}

		$jetpack_is_module_active = array( 'Jetpack', 'is_module_active' );

		return is_callable( $jetpack_is_module_active ) && (bool) call_user_func( $jetpack_is_module_active, 'sso' );
	}
}
