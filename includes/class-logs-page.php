<?php
/**
 * Admin screen: WooCommerce → Prodigi Logs.
 *
 * Renders the communication log (every outbound API call + inbound webhook)
 * recorded by Prodigi_Woo_Logger, with a "Clear log" action.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Logs_Page {

	const PAGE     = 'prodigi-woo-logs';
	const PER_PAGE = 100;

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_prodigi_woo_clear_logs', array( $this, 'clear' ) );
	}

	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Prodigi Logs', 'prodigi-woo' ),
			__( 'Prodigi Logs', 'prodigi-woo' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function clear() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'prodigi-woo' ) );
		}
		check_admin_referer( 'prodigi_woo_clear_logs' );
		Prodigi_Woo_Logger::purge();
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'cleared' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		$rows   = Prodigi_Woo_Logger::recent( self::PER_PAGE, $offset );
		$total  = Prodigi_Woo_Logger::count();
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );

		require PRODIGI_WOO_DIR . 'includes/views/logs-page.php';
	}

	/* ------------------------------------------------------- view helpers */

	public static function badge( $row ) {
		if ( 'in' === $row['direction'] ) {
			return '<span class="prodigi-log-dir prodigi-log-in">' . esc_html__( 'IN', 'prodigi-woo' ) . '</span>';
		}
		return '<span class="prodigi-log-dir prodigi-log-out">' . esc_html__( 'OUT', 'prodigi-woo' ) . '</span>';
	}

	public static function status_class( $row ) {
		if ( (int) $row['ok'] === 1 ) {
			return 'prodigi-log-ok';
		}
		return 'prodigi-log-err';
	}

	/** Pretty-print a stored JSON blob for display; fall back to raw. */
	public static function pretty( $blob ) {
		$blob = (string) $blob;
		if ( '' === $blob ) {
			return '';
		}
		$decoded = json_decode( $blob, true );
		if ( null !== $decoded ) {
			$pretty = wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( $pretty ) {
				return $pretty;
			}
		}
		return $blob;
	}
}
