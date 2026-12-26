<?php
/**
 * Plugin Name:       Marginly – Profit Analytics for WooCommerce
 * Description:       Profit analytics for WooCommerce: product costs, refunds, payment fees, shipping costs, expenses and profit reports.
 * Version:           1.0.0
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Virendra Yadav
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       marginly-profit-analytics
 * WC requires at least: 11.3
 *
 * @package Marginly
 */

defined( 'ABSPATH' ) || exit;

define( 'MARGINLY_VERSION', '1.0.0' );
define( 'MARGINLY_DB_VERSION', 1 );
define( 'MARGINLY_CALC_VERSION', 1 );
define( 'MARGINLY_FILE', __FILE__ );
define( 'MARGINLY_PATH', plugin_dir_path( __FILE__ ) );
define( 'MARGINLY_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'Marginly\\' ) ) {
			return;
		}
		$file = MARGINLY_PATH . 'src/' . str_replace( '\\', '/', substr( $class, strlen( 'Marginly\\' ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Marginly\\Database\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Marginly\\Plugin', 'deactivate' ) );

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

add_action( 'plugins_loaded', array( 'Marginly\\Plugin', 'boot' ), 20 );
