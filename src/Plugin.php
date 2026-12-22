<?php
/**
 * Bootstrap and service wiring.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger;

use WhyviruProfitLedger\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_wc_notice' ) );
			return;
		}

		Schema::maybe_upgrade();

		Orders\SyncListener::register();
		Costs\ProductFields::register();
		Jobs\Jobs::register();
		Security\RestGuard::register();

		// First activation (or re-activation): analyse existing orders in the background.
		if ( get_option( 'wvpl_needs_import' ) && did_action( 'init' ) === 0 ) {
			add_action(
				'init',
				static function () {
					delete_option( 'wvpl_needs_import' );
					Jobs\Jobs::start( false );
				},
				20
			);
		}

		if ( is_admin() ) {
			Admin\Admin::register();
			Admin\OrderMetaBox::register();
		}
	}

	public static function missing_wc_notice(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Whyviru Profit Ledger requires WooCommerce to be installed and active.', 'whyviru-profit-ledger' ) . '</p></div>';
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wvpl_reconcile', array(), 'wvpl' );
		}
	}
}
