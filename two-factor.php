<?php
/**
 * Two Factor
 *
 * @package     Two_Factor
 * @author      WordPress.org Contributors
 * @copyright   2020 Plugin Contributors
 * @license     GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       Two Factor
 * Plugin URI:        https://wordpress.org/plugins/two-factor/
 * Description:       Enable Two-Factor Authentication using time-based one-time passwords, email, and backup verification codes.
 * Requires at least: 6.8
 * Version:           0.17.0
 * Requires PHP:      7.4
 * Author:            WordPress.org Contributors
 * Author URI:        https://github.com/wordpress/two-factor/graphs/contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://spdx.org/licenses/GPL-2.0-or-later.html
 * Text Domain:       two-factor
 * Network:           True
 */

if ( ! defined( 'TWO_FACTOR_DIR' ) ) {
	define( 'TWO_FACTOR_DIR', __DIR__ . '/' );
}

if ( ! defined( 'TWO_FACTOR_VERSION' ) ) {
	define( 'TWO_FACTOR_VERSION', '0.17.0' );
}

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Include the base class here, so that other plugins can also extend it.
 */
require_once TWO_FACTOR_DIR . 'providers/class-two-factor-provider.php';

/**
 * Include the core that handles the common bits.
 */
require_once TWO_FACTOR_DIR . 'class-two-factor-core.php';

/**
 * A compatibility layer for some of the most-used plugins out there.
 */
require_once TWO_FACTOR_DIR . 'class-two-factor-compat.php';

// Load settings UI class so the settings page can be rendered.
require_once TWO_FACTOR_DIR . 'settings/class-two-factor-settings.php';

$two_factor_compat = new Two_Factor_Compat();

Two_Factor_Core::add_hooks( $two_factor_compat );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once TWO_FACTOR_DIR . 'CLI/class-two-factor-cli-command.php';
	WP_CLI::add_command( 'two-factor', 'Two_Factor_CLI_Command' );
}

// Delete our options and user meta during uninstall.
register_uninstall_hook( __FILE__, array( Two_Factor_Core::class, 'uninstall' ) );

/**
 * Register admin menu and plugin action links.
 *
 * @since 0.16
 */
function two_factor_register_admin_hooks() {
	if ( is_admin() ) {
		add_action( 'admin_menu', 'two_factor_add_settings_page' );
	}

	// Load settings page assets when in admin.
	// Settings assets handled inline via standard markup; no extra CSS enqueued.
}

add_action( 'init', 'two_factor_register_admin_hooks' );

/*
 * Enforcement filters: restrict providers based on saved enabled-providers option.
 *
 * Added when the plugin loads, not on `init`: Two_Factor_Core::get_providers()
 * also runs on `init` and instantiates every provider it is given, and the
 * provider constructors register REST routes and other hooks. The site-wide
 * setting must already apply to that first call.
 *
 * The provider filter runs last, so that it also removes a disabled provider
 * that a plugin loaded after Two-Factor registers at the default priority.
 */
add_filter( 'two_factor_providers', 'two_factor_filter_enabled_providers', PHP_INT_MAX );
add_filter( 'two_factor_enabled_providers_for_user', 'two_factor_filter_enabled_providers_for_user', 10, 2 );

/**
 * Add the Two Factor settings page under Settings.
 *
 * @since 0.16
 */
function two_factor_add_settings_page() {
	add_options_page(
		__( 'Two-Factor Settings', 'two-factor' ),
		__( 'Two-Factor', 'two-factor' ),
		'manage_options',
		'two-factor-settings',
		'two_factor_render_settings_page'
	);
}


/**
 * Render the settings page via the settings class if available.
 *
 * @since 0.16
 */
function two_factor_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// Prefer new settings class (keeps main file small).
	if ( class_exists( 'Two_Factor_Settings' ) ) {
		Two_Factor_Settings::render_settings_page();
		return;
	}

	// Fallback: no UI available.
	echo '<div class="wrap"><h1>' . esc_html__( 'Two-Factor Settings', 'two-factor' ) . '</h1>';
	echo '<p>' . esc_html__( 'Settings not available.', 'two-factor' ) . '</p></div>';
}


/**
 * Helper: retrieve the site-enabled providers option.
 * Returns null when the option has never been saved (meaning all providers are allowed).
 * Returns an array (possibly empty) when the admin has explicitly saved a selection.
 *
 * @since 0.16
 *
 * @return array|null
 */
function two_factor_get_enabled_providers_option() {
	$enabled = get_option( Two_Factor_Core::ENABLED_PROVIDERS_OPTION_KEY, null );
	if ( null === $enabled ) {
		return null; // Never saved — allow everything.
	}
	return is_array( $enabled ) ? $enabled : array();
}


/**
 * Filter the registered providers to only those in the site-enabled list.
 * This filter receives providers in core format: classname => path.
 *
 * @since 0.16
 *
 * @param array $providers Registered providers in classname => path format.
 * @return array Filtered list of enabled providers.
 */
function two_factor_filter_enabled_providers( $providers ) {
	$site_enabled = two_factor_get_enabled_providers_option();

	// null means the option was never saved — allow all providers.
	if ( null === $site_enabled ) {
		return $providers;
	}

	// On the settings page itself, show all providers so admins can change the selection.
	// get_current_screen() is not defined yet when this runs on `init` in wp-admin.
	$current_screen = ( is_admin() && function_exists( 'get_current_screen' ) ) ? get_current_screen() : false;
	if ( $current_screen && 'settings_page_two-factor-settings' === $current_screen->base ) {
		return $providers;
	}

	foreach ( $providers as $key => $path ) {
		if ( ! in_array( $key, $site_enabled, true ) ) {
			unset( $providers[ $key ] );
		}
	}

	return $providers;
}


/**
 * Filter enabled providers for a user (classnames array) to enforce the site-enabled list.
 *
 * @since 0.16
 *
 * @param array $enabled  Enabled provider classnames for the user.
 * @param int   $user_id  ID of the user being filtered.
 * @return array Filtered list of provider classnames allowed by the site.
 */
function two_factor_filter_enabled_providers_for_user( $enabled, $user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature includes user_id, but this site-wide restriction only needs the enabled providers list.
	$site_enabled = two_factor_get_enabled_providers_option();

	// null means the option was never saved — allow all.
	if ( null === $site_enabled ) {
		return $enabled;
	}

	return array_values( array_intersect( (array) $enabled, $site_enabled ) );
}

/**
 * Whether a user belongs to a role for which Two-Factor is enforced.
 *
 * On multisite, the `super_admin` pseudo-role matches network super admins,
 * who may have no role on the current site.
 *
 * @since 0.18.0
 *
 * @param int $user_id The user ID.
 * @return bool
 */
function two_factor_user_has_enforced_role( $user_id ) {
	$enforced_roles = (array) get_option( 'two_factor_enforced_roles', array() );
	if ( empty( $enforced_roles ) ) {
		return false;
	}

	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return false;
	}

	if ( is_multisite() && in_array( 'super_admin', $enforced_roles, true ) && is_super_admin( $user_id ) ) {
		return true;
	}

	return ! empty( array_intersect( (array) $user->roles, $enforced_roles ) );
}

/**
 * Whether Two-Factor is enforced for a user via their role.
 *
 * @since 0.18.0
 *
 * @param int $user_id The user ID.
 * @return bool
 */
function two_factor_is_user_enforced( $user_id ) {
	if ( ! two_factor_user_has_enforced_role( $user_id ) ) {
		return false;
	}

	$site_enabled = two_factor_get_enabled_providers_option();
	return null === $site_enabled || in_array( 'Two_Factor_Email', $site_enabled, true );
}

/**
 * Enforce Two-Factor for users in roles that require it.
 *
 * Runs after the site-enabled filter (priority 20). If a user belongs to an
 * enforced role but has no providers configured, the Email provider is injected
 * so they are prompted to authenticate on their next login.
 *
 * Enforcement only activates when the Email provider is site-enabled. Other
 * providers (e.g. TOTP) require per-user setup before they can authenticate,
 * so injecting them without prior configuration would silently fail open.
 *
 * @since 0.18.0
 *
 * @param array $enabled  Currently enabled provider classnames for the user.
 * @param int   $user_id  The user ID.
 * @return array
 */
function two_factor_enforce_for_user( $enabled, $user_id ) {
	// User already has at least one provider — nothing to enforce.
	if ( ! empty( $enabled ) ) {
		return $enabled;
	}

	if ( ! two_factor_user_has_enforced_role( $user_id ) ) {
		return $enabled;
	}

	// Only enforce via Email. Other providers require prior user setup and
	// cannot be injected without risking a silent fail-open.
	$site_enabled = two_factor_get_enabled_providers_option();
	if ( null !== $site_enabled && ! in_array( 'Two_Factor_Email', $site_enabled, true ) ) {
		// Email is disabled site-wide — cannot enforce safely. The settings
		// page will display a warning to the administrator.
		return $enabled;
	}

	return array( 'Two_Factor_Email' );
}
add_filter( 'two_factor_enabled_providers_for_user', 'two_factor_enforce_for_user', 20, 2 );

/**
 * Auto-configure email verification for new users in enforced roles.
 *
 * Fires immediately after a new user account is created so that enforced
 * users are required to verify via email on their very first login.
 *
 * @since 0.18.0
 *
 * @param int $user_id The newly registered user ID.
 * @return void
 */
function two_factor_force_on_user_register( $user_id ) {
	if ( ! two_factor_user_has_enforced_role( $user_id ) ) {
		return;
	}

	$user = get_userdata( $user_id );

	// Do not overwrite a configuration that already exists.
	$existing = get_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true );
	if ( ! empty( $existing ) ) {
		return;
	}

	// Only enrol via Email — same constraint as the runtime enforcement filter.
	$site_enabled = two_factor_get_enabled_providers_option();
	if ( null !== $site_enabled && ! in_array( 'Two_Factor_Email', $site_enabled, true ) ) {
		// Email is disabled site-wide; skip auto-enrolment.
		return;
	}

	// Ensure the Email provider is actually registered/supported for this user.
	$supported_providers = Two_Factor_Core::get_supported_providers_for_user( $user );
	if ( empty( $supported_providers ) || ! isset( $supported_providers['Two_Factor_Email'] ) ) {
		// Email provider is not supported for this user; skip auto-enrolment.
		return;
	}
	update_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Email' ) );
	update_user_meta( $user_id, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Email' );
}
add_action( 'user_register', 'two_factor_force_on_user_register', 10, 1 );

/**
 * Check if a user action is valid.
 *
 * @since 0.18.0
 *
 * @param integer $user_id User ID.
 * @param string  $action User action ID.
 *
 * @return boolean
 */
function two_factor_is_valid_user_action( $user_id, $action ) {
	$request_nonce = isset( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] ) && is_scalar( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] )
		? sanitize_text_field( wp_unslash( $_REQUEST[ Two_Factor_Core::USER_SETTINGS_ACTION_NONCE_QUERY_ARG ] ) )
		: '';

	if ( ! $user_id || ! $action || ! $request_nonce ) {
		return false;
	}

	return wp_verify_nonce(
		$request_nonce,
		sprintf( '%d-%s', $user_id, $action )
	);
}
