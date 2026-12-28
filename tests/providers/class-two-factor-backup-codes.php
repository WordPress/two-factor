<?php
/**
 * Test Two Factor Backup Codes.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Backup_Codes
 *
 * @package Two_Factor
 * @group providers
 * @group backup-codes
 */
class Tests_Two_Factor_Backup_Codes extends WP_UnitTestCase {

	/**
	 * Instance of our provider class.
	 *
	 * @var Two_Factor_Backup_Codes
	 */
	protected $provider;

	/**
	 * Set up a test case.
	 *
	 * @see WP_UnitTestCase_Base::set_up()
	 */
	public function set_up() {
		parent::set_up();

		$this->provider = Two_Factor_Backup_Codes::get_instance();
	}

	/**
	 * Verify an instance exists.
	 *
	 * @covers Two_Factor_Backup_Codes::get_instance
	 */
	public function test_get_instance() {
		$this->assertNotNull( $this->provider->get_instance() );
	}

	/**
	 * Verify the label value.
	 *
	 * @covers Two_Factor_Backup_Codes::get_label
	 */
	public function test_get_label() {
		$this->assertStringContainsString( 'Recovery Codes', $this->provider->get_label() );
	}

	/**
	 * Verify the contents of the authentication page.
	 *
	 * @covers Two_Factor_Backup_Codes::authentication_page
	 */
	public function test_authentication_page() {
		ob_start();
		$this->provider->authentication_page( false );
		$contents = ob_get_clean();

		$this->assertStringContainsString( 'Enter a recovery code.', $contents );
	}

	/**
	 * Verify that validation returns true.
	 *
	 * @covers Two_Factor_Backup_Codes::validate_authentication
	 */
	public function test_validate_authentication() {
		$user = new WP_User( self::factory()->user->create() );
		$code = $this->provider->generate_codes( $user, array( 'number' => 1 ) );

		// Verify authentication correctly fails without a set code.
		$this->assertFalse( $this->provider->validate_authentication( $user ) );

		// Set the code and verify it passes.
		$_REQUEST['two-factor-backup-code'] = $code[0];
		$this->assertTrue( $this->provider->validate_authentication( $user ) );

		unset( $_REQUEST['two-factor-backup-code'] );
	}

	/**
	 * Verify that codes are not available for the user.
	 *
	 * @covers Two_Factor_Backup_Codes::is_available_for_user
	 */
	public function test_is_available_for_user_false() {
		$user = new WP_User( self::factory()->user->create() );

		$this->assertFalse( $this->provider->is_available_for_user( $user ) );
	}

	/**
	 * Verify that codes are available for the user.
	 *
	 * @covers Two_Factor_Backup_Codes::is_available_for_user
	 */
	public function test_is_available_for_user() {
		$user  = new WP_User( self::factory()->user->create() );
		$codes = $this->provider->generate_codes( $user );

		$this->assertTrue( $this->provider->is_available_for_user( $user ) );
	}

	/**
	 * Verify that codes generate and validate.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::validate_code
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 */
	public function test_generate_codes_and_validate_codes() {
		$user  = new WP_User( self::factory()->user->create() );
		$codes = $this->provider->generate_codes( $user );
		foreach ( $codes as $code ) {
			$this->assertTrue( $this->provider->validate_code( $user, $code ) );
		}
		$this->assertEquals( $this->provider->codes_remaining_for_user( $user ), 0 );
	}

	/**
	 * Verify that a validated code can't reused by a user.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::validate_code
	 */
	public function test_generate_code_and_validate_code_false_revalidate() {
		$user     = new WP_User( self::factory()->user->create() );
		$codes    = $this->provider->generate_codes( $user, array( 'number' => 1 ) );
		$validate = $this->provider->validate_code( $user, $codes[0] );

		$this->assertFalse( $this->provider->validate_code( $user, $codes[0] ) );
	}

	/**
	 * Show that validate_code fails for a different user's code.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::validate_code
	 */
	public function test_generate_code_and_validate_code_false_different_users() {
		$user  = new WP_User( self::factory()->user->create() );
		$codes = $this->provider->generate_codes( $user, array( 'number' => 1 ) );

		$user2  = new WP_User( self::factory()->user->create() );
		$codes2 = $this->provider->generate_codes( $user2, array( 'number' => 1 ) );

		$this->assertFalse( $this->provider->validate_code( $user2, $codes[0] ) );
	}

	/**
	 * Verify some of the markup for the user_options method.
	 *
	 * @covers Two_Factor_Backup_Codes::user_options
	 */
	public function test_user_options() {
		$user = new WP_User( self::factory()->user->create() );

		// Register the script so wp_localize_script() can attach data to it.
		$this->provider->enqueue_assets();

		ob_start();
		$this->provider->user_options( $user );
		$buffer = ob_get_clean();

		$this->assertStringContainsString( '<div id="two-factor-backup-codes">', $buffer );
		$this->assertStringContainsString( '<div class="two-factor-backup-codes-wrapper" style="display:none;">', $buffer );

		// User ID is passed via wp_localize_script; check the registered script data rather than the HTML buffer.
		$script_data = wp_scripts()->get_data( 'two-factor-backup-codes-admin', 'data' );
		$this->assertStringContainsString( '"userId":"' . $user->ID . '"', $script_data );
	}

	/**
	 * Verify that a code is generated & deleted.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::delete_code
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 */
	public function test_delete_code() {
		$user = new WP_User( self::factory()->user->create() );

		$this->provider->generate_codes( $user, array( 'number' => 1 ) );
		$this->assertEquals( 1, $this->provider->codes_remaining_for_user( $user ) );

		$this->provider->generate_codes(
			$user,
			array(
				'number' => 1,
				'method' => 'append',
			)
		);
		$this->assertEquals( 2, $this->provider->codes_remaining_for_user( $user ) );

		$backup_codes = get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );
		$this->provider->delete_code( $user, $backup_codes[0] );
		$this->assertEquals( 1, $this->provider->codes_remaining_for_user( $user ) );
	}

	/**
	 * Verify appending codes for a user with no existing codes does not store an empty entry.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 */
	public function test_generate_codes_append_with_no_existing_codes() {
		$user = new WP_User( self::factory()->user->create() );

		$codes = $this->provider->generate_codes(
			$user,
			array(
				'number' => Two_Factor_Backup_Codes::NUMBER_OF_CODES,
				'method' => 'append',
			)
		);

		$this->assertCount( Two_Factor_Backup_Codes::NUMBER_OF_CODES, $codes );

		$backup_codes = get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );

		$this->assertIsArray( $backup_codes );
		$this->assertCount( Two_Factor_Backup_Codes::NUMBER_OF_CODES, $backup_codes );
		$this->assertNotContains( '', $backup_codes );
		$this->assertEquals( Two_Factor_Backup_Codes::NUMBER_OF_CODES, $this->provider->codes_remaining_for_user( $user ) );
	}

	/**
	 * Verify appending codes ignores pre-existing empty entries in the stored list.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 * @covers Two_Factor_Backup_Codes::get_backup_codes_for_user
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 */
	public function test_generate_codes_append_ignores_existing_empty_entries() {
		$user = new WP_User( self::factory()->user->create() );

		$update = update_user_meta(
			$user->ID,
			Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY,
			array(
				'   ',
				'valid-hash',
				'',
			)
		);
		$this->assertTrue( (bool) $update );

		$codes = $this->provider->generate_codes(
			$user,
			array(
				'number' => 2,
				'method' => 'append',
			)
		);

		$this->assertCount( 2, $codes );

		$backup_codes = get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );

		$this->assertIsArray( $backup_codes );
		$this->assertNotContains( '', $backup_codes );
		$this->assertContains( 'valid-hash', $backup_codes );
		$this->assertCount( 3, $backup_codes );
		$this->assertEquals( 3, $this->provider->codes_remaining_for_user( $user ) );
	}

	/**
	 * Verify codes_remaining_for_user() ignores empty entries in the stored list.
	 *
	 * Phantom empty entries left behind by earlier versions must not count
	 * toward the remaining codes or keep the provider "available".
	 *
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 * @covers Two_Factor_Backup_Codes::get_backup_codes_for_user
	 */
	public function test_codes_remaining_ignores_empty_entries() {
		$user = new WP_User( self::factory()->user->create() );

		$update = update_user_meta(
			$user->ID,
			Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY,
			array(
				'   ',
				'valid-hash',
				'',
			)
		);
		$this->assertTrue( (bool) $update );

		// Only the real entry counts.
		$this->assertEquals( 1, $this->provider->codes_remaining_for_user( $user ) );

		// The provider is not available when only empty entries remain.
		update_user_meta(
			$user->ID,
			Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY,
			array( '', '  ' )
		);
		$this->assertEquals( 0, $this->provider->codes_remaining_for_user( $user ) );
		$this->assertFalse( $this->provider->is_available_for_user( $user ) );
	}

	/**
	 * Verify codes_remaining_for_user() handles non-array (corrupt) meta.
	 *
	 * @covers Two_Factor_Backup_Codes::codes_remaining_for_user
	 * @covers Two_Factor_Backup_Codes::get_backup_codes_for_user
	 */
	public function test_codes_remaining_ignores_corrupt_meta() {
		$user = new WP_User( self::factory()->user->create() );

		// No meta at all.
		$this->assertEquals( 0, $this->provider->codes_remaining_for_user( $user ) );

		// Meta holding a non-array corrupt value.
		update_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, '' );
		$this->assertEquals( 0, $this->provider->codes_remaining_for_user( $user ) );
	}

	/**
	 * Verify get_backup_codes_for_user() returns the sanitized stored list.
	 *
	 * @covers Two_Factor_Backup_Codes::get_backup_codes_for_user
	 */
	public function test_get_backup_codes_for_user_returns_sanitized_list() {
		$user = new WP_User( self::factory()->user->create() );

		// No meta at all.
		$this->assertSame( array(), $this->provider->get_backup_codes_for_user( $user->ID ) );

		// Meta holding a non-array corrupt value.
		update_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, '' );
		$this->assertSame( array(), $this->provider->get_backup_codes_for_user( $user->ID ) );

		// Meta holding an array with empty and non-string entries mixed in.
		$update = update_user_meta(
			$user->ID,
			Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY,
			array(
				'',
				'valid-hash',
				'  ',
				array( 'nested' ),
			)
		);
		$this->assertTrue( (bool) $update );

		$this->assertSame( array( 'valid-hash' ), $this->provider->get_backup_codes_for_user( $user->ID ) );
	}

	/**
	 * Test backup code length filter.
	 */
	public function test_backup_code_length_filter() {
		$user = new WP_User( self::factory()->user->create() );

		$code_default = $this->provider->generate_codes( $user, array( 'number' => 1 ) );

		add_filter(
			'two_factor_backup_code_length',
			function () {
				return 7;
			}
		);

		$code_custom_length = $this->provider->generate_codes( $user, array( 'number' => 1 ) );

		$this->assertNotEquals( strlen( $code_custom_length[0] ), strlen( $code_default[0] ), 'Backup code length can be adjusted via filter' );

		$this->assertEquals( 7, strlen( $code_custom_length[0] ), 'Backup code length matches the filtered length' );

		remove_all_filters( 'two_factor_backup_code_length' );
	}

	/**
	 * Verify privacy_export_data reports nothing for a user without codes.
	 *
	 * @covers Two_Factor_Backup_Codes::privacy_export_data
	 */
	public function test_privacy_export_data_without_codes() {
		$user = self::factory()->user->create_and_get();

		$this->assertSame( array(), $this->provider->privacy_export_data( $user ) );
	}

	/**
	 * Verify privacy_export_data reports the remaining count, not the codes.
	 *
	 * @covers Two_Factor_Backup_Codes::privacy_export_data
	 */
	public function test_privacy_export_data_with_codes() {
		$user         = self::factory()->user->create_and_get();
		$codes        = $this->provider->generate_codes( $user, array( 'number' => 2 ) );
		$codes_hashed = (array) get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );

		$data = $this->provider->privacy_export_data( $user );

		$this->assertCount( 1, $data );
		$this->assertSame( 'Recovery codes', $data[0]['name'] );
		$this->assertStringContainsString( '2 unused codes', $data[0]['value'] );

		$payload = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		foreach ( $codes as $code ) {
			$this->assertStringNotContainsString( $code, $payload );
		}
		foreach ( $codes_hashed as $hashed_code ) {
			$this->assertStringNotContainsString( $hashed_code, $payload );
		}
	}

	/**
	 * Verify privacy_export_data still reports a user who used all codes.
	 *
	 * @covers Two_Factor_Backup_Codes::privacy_export_data
	 */
	public function test_privacy_export_data_with_all_codes_used() {
		$user  = self::factory()->user->create_and_get();
		$codes = $this->provider->generate_codes( $user, array( 'number' => 1 ) );

		$this->assertTrue( $this->provider->validate_code( $user, $codes[0] ) );

		$data = $this->provider->privacy_export_data( $user );

		$this->assertCount( 1, $data );
		$this->assertSame( 'Recovery codes', $data[0]['name'] );
		$this->assertStringContainsString( '0 unused codes', $data[0]['value'] );
	}

	/**
	 * Create a user with recovery codes enabled as a two-factor method.
	 *
	 * @param int $number Number of codes to generate.
	 *
	 * @return array The user and their plain-text codes.
	 */
	private function get_user_with_codes( $number ) {
		$user  = new WP_User( self::factory()->user->create() );
		$codes = $this->provider->generate_codes( $user, array( 'number' => $number ) );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Backup_Codes' );

		return array( $user, $codes );
	}

	/**
	 * Validate that using a code emails the user once they are at or below the low-codes
	 * threshold, and that the last code gets the "out of codes" email instead.
	 *
	 * @covers Two_Factor_Backup_Codes::validate_code
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_low_codes_email_sent_as_codes_run_out() {
		list( $user, $codes ) = $this->get_user_with_codes( 4 );

		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		// 3 left is above the default threshold of 2.
		$this->assertTrue( $this->provider->validate_code( $user, $codes[0] ) );
		$this->assertCount( 0, $mailer->mock_sent );

		$this->assertTrue( $this->provider->validate_code( $user, $codes[1] ) );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertSame( sprintf( '[%s] You are running low on recovery codes', get_bloginfo( 'name' ) ), $mailer->mock_sent[0]['subject'] );
		$this->assertStringContainsString( 'You only have 2 recovery codes left.', $mailer->mock_sent[0]['body'] );
		$this->assertStringContainsString( get_edit_profile_url( $user->ID ) . '#two-factor-backup-codes', $mailer->mock_sent[0]['body'] );

		$this->assertTrue( $this->provider->validate_code( $user, $codes[2] ) );
		$this->assertCount( 2, $mailer->mock_sent );
		$this->assertStringContainsString( 'You only have 1 recovery code left.', $mailer->mock_sent[1]['body'] );

		$this->assertTrue( $this->provider->validate_code( $user, $codes[3] ) );
		$this->assertCount( 3, $mailer->mock_sent );
		$this->assertSame( sprintf( '[%s] You are out of recovery codes', get_bloginfo( 'name' ) ), $mailer->mock_sent[2]['subject'] );
		$this->assertStringContainsString( 'You have no recovery codes left.', $mailer->mock_sent[2]['body'] );

		reset_phpmailer_instance();
	}

	/**
	 * Validate that no email is sent for a failed code, or when recovery codes aren't enabled.
	 *
	 * @covers Two_Factor_Backup_Codes::validate_code
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_low_codes_email_not_sent_without_enabled_provider_or_valid_code() {
		list( $user ) = $this->get_user_with_codes( 1 );

		$user_without_provider = new WP_User( self::factory()->user->create() );
		$codes                 = $this->provider->generate_codes( $user_without_provider, array( 'number' => 1 ) );

		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertFalse( $this->provider->validate_code( $user, '00000000' ) );
		$this->assertTrue( $this->provider->validate_code( $user_without_provider, $codes[0] ) );
		$this->assertCount( 0, $mailer->mock_sent );

		reset_phpmailer_instance();
	}

	/**
	 * Validate that the low-codes threshold filter also controls the email, and that the
	 * "out of codes" email is still sent when the threshold is lowered to zero.
	 *
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_low_codes_email_follows_threshold_filter() {
		list( $user, $codes ) = $this->get_user_with_codes( 2 );

		add_filter( 'two_factor_backup_codes_low_threshold', '__return_zero' );

		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertTrue( $this->provider->validate_code( $user, $codes[0] ) );
		$this->assertCount( 0, $mailer->mock_sent );

		$this->assertTrue( $this->provider->validate_code( $user, $codes[1] ) );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertStringContainsString( 'You have no recovery codes left.', $mailer->mock_sent[0]['body'] );

		remove_filter( 'two_factor_backup_codes_low_threshold', '__return_zero' );
		reset_phpmailer_instance();
	}

	/**
	 * Validate that the `two_factor_backup_codes_low_email` filter can customize the email content.
	 *
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_low_codes_email_content_is_filterable() {
		list( $user, $codes ) = $this->get_user_with_codes( 1 );

		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		add_filter(
			'two_factor_backup_codes_low_email',
			function ( $email, $filtered_user, $count ) use ( $user ) {
				$this->assertSame( $user->ID, $filtered_user->ID );
				$this->assertSame( 0, $count );

				$email['subject'] = 'Custom subject';

				return $email;
			},
			10,
			3
		);

		$this->assertTrue( $this->provider->validate_code( $user, $codes[0] ) );

		remove_all_filters( 'two_factor_backup_codes_low_email' );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertSame( 'Custom subject', $mailer->mock_sent[0]['subject'] );

		reset_phpmailer_instance();
	}

	/**
	 * Validate that a non-array value from the low-codes email filter falls back to the default email.
	 *
	 * @covers Two_Factor_Backup_Codes::notify_user_codes_running_low
	 */
	public function test_low_codes_email_filter_non_array_uses_default_email() {
		list( $user, $codes ) = $this->get_user_with_codes( 1 );

		add_filter(
			'two_factor_backup_codes_low_email',
			function () {
				return 'invalid';
			}
		);

		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertTrue( $this->provider->validate_code( $user, $codes[0] ) );

		remove_all_filters( 'two_factor_backup_codes_low_email' );

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertContains( $user->user_email, $mailer->mock_sent[0]['to'][0] );
		$this->assertSame( sprintf( '[%s] You are out of recovery codes', get_bloginfo( 'name' ) ), $mailer->mock_sent[0]['subject'] );
		$this->assertStringContainsString( 'You have no recovery codes left.', $mailer->mock_sent[0]['body'] );

		reset_phpmailer_instance();
	}

	/**
	 * Validate that the provider hooks into both the login and the revalidation flow.
	 *
	 * @covers Two_Factor_Backup_Codes::__construct
	 */
	public function test_redirect_to_regenerate_codes_hooks_registered() {
		$callback = array( $this->provider, 'maybe_redirect_to_regenerate_codes' );

		$this->assertSame( 10, has_action( 'two_factor_user_authenticated', $callback ) );
		$this->assertSame( 10, has_action( 'two_factor_user_revalidated', $callback ) );
	}

	/**
	 * Validate that the login redirect is replaced only once the user has used their last code.
	 *
	 * @covers Two_Factor_Backup_Codes::maybe_redirect_to_regenerate_codes
	 */
	public function test_redirect_to_regenerate_codes_after_last_code() {
		list( $user, $codes ) = $this->get_user_with_codes( 2 );

		// One code left, keep the requested redirect.
		$this->provider->validate_code( $user, $codes[0] );
		$this->provider->maybe_redirect_to_regenerate_codes( $user, $this->provider );
		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), admin_url(), $user ) );

		// No codes left, send them to regenerate.
		$this->provider->validate_code( $user, $codes[1] );
		$this->provider->maybe_redirect_to_regenerate_codes( $user, $this->provider );
		$this->assertSame(
			get_edit_profile_url( $user->ID ) . '#two-factor-backup-codes',
			apply_filters( 'login_redirect', admin_url(), admin_url(), $user )
		);

		remove_all_filters( 'login_redirect' );
		reset_phpmailer_instance();
	}

	/**
	 * Validate that logging in with another provider doesn't redirect, even with no codes left.
	 *
	 * @covers Two_Factor_Backup_Codes::maybe_redirect_to_regenerate_codes
	 */
	public function test_no_redirect_to_regenerate_codes_for_other_provider() {
		$user = new WP_User( self::factory()->user->create() );

		$this->provider->maybe_redirect_to_regenerate_codes( $user, Two_Factor_Dummy::get_instance() );

		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), admin_url(), $user ) );

		remove_all_filters( 'login_redirect' );
	}

	/**
	 * Verify the recovery code input enables auto-submit by default.
	 *
	 * @covers Two_Factor_Backup_Codes::authentication_page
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
	 * @covers Two_Factor_Backup_Codes::authentication_page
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
	 * Verify that pending codes do not replace the stored codes.
	 *
	 * @covers Two_Factor_Backup_Codes::generate_codes
	 */
	public function test_generate_pending_codes_keeps_stored_codes() {
		$user      = self::factory()->user->create_and_get();
		$old_codes = $this->provider->generate_codes( $user );

		$new_codes = $this->provider->generate_codes( $user, array( 'pending' => true ) );

		$this->assertCount( Two_Factor_Backup_Codes::NUMBER_OF_CODES, $new_codes );
		$this->assertSame( Two_Factor_Backup_Codes::NUMBER_OF_CODES, Two_Factor_Backup_Codes::codes_remaining_for_user( $user ) );
		$this->assertTrue( $this->provider->validate_code( $user, $old_codes[0] ) );
		$this->assertFalse( $this->provider->validate_code( $user, $new_codes[0] ) );
		$this->assertCount( Two_Factor_Backup_Codes::NUMBER_OF_CODES, get_user_meta( $user->ID, Two_Factor_Backup_Codes::PENDING_BACKUP_CODES_META_KEY, true ) );
	}

	/**
	 * Verify that saving the profile replaces the stored codes with the pending ones.
	 *
	 * @covers Two_Factor_Backup_Codes::save_pending_codes
	 */
	public function test_save_pending_codes_on_profile_save() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );

		$old_codes = $this->provider->generate_codes( $user );
		$new_codes = $this->provider->generate_codes( $user, array( 'pending' => true ) );

		$this->set_up_profile_form_request();
		$_POST[ Two_Factor_Backup_Codes::SAVE_PENDING_CODES_FIELD ] = '1';

		$this->provider->save_pending_codes( $user->ID );

		$this->assertTrue( $this->provider->validate_code( $user, $new_codes[0] ) );
		$this->assertFalse( $this->provider->validate_code( $user, $old_codes[0] ) );
		$this->assertSame( '', get_user_meta( $user->ID, Two_Factor_Backup_Codes::PENDING_BACKUP_CODES_META_KEY, true ) );
	}

	/**
	 * Verify that a profile save that does not ask for it leaves the stored codes alone.
	 *
	 * @covers Two_Factor_Backup_Codes::save_pending_codes
	 */
	public function test_save_pending_codes_requires_the_form_field() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );

		$old_codes = $this->provider->generate_codes( $user );
		$new_codes = $this->provider->generate_codes( $user, array( 'pending' => true ) );

		$this->set_up_profile_form_request();

		$this->provider->save_pending_codes( $user->ID );

		$this->assertTrue( $this->provider->validate_code( $user, $old_codes[0] ) );
		$this->assertFalse( $this->provider->validate_code( $user, $new_codes[0] ) );
	}

	/**
	 * Verify that a user cannot save pending codes for another user.
	 *
	 * @covers Two_Factor_Backup_Codes::save_pending_codes
	 */
	public function test_save_pending_codes_checks_capabilities() {
		$user  = self::factory()->user->create_and_get();
		$other = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $other->ID );

		$old_codes = $this->provider->generate_codes( $user );
		$new_codes = $this->provider->generate_codes( $user, array( 'pending' => true ) );

		$this->set_up_profile_form_request();
		$_POST[ Two_Factor_Backup_Codes::SAVE_PENDING_CODES_FIELD ] = '1';

		$this->provider->save_pending_codes( $user->ID );

		$this->assertTrue( $this->provider->validate_code( $user, $old_codes[0] ) );
		$this->assertFalse( $this->provider->validate_code( $user, $new_codes[0] ) );
	}

	/**
	 * Verify that saving the profile saves the pending codes before the provider is enabled.
	 *
	 * @covers Two_Factor_Backup_Codes::save_pending_codes
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_pending_codes_can_enable_the_provider_on_profile_save() {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );

		$this->provider->generate_codes( $user, array( 'pending' => true ) );

		$this->set_up_profile_form_request();
		$_POST[ Two_Factor_Backup_Codes::SAVE_PENDING_CODES_FIELD ] = '1';
		$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ]  = array( 'Two_Factor_Backup_Codes' );

		// The pending codes must be saved before the core handler checks if the provider is available.
		foreach ( array( 'personal_options_update', 'edit_user_profile_update' ) as $hook ) {
			$this->assertLessThan(
				has_action( $hook, array( 'Two_Factor_Core', 'user_two_factor_options_update' ) ),
				has_action( $hook, array( $this->provider, 'save_pending_codes' ) )
			);
		}

		$this->provider->save_pending_codes( $user->ID );
		Two_Factor_Core::user_two_factor_options_update( $user->ID );

		$this->assertContains( 'Two_Factor_Backup_Codes', Two_Factor_Core::get_enabled_providers_for_user( $user->ID ) );
		$this->assertSame( Two_Factor_Backup_Codes::NUMBER_OF_CODES, Two_Factor_Backup_Codes::codes_remaining_for_user( $user ) );
	}

	/**
	 * Fill the nonce of the two-factor options on the profile form.
	 */
	private function set_up_profile_form_request() {
		$nonce = wp_create_nonce( 'user_two_factor_options' );

		$_POST['_nonce_user_two_factor_options']    = $nonce;
		$_REQUEST['_nonce_user_two_factor_options'] = $nonce;
	}

	/**
	 * Clean up the profile form request.
	 */
	public function tear_down() {
		unset(
			$_POST['_nonce_user_two_factor_options'],
			$_REQUEST['_nonce_user_two_factor_options'],
			$_POST['two-factor-backup-codes-save'],
			$_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ]
		);

		parent::tear_down();
	}
}
