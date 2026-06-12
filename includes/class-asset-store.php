<?php
/**
 * Secure high-res print-file storage and delivery.
 *
 * Files live in wp-content/uploads/prodigi-private/ (Deny from all). They are
 * NOT directly browsable. Prodigi receives a short-lived, HMAC-signed URL that
 * is validated by a REST endpoint before the file is streamed.
 *
 * Meta model: each product or variation post stores `_prodigi_asset_file`
 * (the stored filename). The asset id in URLs IS that post id.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Asset_Store {

	const META_FILE   = '_prodigi_asset_file';
	const SUBDIR      = 'prodigi-private';
	const URL_TTL     = DAY_IN_SECONDS; // 24h — survives Prodigi download retries.
	const ALLOWED_EXT = array( 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'pdf' );

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_ajax_prodigi_upload_asset', array( $this, 'ajax_upload' ) );
	}

	/* --------------------------------------------------------- filesystem */

	public static function dir() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . self::SUBDIR;
	}

	/**
	 * Create the private dir and drop a hard deny so files are never web-served.
	 */
	public static function ensure_private_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
				$htaccess,
				"Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
			);
		}
		$index = trailingslashit( $dir ) . 'index.html';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	public static function path_for_file( $filename ) {
		return trailingslashit( self::dir() ) . $filename;
	}

	/* ------------------------------------------------------------- signing */

	private static function secret() {
		return (string) get_option( PRODIGI_WOO_OPT_ASSET_SECRET );
	}

	/**
	 * Build a signed, expiring URL Prodigi can download from.
	 *
	 * @param int $asset_id Product/variation post id holding the file meta.
	 */
	public static function signed_url( $asset_id ) {
		$expires = time() + self::URL_TTL;
		$sig     = self::signature( (int) $asset_id, $expires );
		return add_query_arg(
			array(
				'expires' => $expires,
				'sig'     => $sig,
			),
			rest_url( 'prodigi-woo/v1/asset/' . (int) $asset_id )
		);
	}

	private static function signature( $asset_id, $expires ) {
		return hash_hmac( 'sha256', $asset_id . '.' . $expires, self::secret() );
	}

	/* ------------------------------------------------------------ REST GET */

	public function register_routes() {
		register_rest_route(
			'prodigi-woo/v1',
			'/asset/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'serve' ),
			)
		);
	}

	/**
	 * Validate signature + expiry, then stream the file. 403 otherwise.
	 */
	public function serve( $request ) {
		$asset_id = (int) $request['id'];
		$expires  = (int) $request->get_param( 'expires' );
		$sig      = (string) $request->get_param( 'sig' );

		if ( $expires < time() ) {
			return new WP_REST_Response( array( 'error' => 'expired' ), 403 );
		}
		$expected = self::signature( $asset_id, $expires );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_REST_Response( array( 'error' => 'bad_signature' ), 403 );
		}

		$filename = get_post_meta( $asset_id, self::META_FILE, true );
		if ( ! $filename ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}
		$path = self::path_for_file( $filename );
		if ( ! is_readable( $path ) ) {
			return new WP_REST_Response( array( 'error' => 'missing_file' ), 404 );
		}

		$this->stream( $path );
		exit; // streamed directly; nothing for REST to serialize.
	}

	private function stream( $path ) {
		$mime = wp_check_filetype( $path )['type'];
		if ( ! $mime ) {
			$mime = 'application/octet-stream';
		}
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: inline; filename="' . basename( $path ) . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/* ---------------------------------------------------------- AJAX upload */

	/**
	 * Handle a print-file upload from the product editor. Moves the file into
	 * the private dir with a random name and returns the stored filename.
	 */
	public function ajax_upload() {
		check_ajax_referer( 'prodigi_woo_upload', 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'prodigi-woo' ) ), 403 );
		}
		if ( empty( $_FILES['file'] ) || ! isset( $_FILES['file']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file received.', 'prodigi-woo' ) ), 400 );
		}

		$file = $_FILES['file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! empty( $file['error'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload error.', 'prodigi-woo' ) ), 400 );
		}

		$orig = sanitize_file_name( $file['name'] );
		$ext  = strtolower( pathinfo( $orig, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, self::ALLOWED_EXT, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unsupported file type.', 'prodigi-woo' ) ), 400 );
		}

		// Confirm the real mime, do not trust the extension alone.
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $orig );
		if ( empty( $check['type'] ) ) {
			wp_send_json_error( array( 'message' => __( 'File failed type validation.', 'prodigi-woo' ) ), 400 );
		}

		self::ensure_private_dir();
		$stored = wp_generate_password( 24, false, false ) . '.' . $ext;
		$dest   = self::path_for_file( $stored );

		if ( ! @move_uploaded_file( $file['tmp_name'], $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			wp_send_json_error( array( 'message' => __( 'Could not store file.', 'prodigi-woo' ) ), 500 );
		}
		@chmod( $dest, 0640 ); // phpcs:ignore

		wp_send_json_success(
			array(
				'file'  => $stored,
				'label' => $orig,
			)
		);
	}

	/**
	 * Delete a stored file (used when replacing one). Safe-guards path traversal.
	 */
	public static function delete_file( $filename ) {
		$filename = basename( (string) $filename );
		if ( ! $filename ) {
			return;
		}
		$path = self::path_for_file( $filename );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
