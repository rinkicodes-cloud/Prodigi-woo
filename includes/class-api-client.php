<?php
/**
 * Thin wrapper around the Prodigi Print API (v4.0).
 *
 * Auth: header `X-API-Key`. Base URL + key resolved from settings (sandbox|live).
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Api_Client {

	/** @var Prodigi_Woo_Settings */
	private $settings;

	public function __construct( Prodigi_Woo_Settings $settings ) {
		$this->settings = $settings;
	}

	public function has_key() {
		return '' !== trim( (string) $this->settings->api_key() );
	}

	/** GET /products/{sku} — used by the "Validate SKU" admin button. */
	public function get_product( $sku ) {
		return $this->request( 'GET', '/products/' . rawurlencode( $sku ), null, Prodigi_Woo_Logger::CTX_VALIDATE );
	}

	/** POST /quotes — live shipping pricing. */
	public function create_quote( array $payload ) {
		return $this->request( 'POST', '/quotes', $payload, Prodigi_Woo_Logger::CTX_QUOTE );
	}

	/** POST /orders — submit an order for fulfilment. */
	public function create_order( array $payload ) {
		return $this->request( 'POST', '/orders', $payload, Prodigi_Woo_Logger::CTX_ORDER );
	}

	/** GET /orders/{id} — poll order status. */
	public function get_order( $id ) {
		return $this->request( 'GET', '/orders/' . rawurlencode( $id ), null, Prodigi_Woo_Logger::CTX_POLL );
	}

	/**
	 * Perform an HTTP request.
	 *
	 * @return array{ok:bool,status:int,data:mixed,error:string}
	 */
	private function request( $method, $path, $body = null, $context = '' ) {
		if ( ! $this->has_key() ) {
			$err = __( 'No Prodigi API key configured.', 'prodigi-woo' );
			$this->record( $context, $method, $path, $body, '', 0, false, $err );
			return $this->fail( 0, $err );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'X-API-Key'    => $this->settings->api_key(),
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->settings->api_base() . $path, $args );

		if ( is_wp_error( $response ) ) {
			$err = $response->get_error_message();
			$this->record( $context, $method, $path, $body, '', 0, false, $err );
			return $this->fail( 0, $err );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( $status < 200 || $status >= 300 ) {
			$msg = is_array( $data ) && ! empty( $data['message'] )
				? $data['message']
				/* translators: %d: HTTP status code */
				: sprintf( __( 'Prodigi API error (HTTP %d).', 'prodigi-woo' ), $status );
			$this->record( $context, $method, $path, $body, $raw, $status, false, $msg );
			return $this->fail( $status, $msg, $data );
		}

		$this->record( $context, $method, $path, $body, $raw, $status, true, '' );

		return array(
			'ok'     => true,
			'status' => $status,
			'data'   => $data,
			'error'  => '',
		);
	}

	/** Write one outbound entry to the communication log. */
	private function record( $context, $method, $path, $body, $raw, $status, $ok, $message ) {
		if ( ! class_exists( 'Prodigi_Woo_Logger' ) ) {
			return;
		}
		Prodigi_Woo_Logger::log(
			array(
				'direction'   => 'out',
				'context'     => $context,
				'method'      => $method,
				'endpoint'    => $path,
				'http_status' => $status,
				'ok'          => $ok,
				'message'     => $message,
				'request'     => $body,
				'response'    => $raw,
			)
		);
	}

	private function fail( $status, $message, $data = null ) {
		return array(
			'ok'     => false,
			'status' => (int) $status,
			'data'   => $data,
			'error'  => $message,
		);
	}
}
