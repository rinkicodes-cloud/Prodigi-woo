<?php
/**
 * Receives Prodigi order-status callbacks (CloudEvents v1.0) and syncs status
 * + tracking back onto the matching WooCommerce order.
 *
 * Prodigi sends no signature, so the route is gated by a shared `token` secret.
 * Handler is idempotent (dedupes on the CloudEvents `id`) and returns 200 fast.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Webhook {

	const META_PROCESSED = '_prodigi_processed_events';

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			'prodigi-woo/v1',
			'/callback',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'authorize' ),
				'callback'            => array( $this, 'handle' ),
			)
		);
	}

	/**
	 * Constant-time compare of the shared token from the query string.
	 */
	public function authorize( $request ) {
		$token  = (string) $request->get_param( 'token' );
		$secret = (string) get_option( PRODIGI_WOO_OPT_WEBHOOK_SECRET );
		return $secret && hash_equals( $secret, $token );
	}

	public function handle( $request ) {
		$event = $request->get_json_params();

		// Record every inbound hit (order_id is sniffed from merchantReference).
		Prodigi_Woo_Logger::log(
			array(
				'direction' => 'in',
				'context'   => Prodigi_Woo_Logger::CTX_WEBHOOK,
				'method'    => 'POST',
				'endpoint'  => '/callback',
				'ok'        => true,
				'message'   => is_array( $event ) && ! empty( $event['type'] ) ? (string) $event['type'] : 'received',
				'request'   => $request->get_body(),
			)
		);

		// Always ack quickly so Prodigi does not retry; bail quietly on noise.
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Defensive source check (second line of defence after the token).
		if ( ! empty( $event['source'] ) && false === strpos( (string) $event['source'], 'prodigi.com' ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$data  = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		$order = $this->resolve_order( $event, $data );
		if ( ! $order ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		// Dedupe on event id.
		$event_id = isset( $event['id'] ) ? (string) $event['id'] : '';
		if ( $event_id && $this->already_processed( $order, $event_id ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$this->apply( $order, (string) $event['type'], $data );

		if ( $event_id ) {
			$this->mark_processed( $order, $event_id );
		}
		$order->save();

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Find the Woo order from merchantReference (preferred) or Prodigi id.
	 */
	private function resolve_order( $event, $data ) {
		$ref = isset( $data['order']['merchantReference'] )
			? $data['order']['merchantReference']
			: ( isset( $data['merchantReference'] ) ? $data['merchantReference'] : '' );

		if ( $ref && ( $order = wc_get_order( (int) $ref ) ) ) {
			return $order;
		}

		$prodigi_id = isset( $event['subject'] ) ? (string) $event['subject'] : '';
		if ( ! $prodigi_id && isset( $data['order']['id'] ) ) {
			$prodigi_id = (string) $data['order']['id'];
		}
		if ( ! $prodigi_id ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => Prodigi_Woo_Order_Handler::META_ORDER_ID,
				'meta_value' => $prodigi_id,
			)
		);
		return $orders ? $orders[0] : null;
	}

	/**
	 * Translate a Prodigi stage into order notes / status / tracking.
	 */
	private function apply( $order, $type, $data ) {
		// type looks like com.prodigi.order.status.stage.changed#InProgress
		$stage = '';
		if ( false !== strpos( $type, '#' ) ) {
			$stage = substr( $type, strpos( $type, '#' ) + 1 );
		}

		// Surface any Prodigi-reported issues (e.g. asset download failures).
		$issues = isset( $data['order']['status']['issues'] ) ? $data['order']['status']['issues'] : array();
		foreach ( (array) $issues as $issue ) {
			$code = isset( $issue['errorCode'] ) ? $issue['errorCode'] : ( isset( $issue['code'] ) ? $issue['code'] : '' );
			if ( $code ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: Prodigi issue code */
						__( 'Prodigi issue reported: %s', 'prodigi-woo' ),
						$code
					)
				);
			}
		}

		// Tracking from shipments.
		$shipments = isset( $data['order']['shipments'] ) ? $data['order']['shipments']
			: ( isset( $data['shipments'] ) ? $data['shipments'] : array() );

		foreach ( (array) $shipments as $shipment ) {
			$tracking = isset( $shipment['tracking']['number'] ) ? $shipment['tracking']['number'] : '';
			$carrier  = isset( $shipment['carrier']['name'] ) ? $shipment['carrier']['name'] : '';
			$url      = isset( $shipment['tracking']['url'] ) ? $shipment['tracking']['url'] : '';
			if ( $tracking && ! $this->tracking_seen( $order, $tracking ) ) {
				$order->update_meta_data( '_prodigi_tracking_' . sanitize_key( $tracking ), $carrier . '|' . $url );
				$order->add_order_note(
					sprintf(
						/* translators: 1: carrier, 2: tracking number */
						__( 'Prodigi dispatched: %1$s — tracking %2$s', 'prodigi-woo' ),
						$carrier ? $carrier : __( 'carrier', 'prodigi-woo' ),
						$tracking
					),
					true // notify customer.
				);
			}
		}

		switch ( strtolower( $stage ) ) {
			case 'complete':
				$order->add_order_note( __( 'Prodigi reports order complete.', 'prodigi-woo' ) );
				if ( $order->has_status( array( 'processing' ) ) ) {
					$order->update_status( 'completed', __( 'Prodigi fulfilment complete. ', 'prodigi-woo' ) );
				}
				break;
			case 'cancelled':
				$order->add_order_note( __( 'Prodigi reports order cancelled.', 'prodigi-woo' ) );
				break;
			default:
				if ( $stage ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: Prodigi stage */
							__( 'Prodigi status: %s', 'prodigi-woo' ),
							$stage
						)
					);
				}
		}
	}

	/* ---------------------------------------------------------- dedupe util */

	private function processed_list( $order ) {
		$raw = $order->get_meta( self::META_PROCESSED );
		return is_array( $raw ) ? $raw : array();
	}

	private function already_processed( $order, $event_id ) {
		return in_array( $event_id, $this->processed_list( $order ), true );
	}

	private function mark_processed( $order, $event_id ) {
		$list   = $this->processed_list( $order );
		$list[] = $event_id;
		// Keep the list bounded.
		if ( count( $list ) > 100 ) {
			$list = array_slice( $list, -100 );
		}
		$order->update_meta_data( self::META_PROCESSED, $list );
	}

	private function tracking_seen( $order, $tracking ) {
		return '' !== (string) $order->get_meta( '_prodigi_tracking_' . sanitize_key( $tracking ) );
	}
}
