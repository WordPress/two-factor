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
	 * Remove the role added by a test, so it does not leak if an assertion fails.
	 */
	public function tear_down() {
		remove_role( 'two_factor_test_role' );

		parent::tear_down();
	}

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
	 * The all users pseudo-role covers roles added after it was saved, and users with no role.
	 *
	 * @covers ::two_factor_user_has_enforced_role
	 */
	public function test_all_users_covers_roles_added_later() {
		add_role( 'two_factor_test_role', 'Test Role' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.custom_role_add_role -- Test only.

		// Create the users first, so they are not enrolled at registration and only the login-time check applies.
		$new_role = self::factory()->user->create( array( 'role' => 'two_factor_test_role' ) );
		$no_role  = self::factory()->user->create( array( 'role' => '' ) );

		update_option( 'two_factor_enforced_roles', array( 'two_factor_all_users' ) );

		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $new_role ) );
		$this->assertSame( array( 'Two_Factor_Email' ), Two_Factor_Core::get_enabled_providers_for_user( $no_role ) );
	}

	/**
	 * New users in an enforced role are enrolled with Email at registration.
	 *
	 * @covers ::two_factor_force_on_user_register
	 */
	public function test_new_user_in_enforced_role_is_enrolled() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame(
			array( 'Two_Factor_Email' ),
			get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true )
		);
		$this->assertSame(
			'Two_Factor_Email',
			get_user_meta( $user_id, Two_Factor_Core::PROVIDER_USER_META_KEY, true )
		);
	}

	/**
	 * New users outside enforced roles are not enrolled.
	 *
	 * @covers ::two_factor_force_on_user_register
	 */
	public function test_new_user_outside_enforced_role_is_not_enrolled() {
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );
	}

	/**
	 * New users are not enrolled when Email is disabled site-wide.
	 *
	 * @covers ::two_factor_force_on_user_register
	 */
	public function test_new_user_not_enrolled_when_email_disabled() {
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );
		update_option( 'two_factor_enabled_providers', array( 'Two_Factor_Totp' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( '', get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true ) );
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
