<?php
/**
 * Adds Prodigi mapping fields to the product editor (simple + variations),
 * persists them, and powers the "Validate SKU" AJAX button.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Product_Admin {

	/** @var Prodigi_Woo_Api_Client */
	private $api;

	/** @var Prodigi_Woo_Asset_Store */
	private $assets;

	public function __construct( Prodigi_Woo_Api_Client $api, Prodigi_Woo_Asset_Store $assets ) {
		$this->api    = $api;
		$this->assets = $assets;
	}

	public function hooks() {
		// Simple product (General tab).
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'simple_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_simple' ) );

		// Variations.
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );

		// Validate SKU AJAX.
		add_action( 'wp_ajax_prodigi_validate_sku', array( $this, 'ajax_validate_sku' ) );
	}

	/* --------------------------------------------------------------- views */

	public function simple_fields() {
		global $post;
		// Paired artwork — both simple (original) and variable (print). This is the
		// only Prodigi field a simple/original product needs.
		echo '<div class="options_group prodigi-options show_if_simple show_if_variable">';
		$this->render_pair_field( $post->ID, '', null );
		echo '</div>';
		// Full Prodigi fulfilment fields (paper, frame defaults, artwork, the
		// variation generator) — variable products only. Originals are physical.
		echo '<div class="options_group prodigi-options show_if_variable">';
		$this->render_global_fields( $post->ID, '', null );
		echo '</div>';
	}

	/** Paired-artwork dropdown (ORIGINAL/PRINTS storefront tabs). Product-level. */
	private function render_pair_field( $post_id, $suffix, $loop = null ) {
		$wrap = ( '' !== $suffix ) ? 'form-row form-row-full' : '';
		$name = $this->namer( $suffix );
		$fid  = $this->ider( $loop );

		$pair_id = (int) get_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAIR, true );
		echo '<p class="form-field ' . esc_attr( $wrap ) . '">';
		echo '<label for="' . esc_attr( $fid( 'pair_id' ) ) . '">' . esc_html__( 'Paired artwork', 'prodigi-woo' ) . '</label>';
		echo '<select id="' . esc_attr( $fid( 'pair_id' ) ) . '" name="' . esc_attr( $name( 'prodigi_pair_id' ) ) . '" class="prodigi-pair-select" style="width:50%;">';
		echo '<option value="0">' . esc_html__( '— None —', 'prodigi-woo' ) . '</option>';
		foreach ( $this->pairable_products( $post_id ) as $opt_id => $opt_title ) {
			echo '<option value="' . esc_attr( $opt_id ) . '" ' . selected( $pair_id, $opt_id, false ) . '>' . esc_html( $opt_title ) . '</option>';
		}
		echo '</select>';
		echo '<span class="description">' . esc_html__( 'The other side of this artwork — links the ORIGINAL and PRINTS tabs on the storefront. Set on either product; the link is mirrored automatically.', 'prodigi-woo' ) . '</span>';
		echo '</p>';
	}

	public function variation_fields( $loop, $variation_data, $variation ) {
		echo '<div class="prodigi-options prodigi-options--variation">';
		$this->render_variant_fields( $variation->ID, '[' . $loop . ']', $loop );
		echo '</div>';
	}

	/**
	 * Published products that can be paired (all except the current one),
	 * as id => "Title (#id)", ordered by title.
	 *
	 * @return array<int,string>
	 */
	private function pairable_products( $exclude_id ) {
		$posts = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 300,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'exclude'        => array( (int) $exclude_id ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $posts as $pid ) {
			$out[ (int) $pid ] = get_the_title( $pid ) . ' (#' . (int) $pid . ')';
		}
		return $out;
	}

	private function namer( $suffix ) {
		return static function ( $base ) use ( $suffix ) {
			return $suffix ? $base . $suffix : $base;
		};
	}

	private function ider( $loop ) {
		return static function ( $base ) use ( $loop ) {
			return 'prodigi_' . $base . ( null !== $loop ? '_' . $loop : '' );
		};
	}

	/**
	 * GLOBAL fields (parent product / simple): Fulfil, Paper, Sizing, artwork.
	 * These apply to the whole product and are inherited by every variation.
	 */
	private function render_global_fields( $post_id, $suffix, $loop = null ) {
		$enabled    = Prodigi_Woo_Mapping::is_enabled( $post_id );
		$sizing     = get_post_meta( $post_id, Prodigi_Woo_Mapping::META_SIZING, true );
		$asset_file = get_post_meta( $post_id, Prodigi_Woo_Asset_Store::META_FILE, true );
		$wrap       = ( '' !== $suffix ) ? 'form-row form-row-full' : '';
		$name       = $this->namer( $suffix );
		$fid        = $this->ider( $loop );

		echo '<p class="form-field ' . esc_attr( $wrap ) . ' prodigi-heading"><strong>' . esc_html__( 'Prodigi — applies to all variations', 'prodigi-woo' ) . '</strong></p>';

		woocommerce_wp_checkbox(
			array(
				'id'            => $fid( 'enabled' ),
				'name'          => $name( 'prodigi_enabled' ),
				'value'         => $enabled ? 'yes' : 'no',
				'label'         => __( 'Fulfil with Prodigi', 'prodigi-woo' ),
				'description'   => __( 'Send this product to Prodigi for printing when the order is paid.', 'prodigi-woo' ),
				'wrapper_class' => $wrap,
			)
		);

		woocommerce_wp_select(
			array(
				'id'            => $fid( 'sizing' ),
				'name'          => $name( 'prodigi_sizing' ),
				'value'         => $sizing ? $sizing : 'fillPrintArea',
				'label'         => __( 'Sizing', 'prodigi-woo' ),
				'options'       => array(
					'fillPrintArea'      => __( 'Fill print area', 'prodigi-woo' ),
					'fitPrintArea'       => __( 'Fit print area', 'prodigi-woo' ),
					'stretchToPrintArea' => __( 'Stretch to print area', 'prodigi-woo' ),
				),
				'wrapper_class' => $wrap,
			)
		);

		// Print-file uploader (global artwork).
		echo '<p class="form-field prodigi-asset-field ' . esc_attr( $wrap ) . '">';
		echo '<label>' . esc_html__( 'High-res print file', 'prodigi-woo' ) . '</label>';
		echo '<input type="hidden" class="prodigi-asset-input" name="' . esc_attr( $name( 'prodigi_asset_file' ) ) . '" value="' . esc_attr( $asset_file ) . '" />';
		echo '<span class="prodigi-asset-current ' . ( $asset_file ? 'is-set' : '' ) . '">' . ( $asset_file ? esc_html( $asset_file ) : esc_html__( 'No file uploaded', 'prodigi-woo' ) ) . '</span> ';
		echo '<input type="file" class="prodigi-asset-file" accept=".jpg,.jpeg,.png,.tif,.tiff,.pdf" /> ';
		echo '<button type="button" class="button prodigi-upload">' . esc_html__( 'Upload', 'prodigi-woo' ) . '</button> ';
		echo '<span class="prodigi-upload-status"></span>';
		echo '<span class="description">' . esc_html__( 'Sent privately to Prodigi for printing (~300 DPI recommended). Not shown on the storefront.', 'prodigi-woo' ) . '</span>';
		echo '</p>';

		// Variation generator (wizard) — builds Frame/Size/Colour variations.
		echo '<p class="form-field ' . esc_attr( $wrap ) . '">';
		echo '<label>' . esc_html__( 'Variations', 'prodigi-woo' ) . '</label>';
		echo '<button type="button" class="button button-primary prodigi-wizard-open" data-product="' . esc_attr( $post_id ) . '">' . esc_html__( 'Generate Prodigi variations', 'prodigi-woo' ) . '</button>';
		echo '<span class="description">' . esc_html__( 'Pick sizes + framing (and frame colours), validate the SKUs, then auto-create the variations. Prices are left blank for you to set.', 'prodigi-woo' ) . '</span>';
		echo '</p>';

		// Wizard modal mount (built by admin.js). One per page.
		echo '<div id="prodigi-wizard-modal" class="prodigi-wizard-modal" style="display:none;"></div>';

		// Product's stored paper key (set by the wizard) — lets the per-variation
		// manual builder resolve the unframed SKU prefix without a Paper dropdown.
		$paper_key = get_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAPER, true );
		echo '<input type="hidden" id="prodigi_product_paper" value="' . esc_attr( $paper_key ? $paper_key : 'fap' ) . '" />';
	}

	/**
	 * VARIANT fields (each variation / simple): Framing + Size builder, SKU,
	 * Validate, and the resolved attributes (frame colour / glaze / paper finish).
	 */
	private function render_variant_fields( $post_id, $suffix, $loop = null ) {
		$sku        = Prodigi_Woo_Mapping::sku( $post_id );
		$attributes = get_post_meta( $post_id, Prodigi_Woo_Mapping::META_ATTRIBUTES, true );
		$wrap       = ( '' !== $suffix ) ? 'form-row form-row-full' : '';
		$name       = $this->namer( $suffix );
		$fid        = $this->ider( $loop );

		// The wizard generates the SKU from the variation's Frame/Size attributes +
		// the product's Paper, so no per-variation builder is needed. We show the
		// SKU read-only-ish (editable for rare manual overrides) and round-trip the
		// stored Prodigi attributes so saving the variation never wipes them.
		woocommerce_wp_text_input(
			array(
				'id'            => $fid( 'sku' ),
				'name'          => $name( 'prodigi_sku' ),
				'value'         => $sku,
				'label'         => __( 'Prodigi SKU', 'prodigi-woo' ),
				'placeholder'   => __( 'Auto-generated by the wizard', 'prodigi-woo' ),
				'class'         => 'prodigi-sku',
				'wrapper_class' => $wrap,
				'desc_tip'      => true,
				'description'   => __( 'Set automatically by "Generate Prodigi variations". Leave blank to auto-derive from this variation\'s Frame + Size; edit only to override.', 'prodigi-woo' ),
			)
		);

		echo '<input type="hidden" id="' . esc_attr( $fid( 'attributes' ) ) . '" name="' . esc_attr( $name( 'prodigi_attributes' ) ) . '" value="' . esc_attr( $attributes ) . '" />';
	}

	/* --------------------------------------------------------------- save */

	public function save_simple( $post_id ) {
		// woocommerce_process_product_meta runs after nonce checks in WC core.
		$this->persist( $post_id, $_POST, '' ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function save_variation( $variation_id, $i ) {
		$this->persist( $variation_id, $_POST, $i ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Persist fields. For variations, values arrive as arrays indexed by $i.
	 */
	private function persist( $post_id, $src, $i ) {
		$get = static function ( $key ) use ( $src, $i ) {
			if ( '' === $i || null === $i ) {
				return isset( $src[ $key ] ) ? $src[ $key ] : null;
			}
			return isset( $src[ $key ][ $i ] ) ? $src[ $key ][ $i ] : null;
		};

		// Enabled (checkbox absent => not enabled).
		$enabled = $get( 'prodigi_enabled' );
		update_post_meta( $post_id, Prodigi_Woo_Mapping::META_ENABLED, 'yes' === $enabled ? 'yes' : '' );

		update_post_meta( $post_id, Prodigi_Woo_Mapping::META_SKU, sanitize_text_field( wp_unslash( (string) $get( 'prodigi_sku' ) ) ) );

		$sizing  = sanitize_text_field( (string) $get( 'prodigi_sizing' ) );
		$allowed = array( 'fillPrintArea', 'fitPrintArea', 'stretchToPrintArea' );
		update_post_meta( $post_id, Prodigi_Woo_Mapping::META_SIZING, in_array( $sizing, $allowed, true ) ? $sizing : 'fillPrintArea' );

		update_post_meta( $post_id, Prodigi_Woo_Mapping::META_PRINT_AREA, sanitize_text_field( (string) $get( 'prodigi_print_area' ) ) );

		// Paper (global) — store the selected product-line key.
		$paper = $get( 'prodigi_paper' );
		if ( null !== $paper ) {
			update_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAPER, sanitize_key( (string) $paper ) );
		}

		// Framing (variant) — unframed|framed.
		$framing = sanitize_key( (string) $get( 'prodigi_framing' ) );
		if ( in_array( $framing, array( 'unframed', 'framed' ), true ) ) {
			update_post_meta( $post_id, Prodigi_Woo_Mapping::META_FRAMING, $framing );
		}

		// Frame defaults (global) — store valid JSON only.
		$fd = $get( 'prodigi_frame_defaults' );
		if ( null !== $fd ) {
			$fd_raw = trim( (string) wp_unslash( $fd ) );
			if ( '' === $fd_raw ) {
				update_post_meta( $post_id, Prodigi_Woo_Mapping::META_FRAME_DEFAULTS, '' );
			} else {
				$fd_dec = json_decode( $fd_raw, true );
				if ( is_array( $fd_dec ) ) {
					update_post_meta( $post_id, Prodigi_Woo_Mapping::META_FRAME_DEFAULTS, wp_json_encode( $fd_dec ) );
				}
			}
		}

		// Attributes: store only valid JSON objects.
		$attr_raw = trim( (string) wp_unslash( $get( 'prodigi_attributes' ) ) );
		if ( '' === $attr_raw ) {
			update_post_meta( $post_id, Prodigi_Woo_Mapping::META_ATTRIBUTES, '' );
		} else {
			$decoded = json_decode( $attr_raw, true );
			if ( is_array( $decoded ) ) {
				update_post_meta( $post_id, Prodigi_Woo_Mapping::META_ATTRIBUTES, wp_json_encode( $decoded ) );
			}
		}

		// Asset filename (already uploaded via AJAX into the private dir).
		$new_file = sanitize_file_name( (string) $get( 'prodigi_asset_file' ) );
		$old_file = get_post_meta( $post_id, Prodigi_Woo_Asset_Store::META_FILE, true );
		if ( $new_file !== $old_file ) {
			if ( $old_file ) {
				Prodigi_Woo_Asset_Store::delete_file( $old_file );
			}
			update_post_meta( $post_id, Prodigi_Woo_Asset_Store::META_FILE, $new_file );
		}

		// Paired artwork (product-level only) — store + mirror onto the partner.
		if ( '' === $i || null === $i ) {
			$this->save_pair( $post_id, (int) $get( 'prodigi_pair_id' ) );
		}
	}

	/**
	 * Save the paired-product link and mirror it onto the partner so the link is
	 * bidirectional. Clearing it also clears the old partner's back-reference.
	 */
	private function save_pair( $post_id, $new_pair ) {
		$old_pair = (int) get_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAIR, true );
		if ( $new_pair === $old_pair ) {
			return;
		}

		// Drop the back-reference + archive-hiding on the product we left.
		if ( $old_pair && (int) get_post_meta( $old_pair, Prodigi_Woo_Mapping::META_PAIR, true ) === $post_id ) {
			delete_post_meta( $old_pair, Prodigi_Woo_Mapping::META_PAIR );
			delete_post_meta( $old_pair, Prodigi_Woo_Mapping::META_HIDE_ARCHIVE );
		}
		delete_post_meta( $post_id, Prodigi_Woo_Mapping::META_HIDE_ARCHIVE );

		if ( $new_pair && $new_pair !== $post_id && 'product' === get_post_type( $new_pair ) ) {
			update_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAIR, $new_pair );
			update_post_meta( $new_pair, Prodigi_Woo_Mapping::META_PAIR, $post_id );
			$this->sync_archive_hiding( $post_id, $new_pair );
		} else {
			delete_post_meta( $post_id, Prodigi_Woo_Mapping::META_PAIR );
		}
	}

	/**
	 * Of a paired set, keep the PRINTS product in the shop loop and hide the
	 * ORIGINAL. If both/neither are print-side (ambiguous), hide nothing.
	 */
	private function sync_archive_hiding( $a, $b ) {
		$a_print = Prodigi_Woo_Mapping::is_print_side( $a );
		$b_print = Prodigi_Woo_Mapping::is_print_side( $b );

		$hide = 0;
		if ( $a_print && ! $b_print ) {
			$hide = $b;
		} elseif ( $b_print && ! $a_print ) {
			$hide = $a;
		}

		foreach ( array( $a, $b ) as $id ) {
			if ( $hide && $id === $hide ) {
				update_post_meta( $id, Prodigi_Woo_Mapping::META_HIDE_ARCHIVE, 'yes' );
			} else {
				delete_post_meta( $id, Prodigi_Woo_Mapping::META_HIDE_ARCHIVE );
			}
		}
	}

	/* ----------------------------------------------------------- validate */

	public function ajax_validate_sku() {
		check_ajax_referer( 'prodigi_woo_validate', 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'prodigi-woo' ) ), 403 );
		}
		$sku = isset( $_POST['sku'] ) ? sanitize_text_field( wp_unslash( $_POST['sku'] ) ) : '';
		if ( '' === $sku ) {
			wp_send_json_error( array( 'message' => __( 'Enter a SKU first.', 'prodigi-woo' ) ), 400 );
		}

		$res = $this->api->get_product( $sku );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}

		$product = isset( $res['data']['product'] ) ? $res['data']['product'] : $res['data'];
		$desc    = isset( $product['description'] ) ? $product['description'] : $sku;

		// Attribute name => list of allowed values (e.g. paperType => [EMA, MGP…]).
		$attrs = array();
		if ( isset( $product['attributes'] ) && is_array( $product['attributes'] ) ) {
			foreach ( $product['attributes'] as $name => $values ) {
				$attrs[ $name ] = is_array( $values ) ? array_values( array_map( 'strval', $values ) ) : array( (string) $values );
			}
		}

		wp_send_json_success(
			array(
				'message'    => sprintf(
					/* translators: %s: product description */
					__( 'Valid: %s', 'prodigi-woo' ),
					$desc
				),
				'attributes' => $attrs,
			)
		);
	}
}
