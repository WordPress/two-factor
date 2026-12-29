<?php
/**
 * Test role-based Two-Factor enforcement.
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Enforcement
 *
 * @package Two_Factor
 * @group enforcement
 */
class Tests_Two_Factor_Enforcement extends WP_UnitTestCase {

	/**
	 * Enforced user with no configured providers gets the Email provider injected.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_enforced_role_user_without_providers_gets_email() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$enabled = Two_Factor_Core::get_enabled_providers_for_user( $user_id );
		$this->assertSame( array( 'Two_Factor_Email' ), $enabled );

		$available = Two_Factor_Core::get_available_providers_for_user( $user_id );
		$this->assertArrayHasKey( 'Two_Factor_Email', $available );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * Users outside enforced roles are not affected.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_non_enforced_role_user_is_not_affected() {
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( array(), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * No enforcement when the option is not set.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_no_enforcement_by_default() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( array(), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * A user's own provider configuration is left untouched by enforcement.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_enforcement_does_not_override_existing_providers() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		update_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Totp' ) );

		$this->assertSame( array( 'Two_Factor_Totp' ), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
	}

	/**
	 * Enforcement fails closed (no injection) when Email is disabled site-wide.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_enforcement_skipped_when_email_disabled_site_wide() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		update_option( 'two_factor_enabled_providers', array( 'Two_Factor_Totp' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( array(), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * Enforcement matches any of the user's roles, not just the primary one.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_enforcement_matches_secondary_role() {
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_userdata( $user_id );
		$user->add_role( 'editor' );

		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
	}

	/**
	 * New users in an enforced role are asked for a code, but nothing is saved for them.
	 *
	 * So they are treated like users who existed before the role was enforced.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_new_user_in_enforced_role_has_nothing_saved() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );

		delete_option( 'two_factor_enforced_roles' );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * Enforced users who only set up recovery codes keep the Email provider.
	 *
	 * @covers ::two_factor_enforce_for_user
	 */
	public function test_enforced_user_with_only_recovery_codes_keeps_email() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Backup_Codes' );

		$this->assertSame(
			array( 'Two_Factor_Email', 'Two_Factor_Backup_Codes' ),
			Two_Factor_Core::get_enabled_providers_for_user( $user_id )
		);
		$this->assertArrayHasKey( 'Two_Factor_Email', Two_Factor_Core::get_available_providers_for_user( $user_id ) );
	}

	/**
	 * Saving the profile does not store the Email provider added by enforcement.
	 *
	 * @covers Two_Factor_Core::user_two_factor_options_update
	 */
	public function test_profile_save_does_not_store_enforced_email() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$nonce    = wp_create_nonce( 'user_two_factor_options' );
		$_POST    = array(
			'_nonce_user_two_factor_options' => $nonce,
			Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY => array( '', 'Two_Factor_Email' ),
		);
		$_REQUEST = $_POST;
		Two_Factor_Core::user_two_factor_options_update( $user_id );
		$_POST    = array();
		$_REQUEST = array();

		$this->assertSame( array(), get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * Uninstall removes the settings options.
	 *
	 * @covers Two_Factor_Core::uninstall
	 */
	public function test_uninstall_removes_options() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		update_option( 'two_factor_enabled_providers', array( 'Two_Factor_Email' ) );

		Two_Factor_Core::uninstall();

		$this->assertFalse( get_option( 'two_factor_enforced_roles' ) );
		$this->assertFalse( get_option( 'two_factor_enabled_providers' ) );
	}

	/**
	 * On multisite, enforcing the super_admin pseudo-role covers super admins without a site role.
	 *
	 * @covers ::two_factor_user_has_enforced_role
	 */
	public function test_super_admin_pseudo_role_enforced_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		update_option( 'two_factor_enforced_roles', array( 'super_admin' ) );
		$user_id = self::factory()->user->create( array( 'role' => '' ) );
		$other   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		grant_super_admin( $user_id );

		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
		$this->assertSame( array(), Two_Factor_Core::get_enabled_providers_for_user( $other ) );
	}

	/**
	 * On single site, the super_admin pseudo-role has no effect.
	 *
	 * @covers ::two_factor_user_has_enforced_role
	 */
	public function test_super_admin_pseudo_role_ignored_on_single_site() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}

		update_option( 'two_factor_enforced_roles', array( 'super_admin' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->assertSame( array(), Two_Factor_Core::get_enabled_providers_for_user( $user_id ) );
	}
}
