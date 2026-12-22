<?php
/**
 * Custom capabilities (D-13).
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Security;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	const VIEW     = 'wvpl_view_reports';
	const EXPORT   = 'wvpl_export_reports';
	const COSTS    = 'wvpl_manage_costs';
	const EXPENSES = 'wvpl_manage_expenses';
	const SETTINGS = 'wvpl_manage_settings';

	public static function add(): void {
		$all = array( self::VIEW, self::EXPORT, self::COSTS, self::EXPENSES, self::SETTINGS );
		$map = array(
			'administrator' => $all,
			'shop_manager'  => array( self::VIEW, self::EXPORT, self::COSTS, self::EXPENSES ),
		);
		foreach ( $map as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( $caps as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

	public static function remove(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array( self::VIEW, self::EXPORT, self::COSTS, self::EXPENSES, self::SETTINGS ) as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}
