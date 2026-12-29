<?php
/**
 * Test Two Factor Passkey Provider
 *
 * @package Two_Factor
 */

/**
 * Class Tests_Two_Factor_Passkey
 */
class Tests_Two_Factor_Passkey extends WP_UnitTestCase {

	/**
	 * Passkey provider instance.
	 *
	 * @var Two_Factor_Passkey
	 */
	protected $provider;

	/**
	 * Set up test environment.
	 */
	public function set_up() {
		parent::set_up();
		$this->provider = Two_Factor_Passkey::get_instance();
	}

	/**
	 * Test get_label returns expected provider label.
	 */
	public function test_get_label() {
		$this->assertSame( 'Passkeys', $this->provider->get_label() );
	}

	/**
	 * Test is_available_for_user reflects stored passkey meta.
	 */
	public function test_is_available_for_user() {
		$user_id = $this->factory->user->create();
		$user    = get_user_by( 'id', $user_id );

		$this->assertFalse( $this->provider->is_available_for_user( $user ) );

		update_user_meta( $user_id, Two_Factor_Passkey::PASSKEYS_META_KEY, array( 'dummy_credential_id' => 'data' ) );

		$this->assertTrue( $this->provider->is_available_for_user( $user ) );
	}
}
