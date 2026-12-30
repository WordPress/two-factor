<?php
/**
 * Two Factor Core Class Tests.
 *
 * @package Two_Factor
 */

/**
 * Class Test_ClassTwoFactorCore
 *
 * @package Two_Factor
 * @group core
 */
class Test_ClassTwoFactorCore extends WP_UnitTestCase {

	/**
	 * Original User ID set in set_up().
	 *
	 * @var int
	 */
	private $old_user_id;

	/**
	 * Set up error handling before test suite.
	 *
	 * @see WP_UnitTestCase_Base::set_up_before_class()
	 */
	public static function wpSetUpBeforeClass() {
		set_error_handler( array( 'Test_ClassTwoFactorCore', 'error_handler' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		add_action( 'set_auth_cookie', array( __CLASS__, 'set_auth_cookie' ) );
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'set_logged_in_cookie' ) );

		// Several tests exercise failed nonce verification; keep them out of the error log.
		add_filter( 'two_factor_log_login_nonce_failures', '__return_false' );
	}

	/**
	 * Clean up error settings after test suite.
	 *
	 * @see WP_UnitTestCase_Base::tear_down_after_class()
	 */
	public static function wpTearDownAfterClass() {
		restore_error_handler();
		remove_action( 'set_auth_cookie', array( __CLASS__, 'set_auth_cookie' ) );
		remove_action( 'set_logged_in_cookie', array( __CLASS__, 'set_logged_in_cookie' ) );
		remove_filter( 'two_factor_log_login_nonce_failures', '__return_false' );
	}

	/**
	 * Cleanup after each test.
	 */
	public function tearDown(): void {
		parent::tearDown();

		unset( $_COOKIE[ AUTH_COOKIE ], $_COOKIE[ LOGGED_IN_COOKIE ] );

		// Remove the plugin's send_auth_cookies block that filter_authenticate installs,
		// so it does not leak into subsequent tests that expect cookies to be settable.
		remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );

		// get_dummy_user() -- used throughout this file purely as a fixture helper --
		// goes through user_two_factor_options_update(), which now always emails the
		// account owner. Without this, mail sent as a side effect of unrelated fixture
		// setup piles up in the shared mock_sent log and inflates the count for whichever
		// later test happens to assert on it.
		reset_phpmailer_instance();
	}

	/**
	 * Print error messages and return true if error is a notice
	 *
	 * @param integer $errno error number.
	 * @param string  $errstr error message text.
	 *
	 * @return boolean
	 */
	public static function error_handler( $errno, $errstr ) {
		if ( E_USER_NOTICE !== $errno ) {
			echo 'Received a non-notice error: ' . esc_html( $errstr );

			return false;
		}

		return true;
	}

	/**
	 * Simulate the auth cookie having being sent.
	 *
	 * @param string $auth_cookie Auth cookie value.
	 */
	public static function set_auth_cookie( $auth_cookie ) {
		$_COOKIE[ AUTH_COOKIE ] = $auth_cookie;
	}

	/**
	 * Simulate the logged_in cookie having being sent.
	 *
	 * @param string $logged_in_cookie Logged in cookie value.
	 */
	public static function set_logged_in_cookie( $logged_in_cookie ) {
		$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
	}

	/**
	 * Get a dummy user object.
	 *
	 * @param array $meta_key authentication method.
	 *
	 * @return WP_User
	 */
	public function get_dummy_user( $meta_key = array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) ) {
		$user              = new WP_User( self::factory()->user->create() );
		$this->old_user_id = get_current_user_id();
		wp_set_current_user( $user->ID );

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = $meta_key;

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		return $user;
	}

	/**
	 * Clean up the dummy user object data.
	 */
	public function clean_dummy_user() {
		unset( $_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] );

		$key = '_nonce_user_two_factor_options';
		unset( $_REQUEST[ $key ] );
		unset( $_POST[ $key ] );
	}

	/**
	 * Run a callable that may call wp_safe_redirect() + exit.
	 *
	 * Intercepts the redirect via the wp_redirect filter to throw a
	 * Two_Factor_Redirect_Exception, preventing exit() from terminating the
	 * test process. Also captures and discards any output produced.
	 *
	 * @param callable $callback Code that may trigger a redirect.
	 * @return string|null The intercepted redirect URL, or null if no redirect occurred.
	 */
	private function do_redirect_callable( $callback ) {
		$intercepted_url = null;
		$redirect_filter = function ( $location ) {
			throw new Two_Factor_Redirect_Exception( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
		add_filter( 'wp_redirect', $redirect_filter, PHP_INT_MAX );
		ob_start();
		try {
			$callback();
		} catch ( Two_Factor_Redirect_Exception $e ) {
			$intercepted_url = $e->getMessage();
		} finally {
			ob_end_clean();
			remove_filter( 'wp_redirect', $redirect_filter, PHP_INT_MAX );
		}
		return $intercepted_url;
	}

	/**
	 * Reset stored profile errors between tests.
	 */
	private function reset_profile_errors() {
		$reflection = new ReflectionClass( Two_Factor_Core::class );
		$prop       = $reflection->getProperty( 'profile_errors' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, array() );
	}

	/**
	 * Render the user two-factor settings UI and return the markup.
	 *
	 * @param WP_User $user User instance.
	 * @return string
	 */
	private function render_user_two_factor_options( WP_User $user ) {
		$this->reset_profile_errors();

		$ob_level = ob_get_level();
		ob_start();

		try {
			Two_Factor_Core::user_two_factor_options( $user );
			return ob_get_clean();
		} finally {
			// If user_two_factor_options() aborted early, close only the buffer
			// this helper opened and clear the static profile errors, so a leaked
			// buffer or stale error state can't bleed into later tests.
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			$this->reset_profile_errors();
		}
	}

	/**
	 * Verify adding hooks.
	 *
	 * @covers Two_Factor_Core::add_hooks
	 */
	public function test_add_hooks() {
		Two_Factor_Core::add_hooks( new Two_Factor_Compat() );

		$this->assertGreaterThan(
			0,
			has_action(
				'init',
				array( 'Two_Factor_Core', 'get_providers' )
			)
		);
		$this->assertGreaterThan(
			0,
			has_action(
				'login_form_validate_2fa',
				array( 'Two_Factor_Core', 'login_form_validate_2fa' )
			)
		);
	}

	/**
	 * Verify provider list is not empty.
	 *
	 * @covers Two_Factor_Core::get_providers
	 */
	public function test_get_providers_not_empty() {
		$this->assertNotEmpty( Two_Factor_Core::get_providers() );
	}

	/**
	 * Verify provider class exists.
	 *
	 * @covers Two_Factor_Core::get_providers
	 */
	public function test_get_providers_class_exists() {
		$result = Two_Factor_Core::get_providers();

		foreach ( array_keys( $result ) as $class ) {
			$this->assertNotNull( class_exists( $class ) );
		}
	}

	/**
	 * Test fetching user functionality.
	 *
	 * @covers Two_Factor_Core::fetch_user
	 */
	public function test_fetch_user() {
		$this->assertFalse( Two_Factor_Core::fetch_user( null ) );

		$logged_in = self::factory()->user->create_and_get();
		wp_set_current_user( $logged_in->ID );

		$fetched = Two_Factor_Core::fetch_user( null );
		$this->assertSame( $logged_in->ID, $fetched->ID );

		$logged_out = self::factory()->user->create_and_get();

		$fetched = Two_Factor_Core::fetch_user( $logged_out->ID );
		$this->assertSame( $logged_out->ID, $fetched->ID );

		$fetched = Two_Factor_Core::fetch_user( $logged_out );
		$this->assertSame( $logged_out->ID, $fetched->ID );
	}

	/**
	 * Verify enabled providers for non-logged-in user.
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 */
	public function test_get_enabled_providers_for_user_not_logged_in() {
		$this->assertEmpty( Two_Factor_Core::get_enabled_providers_for_user() );
	}

	/**
	 * Verify enabled providers for logged-in user.
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 */
	public function test_get_enabled_providers_for_user_logged_in() {
		$user        = new WP_User( self::factory()->user->create() );
		$old_user_id = get_current_user_id();
		wp_set_current_user( $user->ID );

		$this->assertEmpty( Two_Factor_Core::get_enabled_providers_for_user() );

		wp_set_current_user( $old_user_id );
	}

	/**
	 * Verify enabled providers for logged-in user and set provider.
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 * @covers Two_Factor_Core::fetch_user
	 */
	public function test_get_enabled_providers_for_user_logged_in_and_set_provider() {
		$user = $this->get_dummy_user();

		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		// Revert back to the previous user.
		wp_set_current_user( $this->old_user_id );

		// Verify the counts are still correct for that user ID.
		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		$this->clean_dummy_user();
	}

	/**
	 * Verify enabled providers for invalid input is empty.
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 * @covers Two_Factor_Core::fetch_user
	 */
	public function test_get_enabled_providers_for_user_bad_input() {
		$user = $this->get_dummy_user();

		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		// Check that checking for an invalid input returns 0.
		$this->assertCount( 0, Two_Factor_Core::get_available_providers_for_user( 'bad-input' ) );
		$this->assertCount( 0, Two_Factor_Core::get_enabled_providers_for_user( 'bad-input' ) );

		$this->clean_dummy_user();
	}

	/**
	 * Verify enabled providers for logged-in user and set incorrect provider.
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_get_enabled_providers_for_user_logged_in_and_set_provider_bad_enabled() {
		$user = $this->get_dummy_user( 'test_badness' );

		$this->assertEmpty( Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertEmpty( Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		wp_set_current_user( $this->old_user_id );
		$this->clean_dummy_user();
	}

	/**
	 * Verify available providers for not-logged-in user.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_not_logged_in() {
		$this->assertEmpty( Two_Factor_Core::get_available_providers_for_user() );
	}

	/**
	 * Verify available providers for logged-in user.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_logged_in() {
		$user        = new WP_User( self::factory()->user->create() );
		$old_user_id = get_current_user_id();
		wp_set_current_user( $user->ID );

		$this->assertEmpty( Two_Factor_Core::get_available_providers_for_user() );

		wp_set_current_user( $old_user_id );
	}

	/**
	 * Verify that if a user has a non-existent provider set, that it
	 * swaps to email instead, rather than treating the user as having
	 * no methods enabled.
	 */
	public function test_deprecated_provider_for_user() {
		$user = $this->get_dummy_user();

		// Set the dummy user with a non-existent provider.
		update_user_meta(
			$user->ID,
			Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY,
			array(
				'Two_Factor_Deprecated',
			)
		);

		// This should fail back to `Two_Factor_Email` then.
		$this->assertEquals(
			array(
				'Two_Factor_Email',
			),
			array_keys( Two_Factor_Core::get_available_providers_for_user( $user ) )
		);

		// Set the dummy user with a non-existent provider and a valid one.
		update_user_meta(
			$user->ID,
			Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY,
			array(
				'Two_Factor_Deprecated',
				'Two_Factor_Dummy',
			)
		);

		// This time it should just strip out the invalid one, and not inject a new one.
		$this->assertEquals(
			array(
				'Two_Factor_Dummy',
			),
			array_keys( Two_Factor_Core::get_available_providers_for_user( $user ) )
		);

		$this->clean_dummy_user();
	}

	/**
	 * Verify primary provider for not-logged-in user.
	 *
	 * @covers Two_Factor_Core::get_primary_provider_for_user
	 */
	public function test_get_primary_provider_for_user_not_logged_in() {
		$this->assertEmpty( Two_Factor_Core::get_primary_provider_for_user() );
	}

	/**
	 * Malformed `_two_factor_provider` meta (array or object) must not fatal when the
	 * primary provider is resolved; resolution fails closed to an available provider.
	 *
	 * @see https://github.com/WordPress/two-factor/issues/944
	 *
	 * @covers Two_Factor_Core::get_primary_provider_for_user
	 * @covers Two_Factor_Core::get_primary_provider_key_selected_for_user
	 *
	 * @dataProvider data_malformed_primary_provider_meta
	 *
	 * @param mixed $malformed Malformed stored primary-provider value.
	 */
	public function test_get_primary_provider_for_user_handles_malformed_primary_meta( $malformed ) {
		$user = new WP_User( self::factory()->user->create() );

		// Two available providers are needed to reach the stored-primary lookup; with only one,
		// resolution short-circuits to that provider and never touches the malformed value.
		Two_Factor_Totp::get_instance()->set_user_totp_key( $user->ID, 'foo' );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

		$this->assertCount( 2, Two_Factor_Core::get_available_providers_for_user( $user ), 'Two providers are available.' );

		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, $malformed );

		$provider = Two_Factor_Core::get_primary_provider_for_user( $user->ID );

		$this->assertNotWPError( $provider, 'Malformed primary meta does not surface an error.' );
		$this->assertInstanceOf( Two_Factor_Provider::class, $provider, 'Resolution falls back to an available provider.' );
		$this->assertContains(
			$provider->get_key(),
			array( 'Two_Factor_Totp', 'Two_Factor_Email' ),
			'The fallback is one of the available providers.'
		);
	}

	/**
	 * Data provider of malformed non-scalar primary-provider meta values.
	 *
	 * @return array[]
	 */
	public function data_malformed_primary_provider_meta() {
		return array(
			'array'        => array( array( 'Two_Factor_Totp' ) ),
			'nested array' => array( array( array( 'Two_Factor_Totp' ) ) ),
			'object'       => array( (object) array( 'key' => 'Two_Factor_Totp' ) ),
		);
	}

	/**
	 * Malformed `_two_factor_enabled_providers` meta (scalar or object) must not fatal
	 * when enabled providers are resolved; it normalizes to an empty list.
	 *
	 * @see https://github.com/WordPress/two-factor/issues/941
	 *
	 * @covers Two_Factor_Core::get_enabled_providers_for_user
	 *
	 * @dataProvider data_malformed_enabled_providers_meta
	 *
	 * @param mixed $malformed Malformed stored enabled-providers value.
	 */
	public function test_get_enabled_providers_for_user_handles_malformed_stored_meta( $malformed ) {
		$user = new WP_User( self::factory()->user->create() );

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, $malformed );

		$enabled = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );

		$this->assertIsArray( $enabled, 'Enabled providers resolve to an array.' );
		$this->assertEmpty( $enabled, 'A malformed stored value yields no enabled providers.' );
	}

	/**
	 * Data provider of malformed enabled-providers meta values.
	 *
	 * @return array[]
	 */
	public function data_malformed_enabled_providers_meta() {
		return array(
			'string'  => array( 'Two_Factor_Email' ),
			'integer' => array( 12345 ),
			'object'  => array( (object) array( 'x' => 1 ) ),
		);
	}

	/**
	 * Verify not-logged-in-user is using two facator.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_not_logged_in() {
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor() );
	}

	/**
	 * The two_factor_is_required_for_user filter can bypass an enabled provider.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_filter_can_bypass() {
		$user = $this->get_dummy_user();

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user->ID ), 'Default is true when a provider is enabled.' );

		add_filter( 'two_factor_is_required_for_user', '__return_false' );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user->ID ), 'Filter returning false bypasses two-factor.' );
		remove_filter( 'two_factor_is_required_for_user', '__return_false' );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user->ID ), 'Behavior restored after removing the filter.' );

		$this->clean_dummy_user();
	}

	/**
	 * The two_factor_is_required_for_user filter can force the requirement on.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_filter_can_require() {
		$user_id = self::factory()->user->create();

		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ), 'Default is false without a provider.' );

		add_filter( 'two_factor_is_required_for_user', '__return_true' );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user_id ), 'Filter returning true forces the requirement.' );
		remove_filter( 'two_factor_is_required_for_user', '__return_true' );
	}

	/**
	 * A user without any provider is not using two-factor by default.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_without_provider() {
		$user_id = self::factory()->user->create();

		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ), 'Default is false without a provider.' );
	}

	/**
	 * The filter receives the resolved WP_User and the provider-based default.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_filter_args() {
		$user          = $this->get_dummy_user();
		$plain_user_id = self::factory()->user->create();

		$received = null;
		$callback = function ( $is_required, $filter_user ) use ( &$received ) {
			$received = array( $is_required, $filter_user );
			return $is_required;
		};

		add_filter( 'two_factor_is_required_for_user', $callback, 10, 2 );
		Two_Factor_Core::is_user_using_two_factor( $user->ID ); // Called with an ID on purpose.

		$this->assertNotNull( $received, 'Filter was applied.' );
		$this->assertTrue( $received[0], 'Default reflects the enabled provider.' );
		$this->assertInstanceOf( WP_User::class, $received[1], 'Second argument is a WP_User even when called with an ID.' );
		$this->assertSame( $user->ID, $received[1]->ID );

		Two_Factor_Core::is_user_using_two_factor( $plain_user_id );
		remove_filter( 'two_factor_is_required_for_user', $callback, 10 );

		$this->assertFalse( $received[0], 'Default reflects the missing provider.' );
		$this->assertInstanceOf( WP_User::class, $received[1], 'Second argument is still a WP_User for users without providers.' );
		$this->assertSame( $plain_user_id, $received[1]->ID );

		$this->clean_dummy_user();
	}

	/**
	 * The filter is not applied when no user can be resolved.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_filter_not_applied_without_user() {
		wp_set_current_user( 0 );

		$filter_calls = 0;
		$callback     = function ( $is_required ) use ( &$filter_calls ) {
			++$filter_calls;
			return $is_required;
		};

		add_filter( 'two_factor_is_required_for_user', $callback, 10, 2 );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor(), 'No user resolves to false regardless of the filter.' );
		remove_filter( 'two_factor_is_required_for_user', $callback, 10 );

		$this->assertSame( 0, $filter_calls, 'Filter is short-circuited when no user resolves.' );
	}

	/**
	 * Bypassing via the filter carries through the login flow.
	 *
	 * Asserts both directions: without the filter a 2FA user has auth cookies
	 * blocked (so the second factor can be completed first), and with the bypass
	 * filter that block is never installed, so the login proceeds without 2FA.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_filter_authenticate_respects_bypass_filter() {
		$user_2fa_enabled = $this->get_dummy_user();

		// The WP test framework registers __return_false on send_auth_cookies at priority 10 to
		// prevent real cookies from being set during tests. Check for the plugin's specific
		// __return_false callback at PHP_INT_MAX (see Two_Factor_Core::filter_authenticate).
		$has_plugin_cookie_block = function () {
			global $wp_filter;

			if (
				! isset( $wp_filter['send_auth_cookies'] ) ||
				! $wp_filter['send_auth_cookies'] instanceof WP_Hook ||
				empty( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ] )
			) {
				return false;
			}

			foreach ( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ] as $cb ) {
				if ( '__return_false' === $cb['function'] ) {
					return true;
				}
			}
			return false;
		};

		// Control: without the bypass filter, a 2FA user should have auth cookies blocked.
		Two_Factor_Core::filter_authenticate( $user_2fa_enabled );
		$this->assertTrue(
			$has_plugin_cookie_block(),
			'Without the bypass filter, a 2FA user should have auth cookies blocked.'
		);
		remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );

		// With the bypass filter, the block is never installed and login proceeds without 2FA.
		add_filter( 'two_factor_is_required_for_user', '__return_false' );
		Two_Factor_Core::filter_authenticate( $user_2fa_enabled );
		remove_filter( 'two_factor_is_required_for_user', '__return_false' );

		$this->assertFalse(
			$has_plugin_cookie_block(),
			'Bypassed user login should not block auth cookies.'
		);

		$this->clean_dummy_user();
	}

	/**
	 * Whether the plugin currently prevents WP core from sending the auth cookies.
	 *
	 * The WP test framework registers __return_false on send_auth_cookies at priority 10, so look
	 * for the plugin's own callback at PHP_INT_MAX (see Two_Factor_Core::filter_authenticate).
	 *
	 * @return bool
	 */
	private function has_plugin_cookie_block() {
		global $wp_filter;

		return isset( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ]['__return_false'] );
	}

	/**
	 * A provider that authenticated the user as part of the login completes the login
	 * without the two-factor prompt.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::has_pre_authenticated_provider
	 * @covers Two_Factor_Core::filter_pre_authenticated_session_information
	 * @covers Two_Factor_Core::complete_pre_authenticated_login
	 * @covers Two_Factor_Core::wp_login
	 */
	public function test_pre_authenticated_provider_completes_login() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'username',
				'user_pass'  => 'password',
			)
		);
		Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Dummy' );

		$session_manager = WP_Session_Tokens::get_instance( $user_id );
		$this->assertCount( 0, $session_manager->get_all(), 'No user sessions are present first' );

		$pre_authenticate = function ( $provider_key, $user ) use ( $user_id ) {
			return $user_id === $user->ID ? 'Two_Factor_Dummy' : $provider_key;
		};
		add_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate, 10, 2 );

		$authenticated = array();
		$record        = function ( $user, $provider ) use ( &$authenticated ) {
			$authenticated[] = array( $user->ID, $provider->get_key() );
		};
		add_action( 'two_factor_user_authenticated', $record, 10, 2 );

		// Without the pre-authenticated provider, this would print the two-factor prompt and exit.
		$user = wp_signon(
			array(
				'user_login'    => 'username',
				'user_password' => 'password',
			)
		);

		remove_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate, 10 );
		remove_action( 'two_factor_user_authenticated', $record, 10 );

		$this->assertInstanceOf( WP_User::class, $user, 'The user is logged in' );
		$this->assertSame( $user_id, $user->ID, 'The right user is logged in' );
		$this->assertFalse( $this->has_plugin_cookie_block(), 'WP core is free to send the auth cookies' );
		$this->assertSame( array( array( $user_id, 'Two_Factor_Dummy' ) ), $authenticated, 'two_factor_user_authenticated fired once' );

		$sessions = array_values( $session_manager->get_all() );
		$this->assertCount( 1, $sessions, 'The session of the login is kept' );
		$this->assertSame( 'Two_Factor_Dummy', $sessions[0]['two-factor-provider'], 'The session records the provider' );
		$this->assertEqualsWithDelta( time(), $sessions[0]['two-factor-login'], 5, 'The session is a two-factor session' );

		$this->assertFalse(
			has_filter( 'attach_session_information', array( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) ),
			'The session filter is removed once the login is complete'
		);

		// Later sessions of the same request are not two-factor sessions.
		$session_manager->create( time() + HOUR_IN_SECONDS );
		$sessions = array_values( $session_manager->get_all() );
		$this->assertCount( 2, $sessions );
		$this->assertArrayNotHasKey( 'two-factor-login', $sessions[1], 'Only the session of the login is flagged' );

		$session_manager->destroy_all();
	}

	/**
	 * A pre-authenticated login ends a two-factor prompt that is still open, and keeps the failed attempts.
	 *
	 * @covers Two_Factor_Core::complete_pre_authenticated_login
	 */
	public function test_pre_authenticated_login_deletes_login_nonce_and_keeps_failed_attempts() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'username',
				'user_pass'  => 'password',
			)
		);
		Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Dummy' );

		// Someone left a prompt open, after two wrong codes.
		$login_nonce  = Two_Factor_Core::create_login_nonce( $user_id );
		$last_failure = time() - MINUTE_IN_SECONDS;
		update_user_meta( $user_id, Two_Factor_Core::USER_RATE_LIMIT_KEY, $last_failure );
		update_user_meta( $user_id, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 2 );

		$this->assertTrue( Two_Factor_Core::verify_login_nonce( $user_id, $login_nonce['key'] ), 'The open prompt works first' );

		$pre_authenticate = function () {
			return 'Two_Factor_Dummy';
		};
		add_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );

		$user = wp_signon(
			array(
				'user_login'    => 'username',
				'user_password' => 'password',
			)
		);

		remove_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );

		$this->assertInstanceOf( WP_User::class, $user, 'The user is logged in' );
		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ), 'The login nonce is deleted' );
		$this->assertFalse( Two_Factor_Core::verify_login_nonce( $user_id, $login_nonce['key'] ), 'The open prompt no longer works' );
		$this->assertSame( $last_failure, (int) get_user_meta( $user_id, Two_Factor_Core::USER_RATE_LIMIT_KEY, true ), 'The time of the last failure is kept' );
		$this->assertSame( 2, (int) get_user_meta( $user_id, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ), 'The failed attempts are kept' );

		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}

	/**
	 * A pre-authenticated provider lifts a cookie block left by an earlier authentication in the same request.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::has_pre_authenticated_provider
	 */
	public function test_pre_authenticated_provider_lifts_earlier_cookie_block() {
		$user = $this->get_dummy_user();

		Two_Factor_Core::filter_authenticate( $user );
		$this->assertTrue( $this->has_plugin_cookie_block(), 'A two-factor user has auth cookies blocked' );

		$pre_authenticate = function () {
			return 'Two_Factor_Dummy';
		};
		add_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );
		$result = Two_Factor_Core::filter_authenticate( $user );
		remove_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );

		$this->assertSame( $user, $result );
		$this->assertFalse( $this->has_plugin_cookie_block(), 'The pre-authenticated login is free to send auth cookies' );

		// Authenticating again without the provider asks for the second factor again.
		Two_Factor_Core::filter_authenticate( $user );
		$this->assertTrue( $this->has_plugin_cookie_block(), 'The next authentication is blocked again' );
		$this->assertSame(
			array(),
			Two_Factor_Core::filter_pre_authenticated_session_information( array(), $user->ID ),
			'A stale pre-authentication does not flag the session'
		);

		remove_filter( 'attach_session_information', array( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) );
		$this->clean_dummy_user();
	}

	/**
	 * A pre-authenticated provider that the user cannot use is ignored.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::has_pre_authenticated_provider
	 * @covers Two_Factor_Core::filter_pre_authenticated_session_information
	 *
	 * @dataProvider data_ignored_pre_authenticated_providers
	 *
	 * @param mixed $provider_key What the filter returns.
	 */
	public function test_pre_authenticated_provider_is_ignored( $provider_key ) {
		$user = $this->get_dummy_user();

		$pre_authenticate = function () use ( $provider_key ) {
			return $provider_key;
		};
		add_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );
		Two_Factor_Core::filter_authenticate( $user );
		remove_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );

		$this->assertTrue( $this->has_plugin_cookie_block(), 'The user still has to pass the two-factor prompt' );
		$this->assertFalse(
			has_filter( 'attach_session_information', array( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) ),
			'The session is not going to be flagged'
		);
		$this->assertSame(
			array(),
			Two_Factor_Core::filter_pre_authenticated_session_information( array(), $user->ID ),
			'The session is not flagged'
		);

		$this->clean_dummy_user();
	}

	/**
	 * Values of the `two_factor_pre_authenticated_provider` filter that must not complete a login.
	 *
	 * @return array
	 */
	public function data_ignored_pre_authenticated_providers() {
		return array(
			'default'                      => array( null ),
			'provider the user lacks'      => array( 'Two_Factor_Email' ),
			'provider that does not exist' => array( 'Not_A_Provider' ),
			'empty string'                 => array( '' ),
			'not a provider key'           => array( true ),
		);
	}

	/**
	 * The pre-authenticated provider is not asked for when the user does not use two-factor.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::wp_login
	 * @covers Two_Factor_Core::complete_pre_authenticated_login
	 */
	public function test_pre_authenticated_provider_needs_two_factor_user() {
		$user = self::factory()->user->create_and_get();

		$calls            = 0;
		$pre_authenticate = function () use ( &$calls ) {
			++$calls;
			return 'Two_Factor_Dummy';
		};
		$action           = new MockAction();
		add_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );
		add_action( 'two_factor_user_authenticated', array( $action, 'action' ) );

		Two_Factor_Core::filter_authenticate( $user );
		Two_Factor_Core::wp_login( $user->user_login, $user );

		remove_filter( 'two_factor_pre_authenticated_provider', $pre_authenticate );
		remove_action( 'two_factor_user_authenticated', array( $action, 'action' ) );

		$this->assertSame( 0, $calls, 'The filter does not run' );
		$this->assertSame( 0, $action->get_call_count(), 'It was not a two-factor login' );
		$this->assertFalse( $this->has_plugin_cookie_block() );
	}

	/**
	 * Verify the login URL.
	 *
	 * @covers Two_Factor_Core::login_url
	 */
	public function test_login_url() {
		$this->assertStringContainsString( 'wp-login.php', Two_Factor_Core::login_url() );

		$this->assertStringContainsString(
			'paramencoded=%2F%3D1',
			Two_Factor_Core::login_url(
				array(
					'paramencoded' => '/=1',
				)
			)
		);
	}

	/**
	 * Verify that login_url() adds the passed parameters to the resulting
	 * URL exactly as expected — and only when they are present.
	 *
	 * Each data set is a pair of (params, expected exact URL).
	 *
	 * @covers Two_Factor_Core::login_url
	 * @dataProvider data_login_url_with_params
	 *
	 * @param array  $params         Query args to pass.
	 * @param string $expected_url   The exact URL expected back.
	 */
	public function test_login_url_with_params( $params, $expected_url ) {
		$this->assertSame( $expected_url, Two_Factor_Core::login_url( $params ) );
	}

	/**
	 * Data provider for test_login_url_with_params.
	 *
	 * Note: values are encoded by login_url() itself, so the expected URLs
	 * contain the encoded form of each value.
	 *
	 * @return array[]
	 */
	public function data_login_url_with_params() {
		// Derive the base from core's wp_login_url() so the test is portable
		// across environments and follows the same filter chain as login_url().
		$base = wp_login_url();

		return array(
			'no params'                  => array(
				array(),
				$base,
			),
			'action only'                => array(
				array( 'action' => 'validate_2fa' ),
				$base . '?action=validate_2fa',
			),
			'redirect_to only'           => array(
				array( 'redirect_to' => 'https://example.org/wp-admin/' ),
				$base . '?redirect_to=https%3A%2F%2Fexample.org%2Fwp-admin%2F',
			),
			'action and redirect_to'     => array(
				array(
					'action'      => 'validate_2fa',
					'redirect_to' => 'https://example.org/wp-admin/',
				),
				$base . '?action=validate_2fa&redirect_to=https%3A%2F%2Fexample.org%2Fwp-admin%2F',
			),
			'redirect_to with own query' => array(
				array( 'redirect_to' => 'https://example.org/target/?foo=1&bar=2' ),
				$base . '?redirect_to=https%3A%2F%2Fexample.org%2Ftarget%2F%3Ffoo%3D1%26bar%3D2',
			),
			'values with special chars'  => array(
				array(
					'wp_nonce' => 'abc123',
					'token'    => 'a b+c/d=',
				),
				$base . '?wp_nonce=abc123&token=a+b%2Bc%2Fd%3D',
			),
			'rememberme and provider'    => array(
				array(
					'rememberme' => '1',
					'provider'   => 'Two_Factor_Backup_Codes',
				),
				$base . '?rememberme=1&provider=Two_Factor_Backup_Codes',
			),
			'params order is preserved'  => array(
				array(
					'provider' => 'Two_Factor_Email',
					'wp_nonce' => 'abc123',
				),
				$base . '?provider=Two_Factor_Email&wp_nonce=abc123',
			),
		);
	}

	/**
	 * Verify the login URL includes redirect_to only when passed.
	 *
	 * @covers Two_Factor_Core::login_url
	 */
	public function test_login_url_adds_redirect_to_when_present() {
		$redirect_to = 'https://example.org/some/target/?foo=1';

		$url = Two_Factor_Core::login_url(
			array(
				'action'      => 'validate_2fa',
				'redirect_to' => $redirect_to,
			)
		);

		$this->assertStringContainsString( 'wp-login.php', $url );
		$this->assertStringContainsString( 'action=validate_2fa', $url );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( $redirect_to ), $url );

		// Without params, no redirect_to should be present.
		$this->assertStringNotContainsString( 'redirect_to', Two_Factor_Core::login_url() );
	}

	/**
	 * Verify that revalidation URLs stay on the current site when the login URL is filtered.
	 *
	 * @covers Two_Factor_Core::login_url
	 */
	public function test_login_url_keeps_revalidation_on_current_site() {
		$filter_login_url = static function () {
			return 'https://login.example.org/';
		};
		add_filter( 'login_url', $filter_login_url );

		$validate_url   = Two_Factor_Core::login_url( array( 'action' => 'validate_2fa' ) );
		$revalidate_url = Two_Factor_Core::login_url(
			array(
				'action'        => 'revalidate_2fa',
				'interim-login' => 1,
				'provider'      => 'Two_Factor_Totp',
			)
		);

		remove_filter( 'login_url', $filter_login_url );

		$this->assertSame( set_url_scheme( 'https://login.example.org/?action=validate_2fa', 'login' ), $validate_url );
		$this->assertSame(
			site_url( 'wp-login.php?action=revalidate_2fa&interim-login=1&provider=Two_Factor_Totp', 'login' ),
			$revalidate_url
		);
	}

	/**
	 * Call the private get_login_redirect_fallback() via reflection.
	 *
	 * @param string  $redirect_to The requested redirect destination.
	 * @param WP_User $user        The user to decide the fallback for.
	 * @return string The final redirect destination.
	 */
	private function call_login_redirect_fallback( $redirect_to, WP_User $user ) {
		$method = new ReflectionMethod( Two_Factor_Core::class, 'get_login_redirect_fallback' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $redirect_to, $user );
	}

	/**
	 * Verify that the post-2FA redirect mirrors the wp-login.php decision.
	 *
	 * @covers Two_Factor_Core::get_login_redirect_fallback
	 * @dataProvider data_get_login_redirect_fallback
	 *
	 * @param string $redirect_to The requested redirect destination.
	 * @param string $role        The role to create the test user with.
	 * @param string $expected    The expected final redirect destination.
	 */
	public function test_get_login_redirect_fallback( $redirect_to, $role, $expected ) {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		$user    = new WP_User( $user_id );

		$this->assertSame( $expected, $this->call_login_redirect_fallback( $redirect_to, $user ) );
	}

	/**
	 * Data provider for test_get_login_redirect_fallback.
	 *
	 * Mirrors the capability-based fallback from wp-login.php.
	 *
	 * @return array[]
	 */
	public function data_get_login_redirect_fallback() {
		return array(
			'author, empty redirect'         => array(
				'',
				'author',
				admin_url(),
			),
			'subscriber, empty redirect'     => array(
				'',
				'subscriber',
				admin_url( 'profile.php' ),
			),
			'subscriber, wp-admin/ redirect' => array(
				'wp-admin/',
				'subscriber',
				'wp-admin/',
			),
			'subscriber, plain admin URL'    => array(
				admin_url(),
				'subscriber',
				admin_url(),
			),
			'author, custom URL kept'        => array(
				'https://example.org/custom/',
				'author',
				'https://example.org/custom/',
			),
		);
	}

	/**
	 * Verify that users without the read capability are sent to the front end.
	 *
	 * @covers Two_Factor_Core::get_login_redirect_fallback
	 */
	public function test_get_login_redirect_fallback_without_read_cap() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = new WP_User( $user_id );

		// Strip the role-granted read capability for this check.
		$strip_read = static function ( $caps ) {
			unset( $caps['read'] );
			return $caps;
		};
		add_filter( 'user_has_cap', $strip_read );

		$result = $this->call_login_redirect_fallback( '', $user );

		remove_filter( 'user_has_cap', $strip_read );

		// Core sends users without the read capability to the front end on
		// single site, and to their network dashboard on multisite.
		if ( is_multisite() ) {
			$this->assertSame( get_dashboard_url( $user_id ), $result );
		} else {
			$this->assertSame( home_url(), $result );
		}
	}

	/**
	 * Verify that a successful 2FA validation with no redirect_to uses the
	 * wp-login.php capability-based fallback for the final destination.
	 *
	 * @covers Two_Factor_Core::validate_login_form_2fa
	 */
	public function test_validate_2fa_redirect_uses_login_redirect_fallback() {
		// get_dummy_user() creates a subscriber: no edit_posts, but read.
		$user        = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );
		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		$redirect_url = $this->do_redirect_callable(
			function () use ( $user, $login_nonce ) {
				Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', true );
			}
		);

		$this->assertSame( admin_url( 'profile.php' ), $redirect_url, 'A subscriber should be sent to their profile, mirroring core.' );

		$this->clean_dummy_user();
	}

	/**
	 * Verify that the core login_redirect filter decides the final destination
	 * after 2FA, even when no redirect_to was passed.
	 *
	 * @covers Two_Factor_Core::validate_login_form_2fa
	 */
	public function test_validate_2fa_redirect_respects_login_redirect_filter() {
		$custom_destination = 'https://example.org/custom-destination/';

		add_filter(
			'login_redirect',
			static function () use ( $custom_destination ) {
				return $custom_destination;
			},
			10,
			3
		);

		$user        = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );
		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		$redirect_url = $this->do_redirect_callable(
			function () use ( $user, $login_nonce ) {
				Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', true );
			}
		);

		remove_all_filters( 'login_redirect' );

		$this->assertSame( $custom_destination, $redirect_url, 'The login_redirect filter should decide the destination.' );

		$this->clean_dummy_user();
	}

	/**
	 * Verify that revalidation without redirect_to uses the wp-login.php
	 * capability-based fallback for the final destination.
	 *
	 * @covers Two_Factor_Core::revalidate_login_form_2fa
	 */
	public function test_revalidate_2fa_redirect_uses_login_redirect_fallback() {
		// get_dummy_user() creates a subscriber: no edit_posts, but read.
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		$login_nonce = wp_create_nonce( 'two_factor_revalidate_' . $user->ID );

		$redirect_url = $this->do_redirect_callable(
			function () use ( $login_nonce ) {
				Two_Factor_Core::revalidate_login_form_2fa( $login_nonce, 'Two_Factor_Dummy', '', true );
			}
		);

		$this->assertSame( admin_url( 'profile.php' ), $redirect_url, 'A subscriber should be sent to their profile, mirroring core.' );

		$this->clean_dummy_user();
	}

	/**
	 * Verify user API log is enabled (when disabled by default).
	 *
	 * @covers Two_Factor_Core::is_user_api_login_enabled
	 */
	public function test_user_api_login_is_disabled_by_default() {
		$user_id = self::factory()->user->create();

		$this->assertFalse( Two_Factor_Core::is_user_api_login_enabled( $user_id ) );
	}

	/**
	 * Verify user API log is can be enabled by filter.
	 *
	 * @covers Two_Factor_Core::is_user_api_login_enabled
	 */
	public function test_user_api_login_can_be_enabled_via_filter() {
		$user_id_default = self::factory()->user->create();
		$user_id_enabled = self::factory()->user->create();

		add_filter(
			'two_factor_user_api_login_enable',
			function ( $enabled, $user_id ) use ( $user_id_enabled ) {
				return ( $user_id === $user_id_enabled );
			},
			10,
			2
		);

		$this->assertTrue(
			Two_Factor_Core::is_user_api_login_enabled( $user_id_enabled ),
			'Filters allows specific users to enable API login'
		);

		$this->assertFalse(
			Two_Factor_Core::is_user_api_login_enabled( $user_id_default ),
			'Filter doesnot impact other users'
		);

		// Undo all filters.
		remove_all_filters( 'two_factor_user_api_login_enable', 10 );
	}

	/**
	 * Verify user API login is enabled for the user authenticated via an application password.
	 *
	 * @covers Two_Factor_Core::is_user_api_login_enabled
	 * @covers Two_Factor_Core::app_password_did_authenticate
	 */
	public function test_user_api_login_enabled_for_app_password_user() {
		$user_id = self::factory()->user->create();

		do_action( 'application_password_did_authenticate', new WP_User( $user_id ), array() );

		$this->assertTrue(
			Two_Factor_Core::is_user_api_login_enabled( $user_id ),
			'API login is enabled for the user authenticated via an application password'
		);
	}

	/**
	 * Verify user API login stays disabled for users that were not authenticated
	 * via an application password.
	 *
	 * @covers Two_Factor_Core::is_user_api_login_enabled
	 * @covers Two_Factor_Core::app_password_did_authenticate
	 */
	public function test_user_api_login_not_enabled_for_other_users() {
		$user_id       = self::factory()->user->create();
		$other_user_id = self::factory()->user->create();

		do_action( 'application_password_did_authenticate', new WP_User( $user_id ), array() );

		$this->assertFalse(
			Two_Factor_Core::is_user_api_login_enabled( $other_user_id ),
			'An application password authentication does not enable API login for other users'
		);
	}

	/**
	 * Verify API request authentication for users authenticated via an application password.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::is_user_api_login_enabled
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_filter_authenticate_api_with_app_password() {
		$user_2fa_enabled = $this->get_dummy_user(); // User with a dummy two-factor method enabled.
		$user_other       = $this->get_dummy_user();

		// TODO: Get Two_Factor_Core away from static methods to allow mocking this.
		// Guard against re-definition if the constant is already set in this process.
		if ( ! defined( 'XMLRPC_REQUEST' ) ) {
			define( 'XMLRPC_REQUEST', true );
		}

		do_action( 'application_password_did_authenticate', $user_2fa_enabled, array() );

		$this->assertInstanceOf(
			WP_User::class,
			Two_Factor_Core::filter_authenticate( $user_2fa_enabled ),
			'2FA user authenticated via an application password should be able to authenticate during API requests'
		);

		$this->assertInstanceOf(
			WP_Error::class,
			Two_Factor_Core::filter_authenticate( $user_other ),
			'2FA user without an application password authentication should not be able to authenticate during API requests'
		);
	}

	/**
	 * Verify request is not an API request.
	 *
	 * @covers Two_Factor_Core::is_api_request
	 */
	public function test_is_api_request() {
		$this->assertFalse( Two_Factor_Core::is_api_request() );
	}

	/**
	 * Verify authentication filters.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 */
	public function test_filter_authenticate() {
		$user_default     = new WP_User( self::factory()->user->create() );
		$user_2fa_enabled = $this->get_dummy_user(); // User with a dummy two-factor method enabled.

		$this->assertFalse( Two_Factor_Core::is_api_request(), 'Is not an API request by default' );

		// The WP test framework registers __return_false on send_auth_cookies at priority 10 to
		// prevent real cookies from being set during tests. Check for the plugin's specific
		// __return_false callback at PHP_INT_MAX (see Two_Factor_Core::filter_authenticate).
		$has_plugin_cookie_block = function () {
			global $wp_filter;

			if (
				! isset( $wp_filter['send_auth_cookies'] ) ||
				! $wp_filter['send_auth_cookies'] instanceof WP_Hook ||
				empty( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ] )
			) {
				return false;
			}

			foreach ( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ] as $cb ) {
				if ( '__return_false' === $cb['function'] ) {
					return true;
				}
			}
			return false;
		};

		$this->assertFalse(
			$has_plugin_cookie_block(),
			'Auth cookie block not registered before the `authenticate` filter has run.'
		);

		Two_Factor_Core::filter_authenticate( $user_default );

		$this->assertFalse(
			$has_plugin_cookie_block(),
			'User login without 2fa should not block auth cookies.'
		);

		Two_Factor_Core::filter_authenticate( $user_2fa_enabled );

		$this->assertTrue(
			$has_plugin_cookie_block(),
			'User login with 2fa should block auth cookies.'
		);
	}

	/**
	 * Verify authentication filters.
	 *
	 * @covers Two_Factor_Core::filter_authenticate
	 * @covers Two_Factor_Core::is_api_request
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_filter_authenticate_api() {
		$user_default     = new WP_User( self::factory()->user->create() );
		$user_2fa_enabled = $this->get_dummy_user(); // User with a dummy two-factor method enabled.

		// TODO: Get Two_Factor_Core away from static methods to allow mocking this.
		// Guard against re-definition if the constant is already set in this process.
		if ( ! defined( 'XMLRPC_REQUEST' ) ) {
			define( 'XMLRPC_REQUEST', true );
		}

		$this->assertTrue( Two_Factor_Core::is_api_request(), 'Can detect an API request' );

		$this->assertInstanceOf(
			WP_User::class,
			Two_Factor_Core::filter_authenticate( $user_default ),
			'Non-2FA user should be able to authenticate during API requests'
		);

		$this->assertInstanceOf(
			WP_Error::class,
			Two_Factor_Core::filter_authenticate( $user_2fa_enabled ),
			'2FA user should not be able to authenticate during API requests'
		);
	}

	/**
	 * Verify destruction of auth session.
	 *
	 * @covers Two_Factor_Core::destroy_current_session_for_user
	 * @covers Two_Factor_Core::collect_auth_cookie_tokens
	 */
	public function test_can_distroy_auth_sessions() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'username',
				'user_pass'  => 'password',
			)
		);

		$user = new WP_User( $user_id );

		$session_manager = WP_Session_Tokens::get_instance( $user_id );

		$this->assertCount( 0, $session_manager->get_all(), 'No user sessions are present first' );

		$user_authenticated = wp_signon(
			array(
				'user_login'    => 'username',
				'user_password' => 'password',
			)
		);

		$this->assertEquals( $user_authenticated, $user, 'User can authenticate' );
		$this->assertCount( 1, $session_manager->get_all(), 'Can fetch the authenticated session' );

		// Create one extra session which shouldn't be destroyed.
		$session_manager->create( time() + 60 * 60 );
		$this->assertCount( 2, $session_manager->get_all(), 'Can fetch active sessions' );

		// Now clear all active password-based sessions.
		Two_Factor_Core::destroy_current_session_for_user( $user );
		$this->assertCount( 1, $session_manager->get_all(), 'All known authentication sessions have been destroyed' );

		// Cleanup for the rest.
		$session_manager->destroy_all();
	}

	/**
	 * Test invalid hash input fails.
	 *
	 * @covers Two_Factor_Core::create_login_nonce()
	 * @covers Two_Factor_Core::hash_login_nonce()
	 */
	public function test_invalid_hash_input_fails() {
		$nonce = Two_Factor_Core::create_login_nonce( NAN );

		$this->assertFalse( $nonce );
		$this->assertNotEmpty( json_last_error() );
	}

	/**
	 * Test create login nonce.
	 *
	 * @covers Two_Factor_Core::create_login_nonce()
	 * @covers Two_Factor_Core::hash_login_nonce()
	 */
	public function test_create_login_nonce() {
		$user              = self::factory()->user->create_and_get();
		$plain_nonce       = Two_Factor_Core::create_login_nonce( $user->ID );
		$hashed_nonce      = get_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, true );
		$plain_key_length  = strlen( $plain_nonce['key'] );
		$hashed_key_length = strlen( $hashed_nonce['key'] );

		$this->assertSame( $user->ID, $plain_nonce['user_id'] );
		$this->assertGreaterThan( time() + ( 9 * MINUTE_IN_SECONDS ), $plain_nonce['expiration'] );
		$this->assertIsString( $plain_nonce['key'] );
		$this->assertTrue( 64 === $plain_key_length || 32 === $plain_key_length );

		$this->assertSame( $plain_nonce['expiration'], $hashed_nonce['expiration'] );
		$this->assertIsString( $hashed_nonce['key'] );
		$this->assertTrue( 32 === $hashed_key_length );
		$this->assertNotEquals( $plain_nonce['key'], $hashed_nonce['key'] );
	}

	/**
	 * Check if nonce can be verified.
	 *
	 * @covers Two_Factor_Core::create_login_nonce()
	 * @covers Two_Factor_Core::verify_login_nonce()
	 */
	public function test_can_verify_login_nonce() {
		$user_id = 123456;
		$nonce   = Two_Factor_Core::create_login_nonce( $user_id );

		$this->assertNotEmpty( $nonce['key'], 'Nonce key is present' );
		$this->assertNotEmpty( $nonce['expiration'], 'Nonce expiration is set' );

		$this->assertGreaterThan( time(), $nonce['expiration'], 'Nonce expiration is in the future' );
		$this->assertLessThan( time() + ( 10 * MINUTE_IN_SECONDS ) + 1, $nonce['expiration'], 'Nonce expiration is not more than 10 minutes' );

		$this->assertTrue(
			Two_Factor_Core::verify_login_nonce( $user_id, $nonce['key'] ),
			'Can verify login nonce'
		);

		$this->assertFalse(
			Two_Factor_Core::verify_login_nonce( $user_id, '1234' ),
			'Invalid nonce is invalid'
		);

		$nonce = $this->create_expired_login_nonce( $user_id );

		$this->assertFalse(
			Two_Factor_Core::verify_login_nonce( $user_id, $nonce['key'] ),
			'Expired nonce is invalid'
		);
	}

	/**
	 * Create a login nonce for a user that has already expired.
	 *
	 * The stored hash covers the expiration, so moving the expiration into the past in
	 * usermeta invalidates the hash and produces a mismatch rather than an expiry. Hash
	 * the new expiration too, so the nonce is genuinely expired and still recognizably
	 * one we issued.
	 *
	 * @param int $user_id The user to create the nonce for.
	 * @return array The plaintext nonce, in the shape create_login_nonce() returns.
	 */
	private function create_expired_login_nonce( $user_id ) {
		$nonce      = Two_Factor_Core::create_login_nonce( $user_id );
		$expiration = time() - 1;

		$hash_login_nonce = new ReflectionMethod( Two_Factor_Core::class, 'hash_login_nonce' );
		$hash_login_nonce->setAccessible( true );

		update_user_meta(
			$user_id,
			Two_Factor_Core::USER_META_NONCE_KEY,
			array(
				'expiration' => $expiration,
				'key'        => $hash_login_nonce->invoke(
					null,
					array(
						'user_id'    => $user_id,
						'expiration' => $expiration,
						'key'        => $nonce['key'],
					)
				),
			)
		);

		$nonce['expiration'] = $expiration;

		return $nonce;
	}

	/**
	 * A failed nonce verification fires the failure action with a reason.
	 *
	 * @dataProvider data_login_nonce_failure_reasons
	 *
	 * @covers Two_Factor_Core::verify_login_nonce()
	 * @covers Two_Factor_Core::log_login_nonce_failure()
	 *
	 * @param string $expected_reason The reason the action is expected to report.
	 * @param bool   $create_nonce    Whether to create a login nonce first.
	 * @param bool   $expire_nonce    Whether to backdate the nonce's expiration.
	 * @param bool   $send_valid_key  Whether to present the real key or a bogus one.
	 */
	public function test_failed_login_nonce_fires_action( $expected_reason, $create_nonce, $expire_nonce, $send_valid_key ) {
		$user_id  = self::factory()->user->create();
		$reasons  = array();
		$recorder = function ( $logged_user_id, $reason ) use ( &$reasons ) {
			$reasons[] = array( $logged_user_id, $reason );
		};

		add_action( 'two_factor_login_nonce_failed', $recorder, 10, 2 );

		$key = 'not-a-real-nonce';

		if ( $create_nonce ) {
			$nonce = $expire_nonce
				? $this->create_expired_login_nonce( $user_id )
				: Two_Factor_Core::create_login_nonce( $user_id );

			if ( $send_valid_key ) {
				$key = $nonce['key'];
			}
		}

		try {
			$this->assertFalse( Two_Factor_Core::verify_login_nonce( $user_id, $key ) );
		} finally {
			remove_action( 'two_factor_login_nonce_failed', $recorder, 10 );
		}

		$this->assertSame(
			array( array( $user_id, $expected_reason ) ),
			$reasons,
			'The failure action fires once with the expected user and reason'
		);
	}

	/**
	 * Data provider for test_failed_login_nonce_fires_action().
	 *
	 * @return array[]
	 */
	public function data_login_nonce_failure_reasons() {
		return array(
			'no pending login'           => array( 'no_nonce_stored', false, false, false ),
			'wrong value'                => array( 'mismatch', true, false, false ),
			'past expiration'            => array( 'expired', true, true, true ),
			'past expiration, any value' => array( 'expired', true, true, false ),
		);
	}

	/**
	 * Error log output for failed nonces can be turned off, and is passed the context.
	 *
	 * The incoming value differs by reason: 'expired' and 'mismatch' both require a stored
	 * nonce, so they are bounded by real logins and default to true. 'no_nonce_stored' is
	 * reachable by any unauthenticated request and defaults to false.
	 *
	 * @dataProvider data_login_nonce_failure_log_defaults
	 *
	 * @covers Two_Factor_Core::log_login_nonce_failure()
	 *
	 * @param string $reason           The expected failure reason.
	 * @param bool   $expected_default The expected incoming filter value.
	 */
	public function test_login_nonce_failure_logging_can_be_filtered( $reason, $expected_default ) {
		$user_id = self::factory()->user->create();
		$args    = array();
		$nonce   = 'not-a-real-nonce';

		if ( 'expired' === $reason ) {
			$nonce = $this->create_expired_login_nonce( $user_id )['key'];
		} elseif ( 'mismatch' === $reason ) {
			Two_Factor_Core::create_login_nonce( $user_id );
		}

		$recorder = function ( $log, $logged_user_id, $logged_reason ) use ( &$args ) {
			$args[] = array( $log, $logged_user_id, $logged_reason );

			return false;
		};

		// Stand in for the class-wide suppression so the default value is observable.
		remove_filter( 'two_factor_log_login_nonce_failures', '__return_false' );
		add_filter( 'two_factor_log_login_nonce_failures', $recorder, 10, 3 );

		try {
			$this->assertFalse( Two_Factor_Core::verify_login_nonce( $user_id, $nonce ) );
		} finally {
			// Always put the suppression back, or a failure here spills into later tests.
			remove_filter( 'two_factor_log_login_nonce_failures', $recorder, 10 );
			add_filter( 'two_factor_log_login_nonce_failures', '__return_false' );
		}

		$this->assertSame(
			array( array( $expected_default, $user_id, $reason ) ),
			$args,
			'The filter receives the per-reason default plus the user and reason'
		);
	}

	/**
	 * Data provider for the per-reason error log defaults.
	 *
	 * @return array
	 */
	public function data_login_nonce_failure_log_defaults() {
		return array(
			'nothing stored'  => array( 'no_nonce_stored', false ),
			'wrong value'     => array( 'mismatch', true ),
			'past expiration' => array( 'expired', true ),
		);
	}

	/**
	 * A successful nonce verification does not fire the failure action.
	 *
	 * @covers Two_Factor_Core::verify_login_nonce()
	 */
	public function test_successful_login_nonce_does_not_fire_action() {
		$user_id = self::factory()->user->create();
		$nonce   = Two_Factor_Core::create_login_nonce( $user_id );
		$fired   = false;

		$recorder = function () use ( &$fired ) {
			$fired = true;
		};

		add_action( 'two_factor_login_nonce_failed', $recorder );

		try {
			$this->assertTrue( Two_Factor_Core::verify_login_nonce( $user_id, $nonce['key'] ) );
		} finally {
			remove_action( 'two_factor_login_nonce_failed', $recorder );
		}

		$this->assertFalse( $fired, 'The failure action does not fire on a successful verification' );
	}

	/**
	 * An unrecognized nonce leaves the pending nonce intact.
	 *
	 * Discarding it would let an unauthenticated request end another user's in-progress
	 * login, and it buys no brute-force resistance against a 256-bit key.
	 *
	 * @covers Two_Factor_Core::verify_login_nonce()
	 */
	public function test_invalid_nonce_preserves_valid_nonce() {
		$user_id = 123456;
		$nonce   = Two_Factor_Core::create_login_nonce( $user_id );

		$this->assertFalse(
			Two_Factor_Core::verify_login_nonce( $user_id, '1234' ),
			'Invalid nonce is invalid'
		);

		$this->assertNotEmpty(
			get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ),
			'The pending nonce survives an unrecognized value'
		);

		$this->assertTrue(
			Two_Factor_Core::verify_login_nonce( $user_id, $nonce['key'] ),
			'The correct nonce is still accepted after an invalid one has been attempted'
		);
	}

	/**
	 * An expired nonce is cleared out of usermeta.
	 *
	 * Unlike an unrecognized value, an expired nonce can never succeed again, so there
	 * is nothing to preserve.
	 *
	 * @covers Two_Factor_Core::verify_login_nonce()
	 */
	public function test_expired_nonce_is_deleted() {
		$user_id = 123456;
		$nonce   = $this->create_expired_login_nonce( $user_id );

		$this->assertFalse(
			Two_Factor_Core::verify_login_nonce( $user_id, $nonce['key'] ),
			'Expired nonce is invalid'
		);

		$this->assertEmpty(
			get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ),
			'Expired nonce is removed from usermeta'
		);

		// Cleanup must not depend on the caller knowing the key.
		$this->create_expired_login_nonce( $user_id );

		$this->assertFalse(
			Two_Factor_Core::verify_login_nonce( $user_id, 'not-a-real-nonce' ),
			'Expired nonce is invalid whatever is presented'
		);

		$this->assertEmpty(
			get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ),
			'Expired nonce is removed even when the presented key is wrong'
		);
	}

	/**
	 * Test that the lockout time delay for two factor attempts is respected.
	 *
	 * @covers Two_Factor_Core::get_user_time_delay()
	 */
	public function test_get_user_time_delay() {
		$user = $this->get_dummy_user();

		// Default values, sans filters.
		$rate_limit     = 1;
		$max_rate_limit = 15 * MINUTE_IN_SECONDS;

		// User has never logged in, validate the minimum time delay is in play.
		$this->assertEquals( $rate_limit, Two_Factor_Core::get_user_time_delay( $user ) );

		// Simulate 5 failed login attempts, and validate that the lockout is as expected.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 5 );
		$this->assertEquals( pow( 2, 5 ) * $rate_limit, Two_Factor_Core::get_user_time_delay( $user ) );

		// Simulate 100 failed login attempts, validate that the lockout is not greater than $max_rate_limit.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 100 );
		$this->assertEquals( $max_rate_limit, Two_Factor_Core::get_user_time_delay( $user ) );
	}

	/**
	 * Test that the user rate limit functions return as expected.
	 *
	 * @covers Two_Factor_Core::is_user_rate_limited()
	 */
	public function test_is_user_rate_limited() {
		$user = $this->get_dummy_user();

		// User has never logged in, validate they're not rate limited.
		$this->assertFalse( Two_Factor_Core::is_user_rate_limited( $user ) );

		// Failed login attempt at time(), user should be rate limited.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 1 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );
		$this->assertTrue( Two_Factor_Core::is_user_rate_limited( $user ) );

		// 8 failed logins a minite ago, user should be rate limited.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 8 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() - MINUTE_IN_SECONDS );
		$this->assertTrue( Two_Factor_Core::is_user_rate_limited( $user ) );

		// 8 failed logins an hour ago, user should not be rate limited.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 8 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() - HOUR_IN_SECONDS );
		$this->assertFalse( Two_Factor_Core::is_user_rate_limited( $user ) );
	}

	/**
	 * Test that clearing the login rate limit removes the throttle state.
	 *
	 * @covers Two_Factor_Core::clear_login_rate_limit
	 */
	public function test_clear_login_rate_limit() {
		$user = $this->get_dummy_user();

		// Put the user into a rate-limited state.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 5 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );
		$this->assertTrue( Two_Factor_Core::is_user_rate_limited( $user ) );

		Two_Factor_Core::clear_login_rate_limit( $user );

		$this->assertFalse( Two_Factor_Core::is_user_rate_limited( $user ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );

		// Clearing an already-clean user is a harmless no-op.
		Two_Factor_Core::clear_login_rate_limit( $user );
		$this->assertFalse( Two_Factor_Core::is_user_rate_limited( $user ) );
	}

	/**
	 * Test that email resend requests are blocked while rate limited.
	 *
	 * @covers Two_Factor_Core::process_provider()
	 */
	public function test_process_provider_blocks_email_resend_while_rate_limited() {
		$user     = $this->get_dummy_user( array( 'Two_Factor_Email' => 'Two_Factor_Email' ) );
		$provider = Two_Factor_Email::get_instance();

		$provider->generate_token( $user->ID );

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 1 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		$_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] = 1;

		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		unset( $_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] );

		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );
		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token is preserved when resend is blocked, to prevent auto-send on form re-render' );
	}

	/**
	 * Test that rate limiting preserves the email token on validation attempts.
	 *
	 * @covers Two_Factor_Core::process_provider()
	 */
	public function test_process_provider_preserves_email_token_when_rate_limited() {
		$user     = $this->get_dummy_user( array( 'Two_Factor_Email' => 'Two_Factor_Email' ) );
		$provider = Two_Factor_Email::get_instance();

		$provider->generate_token( $user->ID );

		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token exists before rate limiting' );

		// Simulate a rate-limited state.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );
		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token is preserved when rate limited to avoid triggering re-send on form re-render' );
	}

	/**
	 * Test that switching providers while rate-limited preserves the email token.
	 *
	 * If a user fails on TOTP triggering rate limiting, then switches back
	 * to email, the rate-limit gate should preserve the email token.
	 *
	 * @covers Two_Factor_Core::process_provider()
	 */
	public function test_process_provider_preserves_email_token_on_provider_switch_while_rate_limited() {
		$user           = $this->get_dummy_user( array( 'Two_Factor_Email' => 'Two_Factor_Email' ) );
		$email_provider = Two_Factor_Email::get_instance();

		// Generate an email token.
		$email_provider->generate_token( $user->ID );
		$this->assertTrue( $email_provider->user_has_token( $user->ID ), 'Email token exists before TOTP failures' );

		// Simulate rate-limited state from TOTP failures.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 5 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		// User switches back to email provider while rate-limited.
		$result = Two_Factor_Core::process_provider( $email_provider, $user, true );

		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );
		$this->assertTrue( $email_provider->user_has_token( $user->ID ), 'Email token is preserved when rate-limited via another provider' );
	}

	/**
	 * Test that GET requests pass through without rate-limit side effects.
	 *
	 * Page reloads should not trigger rate limiting, token deletion, or
	 * error messages — even when the user is rate-limited.
	 *
	 * @covers Two_Factor_Core::process_provider()
	 */
	public function test_process_provider_get_request_bypasses_rate_limit() {
		$user     = $this->get_dummy_user( array( 'Two_Factor_Email' => 'Two_Factor_Email' ) );
		$provider = Two_Factor_Email::get_instance();

		$provider->generate_token( $user->ID );

		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token exists before GET request' );

		// Simulate a rate-limited state.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		// GET request (is_post_request = false).
		$result = Two_Factor_Core::process_provider( $provider, $user, false );

		$this->assertFalse( $result, 'GET request returns false, not WP_Error' );
		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token survives GET request while rate-limited' );
	}

	/**
	 * Test that rate limiting applies during the revalidation flow.
	 *
	 * @covers Two_Factor_Core::process_provider()
	 */
	public function test_process_provider_rate_limits_revalidation() {
		$user     = $this->get_dummy_user( array( 'Two_Factor_Email' => 'Two_Factor_Email' ) );
		$provider = Two_Factor_Email::get_instance();

		$provider->generate_token( $user->ID );

		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token exists before revalidation' );

		// Simulate rate-limited state from prior failures.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		// Revalidation is also a POST through process_provider.
		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );
		$this->assertTrue( $provider->user_has_token( $user->ID ), 'Token is preserved during rate-limited revalidation' );
	}

	/**
	 * Test that the "invalid login attempts have occurred" login notice works as expected.
	 *
	 * @covers Two_Factor_Core::maybe_show_last_login_failure_notice()
	 */
	public function test_maybe_show_last_login_failure_notice() {
		$user = $this->get_dummy_user();

		// User has never logged in, validate they're not rate limited.
		ob_start();
		Two_Factor_Core::maybe_show_last_login_failure_notice( $user );
		$contents = ob_get_clean();

		$this->assertEmpty( $contents );

		// A failed login attempts 5 seconds ago.
		// Should throw a notice, even though it's the current user, it will only be displayed if there's no other 2FA errors.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 1 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() - 5 );
		ob_start();
		Two_Factor_Core::maybe_show_last_login_failure_notice( $user );
		$contents = ob_get_clean();

		$this->assertNotEmpty( $contents );
		// A single failure uses the singular form; assert the plural is absent, since
		// "attempt" alone also matches "attempts".
		$this->assertStringContainsString( '1 failed verification code attempt on this account', $contents );
		$this->assertStringNotContainsString( 'failed verification code attempts', $contents );

		// 5 failed login attempts 5 hours ago - User should be informed.
		$five_hours_ago = time() - 5 * HOUR_IN_SECONDS;
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 5 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, $five_hours_ago );
		ob_start();
		Two_Factor_Core::maybe_show_last_login_failure_notice( $user );
		$contents = ob_get_clean();

		$this->assertNotEmpty( $contents );
		$this->assertStringContainsString( '5 failed verification code attempts on this account', $contents );
		$this->assertStringContainsString( human_time_diff( $five_hours_ago ), $contents );
	}

	/**
	 * Test that the login failure notice uses calm, informational language.
	 *
	 * @covers Two_Factor_Core::maybe_show_last_login_failure_notice()
	 */
	public function test_login_failure_notice_language_is_calm_and_informational() {
		$user           = $this->get_dummy_user();
		$one_minute_ago = time() - MINUTE_IN_SECONDS;
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, $one_minute_ago );

		ob_start();
		Two_Factor_Core::maybe_show_last_login_failure_notice( $user );
		$contents = ob_get_clean();

		$this->assertStringNotContainsString( 'WARNING', $contents );
		$this->assertStringNotContainsString( "wasn't you", $contents );
		$this->assertStringContainsString( 'failed verification code', $contents );
		$this->assertStringContainsString( 'someone else may know your password', $contents );
		$this->assertStringContainsString( 'Change your password after you log in', $contents );
		$this->assertStringContainsString(
			'The last attempt was ' . human_time_diff( $one_minute_ago ) . ' ago',
			$contents
		);
	}

	/**
	 * Test no reset notice when no errors.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_no_reset_notice_when_no_errors() {
		$errors = new WP_Error();
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 0, $errors->get_error_codes() );
	}

	/**
	 * Test no reset notice when different error.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_no_reset_notice_when_different_error() {
		$errors = new WP_Error( 'foo_bar', 'Foo Bar' );
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 1, $errors->get_error_codes() );
		$this->assertSame( 'foo_bar', $errors->get_error_code() );
	}

	/**
	 * Test no reset notice when password not reset.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_no_reset_notice_when_password_not_reset() {
		$user         = self::factory()->user->create_and_get();
		$errors       = new WP_Error( 'incorrect_password', 'Incorrect password' );
		$_POST['log'] = $user->user_login;

		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 1, $errors->get_error_codes() );
		$this->assertSame( 'incorrect_password', $errors->get_error_code() );
	}

	/**
	 * Test reset notice when password was reset.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_reset_notice_when_password_was_reset() {
		$user         = self::factory()->user->create_and_get();
		$errors       = new WP_Error( 'incorrect_password', 'Incorrect password' );
		$_POST['log'] = $user->user_login;

		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 1, $errors->get_error_codes() );
		$this->assertSame( 'two_factor_password_reset', $errors->get_error_code() );
	}

	/**
	 * Test the reset notice links to the site's lost password page.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_reset_notice_links_to_lost_password_url() {
		$user         = self::factory()->user->create_and_get();
		$errors       = new WP_Error( 'incorrect_password', 'Incorrect password' );
		$_POST['log'] = $user->user_login;
		$custom_url   = 'https://example.org/account/lost-password/';
		$filter       = static function () use ( $custom_url ) {
			return $custom_url;
		};

		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );
		add_filter( 'lostpassword_url', $filter );
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		remove_filter( 'lostpassword_url', $filter );

		$this->assertStringContainsString( 'href="' . esc_url( $custom_url ) . '"', $errors->get_error_message( 'two_factor_password_reset' ) );
	}

	/**
	 * Test no reset notice when _wpnonce is present but invalid.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_no_reset_notice_when_wpnonce_invalid() {
		$user              = self::factory()->user->create_and_get();
		$errors            = new WP_Error( 'incorrect_password', 'Incorrect password' );
		$_POST['log']      = $user->user_login;
		$_POST['_wpnonce'] = 'invalid-nonce';

		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 1, $errors->get_error_codes() );
		$this->assertSame( 'incorrect_password', $errors->get_error_code() );
		unset( $_POST['_wpnonce'] );
	}

	/**
	 * Test reset notice when _wpnonce is present and valid for log-in.
	 *
	 * @covers Two_Factor_Core::maybe_show_reset_password_notice()
	 */
	public function test_reset_notice_when_wpnonce_valid() {
		$user              = self::factory()->user->create_and_get();
		$errors            = new WP_Error( 'incorrect_password', 'Incorrect password' );
		$_POST['log']      = $user->user_login;
		$_POST['_wpnonce'] = wp_create_nonce( 'log-in' );

		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );
		Two_Factor_Core::maybe_show_reset_password_notice( $errors );
		$this->assertCount( 1, $errors->get_error_codes() );
		$this->assertSame( 'two_factor_password_reset', $errors->get_error_code() );
		unset( $_POST['_wpnonce'] );
	}

	/**
	 * Test clear password reset notice.
	 *
	 * @covers Two_Factor_Core::clear_password_reset_notice()
	 */
	public function test_clear_password_reset_notice() {
		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );

		Two_Factor_Core::clear_password_reset_notice( $user );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true ) );
	}

	/**
	 * Test should reset password.
	 *
	 * @covers Two_Factor_Core::should_reset_password()
	 */
	public function test_should_reset_password() {
		$user = self::factory()->user->create_and_get();

		// Test default limit.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 29 );
		$this->assertFalse( Two_Factor_Core::should_reset_password( $user->ID ) );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 30 );
		$this->assertTrue( Two_Factor_Core::should_reset_password( $user->ID ) );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 31 );
		$this->assertTrue( Two_Factor_Core::should_reset_password( $user->ID ) );

		// Test filtered limit.
		$strict_limit = function () {
			return 7;
		};

		add_filter( 'two_factor_failed_attempt_limit', $strict_limit );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 6 );
		$this->assertFalse( Two_Factor_Core::should_reset_password( $user->ID ) );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 7 );
		$this->assertTrue( Two_Factor_Core::should_reset_password( $user->ID ) );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 8 );
		$this->assertTrue( Two_Factor_Core::should_reset_password( $user->ID ) );
		remove_filter( 'two_factor_failed_attempt_limit', $strict_limit );
	}

	/**
	 * Resetting a password should change the password and notify the user and admin.
	 *
	 * @covers Two_Factor_Core::reset_compromised_password()
	 */
	public function test_reset_compromised_password() {
		$user     = self::factory()->user->create_and_get();
		$old_hash = $user->user_pass;

		// Simulate entered password but failed 2FA too many times.
		Two_Factor_Core::create_login_nonce( $user->ID );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 30 );

		Two_Factor_Core::reset_compromised_password( $user );
		$user = get_user_by( 'id', $user->ID );
		$this->assertNotSame( $old_hash, $user->user_pass );
		$this->assertSame( '1', get_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, false ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, false ) );
	}

	/**
	 * Test both password reset notifications sent.
	 *
	 * @covers Two_Factor_Core::send_password_reset_emails()
	 * @covers Two_Factor_Core::notify_user_password_reset()
	 * @covers Two_Factor_Core::notify_admin_user_password_reset()
	 */
	public function test_both_password_reset_notifications_sent() {
		$user        = self::factory()->user->create_and_get();
		$mailer      = tests_retrieve_phpmailer_instance();
		$admin_email = get_option( 'admin_email' );

		Two_Factor_Core::send_password_reset_emails( $user );

		$this->assertCount( 2, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertContains( $admin_email, $mailer->mock_sent[1]['to'][0] );

		reset_phpmailer_instance();
	}

	/**
	 * Test the password reset email links to the site's lost password page.
	 *
	 * @covers Two_Factor_Core::notify_user_password_reset()
	 */
	public function test_password_reset_email_links_to_lost_password_url() {
		$user       = self::factory()->user->create_and_get();
		$mailer     = tests_retrieve_phpmailer_instance();
		$custom_url = 'https://example.org/?page=account&action=lostpassword';
		$filter     = static function () use ( $custom_url ) {
			return $custom_url;
		};

		add_filter( 'lostpassword_url', $filter );
		Two_Factor_Core::notify_user_password_reset( $user );
		remove_filter( 'lostpassword_url', $filter );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'To pick a new password, please visit ' . $custom_url, $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( 'wp-login.php', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( '&#038;', $mailer->mock_sent[0]['body'] );

		reset_phpmailer_instance();
	}

	/**
	 * Test single email sent when admin password reset.
	 *
	 * @covers Two_Factor_Core::send_password_reset_emails()
	 * @covers Two_Factor_Core::notify_user_password_reset()
	 */
	public function test_single_email_sent_when_admin_password_reset() {
		$admin       = get_user_by( 'id', 1 );
		$mailer      = tests_retrieve_phpmailer_instance();
		$admin_email = get_option( 'admin_email' );

		Two_Factor_Core::send_password_reset_emails( $admin );

		$this->assertSame( $admin->user_email, $admin_email );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $admin_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertStringStartsWith( 'Your password was compromised', $mailer->mock_sent[0]['subject'] );

		reset_phpmailer_instance();
	}

	/**
	 * Test dont notify admin when filter disabled.
	 *
	 * @covers Two_Factor_Core::send_password_reset_emails()
	 * @covers Two_Factor_Core::notify_user_password_reset()
	 */
	public function test_dont_notify_admin_when_filter_disabled() {
		$user        = self::factory()->user->create_and_get();
		$mailer      = tests_retrieve_phpmailer_instance();
		$admin_email = get_option( 'admin_email' );

		add_filter( 'two_factor_notify_admin_user_password_reset', '__return_false' );
		Two_Factor_Core::send_password_reset_emails( $user );
		remove_filter( 'two_factor_notify_admin_user_password_reset', '__return_false' );

		$this->assertNotSame( $user->user_email, $admin_email );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertNotContains( $admin_email, $mailer->mock_sent[0]['to'][0] );

		reset_phpmailer_instance();
	}

	/**
	 * Test show password reset error.
	 *
	 * @covers Two_Factor_Core::show_password_reset_error
	 */
	public function test_show_password_reset_error() {
		ob_start();
		Two_Factor_Core::show_password_reset_error();
		$contents = ob_get_clean();

		$this->assertStringContainsString( 'check your email for instructions on regaining access', $contents );
	}

	/**
	 * Test enable disable provider for user.
	 *
	 * @covers Two_Factor_Core::enable_provider_for_user()
	 * @covers Two_Factor_Core::disable_provider_for_user()
	 */
	public function test_enable_disable_provider_for_user() {
		$user              = self::factory()->user->create_and_get();
		$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertEmpty( $enabled_providers, 'No providers are enabled by default' );

		// Disabling one that's already disabled should succeed.
		$totp_disabled = Two_Factor_Core::disable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		$this->assertTrue( $totp_disabled, 'Disabling something that wasn\'t enabled should succeed' );

		// Disabling one that doesn't exist should fail.
		$nonexistent_enabled = Two_Factor_Core::enable_provider_for_user( $user->ID, 'Nonexistent_Provider' );
		$enabled_providers   = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertFalse( $nonexistent_enabled, 'Nonexistent shouldn\'t be allowed to be enabled' );
		$this->assertEmpty( $enabled_providers, 'Nonexistent wasn\'t enabled' );
		$this->assertNull( Two_Factor_Core::get_primary_provider_for_user( $user->ID ), 'Nonexistent wasn\'t set as primary' );

		// Enabling a valid one should succeed. The first one that's enabled and configured should be the default primary.
		$totp = Two_Factor_Totp::get_instance();
		$totp->set_user_totp_key( $user->ID, 'foo' );
		$totp_enabled      = Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertTrue( $totp_enabled, 'Can enable a valid provider' );
		$this->assertSame( array( 'Two_Factor_Totp' ), $enabled_providers, 'Enabled provider is now listed as enabled' );
		$this->assertSame( 'Two_Factor_Totp', Two_Factor_Core::get_primary_provider_for_user( $user->ID )->get_key(), 'Primary is now the only enabled provider' );

		// Enabling one that's already enabled should succeed.
		$totp_enabled = Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		$this->assertTrue( $totp_enabled, 'Can enable a provider that is already enabled' );

		// Enabling another should succeed, and not change the primary.
		$dummy_enabled     = Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );
		$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertTrue( $dummy_enabled, 'Can enable valid provider' );
		$this->assertSame( array( 'Two_Factor_Totp', 'Two_Factor_Dummy' ), $enabled_providers, 'Multiple can be enabled at the same time' );
		$this->assertSame( 'Two_Factor_Totp', Two_Factor_Core::get_primary_provider_for_user( $user->ID )->get_key(), 'The primary not changed upon additional providers being enabled' );

		// Disabling one that doesn't exist should fail.
		$nonexistent_disabled = Two_Factor_Core::disable_provider_for_user( $user->ID, 'Nonexistent_Provider' );
		$enabled_providers    = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertFalse( $nonexistent_disabled, 'Unavailable provider can\'t be disabled' );
		$this->assertSame( array( 'Two_Factor_Totp', 'Two_Factor_Dummy' ), $enabled_providers, 'Unavailable wasn\'t added to the list of enabled proviers' );
		$this->assertSame( 'Two_Factor_Totp', Two_Factor_Core::get_primary_provider_for_user( $user->ID )->get_key(), 'The primary is still the same after unavailable disable attempt' );

		// Disabling one that's enabled should succeed, and change the primary to the next available one.
		$totp_disabled     = Two_Factor_Core::disable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertTrue( $totp_disabled, 'Can disable a provider that is enabled' );
		$this->assertSame( array( 'Two_Factor_Dummy' ), $enabled_providers, 'The other providers are kept enabled' );
		$this->assertSame( 'Two_Factor_Dummy', Two_Factor_Core::get_primary_provider_for_user( $user->ID )->get_key(), 'Primary is updated to the first available' );
	}

	/**
	 * Ensure that when a user enables two factor, that they are able to continue to change settings.
	 *
	 * @covers Two_Factor_Core::current_user_can_update_two_factor_options()
	 * @covers Two_Factor_Core::user_two_factor_options_update()
	 */
	public function test_enabling_two_factor_is_factored_session() {
		$user = self::factory()->user->create_and_get();

		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Set the cookie without going through two-factor, and fill in $_COOKIE.
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		// Session is not two-factored.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Can view 2FA edit settings.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );
		// Can save 2FA settings.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' );

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		// Validate that the session is flagged as 2FA, the return value being int.
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		// Validate that the session provider is as expected.
		$this->assertArrayHasKey( 'two-factor-login', $session );
		$this->assertEquals( '', $session['two-factor-provider'] ); // No provider was used for login.
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, $session['two-factor-login'] );

		// Can view 2FA edit settings.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );
		// Can save 2FA settings.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Validate that disabling all providers results in a non-two-factor session.
	 *
	 * @covers Two_Factor_Core::current_user_can_update_two_factor_options()
	 * @covers Two_Factor_Core::user_two_factor_options_update()
	 */
	public function test_disabling_two_factor_is_not_factored_session() {
		$user = self::factory()->user->create_and_get();

		// Setup a 2FA session.
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' );

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Disable all providers, and test that the session is invalidated.
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array();
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$session = Two_Factor_Core::get_current_user_session();

		$this->assertArrayNotHasKey( 'two-factor-login', $session );
		$this->assertArrayNotHasKey( 'two-factor-provider', $session );
	}

	/**
	 * Validate that configuring a provider flags the current session as two-factor.
	 *
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor()
	 */
	public function test_maybe_mark_current_session_two_factor() {
		$user = self::factory()->user->create_and_get();

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		// The session is not two-factor yet, and the user has no provider.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertFalse( Two_Factor_Core::maybe_mark_current_session_two_factor( $user->ID, 'Two_Factor_Dummy' ) );

		// Enable the provider outside of the user's own session, since enabling a
		// provider for the current user flags their session on its own.
		wp_set_current_user( 0 );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		$this->assertTrue( Two_Factor_Core::maybe_mark_current_session_two_factor( $user->ID, 'Two_Factor_Dummy' ) );

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertArrayHasKey( 'two-factor-login', $session );
		$this->assertEquals( 'Two_Factor_Dummy', $session['two-factor-provider'] );
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, $session['two-factor-login'] );

		// The user can now update their settings without revalidating.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Validate that enabling a provider for the current user flags their session
	 * as two-factor without recording a validated provider.
	 *
	 * @covers Two_Factor_Core::enable_provider_for_user()
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor()
	 */
	public function test_enable_provider_for_user_marks_current_session_two_factor() {
		$user = self::factory()->user->create_and_get();

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertArrayHasKey( 'two-factor-login', $session );
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, $session['two-factor-login'] );

		// No factor is validated by enabling a provider, so none is recorded.
		$this->assertEquals( '', $session['two-factor-provider'] );

		// The user can now update their settings without revalidating.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Validate that another user's session is never flagged.
	 *
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor()
	 */
	public function test_maybe_mark_current_session_two_factor_ignores_other_users() {
		$current_user = self::factory()->user->create_and_get();
		$other_user   = self::factory()->user->create_and_get();

		wp_set_current_user( $current_user->ID );
		wp_set_auth_cookie( $current_user->ID );

		Two_Factor_Core::enable_provider_for_user( $other_user->ID, 'Two_Factor_Dummy' );

		$this->assertFalse( Two_Factor_Core::maybe_mark_current_session_two_factor( $other_user->ID, 'Two_Factor_Dummy' ) );
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
	}

	/**
	 * Validate that an existing two-factor session keeps its original timestamp.
	 *
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor()
	 */
	public function test_maybe_mark_current_session_two_factor_keeps_existing_time() {
		$user = self::factory()->user->create_and_get();

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );
		Two_Factor_Core::update_current_user_session(
			array(
				'two-factor-provider' => 'Two_Factor_Dummy',
				'two-factor-login'    => time() - HOUR_IN_SECONDS,
			)
		);

		$existing_time = Two_Factor_Core::is_current_user_session_two_factor();

		$this->assertFalse( Two_Factor_Core::maybe_mark_current_session_two_factor( $user->ID, 'Two_Factor_Dummy' ) );

		// The grace period is not extended by a repeated setup request.
		$this->assertEquals( $existing_time, Two_Factor_Core::is_current_user_session_two_factor() );

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertEquals( 'Two_Factor_Dummy', $session['two-factor-provider'] );
	}

	/**
	 * Validate that a non-2fa login doesn't set the session two-factor data.
	 *
	 * @covers Two_Factor_Core::is_current_user_session_two_factor()
	 */
	public function test_is_current_user_session_two_factor_without_two_factor() {
		$user = $this->get_dummy_user();

		// Assert no cookies are set.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );
		$this->assertArrayNotHasKey( LOGGED_IN_COOKIE, $_COOKIE );

		// Assert user not logged in is false.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Set the cookie without going through two-factor, and fill in $_COOKIE.
		wp_set_auth_cookie( $user->ID );

		$this->assertNotEmpty( $_COOKIE[ AUTH_COOKIE ] );
		$this->assertNotEmpty( $_COOKIE[ LOGGED_IN_COOKIE ] );

		// Validate that the session is not flagged as 2FA.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		// Validate the Session data is not set.
		$this->assertArrayNotHasKey( 'two-factor-provider', $session );
	}

	/**
	 * Validate that a simulated 2fa login sets the session two-factor data.
	 *
	 * @covers Two_Factor_Core::is_current_user_session_two_factor()
	 * @covers Two_Factor_Core::current_user_can_update_two_factor_options()
	 * @covers Two_Factor_Core::validate_login_form_2fa()
	 */
	public function test_is_current_user_session_two_factor_with_two_factor() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Assert no cookies are set.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );
		$this->assertArrayNotHasKey( LOGGED_IN_COOKIE, $_COOKIE );

		// Assert user not logged in is false.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Display it.
		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		ob_start();
		Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', false );
		ob_end_clean();

		// Validate that the session is not set, as it wasn't a POST.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		// Process it.
		$redirect_url = $this->do_redirect_callable(
			function () use ( $user, $login_nonce ) {
				Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', true );
			}
		);
		$this->assertNotNull( $redirect_url, 'Expected a redirect after successful 2FA validation.' );

		$this->assertNotEmpty( $_COOKIE[ AUTH_COOKIE ] );
		$this->assertNotEmpty( $_COOKIE[ LOGGED_IN_COOKIE ] );

		// Validate that the session is flagged as 2FA, the return value being int.
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		// Validate that the session provider is as expected.
		$this->assertArrayHasKey( 'two-factor-provider', $session );
		$this->assertEquals( 'Two_Factor_Dummy', $session['two-factor-provider'] );
	}

	/**
	 * Validate that a simulated 2fa revalidation updates the session two-factor data.
	 *
	 * @covers Two_Factor_Core::revalidate_login_form_2fa()
	 * @covers Two_Factor_Core::current_user_can_update_two_factor_options()
	 */
	public function test_revalidation_sets_time() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Assert no cookies are set.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );
		$this->assertArrayNotHasKey( LOGGED_IN_COOKIE, $_COOKIE );

		// Assert user not logged in is false.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Simulate a 2FA login.

		// Display it.
		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		ob_start();
		Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', false );
		ob_end_clean();

		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		// Process it.
		$redirect_url = $this->do_redirect_callable(
			function () use ( $user, $login_nonce ) {
				Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', true );
			}
		);
		$this->assertNotNull( $redirect_url, 'Expected a redirect after successful 2FA validation.' );

		$this->assertNotEmpty( $_COOKIE[ AUTH_COOKIE ] );
		$this->assertNotEmpty( $_COOKIE[ LOGGED_IN_COOKIE ] );

		// Validate that the session is flagged as 2FA, and now-ish.
		$current_session_two_factor = Two_Factor_Core::is_current_user_session_two_factor();
		$this->assertNotFalse( $current_session_two_factor );
		// Verify that it was set to now.
		$this->assertLessThanOrEqual( time(), $current_session_two_factor );
		$this->assertGreaterThanOrEqual( time() - MINUTE_IN_SECONDS, $current_session_two_factor );

		// Validate that the user can update options.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );

		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		// Validate that the session provider is as expected.
		$this->assertArrayHasKey( 'two-factor-provider', $session );
		$this->assertEquals( 'Two_Factor_Dummy', $session['two-factor-provider'] );
		$this->assertEquals( $current_session_two_factor, $session['two-factor-login'] );

		// Set the Session to have started an hour ago.
		$session['two-factor-login'] = time() - HOUR_IN_SECONDS;
		$manager->update( $token, $session );

		// The session should now be "expired" for revalidation.
		$this->assertLessThan( time(), Two_Factor_Core::is_current_user_session_two_factor() );

		// Revalidate.
		// Simulate displaying it.
		ob_start();
		Two_Factor_Core::revalidate_login_form_2fa( '', 'Two_Factor_Dummy', '', false );
		ob_end_clean();

		// Check it's still expired.
		$this->assertLessThan( time(), Two_Factor_Core::is_current_user_session_two_factor() );

		// Simulate clicking it with an incorrect nonce.
		$bad_nonce        = '__BAD_NONCE__';
		$bad_redirect_url = $this->do_redirect_callable(
			function () use ( $bad_nonce ) {
				Two_Factor_Core::revalidate_login_form_2fa( $bad_nonce, 'Two_Factor_Dummy', '', true );
			}
		);
		$this->assertNotNull( $bad_redirect_url, 'Expected a redirect after bad-nonce revalidation attempt.' );
		$this->assertEquals( home_url(), $bad_redirect_url, 'Bad-nonce revalidation should redirect to home.' );

		// Check it's still expired.
		$this->assertLessThan( time(), Two_Factor_Core::is_current_user_session_two_factor() );

		// Simulate clicking it.
		$login_nonce = wp_create_nonce( 'two_factor_revalidate_' . $user->ID );

		$good_redirect_url = $this->do_redirect_callable(
			function () use ( $login_nonce ) {
				Two_Factor_Core::revalidate_login_form_2fa( $login_nonce, 'Two_Factor_Dummy', '', true );
			}
		);
		$this->assertNotNull( $good_redirect_url, 'Expected a redirect after successful revalidation.' );

		// Validate that the session is flagged as 2FA, and set to now-ish.
		$current_session_two_factor = Two_Factor_Core::is_current_user_session_two_factor();
		$this->assertNotFalse( $current_session_two_factor );
		// Verify that it was set to now.
		$this->assertLessThanOrEqual( time(), $current_session_two_factor );
		$this->assertGreaterThanOrEqual( time() - MINUTE_IN_SECONDS, $current_session_two_factor );
	}

	/**
	 * Validate that logging in with the last recovery code redirects to the recovery codes
	 * section of the profile instead of the requested redirect.
	 *
	 * @covers Two_Factor_Core::validate_login_form_2fa()
	 * @covers Two_Factor_Backup_Codes::maybe_redirect_to_regenerate_codes
	 */
	public function test_validate_login_form_2fa_redirects_to_regenerate_codes_after_last_code() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Backup_Codes::get_instance();
		$codes    = $provider->generate_codes( $user, array( 'number' => 2 ) );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Backup_Codes' );

		$log_in_with_code = function ( $code ) use ( $user ) {
			$login_nonce                        = Two_Factor_Core::create_login_nonce( $user->ID );
			$_REQUEST['two-factor-backup-code'] = $code;

			return $this->do_redirect_callable(
				function () use ( $user, $login_nonce ) {
					Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Backup_Codes', admin_url( 'edit.php' ), true );
				}
			);
		};

		// One code left, keep the requested redirect.
		$this->assertSame( admin_url( 'edit.php' ), $log_in_with_code( $codes[0] ) );

		// Last code used, send them to regenerate.
		$this->assertSame( get_edit_profile_url( $user->ID ) . '#two-factor-backup-codes', $log_in_with_code( $codes[1] ) );

		unset( $_REQUEST['two-factor-backup-code'] );
		remove_all_filters( 'login_redirect' );
		reset_phpmailer_instance();
	}

	/**
	 * Test current user can update two factor options functionality.
	 *
	 * @covers Two_Factor_Core::current_user_can_update_two_factor_options()
	 */
	public function test_current_user_can_update_two_factor_options() {
		// Logged out.
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Create a user, set a session.
		$user = self::factory()->user->create_and_get();

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		// Logged in, no 2FA setup.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Manually setup 2FA, but not through the User Options API, such that the
		// next session below is not-2fa. Enabling a provider for the current user
		// flags their session on its own, so this happens before the session starts.
		wp_set_current_user( 0 );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		// Logged in, user has 2FA, session has no 2FA.
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Set the session as 2FA.
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		$session['two-factor-provider'] = 'Two_Factor_Dummy';
		$session['two-factor-login']    = time();
		$manager->update( $token, $session );

		// Logged in, user has 2FA, session has 2FA "now".
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Set the two factor login time to a minute less than the grace time.
		$session['two-factor-login'] = time() - ( 11 * MINUTE_IN_SECONDS );
		$manager->update( $token, $session );

		// Logged in, user has 2FA, session has 2FA that's longer than the grace period. Can Save, can't Display.
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options() );

		// Set the two factor login time to a older than the saving grace time.
		$session['two-factor-login'] = time() - ( 30 * MINUTE_IN_SECONDS );
		$manager->update( $token, $session );

		// Logged in, user has 2FA, session has 2FA way past grace period. Can't Save, can't Display.
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
		$this->assertFalse( Two_Factor_Core::current_user_can_update_two_factor_options() );
	}

	/**
	 * Test the fetch & update session methods.
	 *
	 * @covers Two_Factor_Core::get_current_user_session
	 * @covers Two_Factor_Core::update_current_user_session
	 */
	public function test_session_getter_setter() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Fetch the session, it's not yet a thing.
		$session = Two_Factor_Core::get_current_user_session();
		$this->assertFalse( $session );

		// Set the cookie without going through two-factor, and fill in $_COOKIE, for session handler.
		wp_set_auth_cookie( $user->ID );

		// Fetch the session, check it exists.
		$session = Two_Factor_Core::get_current_user_session();
		$this->assertNotEmpty( $session );

		// Check setting keys works.
		$this->assertArrayNotHasKey( 'test-key', $session );

		// Set the key.
		Two_Factor_Core::update_current_user_session(
			array(
				'test-key'     => true,
				'test-key-two' => true,
			)
		);

		// Retrieve the session again, and verify it's updated.
		$session = Two_Factor_Core::get_current_user_session();
		$this->assertNotEmpty( $session );
		$this->assertArrayHasKey( 'test-key', $session );
		$this->assertArrayHasKey( 'test-key-two', $session );

		// Remove the key by setting it to null.
		Two_Factor_Core::update_current_user_session(
			array(
				'test-key' => null,
			)
		);

		// Check the key is no longer there.
		$session = Two_Factor_Core::get_current_user_session();
		$this->assertNotEmpty( $session );
		$this->assertArrayNotHasKey( 'test-key', $session );
		$this->assertArrayHasKey( 'test-key-two', $session );
	}

	/**
	 * Test get_provider_for_user()
	 *
	 * @covers Two_Factor_Core::get_provider_for_user
	 */
	public function test_get_provider_for_user() {
		$other_user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );
		$user       = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Set the cookie without going through two-factor, and fill in $_COOKIE.
		wp_set_auth_cookie( $user->ID );

		// Setup the current session as 2fa'd.
		Two_Factor_Core::update_current_user_session(
			array(
				'two-factor-provider' => 'Two_Factor_Dummy',
				'two-factor-login'    => time(),
			)
		);

		$dummy = Two_Factor_Dummy::get_instance();
		$email = Two_Factor_Email::get_instance();

		// Ensure the provider returned is the primary for the user.
		$this->assertEquals(
			'Two_Factor_Dummy',
			// Using get_class() to verify the actual class, rather than the provider key.
			get_class( Two_Factor_Core::get_provider_for_user( $user ) )
		);

		// Validate that passing a specific provider that's not enabled, returns their primary provider.
		$this->assertSame(
			$dummy,
			Two_Factor_Core::get_provider_for_user( $user, $email )
		);

		// Validate that upon requesting an invalid provider, valid data comes back.
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user, new stdClass() )->get_key()
		);
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user, false )->get_key()
		);
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user, 'Unknown_Provider' )->get_key()
		);

		// Validate that a provider not setup for the user is not returned.
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user, 'Two_Factor_Email' )->get_key()
		);
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user, $email )->get_key()
		);

		// Validate that even when another provider is set as primary, if the user is the current user it returns their last-used.
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $user )->get_key()
		);

		// Update the session to say that Email was last-used.
		Two_Factor_Core::update_current_user_session(
			array(
				'two-factor-provider' => $email->get_key(),
			)
		);

		// Validate it's now the default for the current session.
		$this->assertEquals(
			'Two_Factor_Email',
			Two_Factor_Core::get_provider_for_user( $user )->get_key()
		);

		// Ensure that passing a specific provider class in comes back out.
		$this->assertSame(
			$dummy,
			Two_Factor_Core::get_provider_for_user( $user, $dummy )
		);
		$this->assertSame(
			$email,
			Two_Factor_Core::get_provider_for_user( $user, $email )
		);

		// Validate that the current user session doesn't affect fetching it for a different user.
		$this->assertEquals(
			'Two_Factor_Dummy',
			Two_Factor_Core::get_provider_for_user( $other_user )->get_key()
		);
	}

	/**
	 * Test that session information related to Two-Factor sync's to new sessions created in the context of the user.
	 *
	 * @covers Two_Factor_Core::filter_session_information
	 */
	public function test_filter_session_information() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Assert no cookies are set.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );
		$this->assertArrayNotHasKey( LOGGED_IN_COOKIE, $_COOKIE );

		// Assert user not logged in is false.
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Display it.
		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		// Process it.
		$redirect_url = $this->do_redirect_callable(
			function () use ( $user, $login_nonce ) {
				Two_Factor_Core::validate_login_form_2fa( $user, $login_nonce['key'], 'Two_Factor_Dummy', '', true );
			}
		);
		$this->assertNotNull( $redirect_url, 'Expected a redirect after successful 2FA validation.' );

		$this->assertNotEmpty( $_COOKIE[ AUTH_COOKIE ] );
		$this->assertNotEmpty( $_COOKIE[ LOGGED_IN_COOKIE ] );

		// Boilerplate ends here.

		// Add a custom meta item to the session.
		Two_Factor_Core::update_current_user_session(
			array(
				'two-factor-test-key1' => 'test-value',
				'two-factor-test-key2' => 'test-value',
				'tests-key'            => 'test-value',
			)
		);

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertArrayHasKey( 'two-factor-test-key1', $session );
		$this->assertArrayHasKey( 'two-factor-test-key2', $session );
		$this->assertArrayHasKey( 'tests-key', $session );

		// Create a new user session.
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = $manager->create( time() + DAY_IN_SECONDS );
		$session = $manager->get( $token );

		$this->assertNotSame( $token, wp_get_session_token() );

		// Validate that the two-factor-* key(s) sync over.
		$this->assertArrayHasKey( 'two-factor-test-key1', $session );
		$this->assertArrayHasKey( 'two-factor-test-key2', $session );
		$this->assertArrayNotHasKey( 'tests-key', $session );

		// Validate that it only applies to new sessions created for this user from this user session.

		// Simulate a new browser session.
		unset( $_COOKIE[ AUTH_COOKIE ], $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );

		$this->assertEmpty( wp_get_session_token() );

		$token2  = $manager->create( time() + DAY_IN_SECONDS );
		$session = $manager->get( $token2 );

		$this->assertNotSame( $token, wp_get_session_token() );
		$this->assertNotSame( $token, $token2 );

		$this->assertArrayNotHasKey( 'two-factor-test-key1', $session );
		$this->assertArrayNotHasKey( 'two-factor-test-key2', $session );
		$this->assertArrayNotHasKey( 'tests-key', $session );
	}


	/**
	 * Validate that other sessions are destroyed once Two-Factor is enabled.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_other_sessions_destroyed_when_enabling_2fa() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'username',
				'user_pass'  => 'password',
			)
		);

		$user = new WP_User( $user_id );

		$session_manager = WP_Session_Tokens::get_instance( $user->ID );

		$this->assertCount( 0, $session_manager->get_all(), 'No user sessions are present first' );

		// Generate multiple existing sessions.
		$session_manager->create( time() + HOUR_IN_SECONDS );
		$session_manager->create( time() + DAY_IN_SECONDS );
		$this->assertCount( 2, $session_manager->get_all(), 'Can fetch active sessions' );

		// Shim the cookie... this allows for functions that use sessions to know the current session.
		add_action(
			'set_logged_in_cookie',
			function ( $logged_in_cookie ) {
				$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
			}
		);

		$user_authenticated = wp_signon(
			array(
				'user_login'    => 'username',
				'user_password' => 'password',
			)
		);
		$this->assertEquals( $user_authenticated, $user, 'User can authenticate' );

		// Enable Two-Factor for the user.
		wp_set_current_user( $user->ID );

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
		);

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		// Validate that Two-Factor is now enabled.
		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		// Validate that only the current session still exists.
		$this->assertCount( 1, $session_manager->get_all(), 'All known authentication sessions have been destroyed' );

		// Create another session, activate another provider, verify sessions are still valid.
		$session_manager->create( time() + DAY_IN_SECONDS );
		$this->assertCount( 2, $session_manager->get_all(), 'Failed to create another session' );

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
			'Two_Factor_Email' => 'Two_Factor_Email',
		);

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		// Validate that Two-Factor is now enabled with two providers.
		$this->assertCount( 2, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 2, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		$this->assertCount( 2, $session_manager->get_all(), 'Adding an additional provider should not destroy other sessions.' );

		// Disable a provider, verify other sessions are destroyed.
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
		);

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		// Validate that Two-Factor is now enabled with two providers.
		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		$this->assertCount( 1, $session_manager->get_all(), 'All known authentication sessions have been destroyed' );

		// Create another session, deactivate two-factor, verify sessions are still valid.
		$session_manager->create( time() + DAY_IN_SECONDS );
		$this->assertCount( 2, $session_manager->get_all(), 'Failed to create another session' );

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array();

		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		// Validate that Two-Factor is now disabled.
		$this->assertCount( 0, Two_Factor_Core::get_available_providers_for_user( $user->ID ) );
		$this->assertCount( 0, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );

		$this->assertCount( 2, $session_manager->get_all(), 'All known authentication sessions have been destroyed' );
	}

	/**
	 * Validate the current users sessions are not modified when modifying another user.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_all_sessions_destroyed_when_enabling_2fa_by_admin() {
		$admin_id = self::factory()->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $admin_id );

		// Create an admin session,.
		$admin_session_manager = WP_Session_Tokens::get_instance( $admin_id );

		$admin_session_manager->create( time() + DAY_IN_SECONDS );
		$this->assertCount( 1, $admin_session_manager->get_all(), 'No admin sessions are present first' );

		// Create the target user.
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'username',
				'user_pass'  => 'password',
			)
		);

		$session_manager = WP_Session_Tokens::get_instance( $user_id );

		$this->assertCount( 0, $session_manager->get_all(), 'No user sessions are present first' );

		// Generate multiple existing sessions.
		$session_manager->create( time() + DAY_IN_SECONDS );
		$this->assertCount( 1, $session_manager->get_all(), 'Can fetch active sessions' );

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' );

		Two_Factor_Core::user_two_factor_options_update( $user_id );

		// Validate that Two-Factor is now enabled.
		$this->assertCount( 1, Two_Factor_Core::get_available_providers_for_user( $user_id ) );
		$this->assertCount( 1, Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );

		// Validate the User has no sessions.
		$this->assertCount( 0, $session_manager->get_all(), 'All known authentication sessions have been destroyed' );

		// Validate that the Admin still has a session.
		$this->assertCount( 1, $admin_session_manager->get_all(), 'No admin sessions are present first' );
	}

	/**
	 * Validate that the account owner is emailed when their own two-factor settings change,
	 * regardless of whether that particular change happened to destroy other sessions.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_user_notified_when_own_two_factor_settings_change() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );
		// A real session token is required: once the first call below enables the user's first
		// provider, current_user_can_update_two_factor_options( 'save' ) requires a two-factor-
		// validated session for every call after that, or user_two_factor_options_update() bails
		// out before doing anything -- including sending mail.
		wp_set_auth_cookie( $user->ID );

		$mailer = tests_retrieve_phpmailer_instance();

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$expected_subject = sprintf( '[%s] Your two-factor authentication settings have changed', get_bloginfo( 'name' ) );

		// Enabling the first provider destroys other sessions.
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
		);
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertSame( $expected_subject, $mailer->mock_sent[0]['subject'] );
		$this->assertStringContainsString( 'Activated: Dummy Method', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( 'All other open sessions have been logged out.', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( 'did NOT make this change', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();

		// Adding a second provider while already enabled does NOT destroy other sessions, so the
		// email must not claim that it did.
		$mailer = tests_retrieve_phpmailer_instance();
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
			'Two_Factor_Email' => 'Two_Factor_Email',
		);
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'Activated: Email', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( 'logged out', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();

		// Disabling every provider doesn't destroy other sessions either.
		$mailer = tests_retrieve_phpmailer_instance();
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array();
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'Deactivated: Email, Dummy Method', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( 'logged out', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();
	}

	/**
	 * Validate that when an administrator changes another user's two-factor settings, the
	 * notification email goes to the account owner, not the administrator making the change.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_target_user_notified_when_admin_changes_their_two_factor_settings() {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );

		$user = self::factory()->user->create_and_get();

		$mailer = tests_retrieve_phpmailer_instance();

		$key              = '_nonce_user_two_factor_options';
		$nonce            = wp_create_nonce( 'user_two_factor_options' );
		$_POST[ $key ]    = $nonce;
		$_REQUEST[ $key ] = $nonce;

		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array(
			'Two_Factor_Dummy' => 'Two_Factor_Dummy',
		);
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertNotContains( $admin->user_email, $mailer->mock_sent[0]['to'][0] );

		reset_phpmailer_instance();
	}

	/**
	 * Validate that the settings-changed notification is sent when the enabled providers change,
	 * that nothing is sent when they did not, and that the
	 * `two_factor_notify_user_settings_changed` filter can suppress it.
	 *
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_settings_changed_notification_sent_and_suppressible() {
		$user = self::factory()->user->create_and_get();

		$mailer = tests_retrieve_phpmailer_instance();

		$sent = Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array() );

		$this->assertTrue( $sent );
		$this->assertCount( 1, $mailer->mock_sent );
		reset_phpmailer_instance();

		// No change in enabled providers -- nothing to notify about.
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array( 'Two_Factor_Dummy' ) );
		$this->assertFalse( $sent );
		$this->assertCount( 0, $mailer->mock_sent );
		reset_phpmailer_instance();

		// A site can opt out of the email via the filter.
		$suppress = static function () {
			return false;
		};
		add_filter( 'two_factor_notify_user_settings_changed', $suppress );

		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array() );
		$this->assertFalse( $sent );
		$this->assertCount( 0, $mailer->mock_sent );
		reset_phpmailer_instance();

		remove_filter( 'two_factor_notify_user_settings_changed', $suppress );
	}

	/**
	 * Validate that the "sessions logged out" statement is only included when sessions were
	 * actually destroyed, and that the email does not HTML-escape the username (plain-text email).
	 *
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_settings_changed_notification_sessions_line_and_plain_username() {
		$user = self::factory()->user->create_and_get();
		// WordPress sanitizes logins on insert, so set the characters on the in-memory object instead.
		$user->user_login = "O'Brien & Co";

		$mailer = tests_retrieve_phpmailer_instance();
		Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array(), false );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringNotContainsString( 'logged out', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( "O'Brien & Co", $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( '&#039;', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( '&amp;', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();

		$mailer = tests_retrieve_phpmailer_instance();
		Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array(), true );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'logged out', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();
	}

	/**
	 * Validate that when an administrator (not the account owner) makes the change, the email
	 * uses the administrator wording rather than the self-change "did NOT make this change" text.
	 *
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_settings_changed_notification_admin_change_wording() {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );

		$user   = self::factory()->user->create_and_get();
		$mailer = tests_retrieve_phpmailer_instance();

		Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array(), true );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'made by a site administrator', $mailer->mock_sent[0]['body'] );
		$this->assertStringNotContainsString( 'did NOT make this change', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( 'All open sessions have been logged out.', $mailer->mock_sent[0]['body'] );
		reset_phpmailer_instance();
	}

	/**
	 * Send settings-change notifications using the recipient's locale and restore the caller's locale.
	 *
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_settings_changed_notification_uses_recipient_locale() {
		$available_locales = array_diff( get_available_languages(), array( get_locale() ) );
		if ( ! $available_locales ) {
			$this->markTestSkipped( 'An alternate installed locale is required.' );
		}

		$user             = self::factory()->user->create_and_get();
		$recipient_locale = reset( $available_locales );
		update_user_meta( $user->ID, 'locale', $recipient_locale );

		$caller_locale       = get_locale();
		$notification_locale = null;
		$filter              = function ( $email ) use ( &$notification_locale ) {
			$notification_locale = get_locale();
			return $email;
		};
		add_filter( 'two_factor_settings_changed_email', $filter );

		Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array() );

		remove_filter( 'two_factor_settings_changed_email', $filter );

		$this->assertSame( $recipient_locale, $notification_locale );
		$this->assertSame( $caller_locale, get_locale() );
	}

	/**
	 * Emails are sent in the language of the recipient, and the caller's language is restored.
	 *
	 * @covers Two_Factor_Core::notify_user_password_reset
	 * @covers Two_Factor_Core::notify_admin_user_password_reset
	 * @covers Two_Factor_Email::generate_and_email_token
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_emails_use_recipient_locale() {
		$user  = self::factory()->user->create_and_get( array( 'locale' => 'en_US' ) );
		$admin = self::factory()->user->create_and_get( array( 'locale' => 'en_US' ) );
		update_option( 'admin_email', $admin->user_email );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Backup_Codes' );

		// English is always installed, so use another language for the site.
		$site_locale = static function () {
			return 'de_DE';
		};
		$locales     = array();
		$log_locale  = static function ( $email ) use ( &$locales ) {
			$locales[] = determine_locale();
			return $email;
		};
		add_filter( 'locale', $site_locale, 1 );
		add_filter( 'wp_mail', $log_locale );

		try {
			Two_Factor_Core::notify_user_password_reset( $user );
			Two_Factor_Core::notify_admin_user_password_reset( $user );
			Two_Factor_Email::get_instance()->generate_and_email_token( $user );
			Two_Factor_Backup_Codes::notify_user_codes_running_low( $user );
			$restored_locale = determine_locale();
		} finally {
			remove_filter( 'locale', $site_locale, 1 );
			remove_filter( 'wp_mail', $log_locale );
		}

		$this->assertSame( array_fill( 0, 4, 'en_US' ), $locales );
		$this->assertSame( 'de_DE', $restored_locale );
	}

	/**
	 * Validate that the `two_factor_settings_changed_email` filter can customize the email
	 * content (recipient, subject, message, headers) without being able to suppress it.
	 *
	 * @covers Two_Factor_Core::notify_user_two_factor_settings_changed
	 */
	public function test_settings_changed_notification_content_is_filterable() {
		$user = self::factory()->user->create_and_get();

		$mailer = tests_retrieve_phpmailer_instance();

		add_filter(
			'two_factor_settings_changed_email',
			function ( $email, $filtered_user, $added, $removed ) use ( $user ) {
				$this->assertSame( $user->ID, $filtered_user->ID );
				$this->assertSame( array( 'Two_Factor_Dummy' ), $added );
				$this->assertSame( array(), $removed );

				$email['subject'] = 'Custom subject';

				return $email;
			},
			10,
			4
		);

		Two_Factor_Core::notify_user_two_factor_settings_changed( $user, array( 'Two_Factor_Dummy' ), array() );

		remove_all_filters( 'two_factor_settings_changed_email' );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertSame( 'Custom subject', $mailer->mock_sent[0]['subject'] );

		reset_phpmailer_instance();
	}

	/**
	 * Test filtering registered providers for user.
	 */
	public function test_can_filter_registered_providers_for_user() {
		$user      = self::factory()->user->create_and_get();
		$providers = Two_Factor_Core::get_providers();

		$this->assertEquals(
			$providers,
			Two_Factor_Core::get_supported_providers_for_user( $user ),
			'All providers are available by default'
		);

		$this->assertTrue( $providers['Two_Factor_Email']::is_supported_for_user( $user ), 'Email provider is supported by default' );

		add_filter(
			'two_factor_providers_for_user',
			function ( $providers, $user ) {
				$this->assertInstanceOf( WP_User::class, $user, 'A user referenced is passed to the filter' );

				return array_diff_key( $providers, array( 'Two_Factor_Email' => null ) );
			},
			10,
			2
		);

		$this->assertNotContains(
			'Two_Factor_Email',
			Two_Factor_Core::get_supported_providers_for_user( $user ),
			'Email provider can be disabled for a user'
		);

		$this->assertFalse( $providers['Two_Factor_Email']::is_supported_for_user( $user ), 'Email provider is disabled if not supported' );

		remove_all_filters( 'two_factor_providers_for_user' );
	}

	/**
	 * Test disabling default providers.
	 */
	public function test_can_disable_default_providers() {
		$user             = self::factory()->user->create_and_get();
		$providers        = Two_Factor_Core::get_providers();
		$default_provider = current( $providers );

		$this->assertContains( 'Two_Factor_Email', array_keys( $providers ), 'Email provider is enabled by default' );

		$this->assertTrue( $default_provider::is_supported_for_user( $user ), 'Available provider is supported by default' );

		add_filter(
			'two_factor_providers',
			function ( $providers ) {
				return array_diff_key( $providers, array( 'Two_Factor_Email' => null ) );
			}
		);

		$this->assertNotContains( 'Two_Factor_Email', array_keys( Two_Factor_Core::get_providers() ), 'Default provider can be disabled via a filter' );

		$this->assertFalse( $default_provider::is_supported_for_user( $user ), 'Disabled provider is not supported for user' );

		remove_all_filters( 'two_factor_providers' );
	}

	/**
	 * Plugin uninstall removes all user meta.
	 *
	 * @covers Two_Factor_Core::uninstall
	 */
	public function test_uninstall_removes_user_meta() {
		$user = self::factory()->user->create_and_get();

		// Enable a provider for the user.
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );

		$this->assertContains(
			'Two_Factor_Totp',
			Two_Factor_Core::get_enabled_providers_for_user( $user->ID ),
			'Sample provider was enabled'
		);

		Two_Factor_Core::uninstall();

		$this->assertNotContains(
			'Two_Factor_Totp',
			Two_Factor_Core::get_enabled_providers_for_user( $user->ID ),
			'Provider was disabled due to uninstall'
		);
	}

	/**
	 * Plugin uninstall removes all user meta even for disabled providers.
	 *
	 * @covers Two_Factor_Core::uninstall
	 */
	public function test_uninstall_removes_disabled_provider_user_meta() {
		$user = self::factory()->user->create_and_get();

		// Enable a provider for the user.
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );

		$totp_provider = Two_Factor_Totp::get_instance();

		$totp_provider->set_user_totp_key( $user->ID, 'some_key' );

		$this->assertEquals( 'some_key', $totp_provider->get_user_totp_key( $user->ID ), 'TOTP secret was set for user' );

		add_filter(
			'two_factor_providers',
			function ( $providers ) {
				return array_diff_key( $providers, array( 'Two_Factor_Totp' => null ) );
			}
		);

		$this->assertNotContains(
			'Two_Factor_Totp',
			Two_Factor_Core::get_enabled_providers_for_user( $user->ID ),
			'TOTP provider is disabled for everyone via filter'
		);

		Two_Factor_Core::uninstall();

		$this->assertEmpty( $totp_provider->get_user_totp_key( $user->ID ), 'TOTP secret was deleted during uninstall' );

		remove_all_filters( 'two_factor_providers' );
	}

	/**
	 * Plugin uninstall removes the site-wide enabled providers option.
	 *
	 * @covers Two_Factor_Core::uninstall
	 */
	public function test_uninstall_removes_enabled_providers_option() {
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Email' ) );

		$this->assertSame(
			array( 'Two_Factor_Email' ),
			get_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY ),
			'Enabled providers option was set'
		);

		Two_Factor_Core::uninstall();

		$this->assertFalse(
			get_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY ),
			'Enabled providers option was deleted during uninstall'
		);
	}

	/**
	 * Test delete_login_nonce removes the nonce.
	 *
	 * @covers Two_Factor_Core::delete_login_nonce
	 */
	public function test_delete_login_nonce() {
		$user_id = self::factory()->user->create();
		$nonce   = Two_Factor_Core::create_login_nonce( $user_id );

		$this->assertNotEmpty( $nonce, 'Login nonce was created' );
		$this->assertNotEmpty( get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ), 'Nonce meta exists' );

		$result = Two_Factor_Core::delete_login_nonce( $user_id );

		$this->assertTrue( $result, 'Nonce was deleted successfully' );
		$this->assertEmpty( get_user_meta( $user_id, Two_Factor_Core::USER_META_NONCE_KEY, true ), 'Nonce meta was removed' );
	}

	/**
	 * Test get_user_update_action_url generates correct URL.
	 *
	 * @covers Two_Factor_Core::get_user_update_action_url
	 */
	public function test_get_user_update_action_url() {
		$user_id = self::factory()->user->create();
		$action  = 'test_action';

		$url = Two_Factor_Core::get_user_update_action_url( $user_id, $action );

		$this->assertStringContainsString( 'two_factor_action=test_action', $url, 'URL contains action parameter' );
		$this->assertStringContainsString( '_two_factor_action_nonce=', $url, 'URL contains nonce parameter' );
	}

	/**
	 * Test get_user_two_factor_revalidate_url generates correct URL.
	 *
	 * @covers Two_Factor_Core::get_user_two_factor_revalidate_url
	 */
	public function test_get_user_two_factor_revalidate_url() {
		$url = Two_Factor_Core::get_user_two_factor_revalidate_url();

		$this->assertStringContainsString( 'action=revalidate_2fa', $url, 'URL contains revalidate action' );
		$this->assertStringNotContainsString( 'interim-login', $url, 'URL does not contain interim login by default' );

		$url_with_interim = Two_Factor_Core::get_user_two_factor_revalidate_url( true );

		$this->assertStringContainsString( 'interim-login=1', $url_with_interim, 'URL contains interim login when requested' );
	}

	/**
	 * Test is_valid_user_action validates actions correctly.
	 *
	 * @covers two_factor_is_valid_user_action
	 */
	public function test_is_valid_user_action() {
		$user_id = self::factory()->user->create();
		$action  = 'test_action';

		// Test without nonce.
		$this->assertFalse( two_factor_is_valid_user_action( $user_id, $action ), 'Action is invalid without nonce' );

		// Test with invalid nonce.
		$_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] = 'invalid_nonce';
		$this->assertFalse( two_factor_is_valid_user_action( $user_id, $action ), 'Action is invalid with wrong nonce' );

		// Test with valid nonce.
		$nonce = wp_create_nonce( sprintf( '%d-%s', $user_id, $action ) );
		$_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] = $nonce;
		$this->assertNotFalse( two_factor_is_valid_user_action( $user_id, $action ), 'Action is valid with correct nonce' );

		// Test with missing user_id.
		$this->assertFalse( two_factor_is_valid_user_action( 0, $action ), 'Action is invalid without user ID' );

		// Test with missing action.
		$this->assertFalse( two_factor_is_valid_user_action( $user_id, '' ), 'Action is invalid without action name' );

		// Cleanup.
		unset( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] );
	}

	/**
	 * Test current_user_being_edited returns correct user ID.
	 *
	 * @covers Two_Factor_Core::current_user_being_edited
	 */
	public function test_current_user_being_edited() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		// Test without user_id in request.
		$this->assertEquals( $user_id, Two_Factor_Core::current_user_being_edited(), 'Returns current user ID when no user_id in request' );

		// Test with user_id in request for current user.
		$_REQUEST['user_id'] = $user_id;
		$this->assertEquals( $user_id, Two_Factor_Core::current_user_being_edited(), 'Returns user ID from request when editing self' );

		// Test with admin editing another user.
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// On multisite, `edit_users` is reserved for network super admins, so a
		// plain site administrator cannot edit another user.
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}

		wp_set_current_user( $admin_id );
		$_REQUEST['user_id'] = $user_id;

		$this->assertEquals( $user_id, Two_Factor_Core::current_user_being_edited(), 'Returns user ID from request when admin edits user' );

		// Test with non-admin trying to edit another user.
		$other_user = self::factory()->user->create();
		wp_set_current_user( $other_user );
		$_REQUEST['user_id'] = $user_id;

		$this->assertEquals( $other_user, Two_Factor_Core::current_user_being_edited(), 'Returns current user ID when user lacks edit permission' );

		// Cleanup.
		unset( $_REQUEST['user_id'] );
	}

	/**
	 * Test trigger_user_settings_action triggers action hook.
	 *
	 * @covers Two_Factor_Core::trigger_user_settings_action
	 */
	public function test_trigger_user_settings_action() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$action        = 'test_action';
		$action_fired  = false;
		$received_args = array();

		// Add a test hook.
		$test_callback = function ( $uid, $act ) use ( &$action_fired, &$received_args ) {
			$action_fired  = true;
			$received_args = array( $uid, $act );
		};
		add_action( 'two_factor_user_settings_action', $test_callback, 10, 2 );

		// Test without valid nonce.
		Two_Factor_Core::trigger_user_settings_action();
		$this->assertFalse( $action_fired, 'Action does not fire without valid nonce' );

		// Set up valid action and nonce.
		$_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_QUERY_VAR ] = $action;
		$nonce = wp_create_nonce( sprintf( '%d-%s', $user_id, $action ) );
		$_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] = $nonce;

		// Trigger the action.
		Two_Factor_Core::trigger_user_settings_action();

		$this->assertTrue( $action_fired, 'Action fires with valid nonce' );
		$this->assertEquals( $user_id, $received_args[0], 'Action receives correct user ID' );
		$this->assertEquals( $action, $received_args[1], 'Action receives correct action name' );

		// Cleanup.
		remove_action( 'two_factor_user_settings_action', $test_callback, 10 );
		unset( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_QUERY_VAR ] );
		unset( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] );
	}

	/**
	 * Test get_primary_provider_for_user with multiple providers.
	 *
	 * @covers Two_Factor_Core::get_primary_provider_for_user
	 */
	public function test_get_primary_provider_for_user_with_multiple_providers() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Enable TOTP as well.
		$totp = Two_Factor_Totp::get_instance();
		$totp->set_user_totp_key( $user->ID, 'test_key' );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );

		// Get the initial primary provider.
		$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );
		$this->assertNotNull( $primary, 'Primary provider exists when multiple are enabled' );
		$initial_primary_key = $primary->get_key();
		$this->assertContains( $initial_primary_key, array( 'Two_Factor_Dummy', 'Two_Factor_Totp' ), 'Primary is one of enabled providers' );

		// Set Dummy as primary explicitly.
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Dummy' );
		$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );
		$this->assertEquals( 'Two_Factor_Dummy', $primary->get_key(), 'Primary provider can be set to Dummy' );

		// Set TOTP as primary.
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Totp' );
		$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );
		$this->assertEquals( 'Two_Factor_Totp', $primary->get_key(), 'Primary provider can be changed to TOTP' );

		// Disable TOTP, should fall back to Dummy.
		Two_Factor_Core::disable_provider_for_user( $user->ID, 'Two_Factor_Totp' );
		$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );
		$this->assertEquals( 'Two_Factor_Dummy', $primary->get_key(), 'Primary falls back when selected provider is disabled' );

		$this->clean_dummy_user();
	}

	/**
	 * Test get_primary_provider_for_user with filter.
	 *
	 * @covers Two_Factor_Core::get_primary_provider_for_user
	 */
	public function test_get_primary_provider_for_user_with_filter() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Enable Email provider as well.
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

		// Add filter to force Email as primary.
		add_filter(
			'two_factor_primary_provider_for_user',
			function ( $provider, $user_id ) use ( $user ) {
				if ( $user_id === $user->ID ) {
					return 'Two_Factor_Email';
				}
				return $provider;
			},
			10,
			2
		);

		$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );
		$this->assertEquals( 'Two_Factor_Email', $primary->get_key(), 'Filter can override primary provider' );

		remove_all_filters( 'two_factor_primary_provider_for_user' );
		$this->clean_dummy_user();
	}

	/**
	 * Verify get_primary_provider_for_user() returns a WP_Error instead of
	 * calling wp_die() when the user's only configured provider is no longer
	 * registered and no fallback is available.
	 *
	 * @covers Two_Factor_Core::get_primary_provider_for_user
	 */
	public function test_get_primary_provider_for_user_returns_wp_error_when_deregistered() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Missing' ) );
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Missing' );

		$filter = function () {
			return 'Two_Factor_Nonexistent';
		};

		add_filter( 'two_factor_fallback_provider_for_user', $filter );

		try {
			$primary = Two_Factor_Core::get_primary_provider_for_user( $user->ID );

			$this->assertInstanceOf( WP_Error::class, $primary, 'A deregistered provider with no fallback results in a WP_Error, not a fatal' );
			$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user->ID ), 'User is still treated as using two-factor (fail closed)' );
		} finally {
			remove_filter( 'two_factor_fallback_provider_for_user', $filter );
		}
	}

	/**
	 * Verify manage_users_custom_column() renders a non-fatal error indicator,
	 * instead of fataling the whole Users list table, when a user's provider
	 * has been deregistered.
	 *
	 * @covers Two_Factor_Core::manage_users_custom_column
	 */
	public function test_manage_users_custom_column_deregistered_provider() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Missing' ) );
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Missing' );

		$filter = function () {
			return 'Two_Factor_Nonexistent';
		};

		add_filter( 'two_factor_fallback_provider_for_user', $filter );

		try {
			$result = Two_Factor_Core::manage_users_custom_column( '', 'two-factor', $user->ID );

			$this->assertStringContainsString( 'legacy 2FA method', $result, 'Deregistered provider renders a legacy/error indicator instead of fataling' );
		} finally {
			remove_filter( 'two_factor_fallback_provider_for_user', $filter );
		}
	}

	/**
	 * Test show_two_factor_login displays login form.
	 *
	 * @covers Two_Factor_Core::show_two_factor_login
	 */
	public function test_show_two_factor_login() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		// Test with user parameter.
		ob_start();
		Two_Factor_Core::show_two_factor_login( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'wp-login.php', $output, 'Output contains login form action' );
		$this->assertStringContainsString( 'validate_2fa_form', $output, 'Output contains two-factor form' );
		$this->assertStringContainsString( 'wp-auth-nonce', $output, 'Output contains auth nonce field' );

		// Test without user parameter (uses current user).
		wp_set_current_user( $user->ID );
		ob_start();
		Two_Factor_Core::show_two_factor_login( null );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'wp-login.php', $output, 'Output contains login form with current user' );
		$this->assertStringContainsString( 'validate_2fa_form', $output, 'Output contains two-factor form for current user' );

		$this->clean_dummy_user();
	}

	/**
	 * Test get_supported_providers_for_user.
	 *
	 * @covers Two_Factor_Core::get_supported_providers_for_user
	 */
	public function test_get_supported_providers_for_user() {
		$user      = self::factory()->user->create_and_get();
		$providers = Two_Factor_Core::get_supported_providers_for_user( $user );

		$this->assertIsArray( $providers, 'Returns an array of providers' );
		$this->assertArrayHasKey( 'Two_Factor_Email', $providers, 'Email provider is supported by default' );
		$this->assertArrayHasKey( 'Two_Factor_Totp', $providers, 'TOTP provider is supported by default' );
	}

	/**
	 * Test user_two_factor_options output when backup codes are available.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options
	 */
	public function test_user_two_factor_options_mentions_recovery_codes_when_backup_codes_are_available() {
		$user = self::factory()->user->create_and_get();

		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

		try {
			$output = $this->render_user_two_factor_options( $user );

			$this->assertStringContainsString(
				'consider enabling a backup method like Recovery Codes',
				$output
			);
			$this->assertStringContainsString(
				'Configure a primary two-factor method along with a backup method, such as Recovery Codes',
				$output
			);
			$this->assertStringNotContainsString(
				'consider enabling an additional two-factor method',
				$output
			);
		} finally {
			$this->reset_profile_errors();
		}
	}

	/**
	 * Test user_two_factor_options output when backup codes are filtered out.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options
	 */
	public function test_user_two_factor_options_uses_generic_wording_when_backup_codes_are_filtered_out() {
		$filter = static function ( $providers ) {
			unset( $providers['Two_Factor_Backup_Codes'] );
			return $providers;
		};

		add_filter( 'two_factor_providers', $filter );

		try {
			$user = self::factory()->user->create_and_get();

			Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

			$output = $this->render_user_two_factor_options( $user );

			$this->assertStringContainsString(
				'consider enabling an additional two-factor method',
				$output
			);
			$this->assertStringContainsString(
				'Configure a primary two-factor method along with an additional two-factor method',
				$output
			);
			$this->assertStringNotContainsString( 'Recovery Codes', $output );
		} finally {
			remove_filter( 'two_factor_providers', $filter );
			$this->reset_profile_errors();
		}
	}

	/**
	 * Test is_user_using_two_factor with enabled provider.
	 *
	 * @covers Two_Factor_Core::is_user_using_two_factor
	 */
	public function test_is_user_using_two_factor_with_enabled_provider() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user->ID ), 'User with enabled provider is using two factor' );

		wp_set_current_user( $user->ID );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor(), 'Current user with enabled provider is using two factor' );

		$this->clean_dummy_user();
	}

	/**
	 * Test user_two_factor_options_update with invalid nonce.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_user_two_factor_options_update_with_invalid_nonce() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );

		// Do NOT set nonce — the function skips the update block entirely when nonce is absent.
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] = array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' );

		// Should not enable provider without a valid nonce.
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
		$this->assertEmpty( $providers, 'Providers not enabled without a valid nonce' );

		// Cleanup.
		unset( $_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] );
	}

	/**
	 * Test collect_auth_cookie_tokens stores tokens correctly.
	 *
	 * @covers Two_Factor_Core::collect_auth_cookie_tokens
	 */
	public function test_collect_auth_cookie_tokens() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'testuser',
				'user_pass'  => 'password123',
			)
		);

		// Reset the private static before the test to ensure a clean baseline,
		// but capture the original value so it can be restored afterward.
		$reflection = new ReflectionClass( Two_Factor_Core::class );
		$prop       = $reflection->getProperty( 'password_auth_tokens' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$original_tokens = $prop->getValue( null );

		try {
			$prop->setValue( null, array() );

			// Authenticate user — this fires set_auth_cookie / set_logged_in_cookie,
			// which call collect_auth_cookie_tokens() via hook.
			$authenticated = wp_signon(
				array(
					'user_login'    => 'testuser',
					'user_password' => 'password123',
				)
			);

			$this->assertSame( $user_id, $authenticated->ID, 'Correct user authenticated' );

			// Verify collect_auth_cookie_tokens() actually stored at least one token.
			$tokens = $prop->getValue( null );
			$this->assertNotEmpty( $tokens, 'collect_auth_cookie_tokens stored at least one token' );

			// Cleanup.
			WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		} finally {
			// Restore original static state to avoid leaking into other tests.
			$prop->setValue( null, $original_tokens );
		}
	}

	/**
	 * Test get_available_providers_for_user with configured providers.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_with_configured_providers() {
		$user = self::factory()->user->create_and_get();

		// Initially no providers.
		$this->assertEmpty( Two_Factor_Core::get_available_providers_for_user( $user->ID ), 'No providers available initially' );

		// Enable TOTP and configure it.
		$totp = Two_Factor_Totp::get_instance();
		$totp->set_user_totp_key( $user->ID, 'test_key' );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );

		$available = Two_Factor_Core::get_available_providers_for_user( $user->ID );
		$this->assertCount( 1, $available, 'One provider is available when configured' );
		$this->assertArrayHasKey( 'Two_Factor_Totp', $available, 'TOTP provider is available' );

		// Enable Dummy (always available).
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );
		$available = Two_Factor_Core::get_available_providers_for_user( $user->ID );
		$this->assertCount( 2, $available, 'Two providers are available' );
	}

	/**
	 * Ensure an intentionally emptied provider list is respected.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_respects_filter_cleared_list() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );

		$filter = function ( $enabled_providers, $user_id ) use ( $user ) {
			$this->assertSame( $user->ID, $user_id, 'Filter received expected user ID' );
			return array();
		};

		add_filter( 'two_factor_enabled_providers_for_user', $filter, 10, 2 );

		try {
			$this->assertEmpty(
				Two_Factor_Core::get_available_providers_for_user( $user->ID ),
				'No fallback provider is forced when the filter intentionally returns an empty list'
			);
		} finally {
			remove_filter( 'two_factor_enabled_providers_for_user', $filter, 10 );
		}
	}

	/**
	 * Ensure fallback still applies when configured providers are no longer registered.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_falls_back_when_configured_providers_are_missing() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Missing' ) );

		$available = Two_Factor_Core::get_available_providers_for_user( $user->ID );

		$this->assertCount( 1, $available, 'Email fallback remains active when configured providers are missing' );
		$this->assertArrayHasKey( 'Two_Factor_Email', $available, 'Emailed codes are forced on for missing configured providers' );
	}

	/**
	 * Ensure an unregistered `two_factor_fallback_provider_for_user` return value fails closed
	 * instead of silently letting the user through with no second factor.
	 *
	 * @covers Two_Factor_Core::get_available_providers_for_user
	 */
	public function test_get_available_providers_for_user_fails_closed_on_invalid_fallback_provider() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Missing' ) );

		$filter = function () {
			return 'Two_Factor_Nonexistent';
		};

		add_filter( 'two_factor_fallback_provider_for_user', $filter );

		try {
			$result = Two_Factor_Core::get_available_providers_for_user( $user->ID );

			$this->assertInstanceOf( WP_Error::class, $result, 'An unregistered fallback provider results in a WP_Error' );
			$this->assertSame( 'no_available_2fa_methods', $result->get_error_code() );
			$this->assertSame( 'Two_Factor_Nonexistent', $result->get_error_data()['fallback_provider'], 'Error data records the rejected fallback provider' );
		} finally {
			remove_filter( 'two_factor_fallback_provider_for_user', $filter );
		}
	}

	/**
	 * Verify process_provider() returns WP_Error when no provider is given.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_with_null_provider() {
		$user   = self::factory()->user->create_and_get();
		$result = Two_Factor_Core::process_provider( null, $user, true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'two_factor_provider_missing', $result->get_error_code() );
	}

	/**
	 * Verify process_provider() returns false when pre-processing signals a re-send.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_returns_false_when_pre_process_returns_true() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Email::get_instance();

		// Simulate a "resend code" request – triggers pre_process_authentication() to return true.
		$_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] = '1';
		$result = Two_Factor_Core::process_provider( $provider, $user, true );
		unset( $_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] );

		$this->assertFalse( $result );
	}

	/**
	 * Verify process_provider() returns false on a GET (non-POST) request.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_not_post_request() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Dummy::get_instance();

		$result = Two_Factor_Core::process_provider( $provider, $user, false );

		$this->assertFalse( $result );
	}

	/**
	 * Verify process_provider() returns WP_Error when the user is rate-limited.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_rate_limited() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Dummy::get_instance();

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 1 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );
	}

	/**
	 * Verify the rate-limit error message does not use alarming language.
	 *
	 * "ERROR:" and "automated attacks" are alarming to a legitimate user who
	 * simply mistyped their code. The message should be calm and actionable.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_rate_limit_error_message_is_calm_and_actionable() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Dummy::get_instance();

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 1 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		$result  = Two_Factor_Core::process_provider( $provider, $user, true );
		$message = $result->get_error_message();

		$this->assertStringNotContainsString( 'ERROR:', $message, 'Rate-limit message must not use the ERROR: prefix' );
		$this->assertStringNotContainsString( 'automated attacks', $message, 'Rate-limit message must not mention automated attacks' );
	}

	/**
	 * Verify process_provider() returns WP_Error and increments the failed-attempts
	 * counter when authentication fails.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_invalid_authentication() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Email::get_instance();

		// No code submitted in POST → validate_authentication() returns false.
		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'two_factor_invalid', $result->get_error_code() );
		$this->assertEquals( 1, (int) get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );
	}

	/**
	 * Verify process_provider() returns true when authentication succeeds.
	 *
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_process_provider_successful_authentication() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Dummy::get_instance();

		$result = Two_Factor_Core::process_provider( $provider, $user, true );

		$this->assertTrue( $result );
	}

	/**
	 * Verify _login_form_validate_2fa() renders the login form and creates a new
	 * nonce when the provider fails authentication.
	 *
	 * @covers Two_Factor_Core::_login_form_validate_2fa
	 */
	public function test_login_form_validate_2fa_provider_failure() {
		$user = self::factory()->user->create_and_get();
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

		$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
		$this->assertNotFalse( $login_nonce );

		// POST request but no email code supplied → provider fails.
		ob_start();
		Two_Factor_Core::_login_form_validate_2fa( $user, $login_nonce['key'], 'Two_Factor_Email', '', true );
		ob_end_clean();

		// Authentication did not succeed – no auth cookie should be set.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );

		// A new login nonce should have been created for the retry form.
		$stored_nonce = get_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, true );
		$this->assertNotEmpty( $stored_nonce );
	}

	/**
	 * Verify that rest_api_can_edit_user_and_update_two_factor_options() returns
	 * false when the current user cannot edit the target user.
	 *
	 * @covers Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options
	 */
	public function test_rest_api_can_edit_user_no_capability() {
		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$other_user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $subscriber->ID );

		$result = Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $other_user->ID );

		$this->assertFalse( $result );
	}

	/**
	 * Verify that rest_api_can_edit_user_and_update_two_factor_options() returns
	 * WP_Error when revalidation is required.
	 *
	 * @covers Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options
	 */
	public function test_rest_api_can_edit_user_revalidation_required() {
		$user = self::factory()->user->create_and_get();

		// Enable 2FA before the user's session starts, so the session carries no
		// two-factor metadata and current_user_can_update_two_factor_options( 'save' )
		// returns false. Enabling for the current user would flag their session.
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Dummy' );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		$result = Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $user->ID );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'revalidation_required', $result->get_error_code() );
	}

	/**
	 * Verify that rest_api_can_edit_user_and_update_two_factor_options() applies
	 * the two_factor_rest_api_can_edit_user filter when permissions are satisfied.
	 *
	 * @covers Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options
	 */
	public function test_rest_api_can_edit_user_filter_overrides() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID );

		// Set up a valid 2FA session so save-context passes.
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$token   = wp_get_session_token();
		$session = $manager->get( $token );

		$session['two-factor-provider'] = 'Two_Factor_Dummy';
		$session['two-factor-login']    = time();
		$manager->update( $token, $session );

		// Filter should receive (true, $user_id) and its return value used.
		$filter_received_user_id = null;
		$filter                  = function ( $can, $user_id ) use ( &$filter_received_user_id ) {
			$filter_received_user_id = $user_id;
			return false;
		};
		add_filter( 'two_factor_rest_api_can_edit_user', $filter, 10, 2 );

		$result = Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $user->ID );

		remove_filter( 'two_factor_rest_api_can_edit_user', $filter, 10 );

		$this->assertFalse( $result, 'Filter return value overrides default' );
		$this->assertSame( $user->ID, $filter_received_user_id, 'Filter receives correct user ID' );
	}

	/**
	 * Get the logins listed on the Users screen for a Two-Factor view.
	 *
	 * @param string $view  Either 'enabled' or 'disabled'.
	 * @param int[]  $users User IDs to look at.
	 * @return string[]
	 */
	private function get_users_in_two_factor_view( $view, $users ) {
		$_GET['two_factor'] = $view;

		$query = new WP_User_Query(
			apply_filters(
				'users_list_table_query_args',
				array(
					'include' => $users,
					'orderby' => 'login',
				)
			)
		);

		unset( $_GET['two_factor'] );

		return wp_list_pluck( $query->get_results(), 'user_login' );
	}

	/**
	 * Verify the Users screen views list users with and without Two-Factor.
	 *
	 * @covers Two_Factor_Core::filter_users_list_query_args
	 * @covers Two_Factor_Core::filter_user_query_by_two_factor_status
	 */
	public function test_users_views_split_users_by_two_factor_status() {
		$never_set = self::factory()->user->create(
			array(
				'user_login' => 'view-a-never',
				'role'       => 'author',
			)
		);
		$emptied   = self::factory()->user->create(
			array(
				'user_login' => 'view-b-emptied',
				'role'       => 'author',
			)
		);
		$email     = self::factory()->user->create(
			array(
				'user_login' => 'view-c-email',
				'role'       => 'author',
			)
		);
		$editor    = self::factory()->user->create(
			array(
				'user_login' => 'view-d-editor',
				'role'       => 'editor',
			)
		);
		$users     = array( $never_set, $emptied, $email, $editor );

		update_user_meta( $emptied, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array() );
		update_user_meta( $email, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );

		$this->assertSame( array( 'view-c-email' ), $this->get_users_in_two_factor_view( 'enabled', $users ) );
		$this->assertSame( array( 'view-a-never', 'view-b-emptied', 'view-d-editor' ), $this->get_users_in_two_factor_view( 'disabled', $users ) );
		$this->assertCount( 4, $this->get_users_in_two_factor_view( 'something-else', $users ) );

		// Users in enforced roles are asked for an email code, so they count as enabled.
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );
		$this->assertSame( array( 'view-c-email', 'view-d-editor' ), $this->get_users_in_two_factor_view( 'enabled', $users ) );
		$this->assertSame( array( 'view-a-never', 'view-b-emptied' ), $this->get_users_in_two_factor_view( 'disabled', $users ) );

		// Without the Email method, nobody can be asked for an email code.
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Totp' ) );
		$this->assertSame( array( 'view-c-email' ), $this->get_users_in_two_factor_view( 'enabled', $users ) );
		delete_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY );

		// Enforcing Two-Factor for all users leaves nobody in the disabled view.
		update_option( 'two_factor_enforced_roles', array( 'two_factor_all_users' ) );
		$this->assertCount( 4, $this->get_users_in_two_factor_view( 'enabled', $users ) );
		$this->assertSame( array(), $this->get_users_in_two_factor_view( 'disabled', $users ) );
		delete_option( 'two_factor_enforced_roles' );
	}

	/**
	 * Verify users in an enforced role that is no longer registered are listed as disabled.
	 *
	 * @covers Two_Factor_Core::filter_user_query_by_two_factor_status
	 */
	public function test_users_views_ignore_enforced_roles_that_are_not_registered() {
		add_role( 'view_custom_role', 'Custom role' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.custom_role_add_role
		$user = self::factory()->user->create(
			array(
				'user_login' => 'view-custom-role',
				'role'       => 'view_custom_role',
			)
		);
		update_option( 'two_factor_enforced_roles', array( 'view_custom_role' ) );

		$this->assertSame( array( 'view-custom-role' ), $this->get_users_in_two_factor_view( 'enabled', array( $user ) ) );

		remove_role( 'view_custom_role' );
		clean_user_cache( $user );

		$enabled  = $this->get_users_in_two_factor_view( 'enabled', array( $user ) );
		$disabled = $this->get_users_in_two_factor_view( 'disabled', array( $user ) );
		$is_using = Two_Factor_Core::is_user_using_two_factor( $user );

		delete_option( 'two_factor_enforced_roles' );

		$this->assertFalse( $is_using );
		$this->assertSame( array(), $enabled );
		$this->assertSame( array( 'view-custom-role' ), $disabled );
	}

	/**
	 * Verify the views don't change the network Users screen, where the links are not shown.
	 *
	 * @covers Two_Factor_Core::filter_users_list_query_args
	 */
	public function test_users_views_leave_the_network_users_screen_alone() {
		$_GET['two_factor'] = 'disabled';
		set_current_screen( 'users-network' );

		$args = apply_filters( 'users_list_table_query_args', array( 'number' => 20 ) );

		set_current_screen( 'front' );
		unset( $_GET['two_factor'] );

		$this->assertSame( array( 'number' => 20 ), $args );
	}

	/**
	 * Verify a Two-Factor view keeps the meta query set by another plugin.
	 *
	 * @covers Two_Factor_Core::filter_users_list_query_args
	 * @covers Two_Factor_Core::filter_user_query_by_two_factor_status
	 */
	public function test_users_views_keep_existing_meta_query() {
		$match    = self::factory()->user->create( array( 'user_login' => 'view-match' ) );
		$other    = self::factory()->user->create( array( 'user_login' => 'view-other' ) );
		$with_2fa = self::factory()->user->create( array( 'user_login' => 'view-with-2fa' ) );

		update_user_meta( $match, 'department', 'sales' );
		update_user_meta( $with_2fa, 'department', 'sales' );
		update_user_meta( $with_2fa, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );

		$_GET['two_factor'] = 'disabled';

		$query = new WP_User_Query(
			apply_filters(
				'users_list_table_query_args',
				array(
					'include'    => array( $match, $other, $with_2fa ),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small test query.
						array(
							'key'   => 'department',
							'value' => 'sales',
						),
					),
				)
			)
		);

		unset( $_GET['two_factor'] );

		$this->assertSame( array( 'view-match' ), wp_list_pluck( $query->get_results(), 'user_login' ) );
	}

	/**
	 * Verify the selected view is added to the search form once, and only when a view is selected.
	 *
	 * @covers Two_Factor_Core::render_users_view_field
	 */
	public function test_render_users_view_field() {
		$_GET['two_factor'] = 'disabled';

		$top    = get_echo( 'do_action', array( 'restrict_manage_users', 'top' ) );
		$bottom = get_echo( 'do_action', array( 'restrict_manage_users', 'bottom' ) );

		$_GET['two_factor'] = 'something-else';

		$unknown = get_echo( 'do_action', array( 'restrict_manage_users', 'top' ) );

		unset( $_GET['two_factor'] );

		$this->assertSame( '<input type="hidden" name="two_factor" value="disabled" />', $top );
		$this->assertSame( '', $bottom );
		$this->assertSame( '', $unknown );
	}

	/**
	 * Verify the Two-Factor views are added and the selected one is marked as current.
	 *
	 * @covers Two_Factor_Core::filter_users_views
	 * @covers Two_Factor_Core::filter_user_query_by_two_factor_status
	 */
	public function test_filter_users_views() {
		$users = self::factory()->user->create_many( 3 );
		update_user_meta( $users[0], Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );

		$total   = ( new WP_User_Query( array( 'fields' => 'ID' ) ) )->get_total();
		$enabled = 0;
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
			$enabled += Two_Factor_Core::is_user_using_two_factor( $user_id ) ? 1 : 0;
		}

		$_GET['two_factor'] = 'enabled';

		$views = apply_filters( 'views_users', array( 'all' => '<a href="users.php" class="current" aria-current="page">All</a>' ) );

		unset( $_GET['two_factor'] );

		$this->assertGreaterThan( 0, $enabled );
		$this->assertStringContainsString( sprintf( '<span class="count">(%d)</span>', $enabled ), $views['two-factor-enabled'] );
		$this->assertStringContainsString( sprintf( '<span class="count">(%d)</span>', $total - $enabled ), $views['two-factor-disabled'] );

		$this->assertSame( array( 'all', 'two-factor-enabled', 'two-factor-disabled' ), array_keys( $views ) );
		$this->assertStringNotContainsString( 'current', $views['all'] );
		$this->assertStringContainsString( 'aria-current="page"', $views['two-factor-enabled'] );
		$this->assertStringNotContainsString( 'aria-current', $views['two-factor-disabled'] );
	}

	/**
	 * Get a user ID that does not belong to any user.
	 *
	 * @return int
	 */
	private function get_missing_user_id() {
		global $wpdb;

		$max_id = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
		$id     = $max_id + 1000;

		$this->assertFalse( get_user_by( 'id', $id ) );

		return $id;
	}

	/**
	 * Verify that a caller without the capability gets a plain `false` for a
	 * missing user ID, identical to the response for an existing user, so the
	 * helper cannot be used to probe which user IDs exist.
	 *
	 * This locks in the capability-before-existence check order.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 */
	public function test_rest_api_check_edit_capability_and_user_exists_does_not_reveal_missing_users() {
		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$other_user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$missing_id = $this->get_missing_user_id();

		wp_set_current_user( $subscriber->ID );

		$missing_result  = Two_Factor_Core::rest_api_check_edit_capability_and_user_exists( $missing_id );
		$existing_result = Two_Factor_Core::rest_api_check_edit_capability_and_user_exists( $other_user->ID );

		$this->assertNotWPError( $missing_result, 'A missing user ID must not produce a not-found error for an unauthorized caller.' );
		$this->assertFalse( $missing_result );
		$this->assertSame( $existing_result, $missing_result, 'Missing and existing user IDs are indistinguishable to an unauthorized caller.' );

		// The full REST permission check inherits the same behavior.
		$this->assertFalse( Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $missing_id ) );
	}

	/**
	 * Verify that a caller who can edit users gets a 404 not-found error for a
	 * missing user ID.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 */
	public function test_rest_api_check_edit_capability_and_user_exists_reports_missing_user_to_admin() {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );

		// On multisite, `edit_users` is reserved for network super admins.
		if ( is_multisite() ) {
			grant_super_admin( $admin->ID );
		}

		wp_set_current_user( $admin->ID );

		$result = Two_Factor_Core::rest_api_check_edit_capability_and_user_exists( $this->get_missing_user_id() );

		$this->assertWPError( $result );
		$this->assertSame( 'rest_user_invalid_id', $result->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	/**
	 * Verify that the helper allows editing an existing user the caller can edit,
	 * without applying the `two_factor_rest_api_can_edit_user` filter.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 */
	public function test_rest_api_check_edit_capability_and_user_exists_allows_existing_user_without_filter() {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user->ID );

		add_filter( 'two_factor_rest_api_can_edit_user', '__return_false' );
		$result = Two_Factor_Core::rest_api_check_edit_capability_and_user_exists( $user->ID );
		remove_filter( 'two_factor_rest_api_can_edit_user', '__return_false' );

		$this->assertTrue( $result );
	}

	/**
	 * Verify filter_manage_users_columns() adds the two-factor column.
	 *
	 * @covers Two_Factor_Core::filter_manage_users_columns
	 */
	public function test_filter_manage_users_columns() {
		$columns = array(
			'username' => 'Username',
			'email'    => 'Email',
		);

		$result = Two_Factor_Core::filter_manage_users_columns( $columns );

		$this->assertArrayHasKey( 'two-factor', $result );
		// Existing columns must be preserved.
		$this->assertSame( 'Username', $result['username'] );
	}

	/**
	 * Verify manage_users_custom_column() returns the original output for
	 * columns other than 'two-factor'.
	 *
	 * @covers Two_Factor_Core::manage_users_custom_column
	 */
	public function test_manage_users_custom_column_wrong_column() {
		$result = Two_Factor_Core::manage_users_custom_column( 'original_output', 'username', 1 );

		$this->assertSame( 'original_output', $result );
	}

	/**
	 * Verify manage_users_custom_column() returns a "Disabled" indicator for
	 * users who have not enabled two-factor.
	 *
	 * @covers Two_Factor_Core::manage_users_custom_column
	 */
	public function test_manage_users_custom_column_disabled() {
		$user = self::factory()->user->create_and_get();

		$result = Two_Factor_Core::manage_users_custom_column( '', 'two-factor', $user->ID );

		$this->assertStringContainsString( 'Disabled', $result );
	}

	/**
	 * Verify manage_users_custom_column() returns the provider label for users
	 * who have two-factor enabled.
	 *
	 * @covers Two_Factor_Core::manage_users_custom_column
	 */
	public function test_manage_users_custom_column_enabled() {
		$user = $this->get_dummy_user( array( 'Two_Factor_Dummy' => 'Two_Factor_Dummy' ) );

		$result = Two_Factor_Core::manage_users_custom_column( '', 'two-factor', $user->ID );

		$this->assertSame( Two_Factor_Dummy::get_instance()->get_label(), $result );

		$this->clean_dummy_user();
	}

	/**
	 * Verify wp_login() returns early without side-effects for users who have
	 * not enabled two-factor authentication.
	 *
	 * @covers Two_Factor_Core::wp_login
	 */
	public function test_wp_login_non_two_factor_user() {
		$user = self::factory()->user->create_and_get();
		// No 2FA providers enabled – is_user_using_two_factor() returns false.

		// Should return without touching auth cookies or destroying sessions.
		Two_Factor_Core::wp_login( $user->user_login, $user );

		// No auth cookie set by wp_login for a non-2FA user.
		$this->assertArrayNotHasKey( AUTH_COOKIE, $_COOKIE );
	}

	/**
	 * Verify add_settings_action_link() prepends a settings link.
	 *
	 * @covers Two_Factor_Core::add_settings_action_link
	 */
	public function test_add_settings_action_link() {
		$old_user_id = get_current_user_id();
		$admin       = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );

		$links  = array( 'deactivate' => '<a href="#">Deactivate</a>' );
		$result = Two_Factor_Core::add_settings_action_link( $links );

		wp_set_current_user( $old_user_id );

		// Settings link should be first.
		$this->assertCount( 3, $result );
		$first = reset( $result );
		$this->assertStringContainsString( '<a', $first );
		$this->assertStringContainsString( 'Settings', $first );
		$this->assertStringContainsString( 'options-general.php', $first );
	}

	/**
	 * Create a user with every Two Factor record in place.
	 *
	 * Returns the user along with the sensitive strings that must never
	 * show up in an export.
	 *
	 * @return array
	 */
	private function get_fully_configured_user() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Totp', 'Two_Factor_Email', 'Two_Factor_Backup_Codes' ) );
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Totp' );
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() - 100 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, 'login-nonce' );
		update_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true );

		$totp = Two_Factor_Totp::get_instance();
		$totp->set_user_totp_key( $user->ID, Two_Factor_Totp::generate_key() );
		update_user_meta( $user->ID, Two_Factor_Totp::LAST_SUCCESSFUL_LOGIN_META_KEY, time() - 50 );

		$email        = Two_Factor_Email::get_instance();
		$token        = $email->generate_token( $user->ID );
		$token_hashed = get_user_meta( $user->ID, Two_Factor_Email::TOKEN_META_KEY, true );

		$codes        = Two_Factor_Backup_Codes::get_instance()->generate_codes( $user );
		$codes_hashed = (array) get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );

		$sensitive = array_merge(
			array( $totp->get_user_totp_key( $user->ID ), $token, $token_hashed ),
			$codes,
			$codes_hashed
		);

		return array(
			'user'      => $user,
			'sensitive' => array_filter( $sensitive ),
		);
	}

	/**
	 * Verify the personal data exporter and eraser are registered.
	 *
	 * @covers Two_Factor_Core::add_hooks
	 */
	public function test_add_hooks_privacy_filters() {
		Two_Factor_Core::add_hooks( new Two_Factor_Compat() );

		$this->assertGreaterThan(
			0,
			has_filter(
				'wp_privacy_personal_data_exporters',
				array( 'Two_Factor_Core', 'register_personal_data_exporter' )
			)
		);
		$this->assertGreaterThan(
			0,
			has_filter(
				'wp_privacy_personal_data_erasers',
				array( 'Two_Factor_Core', 'register_personal_data_eraser' )
			)
		);
	}

	/**
	 * Verify the exporter registration adds the plugin entry.
	 *
	 * @covers Two_Factor_Core::register_personal_data_exporter
	 */
	public function test_register_personal_data_exporter() {
		$exporters = Two_Factor_Core::register_personal_data_exporter( array() );

		$this->assertArrayHasKey( 'two-factor', $exporters );
		$this->assertSame( array( 'Two_Factor_Core', 'personal_data_exporter' ), $exporters['two-factor']['callback'] );
		$this->assertNotEmpty( $exporters['two-factor']['exporter_friendly_name'] );
	}

	/**
	 * Verify the exporter returns nothing for an unknown email address.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_unknown_email() {
		$response = Two_Factor_Core::personal_data_exporter( 'nobody@example.com' );

		$this->assertSame( array(), $response['data'] );
		$this->assertTrue( $response['done'] );
	}

	/**
	 * Verify the exporter returns nothing for a user without Two Factor data.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_user_without_two_factor() {
		$user     = self::factory()->user->create_and_get();
		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$this->assertSame( array(), $response['data'] );
		$this->assertTrue( $response['done'] );
	}

	/**
	 * Verify the exporter includes the records kept by the core.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_includes_core_records() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$this->assertTrue( $response['done'] );
		$this->assertSame( 'two-factor', $response['data'][0]['group_id'] );

		$items = $response['data'][0]['data'];
		$names = wp_list_pluck( $items, 'name' );

		$this->assertContains( 'Enabled Two Factor methods', $names );
		$this->assertContains( 'Primary Two Factor method', $names );
		$this->assertContains( 'Failed Two Factor login attempts', $names );
		$this->assertContains( 'Last failed Two Factor login', $names );
		$this->assertContains( 'Password reset by Two Factor', $names );

		$values = array_combine( $names, wp_list_pluck( $items, 'value' ) );
		$this->assertSame( 'Authenticator App, Email, Recovery Codes', $values['Enabled Two Factor methods'] );
		$this->assertSame( 'Authenticator App', $values['Primary Two Factor method'] );
		$this->assertSame( '3', $values['Failed Two Factor login attempts'] );
		$this->assertNotEmpty( $values['Last failed Two Factor login'] );
		$this->assertNotEmpty( $values['Password reset by Two Factor'] );
	}

	/**
	 * Verify the exporter shows the provider key for providers that no
	 * longer exist.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_falls_back_to_provider_key() {
		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email', 'Removed_Provider' ) );
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Removed_Provider' );

		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$items  = $response['data'][0]['data'];
		$values = array_combine( wp_list_pluck( $items, 'name' ), wp_list_pluck( $items, 'value' ) );

		$this->assertSame( 'Email, Removed_Provider', $values['Enabled Two Factor methods'] );
		$this->assertSame( 'Removed_Provider', $values['Primary Two Factor method'] );
	}

	/**
	 * Verify malformed provider meta does not stop the export.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_handles_malformed_provider_meta() {
		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email', array( 'Two_Factor_Totp' ) ) );
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, array( 'Two_Factor_Totp' ) );

		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$items  = $response['data'][0]['data'];
		$values = array_combine( wp_list_pluck( $items, 'name' ), wp_list_pluck( $items, 'value' ) );

		$this->assertSame( 'Email, Unknown', $values['Enabled Two Factor methods'] );
		$this->assertSame( 'Unknown', $values['Primary Two Factor method'] );
	}

	/**
	 * Verify the exporter adds the Two Factor details to the sessions
	 * exported by core.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_includes_session_data() {
		$user = self::factory()->user->create_and_get();
		update_user_meta(
			$user->ID,
			'session_tokens',
			array(
				'two-factor-session' => array(
					'expiration'          => time() + HOUR_IN_SECONDS,
					'login'               => time() - 100,
					'two-factor-login'    => time() - 90,
					'two-factor-provider' => 'Two_Factor_Totp',
				),
				'enabled-session'    => array(
					'expiration'          => time() + HOUR_IN_SECONDS,
					'login'               => time() - 80,
					'two-factor-login'    => time() - 70,
					'two-factor-provider' => '',
				),
				'password-session'   => array(
					'expiration' => time() + HOUR_IN_SECONDS,
					'login'      => time() - 50,
				),
			)
		);

		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$this->assertCount( 2, $response['data'] );

		$item = $response['data'][0];
		$this->assertSame( 'session-tokens', $item['group_id'] );
		$this->assertSame( "session-tokens-{$user->ID}-two-factor-session", $item['item_id'] );

		$values = array_combine( wp_list_pluck( $item['data'], 'name' ), wp_list_pluck( $item['data'], 'value' ) );
		$this->assertNotEmpty( $values['Two Factor verified'] );
		$this->assertSame( 'Authenticator App', $values['Two Factor method'] );

		// The item ID must match core so both are merged into one session.
		$core_export = wp_user_personal_data_exporter( $user->user_email );
		$this->assertContains( $item['item_id'], wp_list_pluck( $core_export['data'], 'item_id' ) );

		// A session where Two Factor was enabled has no method to show.
		$enabled_item = $response['data'][1];
		$this->assertSame( "session-tokens-{$user->ID}-enabled-session", $enabled_item['item_id'] );

		$values = array_combine( wp_list_pluck( $enabled_item['data'], 'name' ), wp_list_pluck( $enabled_item['data'], 'value' ) );
		$this->assertArrayNotHasKey( 'Two Factor verified', $values );
		$this->assertNotEmpty( $values['Two Factor enabled'] );
		$this->assertStringContainsString( 'enabled during this session', $values['Two Factor method'] );
	}

	/**
	 * Verify the exporter includes the records kept by the providers.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_includes_provider_records() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$items = $response['data'][0]['data'];
		$names = wp_list_pluck( $items, 'name' );

		$this->assertContains( 'Authenticator app (TOTP)', $names );
		$this->assertContains( 'Last successful TOTP verification', $names );
		$this->assertContains( 'Email login code', $names );
		$this->assertContains( 'Recovery codes', $names );

		$values = array_combine( $names, wp_list_pluck( $items, 'value' ) );
		$this->assertSame( 'Configured', $values['Authenticator app (TOTP)'] );
		$this->assertNotEmpty( $values['Last successful TOTP verification'] );
		$this->assertStringContainsString( 'was generated on', $values['Email login code'] );
		$this->assertStringContainsString( '10 unused codes', $values['Recovery codes'] );
	}

	/**
	 * Verify the export contains no secret, code or hash.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_does_not_leak_secrets() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$payload = wp_json_encode( $response, JSON_UNESCAPED_SLASHES );

		foreach ( $setup['sensitive'] as $secret ) {
			$this->assertStringNotContainsString( $secret, $payload );
		}
	}

	/**
	 * Verify the exporter includes providers that are disabled in the
	 * site-wide settings.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_includes_site_disabled_providers() {
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Email' ) );

		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );

		$items = $response['data'][0]['data'];
		$names = wp_list_pluck( $items, 'name' );

		$this->assertContains( 'Authenticator app (TOTP)', $names );
		$this->assertContains( 'Recovery codes', $names );
	}

	/**
	 * Verify the exporter includes third-party providers that are disabled
	 * in the site-wide settings, and keeps the site-wide filter in place.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_includes_site_disabled_third_party_providers() {
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Email' ) );

		// Register a third-party provider before the site-wide filter runs.
		$add_provider = static function ( $providers ) {
			$providers['Two_Factor_Third_Party'] = '';
			return $providers;
		};
		$map_class    = static function () {
			return 'Two_Factor_Dummy';
		};
		add_filter( 'two_factor_providers', $add_provider, 5 );
		add_filter( 'two_factor_provider_classname_Two_Factor_Third_Party', $map_class );

		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Third_Party' );

		$response = Two_Factor_Core::personal_data_exporter( $user->user_email );
		$items    = wp_list_pluck( $response['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'Dummy Method', $items['Primary Two Factor method'] );
		$this->assertArrayNotHasKey( 'Two_Factor_Third_Party', Two_Factor_Core::get_providers() );

		remove_filter( 'two_factor_providers', $add_provider, 5 );
		remove_filter( 'two_factor_provider_classname_Two_Factor_Third_Party', $map_class );
	}

	/**
	 * Verify the exporter skips a provider that has no export method.
	 *
	 * @covers Two_Factor_Core::personal_data_exporter
	 */
	public function test_personal_data_exporter_skips_provider_without_export_method() {
		$provider     = new class() {
			/**
			 * Matches the provider singleton accessor.
			 */
			public static function get_instance() {
				return new self();
			}
		};
		$add_provider = static function ( $providers ) use ( $provider ) {
			$providers['Two_Factor_Standalone'] = '';
			return $providers;
		};
		$map_class    = static function () use ( $provider ) {
			return get_class( $provider );
		};
		add_filter( 'two_factor_providers', $add_provider );
		add_filter( 'two_factor_provider_classname_Two_Factor_Standalone', $map_class );

		$response = Two_Factor_Core::personal_data_exporter( self::factory()->user->create_and_get()->user_email );

		$this->assertTrue( $response['done'] );

		remove_filter( 'two_factor_providers', $add_provider );
		remove_filter( 'two_factor_provider_classname_Two_Factor_Standalone', $map_class );
	}

	/**
	 * Verify the eraser skips a provider that has no erasure methods.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_skips_provider_without_erasure_methods() {
		$provider     = new class() {
			/**
			 * Matches the provider singleton accessor.
			 */
			public static function get_instance() {
				return new self();
			}
		};
		$add_provider = static function ( $providers ) use ( $provider ) {
			$providers['Two_Factor_Standalone'] = '';
			return $providers;
		};
		$map_class    = static function () use ( $provider ) {
			return get_class( $provider );
		};
		add_filter( 'two_factor_providers', $add_provider );
		add_filter( 'two_factor_provider_classname_Two_Factor_Standalone', $map_class );

		$response = Two_Factor_Core::personal_data_eraser( self::factory()->user->create_and_get()->user_email );

		$this->assertTrue( $response['done'] );

		remove_filter( 'two_factor_providers', $add_provider );
		remove_filter( 'two_factor_provider_classname_Two_Factor_Standalone', $map_class );
	}

	/**
	 * Verify the eraser ignores key lists that are not arrays.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_ignores_non_array_key_lists() {
		$provider     = new class() {
			/**
			 * Matches the provider singleton accessor.
			 */
			public static function get_instance() {
				return new self();
			}

			/**
			 * A broken override of the erasable keys.
			 */
			public static function privacy_eraser_user_meta_keys() {
				return null;
			}

			/**
			 * A broken override of the stored keys.
			 */
			public static function uninstall_user_meta_keys() {
				return false;
			}
		};
		$add_provider = static function ( $providers ) {
			$providers['Two_Factor_Broken'] = '';
			return $providers;
		};
		$map_class    = static function () use ( $provider ) {
			return get_class( $provider );
		};
		add_filter( 'two_factor_providers', $add_provider );
		add_filter( 'two_factor_provider_classname_Two_Factor_Broken', $map_class );

		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, 'nonce' );

		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		remove_filter( 'two_factor_providers', $add_provider );
		remove_filter( 'two_factor_provider_classname_Two_Factor_Broken', $map_class );

		$this->assertTrue( $response['items_removed'] );
		$this->assertFalse( metadata_exists( 'user', $user->ID, Two_Factor_Core::USER_META_NONCE_KEY ) );
	}

	/**
	 * Verify format_privacy_timestamp() handles empty and set timestamps.
	 *
	 * @covers Two_Factor_Core::format_privacy_timestamp
	 */
	public function test_format_privacy_timestamp() {
		$this->assertSame( '', Two_Factor_Core::format_privacy_timestamp( '' ) );
		$this->assertSame( '', Two_Factor_Core::format_privacy_timestamp( 0 ) );

		$timestamp = time() - 100;
		$formatted = Two_Factor_Core::format_privacy_timestamp( $timestamp );

		$this->assertNotEmpty( $formatted );
		$this->assertStringContainsString( gmdate( 'Y', $timestamp ), $formatted );
	}

	/**
	 * Verify the eraser registration adds the plugin entry.
	 *
	 * @covers Two_Factor_Core::register_personal_data_eraser
	 */
	public function test_register_personal_data_eraser() {
		$erasers = Two_Factor_Core::register_personal_data_eraser( array() );

		$this->assertArrayHasKey( 'two-factor', $erasers );
		$this->assertSame( array( 'Two_Factor_Core', 'personal_data_eraser' ), $erasers['two-factor']['callback'] );
		$this->assertNotEmpty( $erasers['two-factor']['eraser_friendly_name'] );
	}

	/**
	 * Verify the eraser does nothing for an unknown email address.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_unknown_email() {
		$response = Two_Factor_Core::personal_data_eraser( 'nobody@example.com' );

		$this->assertFalse( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertSame( array(), $response['messages'] );
		$this->assertTrue( $response['done'] );
	}

	/**
	 * Verify the eraser does nothing for a user without Two Factor data.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_user_without_two_factor() {
		$user     = self::factory()->user->create_and_get();
		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertFalse( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertTrue( $response['done'] );
	}

	/**
	 * Verify the eraser removes the short-lived records, including the
	 * pending email code. The TOTP replay timestamp is not removed, it
	 * still blocks reuse of the most recent code.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_removes_short_lived_records() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertTrue( $response['items_removed'] );
		$this->assertTrue( $response['done'] );

		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_META_NONCE_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Email::TOKEN_META_KEY, true ) );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Email::TOKEN_META_KEY_TIMESTAMP, true ) );

		// The TOTP replay timestamp is retained to keep blocking code reuse.
		$this->assertNotEmpty( get_user_meta( $user->ID, Two_Factor_Totp::LAST_SUCCESSFUL_LOGIN_META_KEY, true ) );
	}

	/**
	 * Verify the eraser keeps the credentials so the account stays protected.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_keeps_credentials() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertSame(
			array( 'Two_Factor_Totp', 'Two_Factor_Email', 'Two_Factor_Backup_Codes' ),
			get_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true )
		);
		$this->assertSame( 'Two_Factor_Totp', get_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, true ) );
		$this->assertNotEmpty( Two_Factor_Totp::get_instance()->get_user_totp_key( $user->ID ) );
		$this->assertNotEmpty( get_user_meta( $user->ID, Two_Factor_Totp::LAST_SUCCESSFUL_LOGIN_META_KEY, true ) );
		$this->assertNotEmpty( get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true ) );
	}

	/**
	 * Verify the eraser keeps the login protection records, so an erasure
	 * request cannot reset the brute force backoff or the forced password reset.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_keeps_login_protection_records() {
		$setup = $this->get_fully_configured_user();
		$user  = $setup['user'];
		Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertEquals( 3, get_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );
		$this->assertNotEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, true ) );
		$this->assertNotEmpty( get_user_meta( $user->ID, Two_Factor_Core::USER_PASSWORD_WAS_RESET_KEY, true ) );
	}

	/**
	 * Verify the login protection records alone are reported as retained.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_reports_retained_login_protection_records() {
		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 2 );

		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
		$this->assertStringContainsString( 'login protection records', $response['messages'][0] );
	}

	/**
	 * Verify the Two Factor details of a session are reported as retained.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_reports_retained_session_details() {
		$user = self::factory()->user->create_and_get();
		update_user_meta(
			$user->ID,
			'session_tokens',
			array(
				'two-factor-session' => array(
					'expiration'          => time() + HOUR_IN_SECONDS,
					'two-factor-login'    => time() - 90,
					'two-factor-provider' => 'Two_Factor_Totp',
				),
			)
		);

		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
		$this->assertStringContainsString( 'session details', $response['messages'][0] );
	}

	/**
	 * Verify the eraser reports the retained credentials through a message.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_reports_retained_credentials() {
		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertTrue( $response['items_retained'] );
		$this->assertNotEmpty( $response['messages'] );
		$this->assertStringContainsString( 'Two Factor', $response['messages'][0] );
	}

	/**
	 * Verify the eraser processes the keys of providers that are disabled
	 * in the site-wide settings.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_covers_site_disabled_providers() {
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Backup_Codes' ) );

		$setup    = $this->get_fully_configured_user();
		$user     = $setup['user'];
		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		$this->assertTrue( $response['items_removed'] );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Email::TOKEN_META_KEY, true ) );
	}

	/**
	 * Verify the eraser processes the keys of a custom provider that is
	 * registered before the site-wide setting filter and disabled there.
	 *
	 * @covers Two_Factor_Core::personal_data_eraser
	 */
	public function test_personal_data_eraser_covers_site_disabled_custom_providers() {
		require_once __DIR__ . '/class-two-factor-privacy-provider.php';

		$register_provider = function ( $providers ) {
			$providers['Two_Factor_Privacy_Provider'] = __DIR__ . '/class-two-factor-privacy-provider.php';
			return $providers;
		};
		add_filter( 'two_factor_providers', $register_provider, 5 );
		update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array( 'Two_Factor_Email' ) );

		$this->assertArrayNotHasKey( 'Two_Factor_Privacy_Provider', Two_Factor_Core::get_providers() );

		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, Two_Factor_Privacy_Provider::TOKEN_META_KEY, 'token' );

		$response = Two_Factor_Core::personal_data_eraser( $user->user_email );

		remove_filter( 'two_factor_providers', $register_provider, 5 );

		$this->assertTrue( $response['items_removed'] );
		$this->assertEmpty( get_user_meta( $user->ID, Two_Factor_Privacy_Provider::TOKEN_META_KEY, true ) );
		$this->assertNotFalse( has_filter( 'two_factor_providers', 'two_factor_filter_enabled_providers' ) );
	}
}
