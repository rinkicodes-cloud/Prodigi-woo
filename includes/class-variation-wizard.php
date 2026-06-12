<?php
/**
 * Interactive variation generator. Admin picks Sizes + Framing (+ Frame colours
 * when framed); the wizard live-validates every Prodigi SKU, then creates the
 * WooCommerce variations with the right attributes + Prodigi meta. Prices are
 * left blank for the admin to set later.
 *
 * Frame colour is a customer-selectable axis: framed variations are created per
 * Size × Colour. The colour is a Prodigi *attribute* (not part of the SKU), so
 * SKU validation runs once per framed size.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Variation_Wizard {

	const FRAME_ATTR  = 'Frame';
	const SIZE_ATTR   = 'Size';
	const COLOUR_ATTR = 'Frame colour';

	/** @var Prodigi_Woo_Api_Client */
	private $api;

	public function __construct( Prodigi_Woo_Api_Client $api ) {
		$this->api = $api;
	}

	public function hooks() {
		add_action( 'wp_ajax_prodigi_wizard_colors', array( $this, 'ajax_colors' ) );
		add_action( 'wp_ajax_prodigi_wizard_validate', array( $this, 'ajax_validate' ) );
		add_action( 'wp_ajax_prodigi_wizard_generate', array( $this, 'ajax_generate' ) );
	}

	/* ------------------------------------------------------------ security */

	private function guard() {
		check_ajax_referer( 'prodigi_woo_wizard', 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'prodigi-woo' ) ), 403 );
		}
	}

	/* ----------------------------------------------------------- colours */

	/**
	 * Live Classic-Frame colour options from Prodigi. The bare `GLOBAL-CFP`
	 * prefix 404s — the products endpoint needs a full SKU, so probe a real
	 * framed SKU (first confirmed size) and read its `color` attribute options.
	 */
	public function ajax_colors() {
		$this->guard();
		$sizes = Prodigi_Woo_Catalogue_Page::sizes();
		$probe = 'GLOBAL-CFP-' . strtoupper( reset( $sizes ) ?: '16X24' );
		$res   = $this->api->get_product( $probe );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		$product = isset( $res['data']['product'] ) ? $res['data']['product'] : $res['data'];
		$colours = array();
		if ( isset( $product['attributes']['color'] ) && is_array( $product['attributes']['color'] ) ) {
			$colours = array_values( array_map( 'strval', $product['attributes']['color'] ) );
		}
		wp_send_json_success( array( 'colors' => $colours ) );
	}

	/* ---------------------------------------------------------- validate */

	/** Validate a list of SKUs against Prodigi. Returns sku => {ok,message}. */
	public function ajax_validate() {
		$this->guard();
		$skus = isset( $_POST['skus'] ) ? (array) wp_unslash( $_POST['skus'] ) : array();
		$out  = array();
		foreach ( $skus as $sku ) {
			$sku = sanitize_text_field( $sku );
			if ( '' === $sku || isset( $out[ $sku ] ) ) {
				continue;
			}
			$res = $this->api->get_product( $sku );
			if ( $res['ok'] ) {
				$product = isset( $res['data']['product'] ) ? $res['data']['product'] : $res['data'];
				$desc    = isset( $product['description'] ) ? $product['description'] : $sku;
				$out[ $sku ] = array( 'ok' => true, 'message' => (string) $desc );
			} else {
				$out[ $sku ] = array( 'ok' => false, 'message' => (string) $res['error'] );
			}
		}
		wp_send_json_success( array( 'results' => $out ) );
	}

	/* ---------------------------------------------------------- generate */

	public function ajax_generate() {
		$this->guard();

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product.', 'prodigi-woo' ) ) );
		}

		$sizes    = $this->clean_sizes( isset( $_POST['sizes'] ) ? (array) wp_unslash( $_POST['sizes'] ) : array() );
		$framings = $this->clean_framings( isset( $_POST['framings'] ) ? (array) wp_unslash( $_POST['framings'] ) : array() );
		$colours  = $this->clean_colours( isset( $_POST['colors'] ) ? (array) wp_unslash( $_POST['colors'] ) : array() );

		// "framing|size" combos to skip (their SKU failed validation).
		$skip = array();
		if ( isset( $_POST['skip'] ) ) {
			foreach ( (array) wp_unslash( $_POST['skip'] ) as $k ) {
				$skip[ sanitize_text_field( $k ) ] = true;
			}
		}

		if ( empty( $sizes ) || empty( $framings ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick at least one size and one framing option.', 'prodigi-woo' ) ) );
		}
		if ( in_array( 'framed', $framings, true ) && empty( $colours ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick at least one frame colour for framed prints.', 'prodigi-woo' ) ) );
		}

		// Paper (single per product) — chosen in the wizard. Stored for reference.
		$paper = $this->clean_paper( isset( $_POST['paper'] ) ? wp_unslash( $_POST['paper'] ) : '' );
		update_post_meta( $product_id, Prodigi_Woo_Mapping::META_PAPER, $paper );

		// Ensure the product is variable.
		wp_set_object_terms( $product_id, 'variable', 'product_type' );

		// Optionally wipe existing variations before regenerating.
		$deleted = 0;
		$replace = ! empty( $_POST['replace'] );
		if ( $replace ) {
			$deleted = $this->delete_variations( $product_id );
		}

		$product = wc_get_product( $product_id ); // reload as variable
		// On replace, the attributes are regenerated to exactly match the selection
		// (options overwritten, not merged); otherwise new values are merged in.
		$this->ensure_attributes( $product, $sizes, $framings, $colours, $replace );

		$products     = Prodigi_Woo_Catalogue_Page::products();
		$paper_prefix = isset( $products[ $paper ]['prefix'] ) ? $products[ $paper ]['prefix'] : 'GLOBAL-FAP';
		$cfp_paper    = $this->cfp_paper_type( $paper ); // framed paperType code, or ''
		$existing     = $this->existing_combos( $product_id );

		$created  = 0;
		$skipped  = 0;
		$messages = array();

		$excluded = 0;
		foreach ( $framings as $framing ) {
			$colour_set = ( 'framed' === $framing ) ? $colours : array( '' );
			foreach ( $sizes as $size ) {
				// Skip a whole framing+size whose SKU failed validation.
				if ( isset( $skip[ $framing . '|' . $size ] ) ) {
					$excluded += count( $colour_set );
					continue;
				}
				foreach ( $colour_set as $colour ) {
					$key = $framing . '|' . $size . '|' . $colour;
					if ( isset( $existing[ $key ] ) ) {
						$skipped++;
						continue;
					}
					$sku = ( 'framed' === $framing )
						? 'GLOBAL-CFP-' . $this->size_token( $size )
						: $paper_prefix . '-' . $this->size_token( $size );

					$this->create_variation( $product_id, $framing, $size, $colour, $sku, $cfp_paper );
					$existing[ $key ] = true;
					$created++;
				}
			}
		}

		// Recalculate the variable product's price range etc.
		if ( class_exists( 'WC_Product_Variable' ) ) {
			WC_Product_Variable::sync( $product_id );
		}
		wc_delete_product_transients( $product_id );

		// Diagnostic: log what arrived + the parent Frame-colour options that were
		// actually persisted, so a "missing colours" issue is visible in the log.
		$saved   = wc_get_product( $product_id );
		$saved_c = array();
		if ( $saved ) {
			$attrs2 = $saved->get_attributes();
			$ckey   = sanitize_title( self::COLOUR_ATTR );
			if ( isset( $attrs2[ $ckey ] ) && $attrs2[ $ckey ] instanceof WC_Product_Attribute ) {
				$saved_c = $attrs2[ $ckey ]->get_options();
			}
		}
		if ( class_exists( 'Prodigi_Woo_Logger' ) ) {
			Prodigi_Woo_Logger::log(
				array(
					'context'  => Prodigi_Woo_Logger::CTX_VALIDATE,
					'endpoint' => '/wizard/generate',
					'ok'       => true,
					'message'  => sprintf(
						'Wizard generate (replace=%s): colours received [%s]; parent Frame-colour options saved [%s]; created %d.',
						$replace ? '1' : '0',
						implode( ', ', $colours ),
						implode( ', ', $saved_c ),
						$created
					),
				)
			);
		}

		wp_send_json_success(
			array(
				'colourCount' => count( $saved_c ),
				'created'  => $created,
				'skipped'  => $skipped,
				'excluded' => $excluded,
				'deleted'  => $deleted,
				'message'  => sprintf(
					/* translators: 1: created, 2: skipped, 3: excluded, 4: deleted, 5: colours */
					__( 'Created %1$d; skipped %2$d; excluded %3$d; deleted %4$d. Frame-colour options now: %5$d.', 'prodigi-woo' ),
					$created,
					$skipped,
					$excluded,
					$deleted,
					count( $saved_c )
				),
				'messages' => $messages,
			)
		);
	}

	/* ------------------------------------------------------------ helpers */

	private function clean_sizes( array $in ) {
		$allowed = Prodigi_Woo_Catalogue_Page::sizes();
		$out     = array();
		foreach ( $in as $s ) {
			$s = sanitize_text_field( $s );
			if ( in_array( $s, $allowed, true ) ) {
				$out[] = $s;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function clean_framings( array $in ) {
		$out = array();
		foreach ( $in as $f ) {
			$f = sanitize_key( $f );
			if ( in_array( $f, array( 'unframed', 'framed' ), true ) ) {
				$out[] = $f;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function clean_colours( array $in ) {
		$out = array();
		foreach ( $in as $c ) {
			$c = sanitize_text_field( $c );
			if ( '' !== $c ) {
				$out[] = $c;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** "12x16" -> "12X16" for the SKU token. */
	private function size_token( $size ) {
		$size = strtoupper( preg_replace( '/\s+/', '', (string) $size ) );
		return str_replace( array( '×', '*' ), 'X', $size );
	}

	/** Validate the chosen paper key against the unframed paper lines. */
	private function clean_paper( $key ) {
		$key      = sanitize_key( $key );
		$products = Prodigi_Woo_Catalogue_Page::products();
		if ( isset( $products[ $key ]['prefix'] ) && 0 === strpos( (string) $products[ $key ]['prefix'], 'GLOBAL-' ) && 'cfp' !== $key ) {
			return $key;
		}
		return 'fap';
	}

	/**
	 * Map a paper key to the Classic Frame `paperType` attribute code, for papers
	 * the framed line supports. Unsupported papers return '' → Prodigi uses its
	 * default framed paper (EMA).
	 */
	private function cfp_paper_type( $key ) {
		$map = array(
			'fap'  => 'EMA',  // Enhanced Matte Art
			'hpr'  => 'HPR',  // Hahnemühle Photo Rag
			'hge'  => 'HGE',  // Hahnemühle German Etching
			'cpwp' => 'CPWP', // Cold Press Watercolour
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : '';
	}

	/**
	 * Create/update the Frame, Size and (when framed) Frame colour product
	 * attributes, all used for variations. Preserves any other attributes.
	 */
	private function ensure_attributes( $product, array $sizes, array $framings, array $colours, $replace = false ) {
		$attributes = $product->get_attributes();

		$frame_opts = array();
		if ( in_array( 'unframed', $framings, true ) ) {
			$frame_opts[] = 'Unframed';
		}
		if ( in_array( 'framed', $framings, true ) ) {
			$frame_opts[] = 'Framed';
		}

		$this->upsert_attribute( $attributes, self::FRAME_ATTR, $frame_opts, $replace );
		$this->upsert_attribute( $attributes, self::SIZE_ATTR, $sizes, $replace );
		if ( in_array( 'framed', $framings, true ) ) {
			$this->upsert_attribute( $attributes, self::COLOUR_ATTR, $colours, $replace );
		} elseif ( $replace ) {
			// No framed prints this run — drop the colour axis entirely.
			unset( $attributes[ sanitize_title( self::COLOUR_ATTR ) ] );
		}

		$product->set_attributes( $attributes );
		$product->save();
	}

	/**
	 * Create/update one variation attribute. On $replace the options are set to
	 * exactly $options (regenerated); otherwise new values are merged into any
	 * existing ones.
	 */
	private function upsert_attribute( array &$attributes, $name, array $options, $replace = false ) {
		$key = sanitize_title( $name );
		$attr = isset( $attributes[ $key ] ) && $attributes[ $key ] instanceof WC_Product_Attribute
			? $attributes[ $key ]
			: new WC_Product_Attribute();
		if ( $replace ) {
			$final = array_values( array_unique( $options ) );
		} else {
			$final = array_values( array_unique( array_merge( (array) $attr->get_options(), $options ) ) );
		}
		$attr->set_id( 0 ); // custom (non-taxonomy) attribute
		$attr->set_name( $name );
		$attr->set_options( $final );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$attributes[ $key ] = $attr;
	}

	/** Delete every variation of a product. Returns the count removed. */
	private function delete_variations( $product_id ) {
		$count   = 0;
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return 0;
		}
		foreach ( $product->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v ) {
				$v->delete( true ); // force delete (skip trash)
				$count++;
			}
		}
		return $count;
	}

	/** Map of existing "framing|size|colour" keys for skip-on-duplicate. */
	private function existing_combos( $product_id ) {
		$out     = array();
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return $out;
		}
		foreach ( $product->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v ) {
				continue;
			}
			$attrs   = $v->get_attributes();
			$frame   = strtolower( (string) ( $attrs[ sanitize_title( self::FRAME_ATTR ) ] ?? '' ) );
			$framing = ( false !== strpos( $frame, 'fram' ) && false === strpos( $frame, 'un' ) ) ? 'framed' : ( $frame ? 'unframed' : '' );
			$size    = (string) ( $attrs[ sanitize_title( self::SIZE_ATTR ) ] ?? '' );
			$colour  = (string) ( $attrs[ sanitize_title( self::COLOUR_ATTR ) ] ?? '' );
			if ( '' === $framing || '' === $size ) {
				continue;
			}
			$out[ $framing . '|' . $size . '|' . $colour ] = true;
		}
		return $out;
	}

	/** Create one variation with Woo attributes + Prodigi meta (price blank). */
	private function create_variation( $product_id, $framing, $size, $colour, $sku, $cfp_paper ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product_id );

		$attrs = array(
			sanitize_title( self::FRAME_ATTR ) => ( 'framed' === $framing ) ? 'Framed' : 'Unframed',
			sanitize_title( self::SIZE_ATTR )  => $size,
		);
		// Frame colour axis: framed = chosen colour; unframed = "Any" (empty).
		$attrs[ sanitize_title( self::COLOUR_ATTR ) ] = ( 'framed' === $framing ) ? $colour : '';

		$variation->set_attributes( $attrs );
		$variation->set_status( 'publish' );
		$variation->set_manage_stock( false );
		$variation->set_stock_status( 'instock' );
		// Price intentionally left blank — admin sets it later.
		$variation_id = $variation->save();

		if ( ! $variation_id ) {
			return 0;
		}

		// WooCommerce's CRUD slugifies custom-attribute values, which breaks
		// multi-word options (e.g. "dark grey" -> "dark-grey" no longer matches the
		// parent option). Write the attribute meta RAW so every colour matches.
		update_post_meta( $variation_id, 'attribute_' . sanitize_title( self::FRAME_ATTR ), $attrs[ sanitize_title( self::FRAME_ATTR ) ] );
		update_post_meta( $variation_id, 'attribute_' . sanitize_title( self::SIZE_ATTR ), $attrs[ sanitize_title( self::SIZE_ATTR ) ] );
		update_post_meta( $variation_id, 'attribute_' . sanitize_title( self::COLOUR_ATTR ), $attrs[ sanitize_title( self::COLOUR_ATTR ) ] );

		update_post_meta( $variation_id, Prodigi_Woo_Mapping::META_FRAMING, $framing );
		update_post_meta( $variation_id, Prodigi_Woo_Mapping::META_SKU, $sku );

		if ( 'framed' === $framing ) {
			// Glaze/mount use Prodigi defaults — we only set colour + (when the
			// chosen paper is supported on the frame) the paperType.
			$attributes = array();
			if ( '' !== $colour ) {
				$attributes['color'] = $colour;
			}
			if ( '' !== $cfp_paper ) {
				$attributes['paperType'] = $cfp_paper;
			}
			if ( ! empty( $attributes ) ) {
				update_post_meta( $variation_id, Prodigi_Woo_Mapping::META_ATTRIBUTES, wp_json_encode( $attributes ) );
			}
		}

		return $variation_id;
	}
}
