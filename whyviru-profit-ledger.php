<?php
/**
 * Plugin Name:       Whyviru Profit Ledger for WooCommerce
 * Description:       Profit analytics for WooCommerce: product costs, refunds, payment fees, shipping costs, expenses and profit reports.
 * Version:           1.0.0
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Virendra Yadav
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       whyviru-profit-ledger
 * WC requires at least: 11.3
 *
 * @package WhyviruProfitLedger
 */

defined( 'ABSPATH' ) || exit;

define( 'WVPL_VERSION', '1.0.0' );
define( 'WVPL_DB_VERSION', 1 );
define( 'WVPL_CALC_VERSION', 1 );
define( 'WVPL_FILE', __FILE__ );
define( 'WVPL_PATH', plugin_dir_path( __FILE__ ) );
define( 'WVPL_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'WhyviruProfitLedger\\' ) ) {
			return;
		}
		$file = WVPL_PATH . 'src/' . str_replace( '\\', '/', substr( $class, strlen( 'WhyviruProfitLedger\\' ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'WhyviruProfitLedger\\Database\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WhyviruProfitLedger\\Plugin', 'deactivate' ) );

// Compatibility declarations live in the main file so they also run under WP-CLI.
// NOTE: per the architecture, these will be confirmed only after the Phase 6 test matrix; declared here for local testing.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'WhyviruProfitLedger\\Plugin', 'boot' ), 20 );
