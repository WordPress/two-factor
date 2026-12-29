<?php
/**
 * Test Two Factor Backup Codes.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Backup_Codes_REST_API.
 *
 * @package Two_Factor
 * @group providers
 * @group backup-codes
 */
class Tests_Two_Factor_Backup_Codes_REST_API extends WP_Test_REST_TestCase {

	/**
	 * Instance of our provider class.
	 *
	 * @var Two_Factor_Backup_Codes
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

		self::$provider = Two_Factor_Backup_Codes::get_instance();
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
	 * Verify that the downloaded file contains the default number of codes.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_code_and_validate_in_download_file() {
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNotEmpty( $data['download_link'] );
		$this->assertNotEmpty( $data['codes'] );
		$this->assertCount( 10, $data['codes'] );
		$this->assertTrue( self::$provider->validate_code( wp_get_current_user(), $data['codes'][0] ) );
		$this->assertStringContainsString( $data['codes'][0], $data['download_link'] );
		$this->assertStringContainsString( 'Two-Factor Recovery Codes for example.org', rawurldecode( $data['download_link'] ) );
		$this->assertStringNotContainsString( home_url(), rawurldecode( $data['download_link'] ) );
	}

	/**
	 * Verify that the download title can be filtered.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_download_file_title_can_be_filtered() {
		wp_set_current_user( self::$admin_id );
		$filter = static function () {
			return 'Custom recovery codes title';
		};
		add_filter( 'two_factor_backup_codes_download_title', $filter );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		remove_filter( 'two_factor_backup_codes_download_title', $filter );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertStringContainsString( 'Custom recovery codes title', rawurldecode( $data['download_link'] ) );
	}

	/**
	 * Verify that a user without edit_user capabilities cannot generate codes for another.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_cannot_generate_code_for_different_user() {
		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertErrorResponse( 'rest_forbidden', $response, 403 );

		$this->assertArrayNotHasKey( 'download_link', $data );
		$this->assertArrayNotHasKey( 'codes', $data );
	}

	/**
	 * Verify that an admin can create Backup codes for another user.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_codes_for_other_users() {
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id' => self::$editor_id,
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNotEmpty( $data['codes'] );

		$this->assertFalse( self::$provider->validate_code( wp_get_current_user(), $data['codes'][0] ) );
		$this->assertTrue( self::$provider->validate_code( get_user_by( 'id', self::$editor_id ), $data['codes'][0] ) );
	}

	/**
	 * Verify that generating recovery codes flags the current session as two-factor.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor
	 */
	public function test_generate_codes_marks_session_two_factor() {
		$this->set_up_session_for_user( self::$admin_id );

		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );

		// The session is flagged, so the user is not asked to revalidate right after setup.
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$session = Two_Factor_Core::get_current_user_session();
		$this->assertEquals( '', $session['two-factor-provider'] );

		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Verify that generating codes still flags the session when Backup Codes was
	 * already enabled but had no codes, so the new codes give the user their first factor.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 * @covers Two_Factor_Core::maybe_mark_current_session_two_factor
	 */
	public function test_generate_codes_marks_session_when_backup_codes_enabled_without_codes() {
		$this->set_up_session_for_user( self::$admin_id );

		update_user_meta( self::$admin_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Backup_Codes' ) );
		delete_user_meta( self::$admin_id, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY );

		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$admin_id ) );
		$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'enable_provider' => true,
			)
		);

		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		$this->assertTrue( Two_Factor_Core::current_user_can_update_two_factor_options( 'save' ) );
	}

	/**
	 * Verify that setting up recovery codes as the first method ends the user's other sessions, but not the current one.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_first_backup_codes_setup_destroys_other_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$admin_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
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
	 * Verify that adding recovery codes to an account that already uses two-factor keeps the other sessions.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_backup_codes_setup_as_additional_method_keeps_other_sessions() {
		update_user_meta( self::$editor_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );
		$manager = WP_Session_Tokens::get_instance( self::$editor_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$editor_id,
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertTrue( $manager->verify( $other ) );
	}

	/**
	 * Verify that setting up recovery codes for another user ends all of that user's sessions.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_first_backup_codes_setup_for_other_user_destroys_their_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$editor_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$editor_id,
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertFalse( $manager->verify( $other ) );
		$this->assertTrue( WP_Session_Tokens::get_instance( self::$admin_id )->verify( wp_get_session_token() ) );
	}

	/**
	 * Verify that a first recovery codes setup without a session token, e.g. with an application password, ends all sessions.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_first_backup_codes_setup_without_session_token_destroys_sessions() {
		$manager = WP_Session_Tokens::get_instance( self::$admin_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		wp_set_current_user( self::$admin_id );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => self::$admin_id,
				'enable_provider' => true,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertFalse( $manager->verify( $other ) );
	}

	/**
	 * Verify that generating codes without enable_provider, as the profile page button does,
	 * keeps the other sessions and sends no email. Saving the profile handles both.
	 *
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_codes_without_enable_provider_keeps_other_sessions() {
		reset_phpmailer_instance();
		$manager = WP_Session_Tokens::get_instance( self::$admin_id );
		$other   = $manager->create( time() + HOUR_IN_SECONDS );
		$this->set_up_session_for_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id' => self::$admin_id,
			)
		);
		$this->assertEquals( 200, rest_do_request( $request )->get_status() );

		$this->assertTrue( $manager->verify( $other ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * A nonexistent user cannot receive generated recovery codes.
	 *
	 * PHPUnit converts warnings to exceptions, so this also verifies that the
	 * invalid target never reaches provider generation logic.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_codes_rejects_nonexistent_user_without_codes_or_mutation() {
		wp_set_current_user( self::$admin_id );
		$before = $this->get_user_meta_rows( 0 );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params( array( 'user_id' => 0 ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assertArrayNotHasKey( 'codes', $data );
		$this->assertArrayNotHasKey( 'download_link', $data );
		$this->assertSame( $before, $this->get_user_meta_rows( 0 ), 'No user meta was written for user ID 0.' );
	}

	/**
	 * A nonexistent user cannot enable recovery codes during generation.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_and_enable_codes_rejects_nonexistent_user_consistently() {
		wp_set_current_user( self::$admin_id );
		$before = $this->get_user_meta_rows( 0 );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => 0,
				'enable_provider' => true,
			)
		);
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assertArrayNotHasKey( 'codes', $data );
		$this->assertArrayNotHasKey( 'download_link', $data );
		$this->assertSame( $before, $this->get_user_meta_rows( 0 ), 'No user meta was written for user ID 0.' );
	}

	/**
	 * Recovery codes cannot be generated for a user that has been deleted.
	 *
	 * Uses the ID of a real user that existed and was then deleted, so the
	 * request targets an ID that once had user meta rows.
	 *
	 * @ticket 937
	 * @covers Two_Factor_Core::rest_api_check_edit_capability_and_user_exists
	 * @covers Two_Factor_Backup_Codes::rest_generate_codes
	 */
	public function test_generate_codes_rejects_deleted_user_without_writing_meta() {
		global $wpdb;

		$deleted_user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertTrue( self::delete_user( $deleted_user_id ) );
		$this->assertFalse( get_user_by( 'id', $deleted_user_id ) );

		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'POST', '/' . Two_Factor_Core::REST_NAMESPACE . '/generate-backup-codes' );
		$request->set_body_params(
			array(
				'user_id'         => $deleted_user_id,
				'enable_provider' => true,
			)
		);
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertErrorResponse( 'rest_user_invalid_id', $response, 404 );
		$this->assertArrayNotHasKey( 'codes', $data );
		$this->assertArrayNotHasKey( 'download_link', $data );

		// Query the table directly to bypass the object cache.
		$meta_rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d", $deleted_user_id )
		);

		$this->assertSame( array(), $meta_rows, 'No user meta was written for the deleted user.' );
		$this->assertSame( '', get_user_meta( $deleted_user_id, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true ) );
	}

	/**
	 * Read user meta rows straight from the database.
	 *
	 * For user ID 0, get_user_meta() returns false without querying,
	 * so it cannot prove that nothing was written for that ID.
	 *
	 * @param int $user_id User ID.
	 * @return array Meta rows as `meta_key => meta_value` pairs.
	 */
	private function get_user_meta_rows( $user_id ) {
		global $wpdb;

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d ORDER BY umeta_id", $user_id ),
			ARRAY_A
		);
	}
}
