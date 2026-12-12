<?php
/**
 * PHPUnit bootstrap. Run: /root/plugin-tests/run.sh <path-to-this-plugin>
 * (shares the test database with the other beltoft plugins' suites: do not run two at once).
 *
 * @package SimpleGoogleLogin
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'WC_USE_TRANSACTIONS', false );
define( 'SGL_CLIENT_ID', 'test-client.apps.googleusercontent.com' );
define( 'SGL_CLIENT_SECRET', 'test-secret' );

$sgl_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/tmp/wordpress-tests-lib';
$sgl_site      = getenv( 'SITE_PLUGINS' );

require_once $sgl_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sgl_site ) {
		if ( $sgl_site && file_exists( $sgl_site . '/woocommerce/woocommerce.php' ) ) {
			require $sgl_site . '/woocommerce/woocommerce.php';
		}

		require dirname( __DIR__ ) . '/simple-google-login.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			WC_Install::create_roles();
			wp_roles()->for_site();
		}
	}
);

require $sgl_tests_dir . '/includes/bootstrap.php';
