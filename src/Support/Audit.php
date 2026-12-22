<?php
/**
 * Audit log writer (no customer personal data).
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Support;

use WhyviruProfitLedger\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Audit {

	public static function log( string $event, string $object_type, int $object_id, $before = null, $after = null ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			Schema::table( 'audit_log' ),
			array(
				'event'          => substr( $event, 0, 32 ),
				'object_type'    => substr( $object_type, 0, 32 ),
				'object_id'      => $object_id,
				'before_json'    => null === $before ? null : wp_json_encode( $before ),
				'after_json'     => null === $after ? null : wp_json_encode( $after ),
				'user_id'        => get_current_user_id(),
				'created_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
}
