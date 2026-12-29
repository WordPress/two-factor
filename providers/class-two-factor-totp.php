<?php
/**
 * Class for creating a Time Based One-Time Password provider.
 *
 * @package Two_Factor
 */

/**
 * Class Two_Factor_Totp
 *
 * @since 0.2.0
 */
class Two_Factor_Totp extends Two_Factor_Provider {

	/**
	 * The user meta key for the TOTP Secret key.
	 *
	 * @var string
	 */
	const SECRET_META_KEY = '_two_factor_totp_key';

	/**
	 * The user meta key for the last successful TOTP token timestamp logged in with.
	 *
	 * @var string
	 */
	const LAST_SUCCESSFUL_LOGIN_META_KEY = '_two_factor_totp_last_successful_login';

	/**
	 * The user meta key for a pending REST enrollment.
	 *
	 * @var string
	 */
	const PENDING_ENROLLMENT_META_KEY = '_two_factor_totp_pending_enrollment';

	/**
	 * Pending enrollments expire after ten minutes.
	 *
	 * @var int
	 */
	const PENDING_ENROLLMENT_TTL = 10 * MINUTE_IN_SECONDS;

	const DEFAULT_KEY_BIT_SIZE        = 160;
	const DEFAULT_CRYPTO              = 'sha1';
	const DEFAULT_DIGIT_COUNT         = 6;
	const DEFAULT_TIME_STEP_SEC       = 30;
	const DEFAULT_TIME_STEP_ALLOWANCE = 4;

	// Decoded secret length accepted at setup. Shorter secrets are padded by calc_totp(),
	// so their codes would not match a standard authenticator app.
	const MIN_KEY_BYTES = 20;  // DEFAULT_KEY_BIT_SIZE / 8: what generate_key() produces (RFC 4226 section 4).
	const MAX_KEY_BYTES = 128; // Sanity cap; real secrets are 20 to 64 bytes.

	/**
	 * Characters used in base32 encoding.
	 *
	 * @var string
	 */
	private static $base_32_chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/**
	 * Class constructor. Sets up hooks, etc.
	 *
	 * @since 0.2.0
	 *
	 * @codeCoverageIgnore
	 */
	protected function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'two_factor_user_options_' . __CLASS__, array( $this, 'user_two_factor_options' ) );

		parent::__construct();
	}

	/**
	 * Timestamp returned by time()
	 *
	 * @var int $now
	 */
	private static $now;

	/**
	 * Override time() in the current object for testing.
	 *
	 * @since 0.15.0
	 *
	 * @return int
	 */
	private static function time() {
		return self::$now ? self::$now : time();
	}

	/**
	 * Set up the internal state of time() invocations for deterministic generation.
	 *
	 * @since 0.15.0
	 *
	 * @param int $now Timestamp to use when overriding time().
	 */
	public static function set_time( $now ) {
		self::$now = $now;
	}

	/**
	 * Register the rest-api endpoints required for this provider.
	 *
	 * @since 0.8.0
	 *
	 * @codeCoverageIgnore
	 */
	public function register_rest_routes() {
		register_rest_route(
			Two_Factor_Core::REST_NAMESPACE,
			'/totp',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_delete_totp' ),
					'permission_callback' => function ( $request ) {
						return Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $request['user_id'] );
					},
					'args'                => array(
						'user_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_setup_totp' ),
					'permission_callback' => function ( $request ) {
						return Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $request['user_id'] );
					},
					'args'                => array(
						'user_id'         => array(
							'required' => true,
							'type'     => 'integer',
						),
						'key'             => array(
							'type'              => 'string',
							'default'           => '',
							'validate_callback' => null, // Note: validation handled in ::rest_setup_totp().
						),
						'code'            => array(
							'type'              => 'string',
							'default'           => '',
							'validate_callback' => null, // Note: validation handled in ::rest_setup_totp().
						),
						'enable_provider' => array(
							'required' => false,
							'type'     => 'boolean',
							'default'  => false,
						),
					),
				),
			)
		);

		register_rest_route(
			Two_Factor_Core::REST_NAMESPACE,
			'/totp/enrollment',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_begin_enrollment' ),
				'permission_callback' => function ( $request ) {
					return Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $request['user_id'] );
				},
				'args'                => array(
					'user_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			)
		);
	}

	/**
	 * Returns the name of the provider.
	 *
	 * @since 0.2.0
	 */
	public function get_label() {
		return _x( 'Authenticator App', 'Provider Label', 'two-factor' );
	}

	/**
	 * Returns the "continue with" text provider for the login screen.
	 *
	 * @since 0.9.0
	 */
	public function get_alternative_provider_label() {
		return __( 'Use your authenticator app for time-based one-time passwords (TOTP)', 'two-factor' );
	}

	/**
	 * Enqueue scripts
	 *
	 * @since 0.8.0
	 *
	 * @codeCoverageIgnore
	 * @param string $hook_suffix Hook suffix.
	 */
	public function enqueue_assets( $hook_suffix ) {
		$environment_prefix = file_exists( TWO_FACTOR_DIR . '/dist' ) ? '/dist' : '';

		wp_register_script(
			'two-factor-qr-code-generator',
			plugins_url( $environment_prefix . '/includes/qrcode-generator/qrcode.js', __DIR__ ),
			array(),
			TWO_FACTOR_VERSION,
			true
		);

		wp_register_script(
			'two-factor-totp-qrcode',
			plugins_url( 'js/totp-admin-qrcode.js', __FILE__ ),
			array( 'two-factor-qr-code-generator' ),
			TWO_FACTOR_VERSION,
			true
		);

		wp_register_script(
			'two-factor-totp-admin',
			plugins_url( 'js/totp-admin.js', __FILE__ ),
			array( 'jquery', 'wp-api-request', 'two-factor-qr-code-generator' ),
			TWO_FACTOR_VERSION,
			true
		);
	}

	/**
	 * Rest API endpoint for handling deactivation of TOTP.
	 *
	 * @since 0.8.0
	 *
	 * @param WP_REST_Request $request The Rest Request object.
	 * @return WP_Error|array Array of data on success, WP_Error on error.
	 */
	public function rest_delete_totp( $request ) {
		$user_id                  = $request['user_id'];
		$user                     = get_user_by( 'id', $user_id );
		$enabled_providers_before = Two_Factor_Core::get_enabled_providers_for_user( $user_id );

		if ( ! Two_Factor_Core::disable_provider_for_user( $user_id, 'Two_Factor_Totp' ) ) {
			return new WP_Error( 'db_error', __( 'Unable to disable TOTP provider for this user.', 'two-factor' ), array( 'status' => 500 ) );
		}

		Two_Factor_Core::notify_user_two_factor_settings_changed(
			$user,
			Two_Factor_Core::get_enabled_providers_for_user( $user_id ),
			$enabled_providers_before,
			false
		);

		$this->delete_user_totp_key( $user_id );

		ob_start();
		$this->user_two_factor_options( $user );
		$html = ob_get_clean();

		return array(
			'success' => true,
			'html'    => $html,
		);
	}

	/**
	 * REST API endpoint for setting up TOTP.
	 *
	 * @since 0.8.0
	 *
	 * @param WP_REST_Request $request The Rest Request object.
	 * @return WP_Error|array Array of data on success, WP_Error on error.
	 */
	public function rest_setup_totp( $request ) {
		$user_id = $request['user_id'];
		$user    = get_user_by( 'id', $user_id );

		$key  = $request['key'];
		$code = preg_replace( '/\s+/', '', $request['code'] );

		if ( empty( $key ) ) {
			$pending_enrollment = $this->get_pending_enrollment( $user_id );
			if ( is_wp_error( $pending_enrollment ) ) {
				return $pending_enrollment;
			}

			$key = $pending_enrollment['key'];
		}

		if ( ! $this->is_valid_key_format( $key ) ) {
			return new WP_Error( 'invalid_key', __( 'Invalid Two Factor Authentication secret key.', 'two-factor' ), array( 'status' => 400 ) );
		}

		if ( ! $this->is_valid_key_length( $key ) ) {
			return new WP_Error(
				'invalid_key_length',
				sprintf(
					/* translators: 1: minimum secret key length in bytes, 2: maximum secret key length in bytes. */
					__( 'The secret key must decode to between %1$d and %2$d bytes.', 'two-factor' ),
					self::MIN_KEY_BYTES,
					self::MAX_KEY_BYTES
				),
				array( 'status' => 400 )
			);
		}

		if ( ! preg_match( '/^[0-9]{' . self::DEFAULT_DIGIT_COUNT . '}$/', $code ) || ! $this->is_valid_authcode( $key, $code ) ) {
			return new WP_Error( 'invalid_key_code', __( 'Invalid Two Factor Authentication code.', 'two-factor' ), array( 'status' => 400 ) );
		}

		if ( ! $this->set_user_totp_key( $user_id, $key ) ) {
			return new WP_Error( 'db_error', __( 'Unable to save Two Factor Authentication code. Please re-scan the QR code and enter the code provided by your application.', 'two-factor' ), array( 'status' => 500 ) );
		}

		delete_user_meta( $user_id, self::PENDING_ENROLLMENT_META_KEY );

		if ( $request->get_param( 'enable_provider' ) ) {
			$enabled_providers_before = Two_Factor_Core::get_enabled_providers_for_user( $user_id );

			if ( ! Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Totp' ) ) {
				return new WP_Error( 'db_error', __( 'Unable to enable TOTP provider for this user.', 'two-factor' ), array( 'status' => 500 ) );
			}

			Two_Factor_Core::notify_user_two_factor_settings_changed(
				$user,
				Two_Factor_Core::get_enabled_providers_for_user( $user_id ),
				$enabled_providers_before,
				false
			);
		}

		ob_start();
		$this->user_two_factor_options( $user );
		$html = ob_get_clean();

		return array(
			'success' => true,
			'html'    => $html,
		);
	}

	/**
	 * Begin a server-owned TOTP enrollment.
	 *
	 * A subsequent request replaces any pending enrollment for the user. The
	 * secret is returned only by this response and must be confirmed via /totp.
	 *
	 * @since 0.18.0
	 *
	 * @param WP_REST_Request $request The REST request object.
	 * @return array|WP_Error Enrollment details or an error.
	 */
	public function rest_begin_enrollment( $request ) {
		$user = get_user_by( 'id', $request['user_id'] );
		if ( ! $user ) {
			return new WP_Error( 'rest_user_invalid_id', __( 'Invalid user ID.', 'two-factor' ), array( 'status' => 404 ) );
		}

		$key        = $this->generate_key();
		$expires_at = self::time() + self::PENDING_ENROLLMENT_TTL;
		$pending    = array(
			'key'        => $key,
			'expires_at' => $expires_at,
		);

		if ( ! update_user_meta( $user->ID, self::PENDING_ENROLLMENT_META_KEY, $pending ) && get_user_meta( $user->ID, self::PENDING_ENROLLMENT_META_KEY, true ) !== $pending ) {
			return new WP_Error( 'db_error', __( 'Unable to begin Two Factor Authentication enrollment.', 'two-factor' ), array( 'status' => 500 ) );
		}

		return array(
			'secret'      => $key,
			'otpauth_uri' => self::generate_qr_code_url( $user, $key ),
			'expires_at'  => $expires_at,
		);
	}

	/**
	 * Get a user's unexpired pending enrollment.
	 *
	 * @since 0.18.0
	 *
	 * @param int $user_id User ID.
	 * @return array|WP_Error Pending enrollment or an error.
	 */
	private function get_pending_enrollment( $user_id ) {
		$pending = get_user_meta( $user_id, self::PENDING_ENROLLMENT_META_KEY, true );

		if ( ! is_array( $pending ) || empty( $pending['key'] ) || empty( $pending['expires_at'] ) ) {
			return new WP_Error( 'totp_enrollment_not_found', __( 'No pending TOTP enrollment was found.', 'two-factor' ), array( 'status' => 400 ) );
		}

		if ( self::time() >= $pending['expires_at'] ) {
			delete_user_meta( $user_id, self::PENDING_ENROLLMENT_META_KEY );

			return new WP_Error( 'totp_enrollment_expired', __( 'The pending TOTP enrollment has expired.', 'two-factor' ), array( 'status' => 400 ) );
		}

		return $pending;
	}

	/**
	 * Generates a URL that can be used to create a QR code.
	 *
	 * @since 0.8.0
	 *
	 * @param WP_User $user       The user to generate a URL for.
	 * @param string  $secret_key The secret key.
	 *
	 * @return string
	 */
	public static function generate_qr_code_url( $user, $secret_key ) {
		$issuer = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		/**
		 * Filters the Issuer for the TOTP.
		 *
		 * Must follow the TOTP format for a "issuer". Do not URL Encode.
		 *
		 * @since 0.8.0
		 *
		 * @see https://github.com/google/google-authenticator/wiki/Key-Uri-Format#issuer
		 *
		 * @param string $issuer The issuer for TOTP.
		 */
		$issuer = apply_filters( 'two_factor_totp_issuer', $issuer );

		/**
		 * Filters the Label for the TOTP.
		 *
		 * Must follow the TOTP format for a "label". Do not URL Encode.
		 *
		 * @since 0.4.7
		 *
		 * @see https://github.com/google/google-authenticator/wiki/Key-Uri-Format#label
		 *
		 * @param string  $totp_title The label for the TOTP.
		 * @param WP_User $user       The User object.
		 * @param string  $issuer     The issuer of the TOTP. This should be the prefix of the result.
		 */
		$totp_title = apply_filters( 'two_factor_totp_title', $issuer . ':' . $user->user_login, $user, $issuer );

		$totp_url = add_query_arg(
			array(
				'secret' => rawurlencode( $secret_key ),
				'issuer' => rawurlencode( $issuer ),
			),
			'otpauth://totp/' . rawurlencode( $totp_title )
		);

		/**
		 * Filters the TOTP generated URL.
		 *
		 * Must follow the TOTP format. Do not URL Encode.
		 *
		 * @since 0.8.0
		 *
		 * @see https://github.com/google/google-authenticator/wiki/Key-Uri-Format
		 *
		 * @param string  $totp_url The TOTP URL.
		 * @param WP_User $user     The user object.
		 */
		$totp_url = apply_filters( 'two_factor_totp_url', $totp_url, $user );
		$totp_url = esc_url_raw( $totp_url, array( 'otpauth' ) );

		return $totp_url;
	}

	/**
	 * Display TOTP options on the user settings page.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_User $user The current user being edited.
	 * @return void
	 *
	 * @codeCoverageIgnore
	 */
	public function user_two_factor_options( $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return;
		}

		$key = $this->get_user_totp_key( $user->ID );

		wp_localize_script(
			'two-factor-totp-admin',
			'twoFactorTotpAdmin',
			array(
				'restPath'        => Two_Factor_Core::REST_NAMESPACE . '/totp',
				'userId'          => $user->ID,
				'qrCodeAriaLabel' => __( 'Authenticator App QR Code', 'two-factor' ),
			)
		);
		wp_enqueue_script( 'two-factor-totp-admin' );

		?>
		<div id="two-factor-totp-options">
		<?php
		if ( empty( $key ) ) :
			$key      = $this->generate_key();
			$totp_url = $this->generate_qr_code_url( $user, $key );
			?>
			<p class="description">
				<?php esc_html_e( 'Please follow these steps in order to complete setup:', 'two-factor' ); ?>
			</p>
			<ol class="totp-steps">
				<li>
					<?php esc_html_e( 'Install an authenticator app on your desktop/laptop and/or phone. Popular examples are Microsoft Authenticator, Google Authenticator and Authy.', 'two-factor' ); ?>
				</li>
				<li>
					<?php esc_html_e( 'Scan this QR code using the app you installed:', 'two-factor' ); ?>
					<p id="two-factor-qr-code">
						<a href="<?php echo esc_url( $totp_url, array( 'otpauth' ) ); ?>">
							<?php esc_html_e( 'Loading…', 'two-factor' ); ?>
							<img src="<?php echo esc_url( admin_url( 'images/spinner.gif' ) ); ?>" alt="">
						</a>
					</p>
					<p>
						<?php
							esc_html_e(
								'If scanning isn\'t possible or doesn\'t work, click on the QR code or use the secret key shown below to add the account to your chosen app:',
								'two-factor'
							);
						?>
					</p>
					<p>
						<code><?php echo esc_html( $key ); ?></code>
					</p>
				</li>
				<li>
					<p><?php esc_html_e( 'Enter the code generated by the Authenticator app to complete the setup:', 'two-factor' ); ?></p>
					<p>
						<input type="hidden" id="two-factor-totp-key" name="two-factor-totp-key" value="<?php echo esc_attr( $key ); ?>">
						<label for="two-factor-totp-authcode">
							<?php esc_html_e( 'Authentication Code:', 'two-factor' ); ?>
							<?php
								/* translators: Example auth code. */
								$placeholder = sprintf( __( 'eg. %s', 'two-factor' ), '123456' );
							?>
							<input type="text" inputmode="numeric" name="two-factor-totp-authcode" id="two-factor-totp-authcode" class="input" value="" size="20" pattern="[0-9 ]*" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off">
						</label>
						<input type="submit" class="button totp-submit" name="two-factor-totp-submit" value="<?php esc_attr_e( 'Verify', 'two-factor' ); ?>">
					</p>
					<p class="description">
						<?php
						printf(
							/* translators: 1: server date and time */
							esc_html__( 'If the code is rejected, check that your web server time is accurate: %1$s. Your device and server times must match.', 'two-factor' ),
							sprintf(
								'<time class="two-factor-server-datetime-epoch" datetime="%1$s">%2$s (%3$s)</time>',
								esc_attr( wp_date( 'c' ) ),
								esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ),
								esc_html( wp_timezone_string() )
							)
						);
						?>
					</p>
				</li>
			</ol>
			<?php
			wp_localize_script(
				'two-factor-totp-qrcode',
				'twoFactorTotpQrcode',
				array(
					'totpUrl'     => $totp_url,
					'qrCodeLabel' => __( 'Authenticator App QR Code', 'two-factor' ),
				)
			);
			wp_enqueue_script( 'two-factor-totp-qrcode' );
			?>
		<?php else : ?>
			<p class="description success">
				<?php esc_html_e( 'An authenticator app is currently configured. You will need to re-scan the QR code on all devices if reset.', 'two-factor' ); ?>
			</p>
			<p>
				<button type="button" class="button button-secondary reset-totp-key hide-if-no-js">
					<?php esc_html_e( 'Reset authenticator app', 'two-factor' ); ?>
				</button>
			</p>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Get the TOTP secret key for a user.
	 *
	 * @since 0.2.0
	 *
	 * @param  int $user_id User ID.
	 *
	 * @return string
	 */
	public function get_user_totp_key( $user_id ) {
		return (string) get_user_meta( $user_id, self::SECRET_META_KEY, true );
	}

	/**
	 * Set the TOTP secret key for a user.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $key TOTP secret key.
	 *
	 * @return int|bool Meta ID if the key did not exist, true on update, false on failure.
	 */
	public function set_user_totp_key( $user_id, $key ) {
		return update_user_meta( $user_id, self::SECRET_META_KEY, $key );
	}

	/**
	 * Delete the TOTP secret key for a user.
	 *
	 * @since 0.2.0
	 *
	 * @param  int $user_id User ID.
	 *
	 * @return boolean If the key was deleted successfully.
	 */
	public function delete_user_totp_key( $user_id ) {
		delete_user_meta( $user_id, self::LAST_SUCCESSFUL_LOGIN_META_KEY );
		return delete_user_meta( $user_id, self::SECRET_META_KEY );
	}

	/**
	 * Check if the TOTP secret key has a proper format and length.
	 *
	 * The key must be base32 and decode to between MIN_KEY_BYTES and MAX_KEY_BYTES.
	 *
	 * @since 0.2.0
	 * @since 0.18.0 Key length must decode to between MIN_KEY_BYTES and MAX_KEY_BYTES bytes.
	 *
	 * @param  string $key TOTP secret key.
	 *
	 * @return boolean
	 */
	public function is_valid_key( $key ) {
		return $this->is_valid_key_format( $key ) && $this->is_valid_key_length( $key );
	}

	/**
	 * Check if the TOTP secret key contains only base32 characters.
	 *
	 * @param string $key TOTP secret key.
	 * @return boolean
	 */
	private function is_valid_key_format( $key ) {
		// The D modifier stops `$` from also matching before a trailing newline.
		$check = sprintf( '/^[%s]+$/D', self::$base_32_chars );

		return is_string( $key ) && 1 === preg_match( $check, $key );
	}

	/**
	 * Check if the TOTP secret key decodes to an allowed length.
	 *
	 * @param string $key TOTP secret key.
	 * @return boolean
	 */
	private function is_valid_key_length( $key ) {
		if ( ! is_string( $key ) ) {
			return false;
		}

		// Each base32 character holds 5 bits, and base32_decode() drops a partial trailing byte.
		$bytes = intdiv( strlen( $key ) * 5, 8 );

		return $bytes >= self::MIN_KEY_BYTES && $bytes <= self::MAX_KEY_BYTES;
	}

	/**
	 * Validates authentication.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 *
	 * @return bool Whether the user gave a valid code
	 */
	public function validate_authentication( $user ) {
		$code = $this->sanitize_code_from_request( 'authcode', self::DEFAULT_DIGIT_COUNT );
		if ( ! $code ) {
			return false;
		}

		return $this->validate_code_for_user( $user, $code );
	}

	/**
	 * Validates an authentication code for a given user, preventing re-use and older TOTP keys.
	 *
	 * @since 0.8.0
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 * @param string  $code The TOTP token to validate.
	 *
	 * @return bool Whether the code is valid for the user and a newer code has not been used.
	 */
	public function validate_code_for_user( $user, $code ) {
		$valid_timestamp = $this->get_authcode_valid_ticktime(
			$this->get_user_totp_key( $user->ID ),
			$code
		);

		if ( ! $valid_timestamp ) {
			return false;
		}

		$last_totp_login = (int) get_user_meta( $user->ID, self::LAST_SUCCESSFUL_LOGIN_META_KEY, true );

		// The TOTP authentication is not valid, if we've seen the same or newer code.
		if ( $last_totp_login && $last_totp_login >= $valid_timestamp ) {
			return false;
		}

		update_user_meta( $user->ID, self::LAST_SUCCESSFUL_LOGIN_META_KEY, $valid_timestamp );

		return true;
	}


	/**
	 * Checks if a given code is valid for a given key, allowing for a certain amount of time drift.
	 *
	 * @since 0.15.0
	 *
	 * @param string $key      The share secret key to use.
	 * @param string $authcode The code to test.
	 * @param string $hash      The hash used to calculate the code.
	 * @param int    $time_step The size of the time step.
	 *
	 * @return bool Whether the code is valid within the time frame.
	 */
	public static function is_valid_authcode( $key, $authcode, $hash = self::DEFAULT_CRYPTO, $time_step = self::DEFAULT_TIME_STEP_SEC ) {
		return (bool) self::get_authcode_valid_ticktime( $key, $authcode, $hash, $time_step );
	}

	/**
	 * Checks if a given code is valid for a given key, allowing for a certain amount of time drift.
	 *
	 * @since 0.15.0
	 *
	 * @param string $key      The share secret key to use.
	 * @param string $authcode The code to test.
	 * @param string $hash      The hash used to calculate the code.
	 * @param int    $time_step The size of the time step.
	 *
	 * @return false|int Returns the timestamp of the authcode on success, False otherwise.
	 */
	public static function get_authcode_valid_ticktime( $key, $authcode, $hash = self::DEFAULT_CRYPTO, $time_step = self::DEFAULT_TIME_STEP_SEC ) {
		/**
		 * Filter the maximum ticks to allow when checking valid codes.
		 *
		 * Ticks are the allowed offset from the correct time in 30 second increments,
		 * so the default of 4 allows codes that are two minutes to either side of server time.
		 *
		 * @since 0.2.0
		 * @deprecated 0.7.0 Use {@see 'two_factor_totp_time_step_allowance'} instead.
		 *
		 * @param int $max_ticks Max ticks of time correction to allow. Default 4.
		 */
		$max_ticks = apply_filters_deprecated( 'two-factor-totp-time-step-allowance', array( self::DEFAULT_TIME_STEP_ALLOWANCE ), '0.7.0', 'two_factor_totp_time_step_allowance' );

		/**
		 * Filters the maximum ticks to allow when checking valid codes.
		 *
		 * Ticks are the allowed offset from the correct time in 30 second increments,
		 * so the default of 4 allows codes that are two minutes to either side of server time.
		 *
		 * @since 0.7.0
		 *
		 * @param int $max_ticks Max ticks of time correction to allow. Default 4.
		 */
		$max_ticks = apply_filters( 'two_factor_totp_time_step_allowance', self::DEFAULT_TIME_STEP_ALLOWANCE );

		// Array of all ticks to allow, sorted using absolute value to test closest match first.
		$ticks = range( - $max_ticks, $max_ticks );
		usort( $ticks, array( __CLASS__, 'abssort' ) );

		$time = (int) floor( self::time() / $time_step );

		$digits = strlen( $authcode );

		foreach ( $ticks as $offset ) {
			$log_time = (int) ( $time + $offset );
			if ( hash_equals( self::calc_totp( $key, $log_time, $digits, $hash, $time_step ), $authcode ) ) {
				// Return the tick timestamp.
				return (int) ( $log_time * self::DEFAULT_TIME_STEP_SEC );
			}
		}

		return false;
	}

	/**
	 * Generates key
	 *
	 * @since 0.2.0
	 *
	 * @param int $bitsize Nume of bits to use for key.
	 *
	 * @return string $bitsize long string composed of available base32 chars.
	 */
	public static function generate_key( $bitsize = self::DEFAULT_KEY_BIT_SIZE ) {
		$bytes  = ceil( $bitsize / 8 );
		$secret = wp_generate_password( (int) $bytes, true, true );

		return self::base32_encode( $secret );
	}

	/**
	 * Pack stuff. We're currently only using this to pack integers, however the generic `pack` method can handle mixed.
	 *
	 * @since 0.2.0
	 *
	 * @param int $value The value to be packed.
	 *
	 * @return string Binary packed string.
	 */
	public static function pack64( int $value ): string {
		// Native 64-bit support (modern PHP on 64-bit builds).
		if ( 8 === PHP_INT_SIZE ) {
			return pack( 'J', $value );
		}

		// 32-bit PHP fallback
		$higher = ( $value >> 32 ) & 0xFFFFFFFF;
		$lower  = $value & 0xFFFFFFFF;

		return pack( 'NN', $higher, $lower );
	}

	/**
	 * Pad a short secret with bytes from the same until it's the correct length
	 * for hashing.
	 *
	 * @since 0.15.0
	 *
	 * @param string $secret Secret key to pad.
	 * @param int    $length Byte length of the desired padded secret.
	 *
	 * @throws InvalidArgumentException If the secret or length are invalid.
	 *
	 * @return string
	 */
	protected static function pad_secret( $secret, $length ) {
		if ( empty( $secret ) ) {
			throw new InvalidArgumentException( 'Secret must be non-empty!' );
		}

		$length = intval( $length );
		if ( $length <= 0 ) {
			throw new InvalidArgumentException( 'Padding length must be non-zero' );
		}

		return str_pad( $secret, $length, $secret, STR_PAD_RIGHT );
	}

	/**
	 * Calculate a valid code given the shared secret key
	 *
	 * @since 0.2.0
	 *
	 * @param string $key        The shared secret key to use for calculating code.
	 * @param mixed  $step_count The time step used to calculate the code, which is the floor of time() divided by step size.
	 * @param int    $digits     The number of digits in the returned code.
	 * @param string $hash       The hash used to calculate the code.
	 * @param int    $time_step  The size of the time step.
	 *
	 * @throws InvalidArgumentException If the hash type is invalid.
	 *
	 * @return string The totp code
	 */
	public static function calc_totp( $key, $step_count = false, $digits = self::DEFAULT_DIGIT_COUNT, $hash = self::DEFAULT_CRYPTO, $time_step = self::DEFAULT_TIME_STEP_SEC ) {
		$secret = self::base32_decode( $key );

		switch ( $hash ) {
			case 'sha1':
				$secret = self::pad_secret( $secret, 20 );
				break;
			case 'sha256':
				$secret = self::pad_secret( $secret, 32 );
				break;
			case 'sha512':
				$secret = self::pad_secret( $secret, 64 );
				break;
			default:
				throw new InvalidArgumentException( 'Invalid hash type specified!' );
		}

		if ( false === $step_count ) {
			$step_count = floor( self::time() / $time_step );
		}

		$timestamp = self::pack64( $step_count );

		$hash = hash_hmac( $hash, $timestamp, $secret, true );

		$offset = ord( $hash[ strlen( $hash ) - 1 ] ) & 0xf;

		$code = (
				( ( ord( $hash[ $offset + 0 ] ) & 0x7f ) << 24 ) |
				( ( ord( $hash[ $offset + 1 ] ) & 0xff ) << 16 ) |
				( ( ord( $hash[ $offset + 2 ] ) & 0xff ) << 8 ) |
				( ord( $hash[ $offset + 3 ] ) & 0xff )
			) % pow( 10, $digits );

		return str_pad( (string) $code, $digits, '0', STR_PAD_LEFT );
	}

	/**
	 * Whether this Two Factor provider is configured and available for the user specified.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 *
	 * @return boolean
	 */
	public function is_available_for_user( $user ) {
		// Only available if the secret key has been saved for the user.
		$key = $this->get_user_totp_key( $user->ID );

		return ! empty( $key );
	}

	/**
	 * Prints the form that prompts the user to authenticate.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_User $user WP_User object of the logged-in user.
	 *
	 * @codeCoverageIgnore
	 */
	public function authentication_page( $user ) {
		require_once ABSPATH . '/wp-admin/includes/template.php';

		?>
		<?php
		/** This action is documented in providers/class-two-factor-backup-codes.php */
		do_action( 'two_factor_before_authentication_prompt', $this );
		?>
		<p class="two-factor-prompt">
			<?php esc_html_e( 'Enter the code generated by your authenticator app.', 'two-factor' ); ?>
		</p>
		<?php
		/** This action is documented in providers/class-two-factor-backup-codes.php */
		do_action( 'two_factor_after_authentication_prompt', $this );
		?>
		<p>
			<label for="authcode"><?php esc_html_e( 'Authentication Code:', 'two-factor' ); ?></label>
			<input type="text" inputmode="numeric" name="authcode" id="authcode" class="input authcode" value="" size="20" pattern="[0-9 ]*" placeholder="123 456" autocomplete="one-time-code" data-digits="<?php echo esc_attr( (string) self::DEFAULT_DIGIT_COUNT ); ?>"<?php echo esc_attr( $this->is_authcode_auto_submit_enabled() ? '' : ' data-no-auto-submit' ); ?>>
		</p>
		<?php
		/** This action is documented in providers/class-two-factor-backup-codes.php */
		do_action( 'two_factor_after_authentication_input', $this );
		?>
		<?php
		wp_enqueue_script( 'two-factor-login' );

		submit_button( __( 'Verify', 'two-factor' ) );
	}

	/**
	 * Returns a base32 encoded string.
	 *
	 * @since 0.2.0
	 *
	 * @param string $input String to be encoded using base32.
	 *
	 * @return string base32 encoded string without padding.
	 */
	public static function base32_encode( $input ) {
		if ( empty( $input ) ) {
			return '';
		}

		$binary_string = '';

		foreach ( str_split( $input ) as $character ) {
			$binary_string .= str_pad( base_convert( (string) ord( $character ), 10, 2 ), 8, '0', STR_PAD_LEFT );
		}

		$five_bit_sections = str_split( $binary_string, 5 );
		$base32_string     = '';

		foreach ( $five_bit_sections as $five_bit_section ) {
			$base32_string .= self::$base_32_chars[ (int) base_convert( str_pad( $five_bit_section, 5, '0' ), 2, 10 ) ];
		}

		return $base32_string;
	}

	/**
	 * Decode a base32 string and return a binary representation
	 *
	 * @since 0.2.0
	 *
	 * @param string $base32_string The base 32 string to decode.
	 *
	 * @throws Exception If string contains non-base32 characters.
	 *
	 * @return string Binary representation of decoded string
	 */
	public static function base32_decode( $base32_string ) {

		$base32_string = strtoupper( $base32_string );

		if ( ! preg_match( '/^[' . self::$base_32_chars . ']+$/', $base32_string, $match ) ) {
			throw new Exception( 'Invalid characters in the base32 string.' );
		}

		$l      = strlen( $base32_string );
		$n      = 0;
		$j      = 0;
		$binary = '';

		for ( $i = 0; $i < $l; $i++ ) {

			$n  = $n << 5; // Move buffer left by 5 to make room.
			$n  = $n + strpos( self::$base_32_chars, $base32_string[ $i ] );    // Add value into buffer.
			$j += 5; // Keep track of number of bits in buffer.

			if ( $j >= 8 ) {
				$j      -= 8;
				$binary .= chr( ( $n & ( 0xFF << $j ) ) >> $j );
			}
		}

		return $binary;
	}

	/**
	 * Used with usort to sort an array by distance from 0
	 *
	 * @since 0.2.0
	 *
	 * @param int $a First array element.
	 * @param int $b Second array element.
	 *
	 * @return int -1, 0, or 1 as needed by usort
	 */
	private static function abssort( $a, $b ) {
		$a = abs( $a );
		$b = abs( $b );
		if ( $a === $b ) {
			return 0;
		}
		return ( $a < $b ) ? -1 : 1;
	}

	/**
	 * Return user meta keys to delete during plugin uninstall.
	 *
	 * @since 0.10.0
	 *
	 * @return array
	 */
	public static function uninstall_user_meta_keys() {
		return array(
			self::SECRET_META_KEY,
			self::LAST_SUCCESSFUL_LOGIN_META_KEY,
			self::PENDING_ENROLLMENT_META_KEY,
		);
	}

	/**
	 * Return the user meta keys that the personal data eraser should delete.
	 *
	 * Nothing is erased. The secret key is kept because erasing it would
	 * disable the provider on an account that still exists. The last
	 * successful login timestamp is kept with it because it still blocks
	 * reuse of the most recent code, so erasing it would briefly weaken
	 * replay protection. Both are reported as retained by the eraser.
	 *
	 * @since 0.18.0
	 *
	 * @return array
	 */
	public static function privacy_eraser_user_meta_keys() {
		return array();
	}

	/**
	 * Return the personal data stored for a user for the exporter.
	 *
	 * The secret key is never included, the credential is only described.
	 *
	 * @since 0.18.0
	 *
	 * @param WP_User $user WP_User object of the user.
	 * @return array
	 */
	public function privacy_export_data( $user ) {
		$data = array();

		if ( ! $this->get_user_totp_key( $user->ID ) ) {
			return $data;
		}

		$data[] = array(
			'name'  => __( 'Authenticator app (TOTP)', 'two-factor' ),
			'value' => __( 'Configured', 'two-factor' ),
		);

		$last_login = (int) get_user_meta( $user->ID, self::LAST_SUCCESSFUL_LOGIN_META_KEY, true );
		if ( $last_login ) {
			$data[] = array(
				'name'  => __( 'Last successful TOTP verification', 'two-factor' ),
				'value' => Two_Factor_Core::format_privacy_timestamp( $last_login ),
			);
		}

		return $data;
	}
}
