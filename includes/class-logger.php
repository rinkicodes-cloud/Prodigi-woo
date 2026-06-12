<?php
/**
 * Persistent communication log for all Prodigi traffic.
 *
 * Every outbound API call (validate / quote / order / poll) and every inbound
 * webhook is recorded to a custom table so the whole exchange is visible in
 * WP Admin without server log access. API keys live in headers, which are never
 * logged, so stored rows are safe to display.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Logger {

	/** Bump when the table schema changes. */
	const DB_VERSION = '1';

	const CTX_VALIDATE = 'validate';
	const CTX_QUOTE    = 'quote';
	const CTX_ORDER    = 'order';
	const CTX_POLL     = 'poll';
	const CTX_WEBHOOK  = 'webhook';

	/** @return string Fully-qualified table name. */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'prodigi_woo_log';
	}

	/**
	 * Create / upgrade the table. Safe to call repeatedly (dbDelta).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			direction VARCHAR(10) NOT NULL DEFAULT 'out',
			context VARCHAR(20) NOT NULL DEFAULT '',
			method VARCHAR(10) NOT NULL DEFAULT '',
			endpoint VARCHAR(255) NOT NULL DEFAULT '',
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			http_status SMALLINT NOT NULL DEFAULT 0,
			ok TINYINT(1) NOT NULL DEFAULT 0,
			message TEXT NULL,
			request_body LONGTEXT NULL,
			response_body LONGTEXT NULL,
			PRIMARY KEY (id),
			KEY created_at (created_at),
			KEY order_id (order_id)
		) {$collate};";

		dbDelta( $sql );
		update_option( PRODIGI_WOO_OPT_LOG_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Run install() automatically when the schema version is out of date. This
	 * lets an already-active plugin gain the table without reactivation.
	 */
	public static function maybe_upgrade() {
		if ( get_option( PRODIGI_WOO_OPT_LOG_DB_VERSION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Record one log row.
	 *
	 * @param array $args context, direction, method, endpoint, order_id,
	 *                    http_status, ok, message, request, response.
	 */
	public static function log( array $args ) {
		global $wpdb;

		$request  = self::stringify( $args['request'] ?? null );
		$response = self::stringify( $args['response'] ?? null );

		$order_id = (int) ( $args['order_id'] ?? 0 );
		if ( ! $order_id ) {
			$order_id = self::sniff_order_id( $request, $response );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'created_at'    => current_time( 'mysql' ),
				'direction'     => substr( (string) ( $args['direction'] ?? 'out' ), 0, 10 ),
				'context'       => substr( (string) ( $args['context'] ?? '' ), 0, 20 ),
				'method'        => substr( (string) ( $args['method'] ?? '' ), 0, 10 ),
				'endpoint'      => substr( (string) ( $args['endpoint'] ?? '' ), 0, 255 ),
				'order_id'      => $order_id,
				'http_status'   => (int) ( $args['http_status'] ?? 0 ),
				'ok'            => ! empty( $args['ok'] ) ? 1 : 0,
				'message'       => (string) ( $args['message'] ?? '' ),
				'request_body'  => self::truncate( $request ),
				'response_body' => self::truncate( $response ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * @return array Recent rows, newest first.
	 */
	public static function recent( $limit = 100, $offset = 0 ) {
		global $wpdb;
		$table  = self::table();
		$limit  = max( 1, min( 500, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ),
			ARRAY_A
		);
	}

	/** @return int Total row count. */
	public static function count() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/** Delete all rows. */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/* ------------------------------------------------------------- helpers */

	private static function stringify( $value ) {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( is_string( $value ) ) {
			return $value;
		}
		return (string) wp_json_encode( $value );
	}

	/** Pretty-print JSON when possible; cap stored size. */
	private static function truncate( $str ) {
		$str = (string) $str;
		if ( strlen( $str ) > 60000 ) {
			$str = substr( $str, 0, 60000 ) . "\n…[truncated]";
		}
		return $str;
	}

	/** Pull a Woo order id out of merchantReference if present. */
	private static function sniff_order_id( $request, $response ) {
		foreach ( array( $request, $response ) as $blob ) {
			if ( $blob && preg_match( '/"merchantReference"\s*:\s*"?(\d+)"?/', $blob, $m ) ) {
				return (int) $m[1];
			}
		}
		return 0;
	}
}
