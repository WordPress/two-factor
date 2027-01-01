<?php
/**
 * Abstract class for creating two factor authentication providers.
 *
 * @package Two_Factor
 */

/**
 * Abstract class for creating two factor authentication providers.
 *
 * @since 0.1-dev
 *
 * @package Two_Factor
 */
abstract class Two_Factor_Provider {

	/**
	 * Ensures only one instance of the provider class exists in memory at any one time.
	 *
	 * @since 0.1-dev
	 */
	public static function get_instance() {
		static $instances = array();

		$class_name = static::class;

		if ( ! isset( $instances[ $class_name ] ) ) {
			$instances[ $class_name ] = new $class_name();
		}

		return $instances[ $class_name ];
	}

	/**
	 * Class constructor.
	 *
	 * @since 0.1-dev
	 */
	protected function __construct() {
	}

	/**
	 * Returns the name of the provider.
	 *
	 * @since 0.1-dev
	 *
	 * @return string
	 */
	abstract public function get_label();

	/**
	 * Returns the "continue with" text provider for the login screen.
	 *
	 * @since 0.9.0
	 *
	 * @return string
	 */
	public function get_alternative_provider_label() {
		return sprintf(
			/* translators: the two factor provider name */
			__( 'Use %s', 'two-factor' ),
			$this->get_label()
		);
	}

	/**
	 * Prints the name of the provider.
	 *
	 * @since 0.1-dev
	 *
	 * @codeCoverageIgnore
	 */
	public function print_label() {
		echo esc_html( $this->get_label() );
	}

	/**
	 * Retrieves the provider key / slug.
	 *
	 * @since 0.9.0
	 *
	 * @return string
	 */
	public function get_key() {
		return get_class( $this );
	}

	/**
	 * Returns whether the authentication code field should auto-submit when the full code has been entered.
	 *
	 * @since 0.18.0
	 *
	 * @param int $code_length Optional. Length of the expected code. A 6 digit code matches the TOTP
	 *                         length, so auto-submit is off by default to avoid submitting a code that a
	 *                         password manager filled from a TOTP entry.
	 * @return bool
	 */
	protected function is_authcode_auto_submit_enabled( int $code_length = 0 ): bool {
		/**
		 * Filters whether the authentication code field should auto-submit when the full code has been entered.
		 *
		 * Providers can surface the filtered value via a `data-no-auto-submit` attribute
		 * on the code input (present only when auto-submit is disabled), which the login
		 * script reads to decide whether to submit the form automatically.
		 *
		 * @since 0.18.0
		 *
		 * @param bool   $auto_submit  Whether to auto-submit the form when the full code has been entered. Default true, or false when the code is 6 digits long and not a TOTP code.
		 * @param string $provider_key The current two-factor provider key.
		 * @param int    $code_length  Length of the expected code, or 0 when the provider does not pass one (TOTP).
		 */
		// TOTP codes are 6 digits long, so do not submit a filled code for other providers by default.
		return (bool) apply_filters( 'two_factor_auto_submit_authcode', 6 !== $code_length, $this->get_key(), $code_length );
	}

	/**
	 * Prints the form that prompts the user to authenticate.
	 *
	 * @since 0.1-dev
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 */
	abstract public function authentication_page( $user );

	/**
	 * Allow providers to do extra processing before the authentication.
	 * Return `true` to prevent the authentication and render the
	 * authentication page.
	 *
	 * @since 0.2.0
	 *
	 * @param  WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	public function pre_process_authentication( $user ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Base implementation keeps the provider interface signature but does not use the user.
		return false;
	}

	/**
	 * Validates the users input token.
	 *
	 * @since 0.1-dev
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	abstract public function validate_authentication( $user );

	/**
	 * Whether this Two Factor provider is configured and available for the user specified.
	 *
	 * @since 0.7.0
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @return boolean
	 */
	abstract public function is_available_for_user( $user );

	/**
	 * If this provider should be available for the user.
	 *
	 * @since 0.13.0
	 *
	 * @param WP_User|int $user WP_User object, user ID or null to resolve the current user.
	 *
	 * @return bool
	 */
	public static function is_supported_for_user( $user = null ) {
		$providers = Two_Factor_Core::get_supported_providers_for_user( $user );

		return isset( $providers[ static::class ] );
	}

	/**
	 * Generate a random eight-digit string to send out as an auth code.
	 *
	 * @since 0.1-dev
	 *
	 * @param int          $length The code length.
	 * @param string|array $chars Valid auth code characters.
	 * @return string
	 */
	public static function get_code( $length = 8, $chars = '1234567890' ) {
		$code = '';
		if ( is_array( $chars ) ) {
			$chars = implode( '', $chars );
		}
		for ( $i = 0; $i < $length; $i++ ) {
			$code .= substr( $chars, wp_rand( 0, strlen( $chars ) - 1 ), 1 );
		}
		return $code;
	}

	/**
	 * Sanitizes a numeric code to be used as an auth code.
	 *
	 * @since 0.8.0
	 *
	 * @param string $field  The _REQUEST field to check for the code.
	 * @param int    $length The valid expected length of the field.
	 * @return false|string Auth code on success, false if the field is not set or not expected length.
	 */
	public static function sanitize_code_from_request( $field, $length = 0 ) {
		if ( empty( $_REQUEST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller (core) verifies nonce before provider processing.
			return false;
		}

		$code = wp_unslash( $_REQUEST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller (core) verifies nonce; value normalized below.
		$code = preg_replace( '/\s+/', '', $code );

		// Maybe validate the length.
		if ( $length && strlen( $code ) !== $length ) {
			return false;
		}

		return (string) $code;
	}

	/**
	 * Return the user meta keys that need to be deletated on plugin uninstall.
	 *
	 * @since 0.10.0
	 *
	 * @return array
	 */
	public static function uninstall_user_meta_keys() {
		return array();
	}

	/**
	 * Return the option keys that need to be deleted on plugin uninstall.
	 *
	 * @since 0.10.0
	 *
	 * Note: this method doesn't have access to the instantiated provider object.
	 *
	 * @return array
	 */
	public static function uninstall_options() {
		return array();
	}

	/**
	 * Return the user meta keys that the personal data eraser should delete.
	 *
	 * Only keys holding short-lived data belong here. Keys holding credentials
	 * are kept, because the erasure tool does not delete the user account and
	 * removing them would leave the account protected by a password only.
	 *
	 * @since 0.18.0
	 *
	 * Note: this method doesn't have access to the instantiated provider object.
	 *
	 * @return array
	 */
	public static function privacy_eraser_user_meta_keys() {
		return array();
	}

	/**
	 * Return the personal data that the provider stores for a user.
	 *
	 * Returns a list of rows for the personal data exporter, each one an array
	 * with a 'name' and a string 'value'. Secrets and hashes must not be
	 * included, describe the credential instead.
	 *
	 * @since 0.18.0
	 *
	 * @param WP_User $user WP_User object of the user.
	 * @return array
	 */
	public function privacy_export_data( $user ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Base implementation keeps the provider interface signature but does not use the user.
		return array();
	}
}
