<?php
/**
 * Storefront restyle for art prints: the ORIGINAL/PRINTS tab bar, artist line,
 * a combined price + Add-to-Cart "buybar", and a body class that scopes the CSS.
 *
 * Visual only — no checkout, pricing, or fulfilment logic is touched. Everything
 * is added through WooCommerce hooks (no template files) so a theme update can
 * never overwrite it.
 */

defined( 'ABSPATH' ) || exit;

class Prodigi_Woo_Storefront {

	public function hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'body_class', array( $this, 'body_class' ) );

		// Tab bar at the top of the summary card (before the title at prio 5).
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_tabs' ), 2 );
		// Artist / location line just under the title.
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_artist' ), 6 );

		// Hide the paired ORIGINAL from shop / category listings (the PRINTS side
		// represents the artwork; the original is reached via the ORIGINAL tab).
		add_action( 'woocommerce_product_query', array( $this, 'hide_paired_originals' ) );

		// A paired ORIGINAL is one-of-a-kind: sell it individually (removes the
		// quantity selector and caps it at one per order).
		add_filter( 'woocommerce_is_sold_individually', array( $this, 'original_sold_individually' ), 10, 2 );
	}

	/** Force "sold individually" on a paired original (physical, unique). */
	public function original_sold_individually( $value, $product ) {
		if ( ! $product ) {
			return $value;
		}
		$id = $product->get_id();
		if ( Prodigi_Woo_Mapping::pair_id( $id ) && ! Prodigi_Woo_Mapping::is_print_side( $id ) ) {
			return true;
		}
		return $value;
	}

	/**
	 * Exclude products flagged hidden (paired originals) from the shop loop.
	 * Single product pages are unaffected — the original stays directly reachable.
	 */
	public function hide_paired_originals( $q ) {
		$meta_query   = (array) $q->get( 'meta_query' );
		$meta_query[] = array(
			'relation' => 'OR',
			array(
				'key'     => Prodigi_Woo_Mapping::META_HIDE_ARCHIVE,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => Prodigi_Woo_Mapping::META_HIDE_ARCHIVE,
				'value'   => 'yes',
				'compare' => '!=',
			),
		);
		$q->set( 'meta_query', $meta_query );
	}

	/* ----------------------------------------------------------- conditions */

	/** True on a single product page that is an art original or print. */
	private function is_art_page() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}
		$id = get_queried_object_id();
		if ( ! $id ) {
			return false;
		}
		return Prodigi_Woo_Mapping::pair_id( $id ) || Prodigi_Woo_Mapping::is_print_side( $id );
	}

	/* -------------------------------------------------------------- assets */

	public function enqueue() {
		if ( ! $this->is_art_page() ) {
			return;
		}
		wp_enqueue_style(
			'prodigi-woo-storefront',
			PRODIGI_WOO_URL . 'assets/storefront.css',
			array(),
			PRODIGI_WOO_VERSION
		);
		wp_enqueue_script(
			'prodigi-woo-storefront',
			PRODIGI_WOO_URL . 'assets/storefront.js',
			array( 'jquery' ),
			PRODIGI_WOO_VERSION,
			true
		);
	}

	public function body_class( $classes ) {
		if ( $this->is_art_page() ) {
			$classes[] = 'prodigi-art-page';
		}
		return $classes;
	}

	/* ---------------------------------------------------------------- views */

	/**
	 * ORIGINAL / PRINTS tab bar. Current product's side is active (non-link);
	 * the other side links to the paired product if one is set.
	 */
	public function render_tabs() {
		if ( ! $this->is_art_page() ) {
			return;
		}
		$id        = get_queried_object_id();
		$is_print  = Prodigi_Woo_Mapping::is_print_side( $id );
		$pair_id   = Prodigi_Woo_Mapping::pair_id( $id );
		$pair_url  = ( $pair_id && 'publish' === get_post_status( $pair_id ) ) ? get_permalink( $pair_id ) : '';

		echo '<div class="prodigi-art-tabs">';
		echo $this->tab( __( 'Original', 'prodigi-woo' ), ! $is_print, $is_print ? $pair_url : '' );
		echo $this->tab( __( 'Prints', 'prodigi-woo' ), $is_print, $is_print ? '' : $pair_url );
		echo '</div>';
	}

	/** One tab: active = non-link; inactive = link if a URL exists, else nothing. */
	private function tab( $label, $active, $url ) {
		if ( $active ) {
			return '<span class="prodigi-art-tab is-active">' . esc_html( $label ) . '</span>';
		}
		if ( $url ) {
			return '<a class="prodigi-art-tab" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		return '';
	}

	/** Artist name + location line under the title. */
	public function render_artist() {
		if ( ! $this->is_art_page() ) {
			return;
		}
		$settings = Prodigi_Woo_Plugin::instance()->settings;
		$name     = trim( (string) $settings->get( 'artist_name' ) );
		$location = trim( (string) $settings->get( 'artist_location' ) );
		if ( '' === $name && '' === $location ) {
			return;
		}
		echo '<div class="prodigi-art-artist">';
		if ( '' !== $name ) {
			echo '<span class="prodigi-art-artist-name">' . esc_html( $name ) . '</span>';
		}
		if ( '' !== $location ) {
			echo '<span class="prodigi-art-artist-loc">' . esc_html( $location ) . '</span>';
		}
		echo '</div>';
	}
}
