<?php
/**
 * Wires all plugin components together.
 */

defined( 'ABSPATH' ) || exit;

final class Prodigi_Woo_Plugin {

	/** @var Prodigi_Woo_Plugin|null */
	private static $instance = null;

	/** @var Prodigi_Woo_Settings */
	public $settings;

	/** @var Prodigi_Woo_Api_Client */
	public $api;

	/** @var Prodigi_Woo_Asset_Store */
	public $assets;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Verify every component class can be autoloaded. Returns false (and queues
	 * an admin notice) if a file is missing — e.g. an incomplete upload.
	 */
	private function all_classes_present() {
		$required = array(
			'Prodigi_Woo_Settings',
			'Prodigi_Woo_Api_Client',
			'Prodigi_Woo_Asset_Store',
			'Prodigi_Woo_Mapping',
			'Prodigi_Woo_Product_Admin',
			'Prodigi_Woo_Order_Handler',
			'Prodigi_Woo_Webhook',
			'Prodigi_Woo_Logger',
			'Prodigi_Woo_Logs_Page',
			'Prodigi_Woo_Catalogue_Page',
			'Prodigi_Woo_Shipping_Method',
			'Prodigi_Woo_Storefront',
			'Prodigi_Woo_Variation_Wizard',
		);

		$missing = array();
		foreach ( $required as $class ) {
			if ( ! class_exists( $class ) ) {
				$missing[] = $class;
			}
		}

		if ( empty( $missing ) ) {
			return true;
		}

		add_action(
			'admin_notices',
			static function () use ( $missing ) {
				echo '<div class="notice notice-error"><p><strong>Prodigi for WooCommerce</strong> is not fully installed — these files are missing or failed to upload: <code>'
					. esc_html( implode( ', ', $missing ) )
					. '</code>. Re-upload the complete plugin folder.</p></div>';
			}
		);
		return false;
	}

	public function init() {
		// Guard against a partial deploy: if any class file is missing, show an
		// admin notice instead of fataling the whole site.
		if ( ! $this->all_classes_present() ) {
			return;
		}

		// Build / upgrade the communication-log table for already-active installs.
		Prodigi_Woo_Logger::maybe_upgrade();

		$this->settings = new Prodigi_Woo_Settings();
		$this->api      = new Prodigi_Woo_Api_Client( $this->settings );
		$this->assets   = new Prodigi_Woo_Asset_Store();

		$this->settings->hooks();
		$this->assets->hooks();

		( new Prodigi_Woo_Product_Admin( $this->api, $this->assets ) )->hooks();
		( new Prodigi_Woo_Order_Handler( $this->api, $this->assets ) )->hooks();
		( new Prodigi_Woo_Webhook() )->hooks();
		( new Prodigi_Woo_Logs_Page() )->hooks();
		( new Prodigi_Woo_Catalogue_Page() )->hooks();
		( new Prodigi_Woo_Storefront() )->hooks();
		( new Prodigi_Woo_Variation_Wizard( $this->api ) )->hooks();

		// Live shipping quotes (registered with WooCommerce shipping system).
		add_filter(
			'woocommerce_shipping_methods',
			static function ( $methods ) {
				$methods['prodigi_live'] = 'Prodigi_Woo_Shipping_Method';
				return $methods;
			}
		);
		add_action(
			'woocommerce_shipping_init',
			static function () {
				// Force the class to load so WooCommerce can instantiate it.
				class_exists( 'Prodigi_Woo_Shipping_Method' );
			}
		);

		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
	}

	/**
	 * Enqueue admin JS/CSS only on product edit + our settings screens.
	 */
	public function admin_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_product = $screen && 'product' === $screen->id;
		$page       = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$is_settings = in_array( $page, array( 'prodigi-woo', 'prodigi-woo-logs', 'prodigi-woo-catalogue' ), true );

		if ( ! $is_product && ! $is_settings ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_style(
			'prodigi-woo-admin',
			PRODIGI_WOO_URL . 'assets/admin.css',
			array(),
			PRODIGI_WOO_VERSION
		);
		wp_enqueue_script(
			'prodigi-woo-admin',
			PRODIGI_WOO_URL . 'assets/admin.js',
			array( 'jquery' ),
			PRODIGI_WOO_VERSION,
			true
		);
		// Unframed paper lines for the wizard's Paper picker (key/label/prefix).
		$papers = array();
		if ( class_exists( 'Prodigi_Woo_Catalogue_Page' ) ) {
			foreach ( Prodigi_Woo_Catalogue_Page::products() as $key => $p ) {
				if ( 'cfp' === $key || 0 !== strpos( (string) $p['prefix'], 'GLOBAL-' ) ) {
					continue; // skip Classic Frame, canvas, custom — paper = unframed lines only.
				}
				$papers[] = array( 'key' => $key, 'label' => $p['label'], 'prefix' => $p['prefix'] );
			}
		}

		wp_localize_script(
			'prodigi-woo-admin',
			'ProdigiWoo',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'uploadNonce'  => wp_create_nonce( 'prodigi_woo_upload' ),
				'validateNonce'=> wp_create_nonce( 'prodigi_woo_validate' ),
				'wizardNonce'  => wp_create_nonce( 'prodigi_woo_wizard' ),
				'sizes'        => class_exists( 'Prodigi_Woo_Catalogue_Page' ) ? Prodigi_Woo_Catalogue_Page::sizes() : array(),
				'papers'       => $papers,
				'i18n'         => array(
					'uploading' => __( 'Uploading…', 'prodigi-woo' ),
					'validating'=> __( 'Validating…', 'prodigi-woo' ),
					'remove'    => __( 'Remove', 'prodigi-woo' ),
					'chooseOptions'=> __( 'Options for this size — choose to set them:', 'prodigi-woo' ),
					'none'      => __( '— none —', 'prodigi-woo' ),
					'optionsLoaded'=> __( 'Options loaded — choose below.', 'prodigi-woo' ),
					'frameGlobal'=> __( 'Frame colour / glaze / mount come from the Frame defaults set on the General tab.', 'prodigi-woo' ),
					'wizardTitle'=> __( 'Generate Prodigi variations', 'prodigi-woo' ),
					'paper'      => __( 'Paper', 'prodigi-woo' ),
					'paperNote'  => __( 'Unframed prints use this paper. Framed prints use the Classic Frame line (with this paper where supported).', 'prodigi-woo' ),
					'sizes'      => __( 'Sizes', 'prodigi-woo' ),
					'selectAll'  => __( 'Select all', 'prodigi-woo' ),
					'framing'    => __( 'Framing', 'prodigi-woo' ),
					'unframed'   => __( 'Unframed', 'prodigi-woo' ),
					'framed'     => __( 'Framed', 'prodigi-woo' ),
					'colours'    => __( 'Frame colours', 'prodigi-woo' ),
					'loading'    => __( 'Loading…', 'prodigi-woo' ),
					'glazeNote'  => __( 'Glaze / mount come from the Frame defaults on the General tab.', 'prodigi-woo' ),
					'validate'   => __( 'Validate SKUs', 'prodigi-woo' ),
					'cancel'     => __( 'Cancel', 'prodigi-woo' ),
					'create'     => __( 'Create variations', 'prodigi-woo' ),
					'replace'    => __( 'Delete existing variations first', 'prodigi-woo' ),
					'creating'   => __( 'Creating…', 'prodigi-woo' ),
					'retry'      => __( 'Retry', 'prodigi-woo' ),
				),
			)
		);
	}
}
