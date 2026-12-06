<?php
/**
 * PHPUnit bootstrap file for the wp-env tests environment.
 *
 * @package Silkrix
 */

$silkrix_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $silkrix_tests_dir ) {
	$silkrix_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

// Composer autoload: Silkrix\ classes and the PHPUnit Polyfills required by the WordPress test suite.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! file_exists( "{$silkrix_tests_dir}/includes/functions.php" ) ) {
	echo "Could not find {$silkrix_tests_dir}/includes/functions.php. Is the wp-env tests environment running? (npm run env:start)" . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// Gives access to tests_add_filter().
require_once "{$silkrix_tests_dir}/includes/functions.php";

/**
 * Load the plugin before WordPress finishes booting.
 */
function silkrix_tests_load_plugin() {
	require dirname( __DIR__ ) . '/silkrix.php';

	// The activation hook does not run in tests; create the tables before the suite cleans up posts.
	\Silkrix\Installer::install();
}

tests_add_filter( 'muplugins_loaded', 'silkrix_tests_load_plugin' );

// Start up the WordPress testing environment.
require "{$silkrix_tests_dir}/includes/bootstrap.php";

// Test doubles.
require_once __DIR__ . '/includes/class-silkrix-test-http-client.php';
require_once __DIR__ . '/includes/class-silkrix-test-clock.php';
require_once __DIR__ . '/includes/class-silkrix-test-fallback-client.php';
