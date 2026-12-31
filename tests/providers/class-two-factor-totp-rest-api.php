<?php
/**
 * Test Two Factor TOTP.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Totp_REST_API
 *
 * @package Two_Factor
 * @group providers
 * @group totp
 */
class Tests_Two_Factor_Totp_REST_API extends WP_Test_REST_TestCase {

	/**
	 * Instance of our provider class.
	 *
	 * @var Two_Factor_Totp
	 */
	protected static $provider;

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	protected static $admin_id;

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * Set up test fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Factory instance.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin_id = $factory->user->create(
			array(
				'role' => 'administrator',
			)
		);

		// On multisite, `edit_users` is reserved for network super admins, so a
		// plain site administrator cannot manage another user's options.
		if ( is_multisite() ) {
			grant_super_admin( self::$admin_id );
		}

		self::$editor_id = $factory->user->create(
			array(
				'role' => 'editor',
			)
		);

		self::$provider = Two_Factor_Totp::get_instance();
	}

	/**
	 * Clean up test fixtures.
	 */
	public static function wpTearDownAfterClass() {
			self::delete_user( self::$admin_id );
			self::delete_user( self::$editor_id );
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		parent::tearDown();

		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}

	/**
	 * Log a user in with a real session token.
	 *
	 * The wp_set_auth_cookie() helper does not populate $_COOKIE on its own here, so
	 * build the session and logged-in cookie directly to give the request a token.
	 *
	 * @param int $user_id User ID.
	 */
	private function set_up_session_for_user( $user_id ) {
		wp_set_current_user( $user_id );

		$expiration = time() + HOUR_IN_SECONDS;
		$manager    = WP_Session_Tokens::get_instance( $user_id );
		$token      = $manager->create( $expiration );

		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
	}

	/**
	 * Verify setting up TOTP with a bad key code.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_available_for_user
	 */
	public function test_user_two_factor_rest_key_bad_auth_code() {
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
				'key'     => 'abcdef',
			)
		);

		$response = rest_do_request( $request );

		$this->assertErrorResponse( 'invalid_key', $response, 400 );

		$this->assertFalse( self::$provider->is_available_for_user( wp_get_current_user() ) );
	}

	/**
	 * Verify setting up TOTP without an authcode.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_available_for_user
	 */
	public function test_user_two_factor_rest_set_key_no_authcode() {
		wp_set_current_user( self::$admin_id );

		$key = self::$provider->generate_key();

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
				'key'     => $key,
			)
		);

		$response = rest_do_request( $request );

		$this->assertErrorResponse( 'invalid_key_code', $response, 400 );

		$this->assertFalse( self::$provider->is_available_for_user( wp_get_current_user() ) );
	}


	/**
	 * Verify setting up TOTP with a bad authcode.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_available_for_user
	 */
	public function test_user_two_factor_rest_set_key_bad_auth_code() {
		wp_set_current_user( self::$admin_id );

		$key = self::$provider->generate_key();

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
				'key'     => $key,
				'code'    => 'abcdef',
			)
		);

		$response = rest_do_request( $request );

		$this->assertErrorResponse( 'invalid_key_code', $response, 400 );

		$this->assertFalse( self::$provider->is_available_for_user( wp_get_current_user() ) );
	}

	/**
	 * Verify a short key is rejected even when the code matches it.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_valid_key
	 */
	public function test_user_two_factor_rest_set_short_key_with_matching_code() {
		wp_set_current_user( self::$admin_id );

		$key = 'JBSWY3DPEHPK3PXP'; // 10 bytes.

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertErrorResponse( 'invalid_key_length', $response, 400 );
		$this->assertSame(
			sprintf(
				/* translators: 1: minimum secret key length in bytes, 2: maximum secret key length in bytes. */
				__( 'The secret key must decode to between %1$d and %2$d bytes.', 'two-factor' ),
				Two_Factor_Totp::MIN_KEY_BYTES,
				Two_Factor_Totp::MAX_KEY_BYTES
			),
			$response->get_data()['message']
		);

		$this->assertSame( '', self::$provider->get_user_totp_key( self::$admin_id ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$admin_id ) );
	}

	/**
	 * Verify keys that decode to an empty or falsy secret return an error instead of throwing.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_valid_key
	 */
	public function test_user_two_factor_rest_set_tiny_key() {
		wp_set_current_user( self::$admin_id );

		// 'A' decodes to an empty string and 'GA' to "0", both of which pad_secret() rejects.
		foreach ( array( 'A', 'GA' ) as $key ) {
			$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
			$request->set_body_params(
				array(
					'user_id' => self::$admin_id,
					'key'     => $key,
					'code'    => '000000',
				)
			);

			$response = rest_do_request( $request );

			$this->assertErrorResponse( 'invalid_key_length', $response, 400 );
		}

		$this->assertFalse( self::$provider->is_available_for_user( wp_get_current_user() ) );
	}

	/**
	 * Verify setting up TOTP with an authcode.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Totp::is_available_for_user
	 */
	public function test_user_two_factor_rest_update_set_key() {
		wp_set_current_user( self::$admin_id );

		$key  = self::$provider->generate_key();
		$code = self::$provider->calc_totp( $key );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
				'key'     => $key,
				'code'    => $code,
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$this->assertTrue( $data['success'] );

		$this->assertTrue( self::$provider->is_available_for_user( wp_get_current_user() ) );
	}

	/**
	 * Verify that setting up TOTP flags the current session as two-factor.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor
	 */
	public function test_user_two_factor_rest_setup_marks_session_two_factor() {
		$this->set_up_session_for_user( self::$admin_id );

		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$mailer        = tests_retrieve_phpmailer_instance();
		$emails_before = count( $mailer->mock_sent );

		$key  = self::$provider->generate_key();
		$code = self::$provider->calc_totp( $key );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'key'             => $key,
				'code'            => $code,
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );

		// The session is flagged, so the user is not asked to revalidate right after setup.
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertCount( $emails_before + 1, $mailer->mock_sent );
		$this->assertContains( get_userdata( self::$admin_id )->user_email, $mailer->mock_sent[ $emails_before ]['to'][0] );

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertEquals( '', $session['two-factor-provider'] );

		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Verify that setting up TOTP for another user does not flag the admin's session.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor
	 */
	public function test_user_two_factor_rest_setup_for_other_user_does_not_mark_session() {
		$this->set_up_session_for_user( self::$admin_id );
		$mailer        = tests_retrieve_phpmailer_instance();
		$emails_before = count( $mailer->mock_sent );

		$key  = self::$provider->generate_key();
		$code = self::$provider->calc_totp( $key );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$editor_id,
				'key'             => $key,
				'code'            => $code,
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );

		// The editor now uses two-factor, but that says nothing about the admin's session.
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( self::$editor_id ) );
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertCount( $emails_before + 1, $mailer->mock_sent );
		$this->assertContains( get_userdata( self::$editor_id )->user_email, $mailer->mock_sent[ $emails_before ]['to'][0] );
	}

	/**
	 * Verify that TOTP setup still flags the session when TOTP was already enabled
	 * but had no key, so the saved key gives the user their first factor.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor
	 */
	public function test_user_two_factor_rest_setup_marks_session_when_totp_enabled_without_key() {
		$this->set_up_session_for_user( self::$admin_id );

		update_user_meta( self::$admin_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Totp' ) );

		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$admin_id ) );
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$key  = self::$provider->generate_key();
		$code = self::$provider->calc_totp( $key );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'key'             => $key,
				'code'            => $code,
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Verify that setting up TOTP as the first method ends the user's other sessions, but not the current one.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_first_totp_setup_destroys_other_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$admin_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$key     = self::$provider->generate_key();
		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertFalse( $manager->verify( $other ) );
		$this->assertTrue( $manager->verify( wp_get_session_token() ) );

		// The email tells the user why they were logged out elsewhere.
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;
		$this->assertStringContainsString( 'All other open sessions have been logged out.', end( $sent )['body'] );
	}

	/**
	 * Verify that adding TOTP to an account that already uses two-factor keeps the other sessions.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_totp_setup_as_additional_method_keeps_other_sessions() {
		update_user_meta( self::$editor_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );
		$manager = WP_Session_Tokens::get_instance( self::$editor_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$key     = self::$provider->generate_key();
		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$editor_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertTrue( $manager->verify( $other ) );
	}

	/**
	 * Verify that setting up TOTP for another user ends all of that user's sessions.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_first_totp_setup_for_other_user_destroys_their_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$editor_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$key     = self::$provider->generate_key();
		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$editor_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertFalse( $manager->verify( $other ) );
		$this->assertTrue( WP_Session_Tokens::get_instance( self::$admin_id )->verify( wp_get_session_token() ) );
	}

	/**
	 * Verify that a first TOTP setup without a session token, e.g. with an application password, ends all sessions.
	 *
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_first_totp_setup_without_session_token_destroys_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$admin_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		wp_set_current_user( self::$admin_id );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );

		$key     = self::$provider->generate_key();
		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertFalse( $manager->verify( $other ) );
	}

	/**
	 * Verify secret deletion via REST API.
	 *
	 * @covers Two_Factor_Totp::rest_delete_totp
	 */
	public function test_user_can_delete_secret() {
		$this->set_up_session_for_user( self::$admin_id );

		$user = wp_get_current_user();
		$key  = self::$provider->generate_key();

		// Configure secret for the user.
		self::$provider->set_user_totp_key( $user->ID, $key );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Totp' );

		$this->assertEquals(
			$key,
			self::$provider->get_user_totp_key( $user->ID ),
			'Secret was stored and can be fetched'
		);
		$mailer        = tests_retrieve_phpmailer_instance();
		$emails_before = count( $mailer->mock_sent );

		$request = new WP_REST_Request( 'DELETE', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( $emails_before + 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[ $emails_before ]['to'][0] );

		$this->assertEquals(
			'',
			self::$provider->get_user_totp_key( $user->ID ),
			'Secret has been deleted'
		);
	}

	/**
	 * Verify secret deletion via REST API.
	 *
	 * @covers Two_Factor_Totp::rest_delete_totp
	 */
	public function test_admin_can_delete_secret_for_others() {
		wp_set_current_user( self::$admin_id );

		$key = self::$provider->generate_key();

		// Configure secret for the user.
		self::$provider->set_user_totp_key( self::$editor_id, $key );

		$this->assertEquals(
			$key,
			self::$provider->get_user_totp_key( self::$editor_id ),
			'Secret was stored and can be fetched'
		);

		$request = new WP_REST_Request( 'DELETE', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$editor_id,
			)
		);
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );

		$this->assertEquals(
			'',
			self::$provider->get_user_totp_key( self::$editor_id ),
			'Secret has been deleted'
		);
	}

	/**
	 * Verify secret deletion via REST API denied for other users.
	 *
	 * @covers Two_Factor_Totp::rest_delete_totp
	 */
	public function test_user_cannot_delete_secret_for_others() {
		wp_set_current_user( self::$editor_id );

		$user = get_user_by( 'id', self::$admin_id );
		$key  = self::$provider->generate_key();

		// Configure secret for the user.
		self::$provider->set_user_totp_key( $user->ID, $key );

		$this->assertEquals(
			$key,
			self::$provider->get_user_totp_key( $user->ID ),
			'Secret was stored and can be fetched'
		);

		$request = new WP_REST_Request( 'DELETE', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);
		$response = rest_do_request( $request );

		$this->assertErrorResponse( 'rest_forbidden', $response, 403 );

		$this->assertEquals(
			$key,
			self::$provider->get_user_totp_key( $user->ID ),
			'Secret has not been deleted'
		);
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
	 * Get a user ID that belonged to a user who has since been deleted.
	 *
	 * @return int
	 */
	private function get_deleted_user_id() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertTrue( self::delete_user( $user_id ) );
		$this->assertFalse( get_user_by( 'id', $user_id ) );

		return $user_id;
	}

	/**
	 * Assert that no user meta rows exist for a user ID.
	 *
	 * Queries the table directly to bypass the object cache.
	 *
	 * @param int $user_id User ID.
	 */
	private function assert_no_user_meta_rows( $user_id ) {
		global $wpdb;

		$meta_rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d", $user_id )
		);

		$this->assertSame( array(), $meta_rows, 'No user meta was written for the missing user.' );
		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Totp::SECRET_META_KEY, true ) );
		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );
	}

	/**
	 * Send a valid TOTP setup request for a user ID as an administrator.
	 *
	 * The key and code are valid, so the request would write TOTP meta if the
	 * permission callback let it through.
	 *
	 * @param int $user_id Target user ID.
	 * @return WP_REST_Response
	 */
	private function request_totp_setup_for( $user_id ) {
		wp_set_current_user( self::$admin_id );

		$key = self::$provider->generate_key();

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id'         => $user_id,
				'key'             => $key,
				'code'            => self::$provider->calc_totp( $key ),
				'enable_provider' => true,
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Send a TOTP delete request for a user ID as an administrator.
	 *
	 * @param int $user_id Target user ID.
	 * @return WP_REST_Response
	 */
	private function request_totp_delete_for( $user_id ) {
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'DELETE', '/' . Two_Factor_Core::REST_NAMESPACE . '/totp' );
		$request->set_body_params(
			array(
				'user_id' => $user_id,
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * TOTP cannot be set up for a user ID that does not exist.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_setup_totp_rejects_nonexistent_user_without_writing_meta() {
		$user_id  = $this->get_missing_user_id();
		$response = $this->request_totp_setup_for( $user_id );

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assert_no_user_meta_rows( $user_id );
	}

	/**
	 * TOTP cannot be deleted for a user ID that does not exist.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Totp::rest_delete_totp
	 */
	public function test_delete_totp_rejects_nonexistent_user() {
		$user_id  = $this->get_missing_user_id();
		$response = $this->request_totp_delete_for( $user_id );

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assert_no_user_meta_rows( $user_id );
	}

	/**
	 * TOTP cannot be set up for a user that has been deleted.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Totp::rest_setup_totp
	 */
	public function test_setup_totp_rejects_deleted_user_without_writing_meta() {
		$user_id  = $this->get_deleted_user_id();
		$response = $this->request_totp_setup_for( $user_id );

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assert_no_user_meta_rows( $user_id );
	}

	/**
	 * TOTP cannot be deleted for a user that has been deleted.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Totp::rest_delete_totp
	 */
	public function test_delete_totp_rejects_deleted_user() {
		$user_id  = $this->get_deleted_user_id();
		$response = $this->request_totp_delete_for( $user_id );

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assert_no_user_meta_rows( $user_id );
	}
}
