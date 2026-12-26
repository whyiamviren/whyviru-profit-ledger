<?php
/**
 * Tables, activation and migrations (docs/DATABASE.md).
 *
 * @package Marginly
 */

namespace Marginly\Database;

use Marginly\Security\Capabilities;
use Marginly\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'marginly_' . $name;
	}

	public static function activate(): void {
		self::create_tables();
		self::seed_categories();
		Capabilities::add();
		if ( false === get_option( 'marginly_settings', false ) ) {
			add_option( 'marginly_settings', Settings::defaults(), '', false );
		}
		update_option( 'marginly_db_version', MARGINLY_DB_VERSION, false );
		update_option( 'marginly_needs_import', 1, false );
	}

	public static function maybe_upgrade(): void {
		if ( (int) get_option( 'marginly_db_version', 0 ) >= MARGINLY_DB_VERSION ) {
			return;
		}
		if ( ! add_option( 'marginly_migration_lock', time(), '', false ) ) {
			if ( time() - (int) get_option( 'marginly_migration_lock' ) < 600 ) {
				return;
			}
		}
		self::activate();
		delete_option( 'marginly_migration_lock' );
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = array(
			'order_snapshots'      => self::table( 'order_snapshots' ),
			'order_item_snapshots' => self::table( 'order_item_snapshots' ),
			'refund_snapshots'     => self::table( 'refund_snapshots' ),
			'cost_history'         => self::table( 'cost_history' ),
			'expenses'             => self::table( 'expenses' ),
			'expense_categories'   => self::table( 'expense_categories' ),
			'audit_log'            => self::table( 'audit_log' ),
		);

		$sql = array();

		$sql[] = "CREATE TABLE {$t['order_snapshots']} (
  order_id BIGINT UNSIGNED NOT NULL,
  order_number VARCHAR(64) NOT NULL DEFAULT '',
  currency CHAR(3) NOT NULL,
  status VARCHAR(32) NOT NULL,
  is_eligible TINYINT(1) NOT NULL DEFAULT 0,
  created_via VARCHAR(32) NOT NULL DEFAULT '',
  payment_method VARCHAR(100) NOT NULL DEFAULT '',
  payment_method_title VARCHAR(191) NOT NULL DEFAULT '',
  date_created_gmt DATETIME NOT NULL,
  date_paid_gmt DATETIME NULL,
  report_date_gmt DATETIME NOT NULL,
  report_date_local DATE NOT NULL,
  gross_product_sales DECIMAL(20,6) NOT NULL DEFAULT 0,
  discounts DECIMAL(20,6) NOT NULL DEFAULT 0,
  product_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_income_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_collected DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  order_total DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_gross DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_reversed DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_source VARCHAR(16) NOT NULL DEFAULT 'none',
  gateway_fee_rule_json TEXT NULL,
  shipping_cost DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_cost_source VARCHAR(16) NOT NULL DEFAULT 'none',
  order_expenses DECIMAL(20,6) NOT NULL DEFAULT 0,
  cost_completeness VARCHAR(8) NOT NULL DEFAULT 'none',
  missing_cost_items SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  has_estimated TINYINT(1) NOT NULL DEFAULT 0,
  flags VARCHAR(255) NOT NULL DEFAULT '',
  calc_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  source_hash CHAR(40) NOT NULL DEFAULT '',
  synced_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (order_id),
  KEY report (is_eligible,currency,report_date_local),
  KEY completeness (is_eligible,currency,cost_completeness,report_date_local),
  KEY status (status),
  KEY payment (payment_method,report_date_local)
) $c;";

		$sql[] = "CREATE TABLE {$t['order_item_snapshots']} (
  item_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  product_name VARCHAR(255) NOT NULL DEFAULT '',
  sku VARCHAR(100) NOT NULL DEFAULT '',
  currency CHAR(3) NOT NULL,
  report_date_local DATE NOT NULL,
  is_eligible TINYINT(1) NOT NULL DEFAULT 0,
  qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  line_subtotal DECIMAL(20,6) NOT NULL DEFAULT 0,
  line_total DECIMAL(20,6) NOT NULL DEFAULT 0,
  refunded_qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  refunded_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  reversible_qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  unit_cost DECIMAL(20,6) NULL,
  cogs_total DECIMAL(20,6) NULL,
  cost_state VARCHAR(16) NOT NULL DEFAULT 'missing',
  cost_source VARCHAR(48) NOT NULL DEFAULT '',
  PRIMARY KEY  (item_id),
  KEY order_id (order_id),
  KEY product (is_eligible,currency,product_id,variation_id,report_date_local),
  KEY cost_state (cost_state,report_date_local)
) $c;";

		$sql[] = "CREATE TABLE {$t['refund_snapshots']} (
  refund_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  is_eligible TINYINT(1) NOT NULL DEFAULT 0,
  refund_date_gmt DATETIME NOT NULL,
  refund_date_local DATE NOT NULL,
  amount_gross DECIMAL(20,6) NOT NULL DEFAULT 0,
  product_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  manual_amount_net DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_reversed DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  estimated_tax_split TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (refund_id),
  KEY order_id (order_id),
  KEY period (is_eligible,currency,refund_date_local)
) $c;";

		$sql[] = "CREATE TABLE {$t['cost_history']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id BIGINT UNSIGNED NOT NULL,
  parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  cost DECIMAL(20,6) NULL,
  cost_state VARCHAR(16) NOT NULL,
  currency CHAR(3) NOT NULL,
  effective_from_gmt DATETIME NOT NULL,
  effective_to_gmt DATETIME NULL,
  source VARCHAR(32) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (product_id,effective_from_gmt),
  KEY current_cost (product_id,effective_to_gmt)
) $c;";

		$sql[] = "CREATE TABLE {$t['expenses']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(200) NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(20,6) NOT NULL,
  currency CHAR(3) NOT NULL,
  expense_date DATE NOT NULL,
  scope VARCHAR(8) NOT NULL DEFAULT 'business',
  order_id BIGINT UNSIGNED NULL,
  description TEXT NULL,
  source VARCHAR(32) NOT NULL DEFAULT 'manual',
  confirmed_not_order_level TINYINT(1) NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at_gmt DATETIME NOT NULL,
  updated_at_gmt DATETIME NOT NULL,
  deleted_at_gmt DATETIME NULL,
  PRIMARY KEY  (id),
  KEY period (currency,deleted_at_gmt,expense_date),
  KEY category (category_id,expense_date),
  KEY order_id (order_id)
) $c;";

		$sql[] = "CREATE TABLE {$t['expense_categories']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug VARCHAR(64) NOT NULL,
  name VARCHAR(100) NOT NULL,
  type VARCHAR(12) NOT NULL DEFAULT 'operational',
  overlaps_order_level TINYINT(1) NOT NULL DEFAULT 0,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug)
) $c;";

		$sql[] = "CREATE TABLE {$t['audit_log']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event VARCHAR(32) NOT NULL,
  object_type VARCHAR(32) NOT NULL,
  object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  before_json TEXT NULL,
  after_json TEXT NULL,
  user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY object (object_type,object_id),
  KEY event (event,created_at_gmt)
) $c;";

		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
	}

	private static function seed_categories(): void {
		global $wpdb;
		$table = self::table( 'expense_categories' );
		$cats  = array(
			array( 'advertising', __( 'Advertising', 'marginly-profit-analytics' ), 'variable', 0 ),
			array( 'shipping', __( 'Shipping', 'marginly-profit-analytics' ), 'variable', 1 ),
			array( 'packaging', __( 'Packaging', 'marginly-profit-analytics' ), 'variable', 0 ),
			array( 'payment-gateway', __( 'Payment gateway', 'marginly-profit-analytics' ), 'variable', 1 ),
			array( 'salaries', __( 'Salaries', 'marginly-profit-analytics' ), 'operational', 0 ),
			array( 'hosting', __( 'Hosting', 'marginly-profit-analytics' ), 'operational', 0 ),
			array( 'rent', __( 'Rent', 'marginly-profit-analytics' ), 'operational', 0 ),
			array( 'software', __( 'Software subscriptions', 'marginly-profit-analytics' ), 'operational', 0 ),
			array( 'utilities', __( 'Utilities', 'marginly-profit-analytics' ), 'operational', 0 ),
			array( 'misc', __( 'Miscellaneous', 'marginly-profit-analytics' ), 'operational', 0 ),
		);
		foreach ( $cats as $i => $cat ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (slug, name, type, overlaps_order_level, is_default, sort_order) VALUES (%s, %s, %s, %d, 1, %d)',
					$table,
					$cat[0],
					$cat[1],
					$cat[2],
					$cat[3],
					$i
				)
			);
		}
	}
}
