<?php
/**
 * Bootstrap the PHPUnit tests.
 *
 * @package two-factor
 */

// Composer autoloader must be loaded before phpunit will be available.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Determine the tests directory (from a WP dev checkout).
// Try the WP_TESTS_DIR environment variable first.
$_tests_dir = getenv( 'WP_TESTS_DIR' );

// See if we're installed inside an existing WP dev instance.
if ( ! $_tests_dir ) {
	$_try_tests_dir = __DIR__ . '/../../../../../tests/phpunit';
	if ( file_exists( $_try_tests_dir . '/includes/functions.php' ) ) {
		$_tests_dir = $_try_tests_dir;
	}
}

// Fallback.
if ( ! $_tests_dir ) {
	$_tests_dir = '/tmp/wordpress-tests-lib';
}

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';
require_once dirname( __DIR__ ) . '/includes/function.login-header.php';
require_once dirname( __DIR__ ) . '/includes/function.login-footer.php';
require_once __DIR__ . '/class-two-factor-redirect-exception.php';

// Activate the plugin.
tests_add_filter(
	'muplugins_loaded',
	function () {
		require_once dirname( __DIR__ ) . '/two-factor.php';

		// Record whether the first provider lookup of the request saw the site-wide setting.
		add_filter(
			'two_factor_providers',
			function ( $providers ) {
				if ( ! isset( $GLOBALS['two_factor_tests_first_lookup_filtered'] ) ) {
					$GLOBALS['two_factor_tests_first_lookup_filtered'] = false !== has_filter( 'two_factor_providers', 'two_factor_filter_enabled_providers' );
				}
				return $providers;
			},
			PHP_INT_MAX
		);
	}
);

// Start up the WP testing environment.
require_once $_tests_dir . '/includes/bootstrap.php';
