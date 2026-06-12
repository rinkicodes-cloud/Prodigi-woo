<?php
/**
 * Plugin Name: Prodigi for WooCommerce
 * Description: Links WooCommerce to the Prodigi Print API — per-product/variation SKU mapping, secure high-res print-file delivery, live shipping quotes, and automatic order fulfilment on payment.
 * Version:     0.8.5
 * Author:      aavoya.co
 * Author URI:  https://aavoya.co
 * Plugin URI:  https://aavoya.co
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 * Text Domain: prodigi-woo
 *
 * NOTE: standalone plugin by design — the active Squared theme auto-updates and
 * would overwrite any theme-level integration. Keep all Prodigi logic here.
 */

defined( 'ABSPATH' ) || exit;

define( 'PRODIGI_WOO_VERSION', '0.8.5' );
define( 'PRODIGI_WOO_FILE', __FILE__ );
define( 'PRODIGI_WOO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PRODIGI_WOO_URL', plugin_dir_url( __FILE__ ) );

// Option keys (single source of truth).
define( 'PRODIGI_WOO_OPT_SETTINGS', 'prodigi_woo_settings' );
define( 'PRODIGI_WOO_OPT_ASSET_SECRET', 'prodigi_woo_asset_secret' );
define( 'PRODIGI_WOO_OPT_WEBHOOK_SECRET', 'prodigi_woo_webhook_secret' );
define( 'PRODIGI_WOO_OPT_LOG_DB_VERSION', 'prodigi_woo_log_db_version' );
define( 'PRODIGI_WOO_OPT_PRODUCTS', 'prodigi_woo_product_lines' );

/**
 * Minimal autoloader. Prodigi_Woo_Api_Client -> includes/class-api-client.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( strpos( $class, 'Prodigi_Woo_' ) !== 0 ) {
			return;
		}
		$slug = strtolower( str_replace( array( 'Prodigi_Woo_', '_' ), array( '', '-' ), $class ) );
		$path = PRODIGI_WOO_DIR . 'includes/class-' . $slug . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

/**
 * Hard dependency: WooCommerce must be active.
 */
function prodigi_woo_requires_wc() {
	if ( class_exists( 'WooCommerce' ) ) {
		return true;
	}
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p><strong>Prodigi for WooCommerce</strong> requires WooCommerce to be installed and active.</p></div>';
		}
	);
	return false;
}

add_action(
	'plugins_loaded',
	static function () {
		if ( ! prodigi_woo_requires_wc() ) {
			return;
		}
		Prodigi_Woo_Plugin::instance()->init();
	}
);

/**
 * Activation: create the private asset dir, lock it down, and seed secrets.
 */
register_activation_hook(
	__FILE__,
	static function () {
		if ( ! get_option( PRODIGI_WOO_OPT_ASSET_SECRET ) ) {
			add_option( PRODIGI_WOO_OPT_ASSET_SECRET, wp_generate_password( 64, true, true ) );
		}
		if ( ! get_option( PRODIGI_WOO_OPT_WEBHOOK_SECRET ) ) {
			add_option( PRODIGI_WOO_OPT_WEBHOOK_SECRET, wp_generate_password( 40, false, false ) );
		}
		require_once PRODIGI_WOO_DIR . 'includes/class-asset-store.php';
		Prodigi_Woo_Asset_Store::ensure_private_dir();
		require_once PRODIGI_WOO_DIR . 'includes/class-logger.php';
		Prodigi_Woo_Logger::install();
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		flush_rewrite_rules();
	}
);
