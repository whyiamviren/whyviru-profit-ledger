<?php
/**
 * Local test-site builder for Marginly (XAMPP). LOCALHOST ONLY. Delete after use.
 *
 * Open http://localhost/wordpress-test/marginly-setup.php and it runs every step in order:
 * download WordPress, create DB, install WP, install WooCommerce, configure store,
 * activate Marginly, 100 products (+ costs and cost history), customers, coupons,
 * ~240 orders over 120 days, refunds, expenses, then analyses everything.
 */

// ---------------------------------------------------------------- Guard.
$marginly_remote = $_SERVER['REMOTE_ADDR'] ?? '';
if ( ! in_array( $marginly_remote, array( '127.0.0.1', '::1' ), true ) ) {
	http_response_code( 403 );
	exit( 'Local only.' );
}
@set_time_limit( 600 );
@ini_set( 'memory_limit', '512M' );

const MARGINLY_DB_NAME  = 'wordpress_test';
const MARGINLY_DB_USER  = 'root';
const MARGINLY_DB_PASS  = '';
const MARGINLY_DB_HOST  = '127.0.0.1';
const MARGINLY_SITE_URL = 'http://localhost/wordpress-test';
const MARGINLY_ORDERS   = 240;
const MARGINLY_BATCH    = 40;

$step = isset( $_GET['step'] ) ? preg_replace( '/[^a-z_]/', '', $_GET['step'] ) : '';
$b    = isset( $_GET['b'] ) ? (int) $_GET['b'] : 0;

if ( '' === $step ) {
	marginly_runner_page();
	exit;
}

header( 'Content-Type: application/json' );
try {
	$fn = 'marginly_step_' . $step;
	if ( ! function_exists( $fn ) ) {
		throw new RuntimeException( 'Unknown step' );
	}
	$msg = $fn( $b );
	echo json_encode( array( 'ok' => true, 'msg' => $msg ) );
} catch ( Throwable $e ) {
	http_response_code( 500 );
	echo json_encode( array( 'ok' => false, 'msg' => $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ) );
}
exit;

// ---------------------------------------------------------------- Helpers.

function marginly_load_wp(): void {
	if ( ! defined( 'ABSPATH' ) ) {
		require __DIR__ . '/wp-load.php';
	}
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	add_filter( 'pre_wp_mail', '__return_false' ); // No emails from seeding.
	wp_set_current_user( 1 );
}

function marginly_rand_ts( int $days_back_max, int $days_back_min = 0 ): int {
	$now = time();
	return mt_rand( $now - $days_back_max * DAY_IN_SECONDS, $now - $days_back_min * DAY_IN_SECONDS - 3600 );
}

// ---------------------------------------------------------------- Steps.

function marginly_rrmdir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ) {
		$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
	}
	@rmdir( $dir );
}

function marginly_curl_to_file( string $url, string $file ): void {
	$fh = fopen( $file, 'w' );
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array( CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300, CURLOPT_FAILONERROR => true ) );
	$ok  = curl_exec( $ch );
	$err = curl_error( $ch );
	curl_close( $ch );
	fclose( $fh );
	if ( ! $ok ) {
		throw new RuntimeException( 'Download failed (' . $url . '): ' . $err );
	}
}

function marginly_step_download_wp(): string {
	if ( file_exists( __DIR__ . '/wp-load.php' ) ) {
		return 'WordPress files already present.';
	}
	marginly_rrmdir( __DIR__ . '/_wpx' );
	@unlink( __DIR__ . '/_wordpress.tar.gz' );
	$zip = __DIR__ . '/_wordpress.zip';
	marginly_curl_to_file( 'https://wordpress.org/latest.zip', $zip );
	// PHP's zip extension is not enabled in this XAMPP, so use PclZip (pure PHP, the fallback WordPress itself uses).
	$pcl = __DIR__ . '/_class-pclzip.php';
	marginly_curl_to_file( 'https://raw.githubusercontent.com/WordPress/WordPress/master/wp-admin/includes/class-pclzip.php', $pcl );
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' ); // PclZip file checks ABSPATH-less access only loosely; harmless here.
	}
	require_once $pcl;
	$archive = new PclZip( $zip );
	$res     = $archive->extract( PCLZIP_OPT_PATH, __DIR__ . '/_wpx', PCLZIP_OPT_REPLACE_NEWER );
	if ( 0 === $res ) {
		throw new RuntimeException( 'Unzip failed: ' . $archive->errorInfo( true ) );
	}
	$src = __DIR__ . '/_wpx/wordpress';
	foreach ( scandir( $src ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			rename( $src . '/' . $entry, __DIR__ . '/' . $entry );
		}
	}
	marginly_rrmdir( __DIR__ . '/_wpx' );
	@unlink( $zip );
	@unlink( $pcl );
	include __DIR__ . '/wp-includes/version.php';
	return 'WordPress ' . $wp_version . ' downloaded and extracted (' . count( $res ) . ' files).';
}

function marginly_step_config(): string {
	mysqli_report( MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR );
	$m = new mysqli( MARGINLY_DB_HOST, MARGINLY_DB_USER, MARGINLY_DB_PASS );
	$m->query( 'CREATE DATABASE IF NOT EXISTS `' . MARGINLY_DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
	$m->close();
	if ( file_exists( __DIR__ . '/wp-config.php' ) ) {
		return 'Database ready; wp-config.php already exists.';
	}
	$salts = '';
	foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) {
		$salts .= "define( '{$k}', '" . bin2hex( random_bytes( 32 ) ) . "' );\n";
	}
	$cfg = "<?php\n// Local test site generated by marginly-setup.php\n"
		. "define( 'DB_NAME', '" . MARGINLY_DB_NAME . "' );\ndefine( 'DB_USER', '" . MARGINLY_DB_USER . "' );\ndefine( 'DB_PASSWORD', '" . MARGINLY_DB_PASS . "' );\ndefine( 'DB_HOST', '" . MARGINLY_DB_HOST . "' );\n"
		. "define( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\n{$salts}"
		. "\$table_prefix = 'wp_';\n"
		. "define( 'WP_DEBUG', true );\ndefine( 'WP_DEBUG_LOG', true );\ndefine( 'WP_DEBUG_DISPLAY', false );\n"
		. "define( 'FS_METHOD', 'direct' );\ndefine( 'WP_ENVIRONMENT_TYPE', 'local' );\n"
		. "if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
	file_put_contents( __DIR__ . '/wp-config.php', $cfg );
	return 'Database `' . MARGINLY_DB_NAME . '` created and wp-config.php written.';
}

function marginly_step_install(): string {
	define( 'WP_INSTALLING', true );
	require __DIR__ . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( is_blog_installed() ) {
		return 'WordPress already installed.';
	}
	$pass = wp_generate_password( 20, true, false );
	wp_install( 'Marginly Test Store', 'admin', 'admin@example.test', false, '', wp_slash( $pass ) );
	update_option( 'siteurl', MARGINLY_SITE_URL );
	update_option( 'home', MARGINLY_SITE_URL );
	update_option( 'timezone_string', 'Asia/Kolkata' );
	update_option( 'date_format', 'd M Y' );
	file_put_contents( __DIR__ . '/marginly-test-credentials.php', "<?php exit; ?>\nLocal test site admin\nURL: " . MARGINLY_SITE_URL . "/wp-admin/\nUsername: admin\nPassword: {$pass}\n" );
	return 'WordPress installed. Admin credentials saved to marginly-test-credentials.php in the site folder.';
}

function marginly_step_woocommerce(): string {
	marginly_load_wp();
	if ( ! file_exists( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' ) ) {
		WP_Filesystem();
		$tmp = download_url( 'https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip', 600 );
		if ( is_wp_error( $tmp ) ) {
			throw new RuntimeException( 'WooCommerce download failed: ' . $tmp->get_error_message() );
		}
		$res = unzip_file( $tmp, WP_PLUGIN_DIR );
		@unlink( $tmp );
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'Unzip failed: ' . $res->get_error_message() );
		}
	}
	$r = activate_plugin( 'woocommerce/woocommerce.php' );
	if ( is_wp_error( $r ) ) {
		throw new RuntimeException( $r->get_error_message() );
	}
	$data = get_plugin_data( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php', false, false );
	return 'WooCommerce ' . $data['Version'] . ' installed and activated.';
}

function marginly_step_configure(): string {
	marginly_load_wp();
	if ( class_exists( 'WC_Install' ) ) {
		WC_Install::install();
	}
	$opts = array(
		'woocommerce_currency'               => 'INR',
		'woocommerce_currency_pos'           => 'left',
		'woocommerce_price_num_decimals'     => '2',
		'woocommerce_default_country'        => 'IN:UP',
		'woocommerce_store_address'          => '12 Hazratganj',
		'woocommerce_store_city'             => 'Lucknow',
		'woocommerce_store_postcode'         => '226001',
		'woocommerce_calc_taxes'             => 'yes',
		'woocommerce_prices_include_tax'     => 'no',
		'woocommerce_tax_based_on'           => 'billing',
		'woocommerce_manage_stock'           => 'yes',
		'woocommerce_coming_soon'            => 'no',
		'woocommerce_store_pages_only'       => 'no',
		'woocommerce_allow_tracking'         => 'no',
		'woocommerce_task_list_hidden'       => 'yes',
		'woocommerce_show_marketplace_suggestions' => 'no',
		'woocommerce_onboarding_profile'     => array( 'skipped' => true, 'completed' => true ),
	);
	foreach ( $opts as $k => $v ) {
		update_option( $k, $v );
	}
	update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery' ) );
	update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Direct bank transfer' ) );

	global $wpdb;
	if ( ! $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ) ) {
		WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'IN', 'tax_rate' => '18.0000', 'tax_rate_name' => 'GST', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => '' ) );
	}
	$zones = WC_Shipping_Zones::get_zones();
	if ( ! $zones ) {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'India' );
		$zone->add_location( 'IN', 'country' );
		$zone->save();
		$iid = $zone->add_shipping_method( 'flat_rate' );
		update_option( 'woocommerce_flat_rate_' . $iid . '_settings', array( 'title' => 'Flat rate', 'tax_status' => 'taxable', 'cost' => '80' ) );
		$fid = $zone->add_shipping_method( 'free_shipping' );
		update_option( 'woocommerce_free_shipping_' . $fid . '_settings', array( 'title' => 'Free shipping', 'requires' => 'min_amount', 'min_amount' => '2000' ) );
	}

	// Activate Marginly.
	$r = activate_plugin( 'marginly-profit-analytics/marginly-profit-analytics.php' );
	if ( is_wp_error( $r ) ) {
		throw new RuntimeException( 'Marginly activation: ' . $r->get_error_message() );
	}
	$s                        = get_option( 'marginly_settings', array() );
	$s['gateway_fee_rules']   = array(
		'razorpay' => array( 'fixed' => '0', 'rate' => '2', 'base' => 'incl', 'refund' => 'none' ),
		'cod'      => array( 'fixed' => '30', 'rate' => '0', 'base' => 'incl', 'refund' => 'none' ),
	);
	$s['shipping_cost_rules'] = array(
		'flat_rate'     => array( 'fixed' => '60', 'per_item' => '5' ),
		'free_shipping' => array( 'fixed' => '70', 'per_item' => '5' ),
	);
	update_option( 'marginly_settings', $s, false );
	flush_rewrite_rules();
	return 'Store configured (INR, Asia/Kolkata, 18% GST, flat-rate & free shipping, COD + bank transfer); Marginly activated with fee rules (Razorpay 2%, COD ₹30) and shipping cost rules.';
}

function marginly_catalog(): array {
	return array(
		'Electronics'    => array( array( 'Wireless Earbuds', 1499 ), array( 'Bluetooth Speaker', 2299 ), array( 'Power Bank 10000mAh', 1199 ), array( 'USB-C Cable 1m', 249 ), array( 'Smart Watch Lite', 3499 ), array( 'Phone Stand', 299 ), array( 'Laptop Sleeve', 899 ), array( 'Webcam HD', 2499 ), array( 'Wireless Mouse', 699 ), array( 'Mechanical Keyboard', 3999 ), array( 'LED Desk Lamp', 1299 ), array( 'Car Charger Dual', 449 ), array( 'Screen Protector', 199 ), array( 'Earphone Case', 149 ), array( 'HDMI Cable 2m', 399 ), array( 'Portable SSD 500GB', 4999 ) ),
		'Apparel'        => array( array( 'Cotton Socks Pack', 349 ), array( 'Canvas Cap', 499 ), array( 'Leather Belt', 899 ), array( 'Woollen Muffler', 799 ), array( 'Sports Wristband', 199 ), array( 'Silk Scarf', 1199 ), array( 'Denim Jacket', 2999 ), array( 'Rain Poncho', 599 ), array( 'Gym Gloves', 449 ), array( 'Sun Hat', 649 ), array( 'Kurta Cotton', 1299 ), array( 'Track Pants', 999 ), array( 'Running Shorts', 699 ), array( 'Handkerchief Set', 249 ), array( 'Winter Gloves', 549 ), array( 'Bandana Pack', 299 ) ),
		'Home & Kitchen' => array( array( 'Steel Water Bottle', 599 ), array( 'Ceramic Mug', 349 ), array( 'Spice Box', 899 ), array( 'Non-stick Tawa', 1199 ), array( 'Glass Storage Jar Set', 799 ), array( 'Cotton Bedsheet', 1499 ), array( 'Cushion Cover Set', 699 ), array( 'Wall Clock', 999 ), array( 'Scented Candle', 449 ), array( 'Chopping Board', 399 ), array( 'Pressure Cooker 3L', 1899 ), array( 'Tea Strainer', 149 ), array( 'Table Runner', 549 ), array( 'Door Mat', 299 ), array( 'Lunch Box', 499 ), array( 'Kitchen Towels Pack', 249 ) ),
		'Books'          => array( array( 'Notebook A5 Ruled', 149 ), array( 'Spiral Notebook A4', 199 ), array( 'Hindi Story Collection', 299 ), array( 'Cookbook: Indian Classics', 599 ), array( 'Kids Activity Book', 249 ), array( 'Planner 2027', 449 ), array( 'Sketchbook', 349 ), array( 'Poetry Anthology', 399 ), array( 'Atlas of India', 699 ), array( 'Math Workbook', 199 ), array( 'Gift Card Envelope', 49 ), array( 'Bookmark Set', 99 ), array( 'Calligraphy Kit', 899 ), array( 'Sticker Pack', 49 ), array( 'Journal Leather', 799 ), array( 'Diary Pocket', 129 ) ),
		'Beauty'         => array( array( 'Herbal Face Wash', 249 ), array( 'Aloe Vera Gel', 199 ), array( 'Hair Oil Coconut', 179 ), array( 'Lip Balm', 99 ), array( 'Sunscreen SPF50', 449 ), array( 'Beard Oil', 349 ), array( 'Neem Soap Pack', 199 ), array( 'Body Lotion', 299 ), array( 'Face Mask Clay', 399 ), array( 'Kajal Pencil', 149 ), array( 'Rose Water', 129 ), array( 'Hair Brush', 249 ), array( 'Perfume Mini', 699 ), array( 'Nail Kit', 349 ), array( 'Shampoo Herbal', 299 ), array( 'Foot Cream', 229 ) ),
	);
}

function marginly_step_products( int $b ): string {
	marginly_load_wp();
	mt_srand( 4200 + $b );
	$catalog  = marginly_catalog();
	$flat     = array();
	foreach ( $catalog as $cat => $list ) {
		foreach ( $list as $p ) {
			$flat[] = array( $cat, $p[0], $p[1] );
		}
	}
	// 80 simple (from catalog) + 20 variable products = 100.
	$variable_defs = array(
		array( 'Apparel', 'Classic Polo T-Shirt', 799, 'Size', array( 'S', 'M', 'L' ) ), array( 'Apparel', 'Hooded Sweatshirt', 1499, 'Size', array( 'S', 'M', 'L' ) ), array( 'Apparel', 'Chino Trousers', 1299, 'Size', array( '30', '32', '34' ) ), array( 'Apparel', 'Running Shoes', 2799, 'Size', array( '7', '8', '9' ) ), array( 'Apparel', 'Formal Shirt', 1199, 'Size', array( 'S', 'M', 'L' ) ),
		array( 'Electronics', 'Phone Case', 399, 'Color', array( 'Black', 'Blue', 'Red' ) ), array( 'Electronics', 'Smart Band Strap', 299, 'Color', array( 'Black', 'Green', 'Pink' ) ), array( 'Electronics', 'Headphones Over-ear', 2999, 'Color', array( 'Black', 'White', 'Navy' ) ), array( 'Electronics', 'Keyboard Cover', 199, 'Color', array( 'Clear', 'Black', 'Grey' ) ),
		array( 'Home & Kitchen', 'Bath Towel', 699, 'Color', array( 'White', 'Grey', 'Blue' ) ), array( 'Home & Kitchen', 'Curtain Panel', 999, 'Color', array( 'Beige', 'Green', 'Maroon' ) ), array( 'Home & Kitchen', 'Dinner Plate Set', 1599, 'Pack', array( '4', '6', '8' ) ), array( 'Home & Kitchen', 'Coffee Beans', 549, 'Weight', array( '250g', '500g', '1kg' ) ),
		array( 'Books', 'Exam Guide', 499, 'Edition', array( 'English', 'Hindi', 'Bilingual' ) ), array( 'Books', 'Coloring Book', 199, 'Age', array( '3-5', '6-8', '9-12' ) ), array( 'Books', 'Novel Box Set', 1499, 'Format', array( 'Paperback', 'Hardcover', 'Deluxe' ) ),
		array( 'Beauty', 'Moisturiser', 399, 'Size', array( '50ml', '100ml', '200ml' ) ), array( 'Beauty', 'Hair Serum', 449, 'Type', array( 'Dry', 'Normal', 'Oily' ) ), array( 'Beauty', 'Fragrance', 1299, 'Size', array( '30ml', '50ml', '100ml' ) ), array( 'Beauty', 'Face Cream', 349, 'Type', array( 'Day', 'Night', 'SPF' ) ),
	);
	$from = gmdate( 'Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS );
	$made = 0;

	$cat_ids = array();
	foreach ( array_keys( $catalog ) as $cat ) {
		$t              = term_exists( $cat, 'product_cat' ) ?: wp_insert_term( $cat, 'product_cat' );
		$cat_ids[ $cat ] = (int) ( is_array( $t ) ? $t['term_id'] : $t );
	}

	$set_cost = static function ( WC_Product $p, ?string $cost ) use ( $from ) {
		$parsed = \Marginly\Costs\CostService::parse_input( null === $cost ? '' : $cost );
		if ( null !== $parsed['cost'] ) {
			\Marginly\Costs\CostService::set( $p, $parsed, 'seed', true, $from, 'Sample data' );
		}
	};
	$cost_for = static function ( string $name, float $price, int $idx ): ?string {
		if ( in_array( $name, array( 'Sticker Pack', 'Gift Card Envelope' ), true ) ) {
			return '0'; // Explicit zero cost (promotional freebies).
		}
		if ( 0 === $idx % 11 ) {
			return null; // ~10% of products: cost not entered → reported as missing.
		}
		if ( in_array( $name, array( 'USB-C Cable 1m', 'Tea Strainer', 'Lip Balm' ), true ) ) {
			return number_format( $price * 1.08, 2, '.', '' ); // Priced below cost → loss-making.
		}
		return number_format( $price * ( mt_rand( 38, 72 ) / 100 ), 2, '.', '' );
	};

	if ( 0 === $b ) {
		foreach ( $flat as $i => $def ) {
			if ( wc_get_product_id_by_sku( 'MARGINLY-S' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) ) ) {
				continue;
			}
			$p = new WC_Product_Simple();
			$p->set_name( $def[1] );
			$p->set_sku( 'MARGINLY-S' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) );
			$p->set_regular_price( (string) $def[2] );
			$p->set_status( 'publish' );
			$p->set_category_ids( array( $cat_ids[ $def[0] ] ) );
			$p->set_manage_stock( true );
			$p->set_stock_quantity( 500 );
			$p->set_short_description( 'Sample product for profit testing.' );
			$p->save();
			$set_cost( $p, $cost_for( $def[1], (float) $def[2], $i + 1 ) );
			$made++;
		}
		return "Created {$made} simple products with costs (including missing, zero and loss-making ones).";
	}

	foreach ( $variable_defs as $i => $def ) {
		if ( wc_get_product_id_by_sku( 'MARGINLY-V' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) ) ) {
			continue;
		}
		list( $cat, $name, $price, $attr_name, $values ) = $def;
		$p    = new WC_Product_Variable();
		$attr = new WC_Product_Attribute();
		$attr->set_name( $attr_name );
		$attr->set_options( $values );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$p->set_name( $name );
		$p->set_sku( 'MARGINLY-V' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) );
		$p->set_status( 'publish' );
		$p->set_category_ids( array( $cat_ids[ $cat ] ) );
		$p->set_attributes( array( $attr ) );
		$p->save();
		foreach ( $values as $vi => $val ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $p->get_id() );
			$v->set_attributes( array( sanitize_title( $attr_name ) => $val ) );
			$vp = (int) round( $price * ( 1 + $vi * 0.15 ) );
			$v->set_regular_price( (string) $vp );
			$v->set_sku( $p->get_sku() . '-' . sanitize_title( $val ) );
			$v->set_manage_stock( true );
			$v->set_stock_quantity( 300 );
			$v->set_status( 'publish' );
			$v->save();
			// One variation of every 7th product has no cost (missing).
			$set_cost( $v, ( 0 === $i % 7 && 2 === $vi ) ? null : number_format( $vp * ( mt_rand( 40, 65 ) / 100 ), 2, '.', '' ) );
		}
		WC_Product_Variable::sync( $p->get_id() );
		$made++;
	}

	// Cost history: supplier price rise 30 days ago on 10 simple products (+12%).
	$changed = 0;
	$at      = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	foreach ( array( 1, 4, 9, 17, 20, 33, 38, 47, 52, 61 ) as $i ) {
		$pid = wc_get_product_id_by_sku( 'MARGINLY-S' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) );
		$p   = $pid ? wc_get_product( $pid ) : null;
		if ( ! $p ) {
			continue;
		}
		$cur = \Marginly\Costs\CostService::current( $p );
		if ( 'known' === $cur['state'] && count( \Marginly\Costs\CostService::history( $pid ) ) < 2 ) {
			$new = number_format( (float) $cur['cost'] * 1.12, 2, '.', '' );
			\Marginly\Costs\CostService::set( $p, \Marginly\Costs\CostService::parse_input( $new ), 'seed', true, $at, 'Supplier price increase' );
			$changed++;
		}
	}
	return "Created {$made} variable products (60 variations) and applied a supplier cost increase to {$changed} products 30 days ago.";
}

function marginly_step_customers(): string {
	marginly_load_wp();
	mt_srand( 77 );
	$people = array( array( 'Aarav', 'Sharma', 'Lucknow', 'UP', '226010' ), array( 'Priya', 'Verma', 'Kanpur', 'UP', '208001' ), array( 'Rohan', 'Gupta', 'Delhi', 'DL', '110001' ), array( 'Ananya', 'Singh', 'Varanasi', 'UP', '221001' ), array( 'Vikram', 'Yadav', 'Prayagraj', 'UP', '211001' ), array( 'Neha', 'Patel', 'Ahmedabad', 'GJ', '380001' ), array( 'Arjun', 'Reddy', 'Hyderabad', 'TS', '500001' ), array( 'Kavya', 'Nair', 'Kochi', 'KL', '682001' ), array( 'Ishaan', 'Mehta', 'Mumbai', 'MH', '400001' ), array( 'Sneha', 'Iyer', 'Chennai', 'TN', '600001' ), array( 'Aditya', 'Joshi', 'Pune', 'MH', '411001' ), array( 'Meera', 'Das', 'Kolkata', 'WB', '700001' ) );
	$made   = 0;
	foreach ( $people as $i => $p ) {
		$email = 'customer' . ( $i + 1 ) . '@example.test';
		if ( email_exists( $email ) ) {
			continue;
		}
		$id = wc_create_new_customer( $email, 'customer' . ( $i + 1 ), wp_generate_password( 16 ), array( 'first_name' => $p[0], 'last_name' => $p[1] ) );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		$c = new WC_Customer( $id );
		$c->set_billing_first_name( $p[0] );
		$c->set_billing_last_name( $p[1] );
		$c->set_billing_address_1( ( 10 + $i ) . ' MG Road' );
		$c->set_billing_city( $p[2] );
		$c->set_billing_state( $p[3] );
		$c->set_billing_postcode( $p[4] );
		$c->set_billing_country( 'IN' );
		$c->set_billing_email( $email );
		$c->set_billing_phone( '98' . str_pad( (string) mt_rand( 0, 99999999 ), 8, '0', STR_PAD_LEFT ) );
		$c->save();
		$made++;
	}
	// A shop manager to test restricted permissions (no Settings access).
	if ( ! username_exists( 'manager' ) ) {
		wp_insert_user( array( 'user_login' => 'manager', 'user_email' => 'manager@example.test', 'user_pass' => wp_generate_password( 16 ), 'role' => 'shop_manager', 'first_name' => 'Store', 'last_name' => 'Manager' ) );
	}
	// Coupons.
	foreach ( array( array( 'SAVE10', 'percent', '10', '' ), array( 'FLAT200', 'fixed_cart', '200', '1500' ), array( 'FESTIVE15', 'percent', '15', '' ) ) as $cp ) {
		if ( wc_get_coupon_id_by_code( $cp[0] ) ) {
			continue;
		}
		$c = new WC_Coupon();
		$c->set_code( $cp[0] );
		$c->set_discount_type( $cp[1] );
		$c->set_amount( $cp[2] );
		if ( $cp[3] ) {
			$c->set_minimum_amount( $cp[3] );
		}
		$c->save();
	}
	return "Created {$made} customer accounts (customer1–12@example.test), a shop-manager account and coupons SAVE10, FLAT200, FESTIVE15.";
}

function marginly_step_orders( int $b ): string {
	marginly_load_wp();
	mt_srand( 9000 + $b );
	$products = wc_get_products( array( 'limit' => -1, 'status' => 'publish', 'type' => array( 'simple', 'variable' ), 'return' => 'objects' ) );
	$pool     = array();
	foreach ( $products as $p ) {
		if ( $p->is_type( 'variable' ) ) {
			foreach ( $p->get_children() as $vid ) {
				$pool[] = $vid;
			}
		} else {
			$pool[] = $p->get_id();
			if ( (float) $p->get_price() < 600 ) {
				$pool[] = $p->get_id(); // Cheaper items sell more often.
			}
		}
	}
	$customers = get_users( array( 'role' => 'customer', 'fields' => 'ID' ) );
	$shipping  = null;
	foreach ( WC_Shipping_Zones::get_zones() as $z ) {
		$shipping = $z;
	}
	$start = $b * MARGINLY_BATCH;
	$end   = min( MARGINLY_ORDERS, $start + MARGINLY_BATCH );
	$made  = 0;
	for ( $n = $start; $n < $end; $n++ ) {
		if ( get_option( 'marginly_seed_order_' . $n ) ) {
			continue;
		}
		$created = marginly_rand_ts( 120 );
		$cust    = ( mt_rand( 1, 100 ) <= 85 && $customers ) ? (int) $customers[ array_rand( $customers ) ] : 0;
		$order   = wc_create_order( array( 'customer_id' => $cust, 'created_via' => mt_rand( 0, 1 ) ? 'checkout' : 'store-api' ) );
		if ( $cust ) {
			$c = new WC_Customer( $cust );
			$order->set_address( $c->get_billing(), 'billing' );
			$order->set_address( $c->get_billing(), 'shipping' );
		} else {
			$addr = array( 'first_name' => 'Guest', 'last_name' => 'Buyer', 'email' => 'guest' . $n . '@example.test', 'address_1' => '1 Station Road', 'city' => 'Gorakhpur', 'state' => 'UP', 'postcode' => '273001', 'country' => 'IN' );
			$order->set_address( $addr, 'billing' );
			$order->set_address( $addr, 'shipping' );
		}
		$lines = mt_rand( 1, 100 ) <= 55 ? 1 : mt_rand( 2, 4 );
		for ( $l = 0; $l < $lines; $l++ ) {
			$prod = wc_get_product( $pool[ array_rand( $pool ) ] );
			$order->add_product( $prod, mt_rand( 1, 100 ) <= 75 ? 1 : mt_rand( 2, 3 ) );
		}
		if ( mt_rand( 1, 100 ) <= 5 ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Gift wrap' );
			$fee->set_amount( '49' );
			$fee->set_total( '49' );
			$fee->set_tax_status( 'taxable' );
			$order->add_item( $fee );
		}
		$order->calculate_totals( false );
		$sub  = (float) $order->get_subtotal();
		$ship = new WC_Order_Item_Shipping();
		if ( $sub >= 2000 ) {
			$ship->set_method_title( 'Free shipping' );
			$ship->set_method_id( 'free_shipping' );
			$ship->set_total( '0' );
		} else {
			$ship->set_method_title( 'Flat rate' );
			$ship->set_method_id( 'flat_rate' );
			$ship->set_total( '80' );
		}
		$order->add_item( $ship );
		$order->calculate_totals( true );
		$roll = mt_rand( 1, 100 );
		if ( $roll <= 12 ) {
			$order->apply_coupon( 'SAVE10' );
		} elseif ( $roll <= 18 && $sub >= 1500 ) {
			$order->apply_coupon( 'FLAT200' );
		} elseif ( $roll <= 24 ) {
			$order->apply_coupon( 'FESTIVE15' );
		}
		$pm = mt_rand( 1, 100 );
		if ( $pm <= 55 ) {
			$order->set_payment_method( 'razorpay' );
			$order->set_payment_method_title( 'Razorpay' );
		} elseif ( $pm <= 85 ) {
			$order->set_payment_method( 'cod' );
			$order->set_payment_method_title( 'Cash on delivery' );
		} else {
			$order->set_payment_method( 'bacs' );
			$order->set_payment_method_title( 'Direct bank transfer' );
		}
		$st = mt_rand( 1, 100 );
		if ( $st <= 68 ) {
			$status = 'completed';
		} elseif ( $st <= 86 ) {
			$status = 'processing';
		} elseif ( $st <= 91 ) {
			$status = 'on-hold';
		} elseif ( $st <= 96 ) {
			$status = 'cancelled';
		} else {
			$status = 'pending';
		}
		// Most recent days: more processing, fewer completed (realistic).
		if ( $created > time() - 3 * DAY_IN_SECONDS && 'completed' === $status ) {
			$status = 'processing';
		}
		$order->set_date_created( $created );
		if ( in_array( $status, array( 'completed', 'processing' ), true ) ) {
			$order->set_date_paid( $created + mt_rand( 60, 3600 ) );
		}
		if ( 'completed' === $status ) {
			$order->set_date_completed( min( time() - 60, $created + mt_rand( 1, 5 ) * DAY_IN_SECONDS ) );
		}
		// ~20% of shipped orders get the actual courier invoice amount.
		if ( 'completed' === $status && mt_rand( 1, 100 ) <= 20 ) {
			$order->update_meta_data( '_marginly_shipping_cost_actual', (string) mt_rand( 55, 110 ) );
		}
		$order->set_status( $status );
		$order->save();
		update_option( 'marginly_seed_order_' . $n, $order->get_id(), false );
		$made++;
	}
	// Three USD orders (e.g. via a multi-currency checkout) to show per-currency reporting.
	if ( $end >= MARGINLY_ORDERS && ! get_option( 'marginly_seed_usd' ) ) {
		for ( $i = 0; $i < 3; $i++ ) {
			$order = wc_create_order();
			$order->set_currency( 'USD' );
			$order->set_address( array( 'first_name' => 'Overseas', 'last_name' => 'Customer', 'email' => 'usd' . $i . '@example.test', 'country' => 'US', 'state' => 'CA', 'city' => 'San Jose', 'postcode' => '95112', 'address_1' => '1 Main St' ), 'billing' );
			$prod = wc_get_product( $pool[ array_rand( $pool ) ] );
			$item = new WC_Order_Item_Product();
			$item->set_product( $prod );
			$item->set_quantity( 1 );
			$usd = number_format( (float) $prod->get_price() / 83, 2, '.', '' );
			$item->set_subtotal( $usd );
			$item->set_total( $usd );
			$order->add_item( $item );
			$order->calculate_totals( false );
			$order->set_payment_method( 'razorpay' );
			$order->set_payment_method_title( 'Razorpay' );
			$ts = marginly_rand_ts( 25 );
			$order->set_date_created( $ts );
			$order->set_date_paid( $ts + 120 );
			$order->set_status( 'completed' );
			$order->save();
		}
		update_option( 'marginly_seed_usd', 1, false );
	}
	return 'Orders ' . ( $start + 1 ) . '–' . $end . ": created {$made}.";
}

function marginly_step_refunds(): string {
	marginly_load_wp();
	if ( get_option( 'marginly_seed_refunds' ) ) {
		return 'Refunds already created.';
	}
	mt_srand( 555 );
	$ids = wc_get_orders( array( 'status' => array( 'completed' ), 'currency' => 'INR', 'limit' => -1, 'return' => 'ids', 'orderby' => 'date', 'order' => 'ASC' ) );
	shuffle( $ids );
	$plan = array_merge( array_fill( 0, 10, 'partial_restock' ), array_fill( 0, 4, 'partial_damaged' ), array_fill( 0, 4, 'full' ), array_fill( 0, 3, 'amount' ) );
	$done = array();
	foreach ( $plan as $k => $type ) {
		$order = wc_get_order( $ids[ $k ] ?? 0 );
		if ( ! $order ) {
			continue;
		}
		$lines = array();
		$amount = 0.0;
		$items = $order->get_items();
		if ( 'amount' === $type ) {
			$amount = (float) mt_rand( 100, 300 );
		} elseif ( 'full' === $type ) {
			foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $iid => $it ) {
				$taxes = $it->get_taxes();
				$lines[ $iid ] = array(
					'qty'          => $it->is_type( 'line_item' ) ? $it->get_quantity() : 0,
					'refund_total' => wc_format_decimal( $it->get_total() ),
					'refund_tax'   => array_map( 'wc_format_decimal', $taxes['total'] ?? array() ),
				);
			}
			$amount = (float) $order->get_total();
		} else {
			$iid = array_key_first( $items );
			$it  = $items[ $iid ];
			$q   = 1;
			$per = (float) $it->get_total() / max( 1, $it->get_quantity() );
			$tax = array();
			foreach ( ( $it->get_taxes()['total'] ?? array() ) as $rid => $t ) {
				$tax[ $rid ] = wc_format_decimal( (float) $t / max( 1, $it->get_quantity() ) * $q, 2 );
			}
			$lines[ $iid ] = array( 'qty' => $q, 'refund_total' => wc_format_decimal( $per * $q, 2 ), 'refund_tax' => $tax );
			$amount        = round( $per * $q + array_sum( array_map( 'floatval', $tax ) ), 2 );
		}
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => wc_format_decimal( $amount, 2 ),
				'reason'         => array( 'partial_restock' => 'Returned unopened', 'partial_damaged' => 'Damaged in transit (not resellable)', 'full' => 'Order cancelled after dispatch', 'amount' => 'Goodwill credit for late delivery' )[ $type ],
				'line_items'     => $lines,
				'refund_payment' => false,
				'restock_items'  => 'partial_restock' === $type,
			)
		);
		if ( is_wp_error( $refund ) ) {
			throw new RuntimeException( 'Refund on order ' . $order->get_id() . ': ' . $refund->get_error_message() );
		}
		$paid = $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time();
		$refund->set_date_created( min( time() - 120, $paid + mt_rand( 2, 12 ) * DAY_IN_SECONDS ) );
		$refund->save();
		$done[ $type ] = ( $done[ $type ] ?? 0 ) + 1;
	}
	update_option( 'marginly_seed_refunds', 1, false );
	return 'Refunds: ' . http_build_query( $done, '', ', ' ) . '.';
}

function marginly_step_expenses(): string {
	marginly_load_wp();
	if ( get_option( 'marginly_seed_expenses' ) ) {
		return 'Expenses already created.';
	}
	mt_srand( 321 );
	$cats = array();
	foreach ( \Marginly\Expenses\ExpenseRepository::categories() as $c ) {
		$cats[ $c['slug'] ] = (int) $c['id'];
	}
	$tz    = wp_timezone();
	$count = 0;
	for ( $m = 3; $m >= 0; $m-- ) {
		$first = ( new DateTimeImmutable( 'first day of this month', $tz ) )->modify( "-{$m} months" );
		$items = array(
			array( 'Meta ads', 'advertising', mt_rand( 11000, 17000 ), 5 ),
			array( 'Google Ads', 'advertising', mt_rand( 6000, 9500 ), 12 ),
			array( 'Staff salaries', 'salaries', 45000, 28 ),
			array( 'Warehouse rent', 'rent', 15000, 1 ),
			array( 'Hosting', 'hosting', 1800, 3 ),
			array( 'Email & accounting software', 'software', 2500, 3 ),
			array( 'Electricity & internet', 'utilities', mt_rand( 1900, 2600 ), 10 ),
			array( 'Boxes and tape (bulk)', 'packaging', mt_rand( 2500, 3500 ), 8 ),
		);
		foreach ( $items as $it ) {
			$date = $first->modify( '+' . ( $it[3] - 1 ) . ' days' );
			if ( $date > new DateTimeImmutable( 'now', $tz ) ) {
				continue;
			}
			$r = \Marginly\Expenses\ExpenseRepository::create( array( 'title' => $it[0], 'category_id' => $cats[ $it[1] ], 'amount' => (string) $it[2], 'currency' => 'INR', 'expense_date' => $date->format( 'Y-m-d' ), 'scope' => 'business', 'source' => 'seed' ) );
			if ( is_wp_error( $r ) ) {
				throw new RuntimeException( $r->get_error_message() );
			}
			$count++;
		}
	}
	// Two order-linked expenses (special packaging for large orders).
	$big = wc_get_orders( array( 'status' => 'completed', 'currency' => 'INR', 'limit' => 2, 'orderby' => 'total', 'order' => 'DESC', 'return' => 'ids' ) );
	foreach ( $big as $oid ) {
		\Marginly\Expenses\ExpenseRepository::create( array( 'title' => 'Gift packaging', 'category_id' => $cats['packaging'], 'amount' => '150', 'expense_date' => wp_date( 'Y-m-d' ), 'scope' => 'order', 'order_id' => $oid, 'source' => 'seed' ) );
		$count++;
	}
	update_option( 'marginly_seed_expenses', 1, false );
	return "Created {$count} expenses over the last 4 months (ads, salaries, rent, hosting, software, utilities, packaging) incl. 2 order-linked.";
}

function marginly_step_analyse(): string {
	marginly_load_wp();
	\Marginly\Jobs\Jobs::start( true, 100 );
	$guard = 0;
	while ( \Marginly\Jobs\Jobs::run_batch() && $guard++ < 50 ) {
		// keep going.
	}
	$s = \Marginly\Jobs\Jobs::state();
	return sprintf( 'Analysed %d orders (%d snapshots written, %d errors).', $s['processed'], $s['saved'], $s['errors'] );
}

function marginly_step_login(): string {
	marginly_load_wp();
	wp_set_auth_cookie( 1, true );
	return 'Logged in as admin.';
}

// ---------------------------------------------------------------- Runner UI.

function marginly_runner_page(): void {
	$steps = array( array( 'download_wp', 0, 'Download WordPress' ), array( 'config', 0, 'Create database + wp-config' ), array( 'install', 0, 'Install WordPress' ), array( 'woocommerce', 0, 'Install WooCommerce' ), array( 'configure', 0, 'Configure store + activate Marginly' ), array( 'products', 0, '80 simple products' ), array( 'products', 1, '20 variable products' ), array( 'customers', 0, 'Customers, manager, coupons' ) );
	for ( $i = 0; $i < ceil( MARGINLY_ORDERS / MARGINLY_BATCH ); $i++ ) {
		$steps[] = array( 'orders', $i, 'Orders batch ' . ( $i + 1 ) );
	}
	$steps = array_merge( $steps, array( array( 'refunds', 0, 'Refunds' ), array( 'expenses', 0, 'Expenses' ), array( 'analyse', 0, 'Analyse all orders' ), array( 'login', 0, 'Log in' ) ) );
	?><!doctype html><html><head><meta charset="utf-8"><title>Marginly test site setup</title>
	<style>body{font:14px/1.5 system-ui;margin:40px;max-width:900px}li{margin:4px 0}.ok{color:#00701a}.err{color:#b32d2e}.run{color:#996800}</style></head>
	<body><h1>Marginly local test site</h1><ol id="log"></ol><p id="done"></p>
	<script>
	const steps = <?php echo json_encode( $steps ); ?>;
	(async () => {
		const log = document.getElementById('log');
		for (const [step, b, label] of steps) {
			const li = document.createElement('li'); li.className = 'run'; li.textContent = label + '…'; log.appendChild(li);
			try {
				const r = await fetch('?step=' + step + '&b=' + b, { credentials: 'same-origin' });
				const j = await r.json();
				li.className = j.ok ? 'ok' : 'err'; li.textContent = label + ': ' + j.msg;
				if (!j.ok) { document.getElementById('done').textContent = 'STOPPED. Fix the error and reload to resume (completed steps are skipped).'; window.marginlySetupDone = 'error'; return; }
			} catch (e) { li.className = 'err'; li.textContent = label + ': ' + e; window.marginlySetupDone = 'error'; return; }
		}
		document.getElementById('done').innerHTML = '<strong>All done.</strong> <a href="wp-admin/admin.php?page=marginly">Open the profit dashboard →</a>';
		window.marginlySetupDone = 'ok';
	})();
	</script></body></html>
	<?php
}
