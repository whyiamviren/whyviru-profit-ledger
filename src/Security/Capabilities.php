<?php
/**
 * Custom capabilities (D-13).
 *
 * @package Marginly
 */

namespace Marginly\Security;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	const VIEW     = 'marginly_view_reports';
	const EXPORT   = 'marginly_export_reports';
	const COSTS    = 'marginly_manage_costs';
	const EXPENSES = 'marginly_manage_expenses';
	const SETTINGS = 'marginly_manage_settings';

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
