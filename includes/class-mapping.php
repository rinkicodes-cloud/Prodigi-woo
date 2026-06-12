<?php
/**
 * Resolves the Prodigi mapping for a product/variation and builds order items.
 *
 * Meta model (stored on the variation post, or the product post for simple
 * products):
 *   _prodigi_enabled     yes|''      route this product to Prodigi
 *   _prodigi_sku         string      Prodigi blank-product SKU
 *   _prodigi_attributes  json        {"paperType":"MGP","frame":"black"}
 *   _prodigi_sizing      string      fillPrintArea|fitPrintArea|stretchToPrintArea
 *   _prodigi_print_area  string      default
 *   _prodigi_asset_file  string      filename in the private dir (Asset_Store)
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Mapping {

	const META_ENABLED    = '_prodigi_enabled';
	const META_SKU        = '_prodigi_sku';
	const META_ATTRIBUTES = '_prodigi_attributes';
	const META_SIZING     = '_prodigi_sizing';
	const META_PRINT_AREA = '_prodigi_print_area';
	const META_PAPER          = '_prodigi_paper';          // global: selected paper key
	const META_FRAMING        = '_prodigi_framing';        // variant: unframed|framed
	const META_FRAME_DEFAULTS = '_prodigi_frame_defaults'; // global: framed attrs JSON
	const META_PAIR           = '_prodigi_pair_id';        // storefront: paired product (original<->print)
	const META_HIDE_ARCHIVE   = '_prodigi_hide_archive';   // storefront: 'yes' = hide from shop loop (paired original)

	/**
	 * For a Woo order line item, return the post id that carries Prodigi meta
	 * (the variation if set, else the product).
	 */
	public static function asset_id_for_item( $item ) {
		$variation_id = (int) $item->get_variation_id();
		return $variation_id ? $variation_id : (int) $item->get_product_id();
	}

	/**
	 * Resolution chain for a line item: variation first, then parent product.
	 * Lets a variable product hold shared settings (file, sizing, Fulfil flag)
	 * on the parent while each size variation only overrides the SKU.
	 *
	 * @return int[]
	 */
	public static function resolve_post_ids( $item ) {
		$vid = (int) $item->get_variation_id();
		$pid = (int) $item->get_product_id();
		return $vid ? array( $vid, $pid ) : array( $pid );
	}

	/** First non-empty value of $key across the resolution chain. */
	private static function meta_first( array $ids, $key ) {
		foreach ( $ids as $id ) {
			$v = get_post_meta( $id, $key, true );
			if ( '' !== $v && null !== $v && false !== $v ) {
				return $v;
			}
		}
		return '';
	}

	public static function is_enabled( $post_id ) {
		return 'yes' === get_post_meta( $post_id, self::META_ENABLED, true );
	}

	/** Paired counterpart product id (original<->print), or 0 if none. */
	public static function pair_id( $post_id ) {
		return (int) get_post_meta( $post_id, self::META_PAIR, true );
	}

	/**
	 * Is this the PRINTS side? True when the product is Prodigi-enabled (Fulfil on)
	 * at the product or any variation level. Otherwise it's the ORIGINAL side.
	 */
	public static function is_print_side( $post_id ) {
		if ( self::is_enabled( $post_id ) ) {
			return true;
		}
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post_id );
			if ( $product && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child_id ) {
					if ( self::is_enabled( $child_id ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	public static function sku( $post_id ) {
		return (string) get_post_meta( $post_id, self::META_SKU, true );
	}

	public static function attributes( $post_id ) {
		$raw = get_post_meta( $post_id, self::META_ATTRIBUTES, true );
		if ( ! $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	public static function sizing( $post_id ) {
		$v = get_post_meta( $post_id, self::META_SIZING, true );
		return $v ? $v : Prodigi_Woo_Plugin::instance()->settings->get( 'default_sizing', 'fillPrintArea' );
	}

	public static function print_area( $post_id ) {
		$v = get_post_meta( $post_id, self::META_PRINT_AREA, true );
		return $v ? $v : 'default';
	}

	/**
	 * Build a single Prodigi order item from a Woo line item.
	 * Returns null if the product is not Prodigi-enabled / has no SKU/asset.
	 *
	 * @return array|null
	 */
	public static function build_order_item( $item ) {
		$ids = self::resolve_post_ids( $item );

		// Enabled if any level (variation or parent) opts in.
		$enabled = false;
		foreach ( $ids as $id ) {
			if ( self::is_enabled( $id ) ) {
				$enabled = true;
				break;
			}
		}
		if ( ! $enabled ) {
			return null;
		}

		// SKU: explicit meta wins (manual override); otherwise auto-derive from
		// the variation's Framing + Size attributes + the parent's Paper.
		$sku = self::meta_first( $ids, self::META_SKU );
		if ( '' === $sku ) {
			$sku = self::derive_sku( $item, $ids );
		}
		if ( '' === $sku ) {
			return null;
		}

		// Print file: use whichever level actually holds it (parent = shared art).
		$asset_post_id = 0;
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, Prodigi_Woo_Asset_Store::META_FILE, true ) ) {
				$asset_post_id = $id;
				break;
			}
		}
		if ( ! $asset_post_id ) {
			return null; // no print file anywhere => cannot fulfil.
		}

		$sizing     = self::meta_first( $ids, self::META_SIZING );
		$sizing     = $sizing ? $sizing : Prodigi_Woo_Plugin::instance()->settings->get( 'default_sizing', 'fillPrintArea' );
		$print_area = self::meta_first( $ids, self::META_PRINT_AREA );
		$print_area = $print_area ? $print_area : 'default';

		// Attributes: per-item override wins; otherwise, for framed (CFP) items,
		// fall back to the product's global frame defaults.
		$attr_raw = self::meta_first( $ids, self::META_ATTRIBUTES );
		if ( '' === $attr_raw && false !== strpos( $sku, 'GLOBAL-CFP' ) ) {
			$attr_raw = self::meta_first( $ids, self::META_FRAME_DEFAULTS );
		}
		$attributes = $attr_raw ? json_decode( $attr_raw, true ) : array();
		$attributes = is_array( $attributes ) ? $attributes : array();

		$prodigi_item = array(
			'sku'    => $sku,
			'copies' => max( 1, (int) $item->get_quantity() ),
			'sizing' => $sizing,
			'assets' => array(
				array(
					'printArea' => $print_area,
					'url'       => Prodigi_Woo_Asset_Store::signed_url( $asset_post_id ),
				),
			),
		);
		if ( ! empty( $attributes ) ) {
			$prodigi_item['attributes'] = $attributes;
		}
		return $prodigi_item;
	}

	/**
	 * Auto-derive a SKU from a variation's Framing + Size attributes plus the
	 * parent product's Paper. Returns '' if it can't (e.g. simple product, or
	 * missing attributes).
	 */
	private static function derive_sku( $item, array $ids ) {
		$variation_id = (int) $item->get_variation_id();
		if ( ! $variation_id || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) {
			return '';
		}

		// Variation attributes: keys like 'framing'/'pa_framing', 'size'/'pa_size'.
		$framing = '';
		$size    = '';
		foreach ( (array) $variation->get_attributes() as $key => $value ) {
			$k = strtolower( (string) $key );
			$v = strtolower( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			// 'frame' / 'framing' = the framing axis, but NOT 'frame-colour'.
			if ( false !== strpos( $k, 'fram' ) && false === strpos( $k, 'colour' ) && false === strpos( $k, 'color' ) ) {
				$framing = ( false !== strpos( $v, 'fram' ) && false === strpos( $v, 'un' ) ) ? 'framed' : 'unframed';
			} elseif ( false !== strpos( $k, 'size' ) ) {
				$size = $value;
			}
		}
		if ( '' === $size ) {
			return '';
		}

		// Normalise the size token: "16 x 24" / "16×24" → "16X24".
		$size = strtoupper( preg_replace( '/\s+/', '', (string) $size ) );
		$size = str_replace( array( '×', '*' ), 'X', $size );

		// Paper prefix from the parent product's global Paper choice.
		$paper_key = '';
		foreach ( $ids as $id ) {
			$pk = get_post_meta( $id, self::META_PAPER, true );
			if ( $pk ) {
				$paper_key = $pk;
				break;
			}
		}
		$prefix = self::prefix_for_paper( $paper_key );

		// Framed overrides the paper line with the Classic Frame line.
		if ( 'framed' === $framing ) {
			$prefix = 'GLOBAL-CFP';
		}
		if ( '' === $prefix ) {
			return '';
		}
		return $prefix . '-' . $size;
	}

	/** Resolve a stored paper key (e.g. "fap") to its SKU prefix. */
	private static function prefix_for_paper( $paper_key ) {
		if ( ! class_exists( 'Prodigi_Woo_Catalogue_Page' ) ) {
			return $paper_key ? '' : 'GLOBAL-FAP';
		}
		$products = Prodigi_Woo_Catalogue_Page::products();
		if ( $paper_key && isset( $products[ $paper_key ]['prefix'] ) ) {
			return $products[ $paper_key ]['prefix'];
		}
		return 'GLOBAL-FAP'; // sensible default = Enhanced Matte.
	}

	/**
	 * Validation helper: does this post have everything needed to be ordered?
	 *
	 * @return array{ok:bool,issues:string[]}
	 */
	public static function readiness( $post_id ) {
		$issues = array();
		if ( ! self::is_enabled( $post_id ) ) {
			$issues[] = __( 'Prodigi fulfilment is disabled.', 'prodigi-woo' );
		}
		if ( '' === self::sku( $post_id ) ) {
			$issues[] = __( 'No Prodigi SKU set.', 'prodigi-woo' );
		}
		if ( ! get_post_meta( $post_id, Prodigi_Woo_Asset_Store::META_FILE, true ) ) {
			$issues[] = __( 'No print file uploaded.', 'prodigi-woo' );
		}
		return array(
			'ok'     => empty( $issues ),
			'issues' => $issues,
		);
	}
}
