<?php
/**
 * Admin screen: WooCommerce → Prodigi Catalogue.
 *
 * Pick a product + sizes; each is checked against GET /products/{sku} so you can
 * confirm it exists and see its real size, paper / attribute options, and
 * required print resolution before mapping it to a WooCommerce variation.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Catalogue_Page {

	const PAGE     = 'prodigi-woo-catalogue';
	const MAX_SKUS = 40;

	/**
	 * Product picker → Prodigi SKU prefix, grouped by family (the framed /
	 * unframed / canvas hierarchy). Paper/material is encoded in the prefix;
	 * the page appends "-{SIZE}". "custom" lets the user paste whole SKUs.
	 *
	 * @return array key => array{label, prefix, group}
	 */
	public static function products() {
		$g_paper  = __( 'Unframed — paper', 'prodigi-woo' );
		$g_framed = __( 'Framed', 'prodigi-woo' );
		$g_canvas = __( 'Canvas', 'prodigi-woo' );
		$g_other  = __( 'Other', 'prodigi-woo' );

		return array(
			'fap'    => array( 'label' => __( 'Enhanced Matte Art', 'prodigi-woo' ), 'prefix' => 'GLOBAL-FAP', 'group' => $g_paper ),
			'hpr'    => array( 'label' => __( 'Hahnemühle Photo Rag', 'prodigi-woo' ), 'prefix' => 'GLOBAL-HPR', 'group' => $g_paper ),
			'hge'    => array( 'label' => __( 'Hahnemühle German Etching', 'prodigi-woo' ), 'prefix' => 'GLOBAL-HGE', 'group' => $g_paper ),
			'cpwp'   => array( 'label' => __( 'Cold Press Watercolour', 'prodigi-woo' ), 'prefix' => 'GLOBAL-CPWP', 'group' => $g_paper ),
			'pap'    => array( 'label' => __( 'Photographic Art Print', 'prodigi-woo' ), 'prefix' => 'GLOBAL-PAP', 'group' => $g_paper ),
			'lpp'    => array( 'label' => __( 'Lustre Photo Paper', 'prodigi-woo' ), 'prefix' => 'GLOBAL-LPP', 'group' => $g_paper ),
			'blp'    => array( 'label' => __( 'Budget Poster', 'prodigi-woo' ), 'prefix' => 'GLOBAL-BLP', 'group' => $g_paper ),
			'pho'    => array( 'label' => __( 'Professional C-Type (Silver Halide)', 'prodigi-woo' ), 'prefix' => 'GLOBAL-PHO', 'group' => $g_paper ),

			'cfp'    => array( 'label' => __( 'Classic Framed Print', 'prodigi-woo' ), 'prefix' => 'GLOBAL-CFP', 'group' => $g_framed ),

			'can19'  => array( 'label' => __( 'Stretched Canvas — 19mm', 'prodigi-woo' ), 'prefix' => 'CAN-19MM-SC', 'group' => $g_canvas ),
			'can38'  => array( 'label' => __( 'Stretched Canvas — 38mm', 'prodigi-woo' ), 'prefix' => 'CAN-38MM-SC', 'group' => $g_canvas ),
			'can44'  => array( 'label' => __( 'Stretched Canvas — 44mm', 'prodigi-woo' ), 'prefix' => 'CAN-44MM-SC', 'group' => $g_canvas ),

			'custom' => array( 'label' => __( 'Custom — paste full SKUs', 'prodigi-woo' ), 'prefix' => '', 'group' => $g_other ),
		);
	}

	/**
	 * Echo <optgroup>/<option> markup for the product picker.
	 *
	 * @param string $selected currently selected key.
	 */
	public static function render_options( $selected = '' ) {
		$by_group = array();
		foreach ( self::products() as $key => $p ) {
			$by_group[ $p['group'] ][ $key ] = $p;
		}
		foreach ( $by_group as $group => $items ) {
			echo '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( $items as $key => $p ) {
				$tail = $p['prefix'] ? ' (' . $p['prefix'] . '-…)' : '';
				echo '<option value="' . esc_attr( $key ) . '" data-prefix="' . esc_attr( $p['prefix'] ) . '" ' . selected( $selected, $key, false ) . '>'
					. esc_html( $p['label'] . $tail ) . '</option>';
			}
			echo '</optgroup>';
		}
	}

	/**
	 * Sizes Prodigi confirmed for Fine Art (Enhanced Matte) + Classic Framed,
	 * offered for both framed and unframed. Inches.
	 *
	 * @return string[]
	 */
	public static function sizes() {
		return array( '12x16', '16x16', '16x20', '16x24', '24x24', '24x30', '24x32', '24x36', '30x30', '30x40', '30x45' );
	}

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
	}

	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Prodigi Catalogue', 'prodigi-woo' ),
			__( 'Prodigi Catalogue', 'prodigi-woo' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$api       = Prodigi_Woo_Plugin::instance()->api;
		$products  = self::products();
		$raw_input = '';
		$product   = 'fap';
		$results   = array();

		if ( isset( $_POST['prodigi_sizes'] ) && check_admin_referer( 'prodigi_woo_catalogue' ) ) {
			$raw_input = (string) wp_unslash( $_POST['prodigi_sizes'] );
			$posted    = isset( $_POST['prodigi_product'] ) ? sanitize_key( wp_unslash( $_POST['prodigi_product'] ) ) : 'fap';
			$product   = isset( $products[ $posted ] ) ? $posted : 'fap';
			$prefix    = $products[ $product ]['prefix'];

			$skus = self::build_skus( $prefix, $raw_input );
			foreach ( $skus as $sku ) {
				$results[] = self::check( $api, $sku );
			}
		}

		$has_key = $api->has_key();
		require PRODIGI_WOO_DIR . 'includes/views/catalogue-page.php';
	}

	/* ----------------------------------------------------------- helpers */

	/**
	 * Build the SKU list. With a prefix each line is a size ("12x16" → "{prefix}-12X16");
	 * empty prefix (custom) treats each line as a full SKU.
	 */
	private static function build_skus( $prefix, $raw ) {
		$parts = preg_split( '/[\r\n,]+/', (string) $raw );
		$out   = array();
		foreach ( (array) $parts as $p ) {
			$p = trim( $p );
			if ( '' === $p ) {
				continue;
			}
			if ( '' === $prefix ) {
				$sku = strtoupper( $p );
			} else {
				$size = strtoupper( preg_replace( '/\s+/', '', $p ) );
				$size = str_replace( array( '×', '*' ), 'X', $size );
				$sku  = $prefix . '-' . $size;
			}
			$out[ $sku ] = $sku;
		}
		return array_slice( array_values( $out ), 0, self::MAX_SKUS );
	}

	/** Query one SKU and normalise the response into a display row. */
	private static function check( $api, $sku ) {
		$res = $api->get_product( $sku );

		if ( empty( $res['ok'] ) ) {
			return array(
				'sku'     => $sku,
				'ok'      => false,
				'message' => $res['error'] ? $res['error'] : __( 'Not found.', 'prodigi-woo' ),
			);
		}

		$product = isset( $res['data']['product'] ) ? $res['data']['product'] : $res['data'];

		return array(
			'sku'         => isset( $product['sku'] ) ? $product['sku'] : $sku,
			'ok'          => true,
			'message'     => isset( $product['description'] ) ? $product['description'] : '',
			'dimensions'  => self::dimensions( $product ),
			'attributes'  => self::attributes( $product ),
			'print_sizes' => self::print_sizes( $product ),
			'ships_to'    => self::ships_to( $product ),
		);
	}

	private static function dimensions( $product ) {
		$d = isset( $product['productDimensions'] ) ? $product['productDimensions'] : null;
		if ( ! is_array( $d ) || ! isset( $d['width'], $d['height'] ) ) {
			return '';
		}
		$units = isset( $d['units'] ) ? $d['units'] : '';
		return trim( $d['width'] . ' x ' . $d['height'] . ' ' . $units );
	}

	private static function attributes( $product ) {
		$attrs = isset( $product['attributes'] ) && is_array( $product['attributes'] ) ? $product['attributes'] : array();
		$out   = array();
		foreach ( $attrs as $name => $values ) {
			$out[ $name ] = is_array( $values ) ? array_map( 'strval', $values ) : array( (string) $values );
		}
		return $out;
	}

	private static function print_sizes( $product ) {
		$variants = isset( $product['variants'] ) && is_array( $product['variants'] ) ? $product['variants'] : array();
		if ( empty( $variants ) ) {
			return array();
		}
		$first = $variants[0];
		$sizes = isset( $first['printAreaSizes'] ) && is_array( $first['printAreaSizes'] ) ? $first['printAreaSizes'] : array();
		$out   = array();
		foreach ( $sizes as $area => $px ) {
			if ( isset( $px['horizontalResolution'], $px['verticalResolution'] ) ) {
				$out[ $area ] = (int) $px['horizontalResolution'] . ' x ' . (int) $px['verticalResolution'] . ' px';
			}
		}
		return $out;
	}

	private static function ships_to( $product ) {
		$variants = isset( $product['variants'] ) && is_array( $product['variants'] ) ? $product['variants'] : array();
		if ( empty( $variants ) || empty( $variants[0]['shipsTo'] ) || ! is_array( $variants[0]['shipsTo'] ) ) {
			return '';
		}
		$n = count( $variants[0]['shipsTo'] );
		/* translators: %d: number of countries */
		return sprintf( _n( '%d country', '%d countries', $n, 'prodigi-woo' ), $n );
	}
}
