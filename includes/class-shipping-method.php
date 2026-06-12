<?php
/**
 * Live Prodigi shipping rates at checkout via POST /quotes.
 *
 * Registered with WooCommerce in Prodigi_Woo_Plugin::init(). Falls back
 * silently (adds no rate) if quotes are disabled, no key, or the cart has no
 * Prodigi-fulfilled items.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WC_Shipping_Method' ) ) {
	return;
}

class Prodigi_Woo_Shipping_Method extends WC_Shipping_Method {

	const CACHE_TTL = 600; // 10 min — quotes are short-lived.

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'prodigi_live';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Prodigi live rates', 'prodigi-woo' );
		$this->method_description = __( 'Real-time shipping rates from the Prodigi Print API.', 'prodigi-woo' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );
		$this->init();
	}

	public function init() {
		$this->init_form_fields();
		$this->init_settings();
		$this->title   = $this->get_option( 'title', __( 'Prodigi shipping', 'prodigi-woo' ) );
		$this->enabled = $this->get_option( 'enabled', 'yes' );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->instance_form_fields = array(
			'title' => array(
				'title'   => __( 'Method title', 'prodigi-woo' ),
				'type'    => 'text',
				'default' => __( 'Prodigi shipping', 'prodigi-woo' ),
			),
		);
	}

	/**
	 * WooCommerce calls this to add rates for the current package.
	 */
	public function calculate_shipping( $package = array() ) {
		$plugin   = Prodigi_Woo_Plugin::instance();
		$settings = $plugin->settings;

		if ( 'yes' !== $settings->get( 'enable_quotes', 'yes' ) || ! $plugin->api->has_key() ) {
			return;
		}

		$items = $this->collect_items( $package );
		if ( empty( $items ) ) {
			return; // nothing Prodigi-fulfilled in this package.
		}

		$destination = $this->destination( $package );
		if ( empty( $destination['countryCode'] ) ) {
			return;
		}

		$rates = $this->fetch_quotes( $settings, $items, $destination );
		foreach ( $rates as $rate ) {
			$this->add_rate( $rate );
		}
	}

	private function collect_items( $package ) {
		$items = array();
		foreach ( (array) $package['contents'] as $line ) {
			$post_id = ! empty( $line['variation_id'] ) ? (int) $line['variation_id'] : (int) $line['product_id'];
			if ( ! Prodigi_Woo_Mapping::is_enabled( $post_id ) ) {
				continue;
			}
			$sku = Prodigi_Woo_Mapping::sku( $post_id );
			if ( '' === $sku ) {
				continue;
			}
			$item = array(
				'sku'    => $sku,
				'copies' => max( 1, (int) $line['quantity'] ),
			);
			$attrs = Prodigi_Woo_Mapping::attributes( $post_id );
			if ( ! empty( $attrs ) ) {
				$item['attributes'] = $attrs;
			}
			$items[] = $item;
		}
		return $items;
	}

	private function destination( $package ) {
		$d = isset( $package['destination'] ) ? $package['destination'] : array();
		return array(
			'countryCode'     => isset( $d['country'] ) ? $d['country'] : '',
			'postalOrZipCode' => isset( $d['postcode'] ) ? $d['postcode'] : '',
		);
	}

	/**
	 * Call /quotes for each shipping method and turn results into WC rates.
	 * Cached by cart+destination signature to avoid hammering the API.
	 */
	private function fetch_quotes( $settings, $items, $destination ) {
		$sig = md5( wp_json_encode( array( $items, $destination, $settings->get( 'mode' ) ) ) );
		$key = 'prodigi_quote_' . $sig;

		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		$payload = array(
			'shippingMethod'         => $settings->get( 'default_shipping', 'Standard' ),
			'destinationCountryCode' => $destination['countryCode'],
			'currencyCode'           => get_woocommerce_currency(),
			'items'                  => $items,
		);

		$res   = Prodigi_Woo_Plugin::instance()->api->create_quote( $payload );
		$rates = array();

		if ( $res['ok'] && ! empty( $res['data']['quotes'] ) ) {
			foreach ( $res['data']['quotes'] as $quote ) {
				$method = isset( $quote['shipmentMethod'] ) ? $quote['shipmentMethod'] : $settings->get( 'default_shipping' );
				$cost   = $this->quote_total( $quote );
				if ( null === $cost ) {
					continue;
				}
				$rates[] = array(
					'id'    => $this->id . ':' . sanitize_title( $method ),
					'label' => sprintf( '%s (%s)', $this->title, $method ),
					'cost'  => $cost,
					'meta_data' => array( Prodigi_Woo_Order_Handler::META_SHIPPING => $method ),
				);
			}
		}

		set_transient( $key, $rates, self::CACHE_TTL );
		return $rates;
	}

	/**
	 * Sum shipping + item costs from a quote into a single shipping figure.
	 * (Item product cost is the merchant's COGS; here we surface shipping only.)
	 */
	private function quote_total( $quote ) {
		if ( isset( $quote['costSummary']['shipping']['amount'] ) ) {
			return (float) $quote['costSummary']['shipping']['amount'];
		}
		if ( isset( $quote['shipments'][0]['cost']['amount'] ) ) {
			return (float) $quote['shipments'][0]['cost']['amount'];
		}
		return null;
	}
}
