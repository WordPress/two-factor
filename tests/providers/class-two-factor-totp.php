<?php
/**
 * Test Two Factor TOTP.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Totp
 *
 * @package Two_Factor
 * @group providers
 * @group totp
 */
class Tests_Two_Factor_Totp extends WP_UnitTestCase {

	/**
	 * Shared token test vector seed.
	 *
	 * @var string
	 */
	private static $token = '12345678901234567890';

	/**
	 * TOTP step size used for RFC vectors.
	 *
	 * @var int
	 */
	private static $step = 30;

	/**
	 * RFC test vectors keyed by timestamp.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static $vectors = array(
		59          => array( '94287082', '46119246', '90693936' ),
		1111111109  => array( '07081804', '68084774', '25091201' ),
		1111111111  => array( '14050471', '67062674', '99943326' ),
		1234567890  => array( '89005924', '91819424', '93441116' ),
		2000000000  => array( '69279037', '90698825', '38618901' ),
		20000000000 => array( '65353130', '77737706', '47863826' ),
	);

	/**
	 * Instance of our provider class.
	 *
	 * @var Two_Factor_Totp
	 */
	protected $provider;

	/**
	 * Set up a test case.
	 *
	 * @see WP_UnitTestCase_Base::set_up()
	 */
	public function set_up() {
		parent::set_up();

		$this->provider = Two_Factor_Totp::get_instance();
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
	 * Verify an instance exists.
	 *
	 * @covers Two_Factor_Totp::get_instance
	 */
	public function test_get_instance() {
		$this->assertNotNull( $this->provider->get_instance() );
	}

	/**
	 * Verify the label value.
	 *
	 * @covers Two_Factor_Totp::get_label
	 */
	public function test_get_label() {
		$this->assertStringContainsString( 'Authenticator App', $this->provider->get_label() );
	}

	/**
	 * Verify getting user options creates a key.
	 *
	 * @covers Two_Factor_Totp::user_two_factor_options
	 * @covers Two_Factor_Totp::is_available_for_user
	 */
	public function test_user_two_factor_options_generates_key() {
		$user = new WP_User( self::factory()->user->create() );

		ob_start();
		$this->provider->user_two_factor_options( $user );
		$content = ob_get_clean();

		$this->assertStringContainsString( __( 'Authentication Code:', 'two-factor' ), $content );
	}

	/**
	 * Verify QR code URL generation.
	 *
	 * @covers Two_Factor_Totp::generate_qr_code_url
	 */
	public function test_generate_qr_code_url() {
		$user     = new WP_User( self::factory()->user->create() );
		$expected = 'otpauth://totp/Test%20Blog%3A' . rawurlencode( $user->user_login ) . '?secret=my%20secret%20key&issuer=Test%20Blog';
		$actual   = $this->provider->generate_qr_code_url( $user, 'my secret key' );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Verify QR code URL generation uses the site title as text, not as escaped HTML.
	 *
	 * @covers Two_Factor_Totp::generate_qr_code_url
	 */
	public function test_generate_qr_code_url_decodes_site_title() {
		update_option( 'blogname', 'Tom & Jerry\'s "Blog"' );

		$user     = new WP_User( self::factory()->user->create() );
		$issuer   = rawurlencode( 'Tom & Jerry\'s "Blog"' );
		$expected = 'otpauth://totp/' . $issuer . '%3A' . rawurlencode( $user->user_login ) . '?secret=my%20secret%20key&issuer=' . $issuer;
		$actual   = $this->provider->generate_qr_code_url( $user, 'my secret key' );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Verify base32 encoding.
	 *
	 * @covers Two_Factor_Totp::base32_encode
	 */
	public function test_base32_encode() {
		$string        = 'EV5XW7TOL4QHIKBIGVEU23KAFRND66LY';
		$string_base32 = 'IVLDKWCXG5KE6TBUKFEESS2CJFDVMRKVGIZUWQKGKJHEINRWJRMQ';

		$this->assertEquals( $string_base32, $this->provider->base32_encode( $string ) );
		$this->assertEquals( '', $this->provider->base32_encode( '' ) );
	}

	/**
	 * Verify base32 decoding.
	 *
	 * @covers Two_Factor_Totp::base32_decode
	 */
	public function test_base32_decode() {
		$string        = 'EV5XW7TOL4QHIKBIGVEU23KAFRND66LY';
		$string_base32 = 'IVLDKWCXG5KE6TBUKFEESS2CJFDVMRKVGIZUWQKGKJHEINRWJRMQ';

		$this->assertEquals( $string, $this->provider->base32_decode( $string_base32 ) );
	}

	/**
	 * Test base32 decoding an invalid string.
	 *
	 * @covers Two_Factor_Totp::base32_decode
	 */
	public function test_base32_decode_exception() {
		$string_base32 = 'IVLDKWCXG5KE6TBUKFEESS2CJFDVMRKVGIZUWQKGKJHEINRWJRMQ';

		$this->expectExceptionMessage( 'Invalid characters in the base32 string.' );
		$this->provider->base32_decode( $string_base32 . '@' );
	}

	/**
	 * Verify authcode validation.
	 *
	 * @covers Two_Factor_Totp::is_valid_authcode
	 * @covers Two_Factor_Totp::get_authcode_valid_ticktime
	 * @covers Two_Factor_Totp::generate_key
	 * @covers Two_Factor_Totp::calc_totp
	 * @covers Two_Factor_Totp::pack64
	 * @covers Two_Factor_Totp::base32_decode
	 * @covers Two_Factor_Totp::abssort
	 */
	public function test_is_valid_authcode() {
		$key      = $this->provider->generate_key();
		$authcode = $this->provider->calc_totp( $key );

		$this->assertTrue( $this->provider->is_valid_authcode( $key, $authcode ) );
	}

	/**
	 * Verify authcode rejection.
	 *
	 * @covers Two_Factor_Totp::is_valid_authcode
	 * @covers Two_Factor_Totp::get_authcode_valid_ticktime
	 */
	public function test_invalid_authcode_rejected() {
		$key = $this->provider->generate_key();

		$this->assertFalse( $this->provider->is_valid_authcode( $key, '012345' ) );
	}

	/**
	 * Check secret key CRUD operations.
	 *
	 * @covers Two_Factor_Totp::get_user_totp_key
	 * @covers Two_Factor_Totp::set_user_totp_key
	 * @covers Two_Factor_Totp::delete_user_totp_key
	 */
	public function test_user_totp_key() {
		$user = new WP_User( self::factory()->user->create() );

		$this->assertEquals(
			'',
			$this->provider->get_user_totp_key( $user->ID ),
			'User does not have TOTP secret configured by default'
		);

		$this->provider->set_user_totp_key( $user->ID, '1234' );

		$this->assertEquals(
			'1234',
			$this->provider->get_user_totp_key( $user->ID ),
			'User has a secret key'
		);

		$this->provider->delete_user_totp_key( $user->ID );

		$this->assertEquals(
			'',
			$this->provider->get_user_totp_key( $user->ID ),
			'User no longer has a secret key stored'
		);
	}

	/**
	 * Verify key validation.
	 *
	 * @covers Two_Factor_Totp::is_valid_key
	 */
	public function test_is_valid_key() {
		$this->assertTrue( $this->provider->is_valid_key( $this->provider->generate_key() ), 'Generated keys are valid' );
		$this->assertTrue( $this->provider->is_valid_key( str_repeat( 'ABC234', 6 ) ), 'Base32 chars are valid' );
		$this->assertFalse( $this->provider->is_valid_key( '' ), 'Empty string is invalid' );
		$this->assertFalse( $this->provider->is_valid_key( str_repeat( 'abc234', 6 ) ), 'Lowercase chars are invalid' );
		$this->assertFalse( $this->provider->is_valid_key( str_repeat( 'ABC 234', 6 ) ), 'Spaces not allowed' );
		$this->assertFalse( $this->provider->is_valid_key( str_repeat( 'A', 32 ) . "\n" ), 'Trailing newline not allowed' );
		$this->assertFalse( $this->provider->is_valid_key( null ), 'Non-strings are invalid' );
	}

	/**
	 * Verify key validation enforces the decoded secret length.
	 *
	 * @covers Two_Factor_Totp::is_valid_key
	 */
	public function test_is_valid_key_length() {
		$this->assertFalse( $this->provider->is_valid_key( 'A' ), 'A single character decodes to nothing' );
		$this->assertFalse( $this->provider->is_valid_key( 'ABC234' ), 'Short keys are invalid' );
		$this->assertFalse( $this->provider->is_valid_key( str_repeat( 'A', 31 ) ), '31 characters is only 19 bytes' );
		$this->assertTrue( $this->provider->is_valid_key( str_repeat( 'A', 32 ) ), '32 characters is exactly 20 bytes' );
		$this->assertTrue( $this->provider->is_valid_key( str_repeat( 'A', 206 ) ), '206 characters is exactly 128 bytes' );
		$this->assertFalse( $this->provider->is_valid_key( str_repeat( 'A', 207 ) ), '207 characters is over the 128-byte cap' );

		// The length check must agree with what base32_decode() actually produces.
		for ( $length = 1; $length <= 210; $length++ ) {
			$key   = str_repeat( 'A', $length );
			$bytes = strlen( $this->provider->base32_decode( $key ) );

			$this->assertSame(
				$bytes >= Two_Factor_Totp::MIN_KEY_BYTES && $bytes <= Two_Factor_Totp::MAX_KEY_BYTES,
				$this->provider->is_valid_key( $key ),
				"Key of {$length} characters"
			);
		}
	}

	/**
	 * Verify a short key stored before the length check was added still works at login.
	 *
	 * @covers Two_Factor_Totp::validate_code_for_user
	 */
	public function test_short_stored_key_still_validates() {
		$user = new WP_User( self::factory()->user->create() );
		$key  = 'JBSWY3DPEHPK3PXP'; // 10 bytes.

		$this->assertFalse( $this->provider->is_valid_key( $key ), 'Key is too short to set up today' );

		$this->provider->set_user_totp_key( $user->ID, $key );

		$this->assertTrue( $this->provider->validate_code_for_user( $user, $this->provider->calc_totp( $key ) ) );
	}

	/**
	 * Test that the validation function works.
	 *
	 * @covers Two_Factor_Totp::validate_authentication
	 * @covers Two_Factor_Totp::validate_code_for_user
	 * @covers Two_Factor_Totp::get_authcode_valid_ticktime
	 */
	public function test_validate_authentication() {
		$user = new WP_User( self::factory()->user->create() );
		$key  = $this->provider->generate_key();

		// Configure secret for the user.
		$this->provider->set_user_totp_key( $user->ID, $key );

		$authcode = $this->provider->calc_totp( $key );

		// Validate that a missing key results in failure.
		unset( $_REQUEST['authcode'] );
		$this->assertFalse( $this->provider->validate_authentication( $user ) );

		// Validate that an invalid key doesn't succeed.
		$_REQUEST['authcode'] = '123456'; // Okay, that's valid once in a blue moon.
		$this->assertFalse( $this->provider->validate_authentication( $user ) );

		// Validate that the login would succeed using the current authcode.
		$_REQUEST['authcode'] = $authcode;
		$this->assertTrue( $this->provider->validate_authentication( $user ) );

		// Validate that a second attempt with the same authcode will fail.
		$this->assertFalse( $this->provider->validate_authentication( $user ) );
	}

	/**
	 * Validate that a TOTP code works even if presented with spaces, but invalid characters cause a rejection.
	 *
	 * @covers Two_Factor_Totp::validate_authentication
	 */
	public function test_validate_authentication_invalid_chars_spaces() {
		$user = new WP_User( self::factory()->user->create() );
		$key  = $this->provider->generate_key();

		// Configure secret for the user.
		$this->provider->set_user_totp_key( $user->ID, $key );

		$authcode = $this->provider->calc_totp( $key );

		// Validate that an authcode with HTML in the string is not accepted.
		$_REQUEST['authcode'] = '<strong>' . $authcode . '</strong>';
		$this->assertFalse( $this->provider->validate_authentication( $user ), $_REQUEST['authcode'] );

		// Validate that an authcode with leading encoded spaces aren't accepted.
		$_REQUEST['authcode'] = '%20%20' . $authcode;
		$this->assertFalse( $this->provider->validate_authentication( $user ), $_REQUEST['authcode'] );

		// Validate that an authcode with leading, trailing, and middle whitespace is accepted.
		$_REQUEST['authcode'] = ' ' . substr( $authcode, 0, 3 ) . ' ' . substr( $authcode, 3 ) . " \n"; // eg ' 123 456 \n'.
		$this->assertTrue( $this->provider->validate_authentication( $user ), $_REQUEST['authcode'] );
	}

	/**
	 * Test that the validation function works.
	 *
	 * @covers Two_Factor_Totp::validate_code_for_user
	 * @covers Two_Factor_Totp::get_authcode_valid_ticktime
	 */
	public function test_validate_code_for_user() {
		$user = new WP_User( self::factory()->user->create() );
		$key  = $this->provider->generate_key();

		// Configure secret for the user.
		$this->provider->set_user_totp_key( $user->ID, $key );

		$oldcode  = $this->provider->calc_totp( $key, floor( time() / Two_Factor_Totp::DEFAULT_TIME_STEP_SEC ) - 2 );
		$prevcode = $this->provider->calc_totp( $key, floor( time() / Two_Factor_Totp::DEFAULT_TIME_STEP_SEC ) - 1 );
		$authcode = $this->provider->calc_totp( $key );
		$nextcode = $this->provider->calc_totp( $key, floor( time() / Two_Factor_Totp::DEFAULT_TIME_STEP_SEC ) + 1 );

		// Validate that the login would succeed using the previous authcode.
		$this->assertTrue( $this->provider->validate_code_for_user( $user, $prevcode ) );

		// Validate that the login would succeed using the current authcode.
		$this->assertTrue( $this->provider->validate_code_for_user( $user, $authcode ) );

		// Validate that a second attempt with the same authcode will fail.
		$this->assertFalse( $this->provider->validate_code_for_user( $user, $authcode ) );

		// Validate that the future authcode will succeed (but not more than once).
		$this->assertTrue( $this->provider->validate_code_for_user( $user, $nextcode ) );
		$this->assertFalse( $this->provider->validate_code_for_user( $user, $nextcode ) );

		// Validate that the older unused authcode will not succeed.
		$this->assertFalse( $this->provider->validate_code_for_user( $user, $oldcode ) );
	}

	/**
	 * A stored secret that is not base32 (e.g. encrypted by another plugin sharing the
	 * same meta key) must reject codes instead of throwing a fatal error.
	 *
	 * @covers Two_Factor_Totp::validate_code_for_user
	 * @expectedIncorrectUsage Two_Factor_Totp::validate_code_for_user
	 */
	public function test_validate_code_for_user_rejects_non_base32_stored_secret() {
		$user = new WP_User( self::factory()->user->create() );

		// Mimics an encrypted secret written by Solid / Kadence Security.
		update_user_meta( $user->ID, Two_Factor_Totp::SECRET_META_KEY, '$t1$c2VjcmV0K2NpcGhlcnRleHQ=' );

		$this->assertTrue( $this->provider->is_available_for_user( $user ), 'TOTP must stay required so the user does not drop to one factor.' );
		$this->assertFalse( $this->provider->validate_code_for_user( $user, '123456' ) );
	}

	/**
	 * A lowercase base32 secret still decodes, so it must keep working.
	 *
	 * @covers Two_Factor_Totp::validate_code_for_user
	 */
	public function test_validate_code_for_user_accepts_lowercase_stored_secret() {
		$user = new WP_User( self::factory()->user->create() );
		$key  = $this->provider->generate_key();

		update_user_meta( $user->ID, Two_Factor_Totp::SECRET_META_KEY, strtolower( $key ) );

		$this->assertTrue( $this->provider->validate_code_for_user( $user, $this->provider->calc_totp( $key ) ) );
	}

	/**
	 * Validate that the time returned for a tick is correct.
	 *
	 * @covers Two_Factor_Totp::get_authcode_valid_ticktime
	 */
	public function test_get_authcode_valid_ticktime() {
		$key              = $this->provider->generate_key();
		$max_grace_period = Two_Factor_Totp::DEFAULT_TIME_STEP_ALLOWANCE;

		foreach ( range( - $max_grace_period, $max_grace_period ) as $tick ) {
			$tick_time = floor( time() / Two_Factor_Totp::DEFAULT_TIME_STEP_SEC ) + $tick;
			$expected  = $tick_time * Two_Factor_Totp::DEFAULT_TIME_STEP_SEC;
			$code      = $this->provider->calc_totp( $key, $tick_time );

			$this->assertEquals( $expected, Two_Factor_Totp::get_authcode_valid_ticktime( $key, $code ) );
		}

		$this->assertFalse( Two_Factor_Totp::get_authcode_valid_ticktime( $key, '000000' ) );
	}

	/**
	 * Verify SHA-1 test vectors generate the expected TOTP values.
	 *
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha1_generate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha1';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertEquals( $vector[0], $provider::calc_totp( $token, false, 8, $hash, self::$step ) );
			$this->assertEquals( substr( $vector[0], 2 ), $provider::calc_totp( $token, false, 6, $hash, self::$step ) );
		}
	}

	/**
	 * Verify SHA-1 generated codes authenticate successfully.
	 *
	 * @covers Two_Factor_Totp::is_valid_authcode
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha1_authenticate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha1';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertTrue( $provider::is_valid_authcode( $token, $vector[0], $hash ) );
			$this->assertTrue( $provider::is_valid_authcode( $token, substr( $vector[0], 2 ), $hash ) );
		}
	}

	/**
	 * Verify SHA-256 test vectors generate the expected TOTP values.
	 *
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha256_generate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha256';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertEquals( $vector[1], $provider::calc_totp( $token, false, 8, $hash, self::$step ) );
			$this->assertEquals( substr( $vector[1], 2 ), $provider::calc_totp( $token, false, 6, $hash, self::$step ) );
		}
	}

	/**
	 * Verify SHA-256 generated codes authenticate successfully.
	 *
	 * @covers Two_Factor_Totp::is_valid_authcode
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha256_authenticate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha256';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertTrue( $provider::is_valid_authcode( $token, $vector[1], $hash ) );
			$this->assertTrue( $provider::is_valid_authcode( $token, substr( $vector[1], 2 ), $hash ) );
		}
	}

	/**
	 * Verify SHA-512 test vectors generate the expected TOTP values.
	 *
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha512_generate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha512';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertEquals( $vector[2], $provider::calc_totp( $token, false, 8, $hash, self::$step ) );
			$this->assertEquals( substr( $vector[2], 2 ), $provider::calc_totp( $token, false, 6, $hash, self::$step ) );
		}
	}

	/**
	 * Verify SHA-512 generated codes authenticate successfully.
	 *
	 * @covers Two_Factor_Totp::is_valid_authcode
	 * @covers Two_Factor_Totp::calc_totp
	 */
	public function test_sha512_authenticate() {
		if ( PHP_INT_SIZE === 4 ) {
			$this->markTestSkipped( 'calc_totp requires 64-bit PHP' );
		}

		$provider = $this->provider;
		$hash     = 'sha512';
		$token    = $provider->base32_encode( self::$token );

		foreach ( self::$vectors as $time => $vector ) {
			$provider::set_time( (int) $time );
			$this->assertTrue( $provider::is_valid_authcode( $token, $vector[2], $hash ) );
			$this->assertTrue( $provider::is_valid_authcode( $token, substr( $vector[2], 2 ), $hash ) );
		}
	}

	/**
	 * Helper to call the protected static pad_secret() method via reflection.
	 *
	 * @param string $secret The secret to pad.
	 * @param int    $length The desired padded length.
	 * @return string
	 */
	private function call_pad_secret( $secret, $length ) {
		$method = new ReflectionMethod( 'Two_Factor_Totp', 'pad_secret' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $secret, $length );
	}

	/**
	 * Verify pad_secret() pads the secret to the specified length by repeating itself.
	 *
	 * @covers Two_Factor_Totp::pad_secret
	 */
	public function test_pad_secret_pads_to_length() {
		$this->assertSame( 'ABABAB', $this->call_pad_secret( 'AB', 6 ) );
	}

	/**
	 * Verify pad_secret() returns the secret unchanged when it already equals the target length.
	 *
	 * @covers Two_Factor_Totp::pad_secret
	 */
	public function test_pad_secret_exact_length() {
		$this->assertSame( 'ABCDEF', $this->call_pad_secret( 'ABCDEF', 6 ) );
	}

	/**
	 * Verify pad_secret() throws InvalidArgumentException for an empty secret.
	 *
	 * @covers Two_Factor_Totp::pad_secret
	 */
	public function test_pad_secret_empty_throws_exception() {
		$this->expectException( InvalidArgumentException::class );
		$this->call_pad_secret( '', 6 );
	}

	/**
	 * Verify pad_secret() throws InvalidArgumentException when length is zero.
	 *
	 * @covers Two_Factor_Totp::pad_secret
	 */
	public function test_pad_secret_zero_length_throws_exception() {
		$this->expectException( InvalidArgumentException::class );
		$this->call_pad_secret( 'ABC', 0 );
	}

	/**
	 * Verify privacy_export_data() reports nothing for a user without a key.
	 *
	 * @covers Two_Factor_Totp::privacy_export_data
	 */
	public function test_privacy_export_data_without_key() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Totp::get_instance();

		$this->assertSame( array(), $provider->privacy_export_data( $user ) );
	}

	/**
	 * Verify privacy_export_data() reports configuration and the last login
	 * date, but not the secret.
	 *
	 * @covers Two_Factor_Totp::privacy_export_data
	 */
	public function test_privacy_export_data_with_key() {
		$user     = self::factory()->user->create_and_get();
		$provider = Two_Factor_Totp::get_instance();

		$key = Two_Factor_Totp::generate_key();
		$provider->set_user_totp_key( $user->ID, $key );
		update_user_meta( $user->ID, Two_Factor_Totp::LAST_SUCCESSFUL_LOGIN_META_KEY, time() - 50 );

		$data = $provider->privacy_export_data( $user );

		$this->assertCount( 2, $data );
		$this->assertSame( 'Authenticator app (TOTP)', $data[0]['name'] );
		$this->assertSame( 'Configured', $data[0]['value'] );
		$this->assertSame( 'Last successful TOTP verification', $data[1]['name'] );
		$this->assertNotEmpty( $data[1]['value'] );

		$payload = wp_json_encode( $data );
		$this->assertStringNotContainsString( $key, $payload );
	}

	/**
	 * Verify the TOTP code input enables auto-submit by default.
	 *
	 * @covers Two_Factor_Totp::authentication_page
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
	 * @covers Two_Factor_Totp::authentication_page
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
	 * Verify privacy_eraser_user_meta_keys() erases nothing.
	 *
	 * The secret is kept so the provider stays configured, and the last
	 * successful login timestamp is kept with it because it still blocks
	 * reuse of the most recent code after erasure.
	 *
	 * @covers Two_Factor_Totp::privacy_eraser_user_meta_keys
	 */
	public function test_privacy_eraser_user_meta_keys() {
		$this->assertSame(
			array(),
			Two_Factor_Totp::privacy_eraser_user_meta_keys()
		);
	}
}
