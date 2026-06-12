<?php
/**
 * Submits paid WooCommerce orders to Prodigi.
 *
 * Trigger: order enters "processing" (paid). Idempotent — an order already
 * sent (has _prodigi_order_id) is never resubmitted.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Order_Handler {

	const META_ORDER_ID = '_prodigi_order_id';
	const META_SENT     = '_prodigi_sent';
	const META_SHIPPING = '_prodigi_shipping_method';

	/** @var Prodigi_Woo_Api_Client */
	private $api;

	public function __construct( Prodigi_Woo_Api_Client $api, Prodigi_Woo_Asset_Store $assets ) {
		$this->api = $api;
		unset( $assets ); // signing is static via Asset_Store; injected for symmetry.
	}

	public function hooks() {
		add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_submit' ), 20, 1 );
	}

	public function maybe_submit( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// Idempotency guard.
		if ( $order->get_meta( self::META_SENT ) || $order->get_meta( self::META_ORDER_ID ) ) {
			Prodigi_Woo_Logger::log(
				array(
					'context'  => Prodigi_Woo_Logger::CTX_ORDER,
					'endpoint' => '/orders',
					'order_id' => $order_id,
					'ok'       => true,
					'message'  => 'Skipped — already submitted (idempotency guard).',
				)
			);
			return;
		}

		$items   = array();
		$skipped = array();
		foreach ( $order->get_items() as $item ) {
			$built = Prodigi_Woo_Mapping::build_order_item( $item );
			if ( $built ) {
				$items[] = $built;
			} else {
				$product_id = method_exists( $item, 'get_product_id' ) ? $item->get_product_id() : 0;
				$variation  = method_exists( $item, 'get_variation_id' ) ? $item->get_variation_id() : 0;
				$skipped[]  = sprintf( '%s (product %d / variation %d)', $item->get_name(), $product_id, $variation );
			}
		}

		if ( empty( $items ) ) {
			// Surface WHY nothing was sent: each line failed the readiness check
			// (Fulfil-with-Prodigi off, missing SKU, or no print file uploaded).
			Prodigi_Woo_Logger::log(
				array(
					'context'  => Prodigi_Woo_Logger::CTX_ORDER,
					'endpoint' => '/orders',
					'order_id' => $order_id,
					'ok'       => false,
					'message'  => 'Nothing sent — no order lines are Prodigi-ready. Skipped: ' . ( $skipped ? implode( '; ', $skipped ) : 'no items' ) . '. Check each product has "Fulfil with Prodigi" ticked, a valid SKU, and a high-res file uploaded.',
				)
			);
			return; // no Prodigi-fulfilled lines in this order.
		}

		$payload = $this->build_payload( $order, $items );
		$res     = $this->api->create_order( $payload );

		if ( ! $res['ok'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'Prodigi order submission failed: %s', 'prodigi-woo' ),
					$res['error']
				)
			);
			$order->save();
			return;
		}

		$prodigi_id = $this->extract_order_id( $res['data'] );
		$order->update_meta_data( self::META_SENT, current_time( 'mysql' ) );
		if ( $prodigi_id ) {
			$order->update_meta_data( self::META_ORDER_ID, $prodigi_id );
		}
		$order->add_order_note(
			sprintf(
				/* translators: %s: Prodigi order id */
				__( 'Order sent to Prodigi (id: %s).', 'prodigi-woo' ),
				$prodigi_id ? $prodigi_id : __( 'unknown', 'prodigi-woo' )
			)
		);
		$order->save();
	}

	/**
	 * Assemble the POST /orders payload from the Woo order.
	 */
	private function build_payload( $order, array $items ) {
		$settings = Prodigi_Woo_Plugin::instance()->settings;

		$chosen = $this->chosen_shipping_method( $order );
		$ship   = $chosen ? $chosen : $settings->get( 'default_shipping', 'Standard' );

		// Required address fields.
		$address = array(
			'line1'           => $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
			'townOrCity'      => $order->get_shipping_city() ?: $order->get_billing_city(),
			'postalOrZipCode' => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
			'countryCode'     => $order->get_shipping_country() ?: $order->get_billing_country(),
		);

		// Optional fields — Prodigi rejects empty strings, so include only when set.
		$line2 = trim( (string) ( $order->get_shipping_address_2() ?: $order->get_billing_address_2() ) );
		$state = trim( (string) ( $order->get_shipping_state() ?: $order->get_billing_state() ) );
		if ( '' !== $line2 ) {
			$address['line2'] = $line2;
		}
		if ( '' !== $state ) {
			$address['stateOrCounty'] = $state;
		}

		$recipient = array(
			'name'    => trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() ),
			'address' => $address,
		);

		$email = $order->get_billing_email();
		$phone = $order->get_billing_phone();
		if ( $email ) {
			$recipient['email'] = $email;
		}
		if ( $phone ) {
			$recipient['phoneNumber'] = $phone;
		}

		return array(
			'merchantReference' => (string) $order->get_id(),
			'idempotencyKey'    => 'wc-' . $order->get_id(),
			'shippingMethod'    => $ship,
			'callbackUrl'       => $settings->webhook_url(),
			'recipient'         => $recipient,
			'items'             => $items,
		);
	}

	/**
	 * Read the Prodigi shipping method the live-rate method stored on the
	 * chosen shipping line item, if any.
	 */
	private function chosen_shipping_method( $order ) {
		foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
			$method = $shipping_item->get_meta( self::META_SHIPPING );
			if ( $method ) {
				return $method;
			}
		}
		return '';
	}

	private function extract_order_id( $data ) {
		if ( is_array( $data ) ) {
			if ( isset( $data['order']['id'] ) ) {
				return (string) $data['order']['id'];
			}
			if ( isset( $data['id'] ) ) {
				return (string) $data['id'];
			}
		}
		return '';
	}
}
