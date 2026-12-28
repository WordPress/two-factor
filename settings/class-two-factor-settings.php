<?php
/**
 * Admin settings UI for the Two-Factor plugin.
 * Provides a site-wide settings screen for disabling individual Two-Factor providers.
 *
 * @since 0.16
 *
 * @package Two_Factor
 */

/**
 * Settings screen renderer for Two-Factor.
 *
 * @since 0.16
 */
class Two_Factor_Settings {

	/**
	 * Render the settings page.
	 * Also handles saving of settings when the form is submitted.
	 *
	 * @since 0.16
	 *
	 * @return void
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Handle save.
		if ( isset( $_POST['two_factor_settings_submit'] ) ) {
			check_admin_referer( 'two_factor_save_settings', 'two_factor_settings_nonce' );

			$posted = isset( $_POST['two_factor_enabled_providers'] ) && is_array( $_POST['two_factor_enabled_providers'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['two_factor_enabled_providers'] ) )
				: array();

			// Remove empty values.
			$enabled = array_values(
				array_filter(
					$posted,
					static function ( $value ) {
						return '' !== $value;
					}
				)
			);

			update_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, array_values( array_unique( $enabled ) ) );

			// Keep only existing roles. Sanitizing would change slugs such as "Shop Manager".
			$all_roles      = self::get_enforceable_roles();
			$enforced_roles = array_filter(
				isset( $_POST['two_factor_enforced_roles'] ) ? (array) wp_unslash( $_POST['two_factor_enforced_roles'] ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only existing roles are kept.
				static function ( $role ) use ( $all_roles ) {
					return is_string( $role ) && isset( $all_roles[ $role ] );
				}
			);
			update_option( 'two_factor_enforced_roles', array_values( array_unique( $enforced_roles ) ) );

			echo '<div class="updated"><p>' . esc_html__( 'Settings saved.', 'two-factor' ) . '</p></div>';
		}

		// Show a warning when enforcement is active but the Email provider is disabled,
		// because enforcement relies on Email being available for users not yet enrolled.
		$enforced_roles = (array) get_option( 'two_factor_enforced_roles', array() );
		if ( ! empty( $enforced_roles ) ) {
			$site_enabled = function_exists( 'two_factor_get_enabled_providers_option' )
				? two_factor_get_enabled_providers_option()
				: null;
			if ( null !== $site_enabled && ! in_array( 'Two_Factor_Email', $site_enabled, true ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Two-Factor enforcement is active, but the Email provider is disabled. Users in enforced roles who have not yet set up 2FA will not be challenged on login. Enable the Email provider to ensure enforcement works.', 'two-factor' ) . '</p></div>';
			}
		}

		// Build provider list for display using public core API.
		$provider_instances = Two_Factor_Core::get_providers();
		if ( ! is_array( $provider_instances ) ) {
			$provider_instances = array();
		}

		// Default to all providers enabled when the option has never been saved.
		$all_provider_keys = array_keys( $provider_instances );
		$saved_enabled     = get_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, $all_provider_keys );

		echo '<div class="wrap two-factor-settings">';
		echo '<h1>' . esc_html__( 'Two-Factor Settings', 'two-factor' ) . '</h1>';
		echo '<h2>' . esc_html__( 'Enabled Providers', 'two-factor' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Choose which Two-Factor providers are available on this site. All providers are enabled by default.', 'two-factor' ) . '</p>';
		echo '<form method="post" action="">';
		wp_nonce_field( 'two_factor_save_settings', 'two_factor_settings_nonce' );

		echo '<fieldset class="two-factor-providers"><legend class="screen-reader-text">' . esc_html__( 'Providers', 'two-factor' ) . '</legend>';
		echo '<table class="form-table"><tbody>';

		if ( empty( $provider_instances ) ) {
			echo '<tr><td>' . esc_html__( 'No providers found.', 'two-factor' ) . '</td></tr>';
		} else {
			// Render a compact stacked list of provider checkboxes below the title/description.
			echo '<tr>';
			echo '<td>';
			foreach ( $provider_instances as $provider_key => $instance ) {
				$label = method_exists( $instance, 'get_label' ) ? $instance->get_label() : $provider_key;

				echo '<p class="provider-item"><label for="provider_' . esc_attr( $provider_key ) . '">';
				echo '<input type="checkbox" name="two_factor_enabled_providers[]" id="provider_' . esc_attr( $provider_key ) . '" value="' . esc_attr( $provider_key ) . '" ' . checked( in_array( $provider_key, (array) $saved_enabled, true ), true, false ) . '> ';
				echo esc_html( $label );
				echo '</label></p>';
			}

			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		echo '</fieldset>';

		// --- Enforcement section ---
		$saved_enforced_roles = (array) get_option( 'two_factor_enforced_roles', array() );
		$all_roles            = self::get_enforceable_roles();

		echo '<h2>' . esc_html__( 'Two-Factor Enforcement', 'two-factor' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Require Two-Factor authentication for specific user roles. Users in enforced roles who have not yet set up 2FA will be challenged via the Email provider on login. This requires the Email provider to be enabled above. Make sure your site can send email. Otherwise these users, including administrators, won\'t be able to log in.', 'two-factor' ) . '</p>';

		echo '<fieldset class="two-factor-enforcement"><legend class="screen-reader-text">' . esc_html__( 'Enforced Roles', 'two-factor' ) . '</legend>';
		echo '<table class="form-table"><tbody>';

		echo '<tr><td>';
		foreach ( $all_roles as $role_slug => $role_name ) {
			$role_slug = (string) $role_slug;
			echo '<p class="provider-item"><label for="role_' . esc_attr( $role_slug ) . '">';
			echo '<input type="checkbox" name="two_factor_enforced_roles[]" id="role_' . esc_attr( $role_slug ) . '" value="' . esc_attr( $role_slug ) . '" ' . checked( in_array( $role_slug, $saved_enforced_roles, true ), true, false ) . ' /> ';
			echo esc_html( in_array( $role_slug, array( 'two_factor_all_users', 'super_admin' ), true ) ? $role_name : translate_user_role( $role_name ) );
			echo '</label></p>';
		}
		echo '</td></tr>';

		echo '</tbody></table>';
		echo '</fieldset>';

		submit_button( __( 'Save Settings', 'two-factor' ), 'primary', 'two_factor_settings_submit' );
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Get the roles Two-Factor can be enforced for.
	 *
	 * @since 0.18.0
	 *
	 * @return string[] Role names keyed by role slug.
	 */
	private static function get_enforceable_roles() {
		// Pseudo-role: covers every user, including roles added later.
		$roles = array( 'two_factor_all_users' => __( 'All users, including roles added later', 'two-factor' ) ) + wp_roles()->get_names();

		if ( is_multisite() ) {
			// Pseudo-role: network super admins often have no role on the site.
			$roles['super_admin'] = __( 'Super Admin (network)', 'two-factor' );
		}

		return $roles;
	}
}
