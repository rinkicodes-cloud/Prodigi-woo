<?php
/**
 * Plugin settings: API keys, environment toggle, defaults, and secrets.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Settings {

	const PAGE = 'prodigi-woo';

	/** @var array */
	private $data;

	public function __construct() {
		$this->data = wp_parse_args(
			(array) get_option( PRODIGI_WOO_OPT_SETTINGS, array() ),
			$this->defaults()
		);
	}

	private function defaults() {
		return array(
			'mode'             => 'sandbox', // sandbox|live
			'sandbox_key'      => '',
			'live_key'         => '',
			'default_shipping' => 'Standard', // Budget|Standard|StandardPlus|Express|Overnight
			'enable_quotes'    => 'yes',
			'default_sizing'   => 'fillPrintArea',
			'artist_name'      => 'Lewis Evans', // storefront artist line
			'artist_location'  => 'Canada',      // storefront location line
		);
	}

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_prodigi_woo_save_settings', array( $this, 'save' ) );
	}

	/* ----------------------------------------------------------- accessors */

	public function get( $key, $fallback = '' ) {
		return isset( $this->data[ $key ] ) ? $this->data[ $key ] : $fallback;
	}

	public function is_sandbox() {
		return 'live' !== $this->get( 'mode' );
	}

	public function api_key() {
		return $this->is_sandbox() ? $this->get( 'sandbox_key' ) : $this->get( 'live_key' );
	}

	public function api_base() {
		return $this->is_sandbox()
			? 'https://api.sandbox.prodigi.com/v4.0'
			: 'https://api.prodigi.com/v4.0';
	}

	public function webhook_url() {
		$secret = get_option( PRODIGI_WOO_OPT_WEBHOOK_SECRET );
		return add_query_arg(
			'token',
			rawurlencode( $secret ),
			rest_url( 'prodigi-woo/v1/callback' )
		);
	}

	/* -------------------------------------------------------------- admin */

	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Prodigi', 'prodigi-woo' ),
			__( 'Prodigi', 'prodigi-woo' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'prodigi-woo' ) );
		}
		check_admin_referer( 'prodigi_woo_save_settings' );

		$in = wp_unslash( $_POST );

		$mode = isset( $in['mode'] ) && 'live' === $in['mode'] ? 'live' : 'sandbox';

		$allowed_ship = array( 'Budget', 'Standard', 'StandardPlus', 'Express', 'Overnight' );
		$ship = isset( $in['default_shipping'] ) && in_array( $in['default_shipping'], $allowed_ship, true )
			? $in['default_shipping'] : 'Standard';

		$allowed_size = array( 'fillPrintArea', 'fitPrintArea', 'stretchToPrintArea' );
		$size = isset( $in['default_sizing'] ) && in_array( $in['default_sizing'], $allowed_size, true )
			? $in['default_sizing'] : 'fillPrintArea';

		$clean = array(
			'mode'             => $mode,
			'sandbox_key'      => sanitize_text_field( $in['sandbox_key'] ?? '' ),
			'live_key'         => sanitize_text_field( $in['live_key'] ?? '' ),
			'default_shipping' => $ship,
			'enable_quotes'    => isset( $in['enable_quotes'] ) ? 'yes' : 'no',
			'default_sizing'   => $size,
			'artist_name'      => sanitize_text_field( $in['artist_name'] ?? 'Lewis Evans' ),
			'artist_location'  => sanitize_text_field( $in['artist_location'] ?? 'Canada' ),
		);

		update_option( PRODIGI_WOO_OPT_SETTINGS, $clean );

		// Optional secret rotation.
		if ( ! empty( $in['rotate_asset_secret'] ) ) {
			update_option( PRODIGI_WOO_OPT_ASSET_SECRET, wp_generate_password( 64, true, true ) );
		}
		if ( ! empty( $in['rotate_webhook_secret'] ) ) {
			update_option( PRODIGI_WOO_OPT_WEBHOOK_SECRET, wp_generate_password( 40, false, false ) );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'updated' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render() {
		// Refresh in case we just saved.
		$this->data = wp_parse_args( (array) get_option( PRODIGI_WOO_OPT_SETTINGS, array() ), $this->defaults() );
		require PRODIGI_WOO_DIR . 'includes/views/settings-page.php';
	}
}
