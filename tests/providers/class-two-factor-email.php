<?php
/**
 * Test Two Factor Email.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Email
 *
 * @package Two_Factor
 * @group providers
 * @group email
 */
class Tests_Two_Factor_Email extends WP_UnitTestCase {

	/**
	 * Instance of our provider class.
	 *
	 * @var Two_Factor_Email
	 */
	protected $provider;

	/**
	 * Instance of the PHPMailer class.
	 *
	 * @var PHPMailer
	 */
	protected static $phpmailer = null;

	/**
	 * Instance of the MockPHPMailer class.
	 *
	 * @var MockPHPMailer
	 */
	protected static $mockmailer;

	/**
	 * Set up a test case.
	 *
	 * @see WP_UnitTestCase_Base::set_up()
	 */
	public function set_up() {
		parent::set_up();

		$this->provider = Two_Factor_Email::get_instance();
	}

	/**
	 * Clean up after tests.
	 *
	 * @see WP_UnitTestCase::tearDown()
	 */
	public function tear_down() {
		unset( $this->provider );

		parent::tear_down();
	}

	/**
	 * Set up before class.
	 */
	public static function wpSetUpBeforeClass() {
		self::$mockmailer = new MockPHPMailer();

		if ( isset( $GLOBALS['phpmailer'] ) ) {
			self::$phpmailer      = $GLOBALS['phpmailer'];
			$GLOBALS['phpmailer'] = self::$mockmailer;
		}

		$_SERVER['SERVER_NAME'] = 'example.com';
	}

	/**
	 * Tear down after class.
	 */
	public static function wpTearDownAfterClass() {
		unset( $_SERVER['SERVER_NAME'] );

		if ( isset( self::$phpmailer ) ) {
			$GLOBALS['phpmailer'] = self::$phpmailer;
			self::$phpmailer      = null;
		}
	}

	/**
	 * Verify an instance exists.
	 *
	 * @covers Two_Factor_Email::get_instance
	 */
	public function test_get_instance() {
		$this->assertNotNull( $this->provider->get_instance() );
	}

	/**
	 * Verify the label value.
	 *
	 * @covers Two_Factor_Email::get_label
	 */
	public function test_get_label() {
		$this->assertStringContainsString( 'Email', $this->provider->get_label() );
	}

	/**
	 * Verify that validate_token validates a generated token.
	 *
	 * @covers Two_Factor_Email::generate_token
	 * @covers Two_Factor_Email::validate_token
	 */
	public function test_generate_token_and_validate_token() {
		$user_id = 1;

		$token = $this->provider->generate_token( $user_id );

		$this->assertTrue( $this->provider->validate_token( $user_id, $token ) );
	}

	/**
	 * Show that validate_token fails for a different user's token.
	 *
	 * @covers Two_Factor_Email::generate_token
	 * @covers Two_Factor_Email::validate_token
	 */
	public function test_generate_token_and_validate_token_false_different_users() {
		$user_id = 1;

		$token = $this->provider->generate_token( $user_id );

		$this->assertFalse( $this->provider->validate_token( $user_id + 1, $token ) );
	}

	/**
	 * Show that a deleted token can't validate for a user.
	 *
	 * @covers Two_Factor_Email::generate_token
	 * @covers Two_Factor_Email::validate_token
	 * @covers Two_Factor_Email::delete_token
	 */
	public function test_generate_token_and_validate_token_false_deleted() {
		$user_id = 1;

		$token = $this->provider->generate_token( $user_id );
		$this->provider->delete_token( $user_id );

		$this->assertFalse( $this->provider->validate_token( $user_id, $token ) );
	}

	/**
	 * Verify emailed tokens can be validated.
	 *
	 * @covers Two_Factor_Email::generate_and_email_token
	 * @covers Two_Factor_Email::get_client_ip
	 * @covers Two_Factor_Email::validate_token
	 */
	public function test_generate_and_email_token() {
		$user = new WP_User( self::factory()->user->create() );

		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Test fixture for IP-dependent email token generation.
		$prev_remote_addr       = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		try {
			$this->provider->generate_and_email_token( $user );
		} finally {
			if ( null === $prev_remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $prev_remote_addr;
			}
		}
		// phpcs:enable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

		$pattern = '/verification code below:\R\R(\d+)/';
		$content = $GLOBALS['phpmailer']->Body;
		$subject = $GLOBALS['phpmailer']->Subject;

		$this->assertGreaterThan( 0, preg_match( $pattern, $content, $match ) );
		$this->assertStringContainsString( $match[1], $subject );
		$this->assertTrue( $this->provider->validate_token( $user->ID, $match[1] ) );
	}

	/**
	 * Verify the contents of the authentication page when no user is provided.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 */
	public function test_authentication_page_no_user() {
		ob_start();
		$this->provider->authentication_page( false );
		$contents = ob_get_clean();

		$this->assertEmpty( $contents );
	}

	/**
	 * Verify that email validation fails if user or token are missing.
	 *
	 * @covers Two_Factor_Email::validate_authentication
	 */
	public function test_validate_authentication_fails_with_missing_input() {
		$logged_out_user = new WP_User();
		$valid_user      = new WP_User( self::factory()->user->create() );

		// User but no code.
		$this->assertFalse( $this->provider->validate_authentication( $valid_user ) );

		// Code but no user.
		$_REQUEST['two-factor-email-code'] = $this->provider->generate_token( $valid_user->ID );
		$this->assertFalse( $this->provider->validate_authentication( $logged_out_user ) );
	}

	/**
	 * Verify that email validation with no user returns false.
	 *
	 * @covers Two_Factor_Email::validate_authentication
	 */
	public function test_validate_authentication() {
		$user = new WP_User( self::factory()->user->create() );

		$token                             = $this->provider->generate_token( $user->ID );
		$_REQUEST['two-factor-email-code'] = $token;

		$this->assertTrue( $this->provider->validate_authentication( $user ) );

		unset( $_REQUEST['two-factor-email-code'] );
	}

	/**
	 * Can strip away blank spaces and new line characters in code input.
	 *
	 * @covers Two_Factor_Email::validate_authentication
	 */
	public function test_validate_authentication_code_with_spaces() {
		$user = new WP_User( self::factory()->user->create() );

		$token                             = $this->provider->generate_token( $user->ID );
		$_REQUEST['two-factor-email-code'] = sprintf( ' %s ', $token );

		$this->assertTrue( $this->provider->validate_authentication( $user ) );

		unset( $_REQUEST['two-factor-email-code'] );
	}

	/**
	 * Verify that availability returns true.
	 *
	 * @covers Two_Factor_Email::is_available_for_user
	 */
	public function test_is_available_for_user() {
		$this->assertTrue( $this->provider->is_available_for_user( false ) );
	}

	/**
	 * Verify that user tokens are checked correctly.
	 *
	 * @covers Two_Factor_Email::get_user_token
	 */
	public function test_get_user_token() {
		$user_with_token    = self::factory()->user->create_and_get();
		$user_without_token = self::factory()->user->create_and_get();

		$token = wp_hash( $this->provider->generate_token( $user_with_token->ID ) );

		$this->assertEquals( $token, $this->provider->get_user_token( $user_with_token->ID ), 'Failed to retrieve a valid user token.' );
		$this->assertFalse( $this->provider->get_user_token( $user_without_token->ID ), 'Failed to recognize a missing token.' );
	}

	/**
	 * Check if an email code is re-sent.
	 *
	 * @covers Two_Factor_Email::pre_process_authentication
	 */
	public function test_pre_process_authentication() {
		$user           = self::factory()->user->create_and_get();
		$token_original = wp_hash( $this->provider->generate_token( $user->ID ) );

		// Check pre_process_authentication() will prevent any further authentication.
		$_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] = 1;
		$this->assertTrue( $this->provider->pre_process_authentication( $user ), 'Failed to recognize a code resend request.' );
		unset( $_REQUEST[ Two_Factor_Email::INPUT_NAME_RESEND_CODE ] );

		// Verify that a new token has been generated.
		$token_new = $this->provider->get_user_token( $user->ID );
		$this->assertNotEquals( $token_original, $token_new, 'Failed to generate a new code as requested.' );
	}

	/**
	 * Ensure that a default TTL is set.
	 *
	 * @covers Two_Factor_Email::user_token_ttl
	 */
	public function test_user_token_has_ttl() {
		$this->assertEquals(
			15 * 60,
			$this->provider->user_token_ttl( 123 ),
			'Default TTL is 15 minutes'
		);
	}

	/**
	 * Ensure the token generation time is stored.
	 *
	 * @covers Two_Factor_Email::user_has_token
	 * @covers Two_Factor_Email::user_token_lifetime
	 */
	public function test_tokens_have_generation_time() {
		$user_id = self::factory()->user->create();

		$this->assertFalse(
			$this->provider->user_has_token( $user_id ),
			'User does not have a valid token before requesting it'
		);

		$this->assertNull(
			$this->provider->user_token_lifetime( $user_id ),
			'Token lifetime is not present until a token is generated'
		);

		$this->provider->generate_token( $user_id );

		$this->assertTrue(
			$this->provider->user_has_token( $user_id ),
			'User has a token after requesting it'
		);

		$this->assertTrue(
			is_int( $this->provider->user_token_lifetime( $user_id ) ),
			'Lifetime is a valid integer if present'
		);

		$this->assertFalse(
			$this->provider->user_token_has_expired( $user_id ),
			'Fresh token do not expire'
		);
	}

	/**
	 * Ensure the token generation time is stored.
	 *
	 * @covers Two_Factor_Email::user_token_has_expired
	 * @covers Two_Factor_Email::validate_token
	 */
	public function test_tokens_can_expire() {
		$user_id = self::factory()->user->create();
		$token   = $this->provider->generate_token( $user_id );

		$this->assertFalse(
			$this->provider->user_token_has_expired( $user_id ),
			'Fresh token have not expired'
		);

		$this->assertTrue(
			$this->provider->validate_token( $user_id, $token ),
			'Fresh tokens are also valid'
		);

		// Regenerate a fresh token (previous validate_token call deleted the original).
		$token = $this->provider->generate_token( $user_id );

		// Update the generation time to one second after the TTL.
		$expired_token_timestamp = time() - $this->provider->user_token_ttl( $user_id ) - 1;
		update_user_meta( $user_id, Two_Factor_Email::TOKEN_META_KEY_TIMESTAMP, $expired_token_timestamp );

		$this->assertTrue(
			$this->provider->user_token_has_expired( $user_id ),
			'Tokens expire after their TTL'
		);

		$this->assertFalse(
			$this->provider->validate_token( $user_id, $token ),
			'Expired tokens are invalid'
		);
	}

	/**
	 * Test custom token length filter.
	 */
	public function test_custom_token_length() {
		$user_id = self::factory()->user->create();

		$default_token = $this->provider->generate_token( $user_id );

		add_filter(
			'two_factor_email_token_length',
			function () {
				return 15;
			}
		);

		$custom_token = $this->provider->generate_token( $user_id );

		$this->assertNotEquals( strlen( $default_token ), strlen( $custom_token ), 'Token length is different due to filter' );
		$this->assertEquals( 15, strlen( $custom_token ), 'Token length matches the filter value' );

		remove_all_filters( 'two_factor_email_token_length' );
	}

	/**
	 * Test the email token TTL.
	 *
	 * @expectedDeprecated two_factor_token_ttl
	 */
	public function test_email_token_ttl() {
		$this->assertEquals(
			15 * MINUTE_IN_SECONDS,
			$this->provider->user_token_ttl( 123 ),
			'The email token matches the default TTL'
		);

		add_filter(
			'two_factor_email_token_ttl',
			function () {
				return 42;
			}
		);

		$this->assertEquals(
			42,
			$this->provider->user_token_ttl( 123 ),
			'The email token ttl can be filtered'
		);

		remove_all_filters( 'two_factor_email_token_ttl' );

		add_filter(
			'two_factor_token_ttl',
			function () {
				return 66;
			}
		);

		$this->assertEquals(
			66,
			$this->provider->user_token_ttl( 123 ),
			'The email token matches can be filtered with the deprecated filter'
		);

		remove_all_filters( 'two_factor_token_ttl' );
	}

	/**
	 * Test that the full token email, including headers, can be filtered.
	 *
	 * @covers Two_Factor_Email::generate_and_email_token
	 */
	public function test_email_token_email_filter() {
		$user = self::factory()->user->create_and_get();

		add_filter(
			'two_factor_email_token_email',
			function ( $email, $filtered_user, $token ) {
				return array(
					'to'      => 'custom@example.org',
					'subject' => "Code {$token}",
					'message' => "<p>Hello {$filtered_user->user_login}</p>",
					'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
				);
			},
			10,
			3
		);

		$this->provider->generate_and_email_token( $user );
		$sent = end( self::$mockmailer->mock_sent );

		remove_all_filters( 'two_factor_email_token_email' );

		$this->assertContains( 'custom@example.org', $sent['to'][0], 'Recipient matches the filter value' );
		$this->assertStringStartsWith( 'Code ', $sent['subject'], 'Subject matches the filter value' );
		$this->assertStringContainsString( '<p>Hello ' . $user->user_login . '</p>', $sent['body'], 'Body matches the filter value' );
		$this->assertStringContainsString( 'text/html', $sent['header'], 'Content-Type header is applied' );
	}

	/**
	 * Test that an invalid or partial value from the full token email filter falls back to the defaults.
	 *
	 * @covers Two_Factor_Email::generate_and_email_token
	 */
	public function test_email_token_email_filter_invalid_value_uses_default_email() {
		$user = self::factory()->user->create_and_get();

		add_filter(
			'two_factor_email_token_email',
			function () {
				return 'invalid';
			}
		);

		$this->provider->generate_and_email_token( $user );
		$invalid_sent = end( self::$mockmailer->mock_sent );

		remove_all_filters( 'two_factor_email_token_email' );

		add_filter(
			'two_factor_email_token_email',
			function () {
				return array( 'subject' => 'Partial subject' );
			}
		);

		$this->provider->generate_and_email_token( $user );
		$partial_sent = end( self::$mockmailer->mock_sent );

		remove_all_filters( 'two_factor_email_token_email' );

		$this->assertContains( $user->user_email, $invalid_sent['to'][0], 'Invalid value keeps the default recipient' );
		$this->assertStringContainsString( 'Login confirmation code', $invalid_sent['subject'], 'Invalid value keeps the default subject' );
		$this->assertContains( $user->user_email, $partial_sent['to'][0], 'Partial array keeps the default recipient' );
		$this->assertSame( 'Partial subject', $partial_sent['subject'], 'Partial array overrides the given key' );
	}

	/**
	 * Test that the token email subject can be filtered.
	 * Tests cover current and deprecated filters.
	 *
	 * @expectedDeprecated two_factor_token_email_subject
	 */
	public function test_email_token_subject_filter() {
		$user = self::factory()->user->create_and_get();
		$this->provider->generate_and_email_token( $user );
		$default_email = end( self::$mockmailer->mock_sent );

		add_filter(
			'two_factor_token_email_subject',
			function ( $subject ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required to match filter signature.
				return 'New Subject';
			}
		);

		$this->provider->generate_and_email_token( $user );
		$custom_email_deprecated = end( self::$mockmailer->mock_sent );

		$this->assertNotEquals( $default_email['subject'], $custom_email_deprecated['subject'], 'Email subject modified by filter' );
		$this->assertEquals( 'New Subject', $custom_email_deprecated['subject'], 'Email subject matches the filter value' );

		remove_all_filters( 'two_factor_token_email_subject' );

		add_filter(
			'two_factor_email_token_subject',
			function ( $subject, $token ) {
				return "Your token is: {$token}!";
			},
			10,
			2
		);

		$this->provider->generate_and_email_token( $user );
		$custom_email = end( self::$mockmailer->mock_sent );

		$this->assertNotEquals( $default_email['subject'], $custom_email['subject'], 'Email subject modified by filter' );
		$this->assertMatchesRegularExpression( '/Your token is: [0-9]+!/', $custom_email['subject'], 'Email subject matches the filter value' );

		remove_all_filters( 'two_factor_email_token_subject' );
	}

	/**
	 * Test that the token email message can be filtered.
	 * Tests cover current and deprecated filters.
	 *
	 * @expectedDeprecated two_factor_token_email_message
	 */
	public function test_email_token_message_filter() {
		$user = self::factory()->user->create_and_get();
		$this->provider->generate_and_email_token( $user );
		$default_email = end( self::$mockmailer->mock_sent );

		// Deprecated filter was renamed, use the same callback to test both filters.
		$callback = function ( $message, $token ) {
			return "<span>$token</span>";
		};

		add_filter(
			'two_factor_token_email_message',
			$callback,
			10,
			2
		);

		$this->provider->generate_and_email_token( $user );
		$custom_email_deprecated = end( self::$mockmailer->mock_sent );

		$this->assertNotEquals( $default_email['body'], $custom_email_deprecated['body'], 'Email message modified by filter' );
		$this->assertMatchesRegularExpression( '/<span>[0-9]+<\/span>/', $custom_email_deprecated['body'], 'Email messages contains the wrapped token' );

		remove_all_filters( 'two_factor_token_email_message' );

		add_filter(
			'two_factor_email_token_message',
			$callback,
			10,
			2
		);

		$this->provider->generate_and_email_token( $user );
		$custom_email = end( self::$mockmailer->mock_sent );

		$this->assertNotEquals( $default_email['body'], $custom_email['body'], 'Email message modified by filter' );
		$this->assertMatchesRegularExpression( '/<span>[0-9]+<\/span>/', $custom_email['body'], 'Email messages contains the wrapped token' );

		remove_all_filters( 'two_factor_email_token_message' );
	}

	/**
	 * Verify the alternative provider label contains expected text.
	 *
	 * @covers Two_Factor_Email::get_alternative_provider_label
	 */
	public function test_get_alternative_provider_label() {
		$label = $this->provider->get_alternative_provider_label();
		$this->assertStringContainsString( 'email', strtolower( $label ) );
	}

	/**
	 * Verify pre_process_authentication returns false when no resend code is set.
	 *
	 * @covers Two_Factor_Email::pre_process_authentication
	 */
	public function test_pre_process_authentication_without_resend() {
		$user = self::factory()->user->create_and_get();

		$this->assertFalse(
			$this->provider->pre_process_authentication( $user ),
			'Returns false when no resend is requested'
		);
	}

	/**
	 * Verify authentication_page outputs the login form for a valid user with no token.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 * @covers Two_Factor_Email::get_client_ip
	 */
	public function test_authentication_page_with_user_no_token() {
		$user = self::factory()->user->create_and_get();

		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'two-factor-email-code', $output );
		$this->assertStringContainsString( 'authcode', $output );
	}

	/**
	 * Verify authentication_page skips token generation when a valid token already exists.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 */
	public function test_authentication_page_with_existing_token() {
		$user = self::factory()->user->create_and_get();

		// Pre-generate a token so authentication_page should NOT email a new one.
		$this->provider->generate_token( $user->ID );

		$emails_before = count( self::$mockmailer->mock_sent );

		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertCount( $emails_before, self::$mockmailer->mock_sent, 'No new email sent when token already exists' );
		$this->assertStringContainsString( 'two-factor-email-code', $output );
	}

	/**
	 * Verify the email code input enables auto-submit by default.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 * @covers Two_Factor_Provider::is_authcode_auto_submit_enabled
	 */
	public function test_authentication_page_auto_submit_enabled_by_default() {
		$user = self::factory()->user->create_and_get();

		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( ' data-no-auto-submit', $output );
	}

	/**
	 * Verify the two_factor_auto_submit_authcode filter adds the data-no-auto-submit attribute.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 * @covers Two_Factor_Provider::is_authcode_auto_submit_enabled
	 */
	public function test_authentication_page_auto_submit_disabled_via_filter() {
		$user = self::factory()->user->create_and_get();

		$filter = function () {
			return false;
		};
		add_filter( 'two_factor_auto_submit_authcode', $filter );
		try {
			ob_start();
			$this->provider->authentication_page( $user );
			$output = ob_get_clean();
		} finally {
			remove_filter( 'two_factor_auto_submit_authcode', $filter );
		}

		$this->assertStringContainsString( ' data-no-auto-submit', $output );
	}

	/**
	 * Verify the email form remains visible with disabled controls during a lockout.
	 *
	 * Showing an interactive resend button during a lockout misleads the user
	 * into thinking it will work.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 */
	public function test_authentication_page_disables_controls_when_rate_limited() {
		$user = self::factory()->user->create_and_get();
		$this->provider->generate_token( $user->ID );

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'A verification code has been sent', $output );
		$this->assertSame(
			1,
			preg_match( '/<input[^>]*name="submit"[^>]*disabled/', $output ),
			'Verify button must remain visible and be disabled during the lockout'
		);
		$this->assertSame(
			1,
			preg_match( '/<input[^>]*name="' . preg_quote( Two_Factor_Email::INPUT_NAME_RESEND_CODE, '/' ) . '"[^>]*disabled/', $output ),
			'Resend Code button must remain visible and be disabled during the lockout'
		);
	}

	/**
	 * Verify no email is sent when authentication_page() is called while rate-limited and no token exists.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 */
	public function test_authentication_page_does_not_send_email_when_rate_limited_and_no_token() {
		$user = self::factory()->user->create_and_get();

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );
		$this->assertFalse( $this->provider->user_has_token( $user->ID ) );

		$emails_before = count( self::$mockmailer->mock_sent );
		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertCount(
			$emails_before,
			self::$mockmailer->mock_sent,
			'No email must be sent when authentication_page() is called while rate-limited'
		);
		$this->assertStringNotContainsString( 'A verification code has been sent', $output );
	}

	/**
	 * Verify that a rate-limited POST does not trigger a new email when login_html()
	 * re-renders the form via authentication_page().
	 *
	 * The process_provider() blocks the attempt and returns WP_Error; login_html() then
	 * calls authentication_page() to redisplay the form. If the token were deleted by
	 * the rate-limit gate, authentication_page() would see no token and send a new email
	 * on every blocked submission — recreating the flooding vector the rate-limit prevents.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 * @covers Two_Factor_Core::process_provider
	 */
	public function test_authentication_page_does_not_send_email_when_rate_limited() {
		$user = self::factory()->user->create_and_get();
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Email' );

		// Generate an initial token (simulates the user already having a code).
		$this->provider->generate_token( $user->ID );
		$this->assertTrue( $this->provider->user_has_token( $user->ID ) );

		// Force the rate-limited state.
		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		// Step 1: process_provider() blocks the POST (as in login_form_validate_2fa).
		$result = Two_Factor_Core::process_provider( $this->provider, $user, true );
		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_too_fast', $result->get_error_code() );

		// Step 2: login_html() calls authentication_page() to re-render the form.
		$emails_before = count( self::$mockmailer->mock_sent );
		ob_start();
		$this->provider->authentication_page( $user );
		ob_get_clean();

		$this->assertCount(
			$emails_before,
			self::$mockmailer->mock_sent,
			'No new email must be sent when re-rendering the form after a rate-limited POST'
		);
	}

	/**
	 * Verify expired email codes are not described as available during a lockout.
	 *
	 * @covers Two_Factor_Email::authentication_page
	 */
	public function test_authentication_page_does_not_show_sent_code_prompt_for_expired_token_while_rate_limited() {
		$user = self::factory()->user->create_and_get();
		$this->provider->generate_token( $user->ID );
		update_user_meta( $user->ID, Two_Factor_Email::TOKEN_META_KEY_TIMESTAMP, time() - ( 20 * MINUTE_IN_SECONDS ) );

		update_user_meta( $user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, 3 );
		update_user_meta( $user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, time() );

		$emails_before = count( self::$mockmailer->mock_sent );
		ob_start();
		$this->provider->authentication_page( $user );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'A verification code has been sent', $output );
		$this->assertSame( $emails_before, count( self::$mockmailer->mock_sent ), 'No new code is sent during the lockout' );
	}

	/**
	 * Verify user_options outputs the user's email address.
	 *
	 * @covers Two_Factor_Email::user_options
	 */
	public function test_user_options() {
		$user = self::factory()->user->create_and_get(
			array(
				'user_email' => 'test-coverage@example.com',
			)
		);

		ob_start();
		$this->provider->user_options( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'test-coverage@example.com', $output );
	}

	/**
	 * Verify uninstall_user_meta_keys returns the expected meta keys.
	 *
	 * @covers Two_Factor_Email::uninstall_user_meta_keys
	 */
	public function test_uninstall_user_meta_keys() {
		$keys = Two_Factor_Email::uninstall_user_meta_keys();

		$this->assertContains( Two_Factor_Email::TOKEN_META_KEY, $keys );
		$this->assertContains( Two_Factor_Email::TOKEN_META_KEY_TIMESTAMP, $keys );
	}

	/**
	 * Verify privacy_eraser_user_meta_keys returns both short-lived keys.
	 *
	 * @covers Two_Factor_Email::privacy_eraser_user_meta_keys
	 */
	public function test_privacy_eraser_user_meta_keys() {
		$this->assertSame(
			array( Two_Factor_Email::TOKEN_META_KEY, Two_Factor_Email::TOKEN_META_KEY_TIMESTAMP ),
			Two_Factor_Email::privacy_eraser_user_meta_keys()
		);
	}

	/**
	 * Verify privacy_export_data reports nothing for a user without a token.
	 *
	 * @covers Two_Factor_Email::privacy_export_data
	 */
	public function test_privacy_export_data_without_token() {
		$user = self::factory()->user->create_and_get();

		$this->assertSame( array(), $this->provider->privacy_export_data( $user ) );
	}

	/**
	 * Verify privacy_export_data reports when the code was generated, not the hash.
	 *
	 * @covers Two_Factor_Email::privacy_export_data
	 */
	public function test_privacy_export_data_with_token() {
		$user  = self::factory()->user->create_and_get();
		$token = $this->provider->generate_token( $user->ID );

		$data = $this->provider->privacy_export_data( $user );

		$this->assertCount( 1, $data );
		$this->assertSame( 'Email login code', $data[0]['name'] );
		$this->assertStringContainsString( 'was generated on', $data[0]['value'] );

		$payload = wp_json_encode( $data );
		$this->assertStringNotContainsString( $token, $payload );
		$this->assertStringNotContainsString( wp_hash( $token ), $payload );
	}

	/**
	 * Verify privacy_export_data still reports the generation time after the
	 * token was consumed, because the timestamp meta stays stored.
	 *
	 * @covers Two_Factor_Email::privacy_export_data
	 */
	public function test_privacy_export_data_after_token_deleted() {
		$user = self::factory()->user->create_and_get();
		$this->provider->generate_token( $user->ID );
		$this->provider->delete_token( $user->ID );

		$data = $this->provider->privacy_export_data( $user );

		$this->assertCount( 1, $data );
		$this->assertStringContainsString( 'was generated on', $data[0]['value'] );
	}
}
