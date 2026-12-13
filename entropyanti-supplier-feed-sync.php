<?php
/**
 * Plugin Name:       EntropyAnti Supplier Feed Sync
 * Plugin URI:        https://entropyanti-feed-sync.pages.dev/
 * Description:       Safe supplier CSV and Google Sheets stock and price sync for WooCommerce with Dry-Run Diff Preview and Anomaly Guard.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            EntropyAnti
 * Author URI:        https://entropyanti-dev.pages.dev/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       entropyanti-supplier-feed-sync
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   10.9
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SGSYNC_VERSION', '1.0.0' );
define( 'SGSYNC_PLUGIN_FILE', __FILE__ );
define( 'SGSYNC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SGSYNC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SGSYNC_OPTION_SETTINGS', 'sgsync_settings' );
define( 'SGSYNC_OPTION_AUDIT_LOG', 'sgsync_audit_log' );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS)
 * and Cart/Checkout Blocks.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				__FILE__,
				true
			);
		}
	}
);

/**
 * Check if WooCommerce is active before bootstrapping.
 *
 * @return bool
 */
function sgsync_is_woocommerce_active() {
	return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product_id_by_sku' );
}

/**
 * Render an admin notice when WooCommerce is missing.
 */
function sgsync_woocommerce_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html__(
		'EntropyAnti Supplier Feed Sync requires WooCommerce to be installed and active.',
		'entropyanti-supplier-feed-sync'
	);
	echo '</p></div>';
}

/**
 * Return default plugin settings.
 *
 * @return array<string, mixed>
 */
function sgsync_get_default_settings() {
	return array(
		'source_type'            => 'url',
		'feed_url'               => '',
		'delimiter'              => 'auto',
		'map_sku'                => '',
		'map_stock_qty'          => '',
		'map_stock_status'       => '',
		'map_regular_price'      => '',
		'map_sale_price'         => '',
		'price_formula'          => '',
		'price_rounding'         => 'none',
		'auto_stock_status'      => true,
		'max_zero_stock_pct'     => 30,
		'block_zero_price'       => true,
		'max_price_drop_pct'     => 50,
	);
}

/**
 * Retrieve saved settings merged with defaults.
 *
 * @return array<string, mixed>
 */
function sgsync_get_settings() {
	$saved = get_option( SGSYNC_OPTION_SETTINGS, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, sgsync_get_default_settings() );
}

/**
 * Bootstrap the plugin after all plugins are loaded.
 */
function sgsync_bootstrap() {
	if ( ! sgsync_is_woocommerce_active() ) {
		add_action( 'admin_notices', 'sgsync_woocommerce_missing_notice' );
		return;
	}

	require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-csv-fetcher.php';
	require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-price-formula.php';
	require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-anomaly-guard.php';
	require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-audit-log.php';
	require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-sync-engine.php';

	if ( is_admin() ) {
		require_once SGSYNC_PLUGIN_DIR . 'includes/class-sgsync-admin.php';
		$admin = new SGSYNC_Admin();
		$admin->init();
	}
}
add_action( 'plugins_loaded', 'sgsync_bootstrap', 20 );

/**
 * Add Settings link on the Plugins list screen.
 *
 * @param array<int, string> $links Existing plugin action links.
 * @return array<int, string>
 */
function sgsync_plugin_action_links( $links ) {
	if ( ! sgsync_is_woocommerce_active() ) {
		return $links;
	}
	$url          = admin_url( 'admin.php?page=entropyanti-supplier-feed-sync' );
	$settings_tag = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $url ),
		esc_html__( 'Open Sync', 'entropyanti-supplier-feed-sync' )
	);
	array_unshift( $links, $settings_tag );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'sgsync_plugin_action_links' );
