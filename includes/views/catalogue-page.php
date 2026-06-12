<?php
/**
 * View: Prodigi Catalogue / SKU lookup.
 *
 * @var string $raw_input Submitted size/SKU text.
 * @var string $product   Selected product key.
 * @var array  $products  Product picker map.
 * @var array  $results   Normalised lookup rows.
 * @var bool   $has_key   Whether an API key is configured.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap prodigi-catalogue">
	<h1><?php esc_html_e( 'Prodigi Catalogue', 'prodigi-woo' ); ?></h1>

	<?php if ( ! $has_key ) : ?>
		<div class="notice notice-error"><p>
			<?php
			printf(
				/* translators: %s: settings link */
				wp_kses_post( __( 'No Prodigi API key set. Add one under <a href="%s">WooCommerce → Prodigi</a> first.', 'prodigi-woo' ) ),
				esc_url( admin_url( 'admin.php?page=prodigi-woo' ) )
			);
			?>
		</p></div>
	<?php endif; ?>

	<p class="description">
		<?php esc_html_e( 'Pick a product, then enter the sizes you want to offer (one per line). Each is checked against Prodigi so you can confirm it exists and see its real size, attribute options, and required print resolution before mapping to a variation. Uses the current environment (sandbox/live) from settings.', 'prodigi-woo' ); ?>
	</p>

	<form method="post">
		<?php wp_nonce_field( 'prodigi_woo_catalogue' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="prodigi_product"><?php esc_html_e( 'Product', 'prodigi-woo' ); ?></label></th>
				<td>
					<select name="prodigi_product" id="prodigi_product">
						<?php Prodigi_Woo_Catalogue_Page::render_options( $product ); ?>
					</select>
					<p class="description"><?php esc_html_e( 'Friendly name → builds the Prodigi SKU prefix for you. Choose "Custom" to paste whole SKUs instead.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="prodigi_sizes"><?php esc_html_e( 'Sizes', 'prodigi-woo' ); ?></label></th>
				<td>
					<textarea name="prodigi_sizes" id="prodigi_sizes" rows="6" class="large-text code" placeholder="12x16&#10;16x24&#10;24x36"><?php echo esc_textarea( $raw_input ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One size per line, e.g. 12x16 or 16 x 24 (spaces/× ok). For "Custom", paste full SKUs instead. Up to 40 at a time.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
		</table>
		<p>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Check sizes', 'prodigi-woo' ); ?></button>
		</p>
	</form>

	<?php if ( ! empty( $results ) ) : ?>
		<table class="wp-list-table widefat fixed striped" style="margin-top:16px;">
			<thead>
				<tr>
					<th style="width:60px;"><?php esc_html_e( 'Status', 'prodigi-woo' ); ?></th>
					<th style="width:200px;"><?php esc_html_e( 'SKU', 'prodigi-woo' ); ?></th>
					<th style="width:120px;"><?php esc_html_e( 'Size', 'prodigi-woo' ); ?></th>
					<th><?php esc_html_e( 'Description', 'prodigi-woo' ); ?></th>
					<th><?php esc_html_e( 'Attributes (allowed values)', 'prodigi-woo' ); ?></th>
					<th style="width:160px;"><?php esc_html_e( 'Print area', 'prodigi-woo' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $results as $r ) : ?>
				<tr>
					<td class="<?php echo $r['ok'] ? 'prodigi-log-ok' : 'prodigi-log-err'; ?>">
						<?php echo $r['ok'] ? '✓' : '✕'; ?>
					</td>
					<td><code><?php echo esc_html( $r['sku'] ); ?></code></td>
					<td><?php echo esc_html( ! empty( $r['dimensions'] ) ? $r['dimensions'] : '—' ); ?></td>
					<td>
						<?php echo esc_html( $r['message'] ); ?>
						<?php if ( $r['ok'] && ! empty( $r['ships_to'] ) ) : ?>
							<br><span class="description"><?php echo esc_html( $r['ships_to'] ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( ! empty( $r['attributes'] ) ) : ?>
							<?php foreach ( $r['attributes'] as $name => $values ) : ?>
								<div><code><?php echo esc_html( $name ); ?></code>: <?php echo esc_html( implode( ', ', $values ) ); ?></div>
							<?php endforeach; ?>
						<?php elseif ( $r['ok'] ) : ?>
							<span class="description"><?php esc_html_e( 'none', 'prodigi-woo' ); ?></span>
						<?php else : ?>—<?php endif; ?>
					</td>
					<td>
						<?php if ( ! empty( $r['print_sizes'] ) ) : ?>
							<?php foreach ( $r['print_sizes'] as $area => $px ) : ?>
								<div><code><?php echo esc_html( $area ); ?></code>: <?php echo esc_html( $px ); ?></div>
							<?php endforeach; ?>
						<?php else : ?>—<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description" style="margin-top:8px;">
			<?php esc_html_e( '✓ = exists in the current environment. ✕ = not found (wrong code, wrong environment, or Prodigi does not offer it). Print area = pixels needed for a full-quality print; your high-res file should meet or exceed this.', 'prodigi-woo' ); ?>
		</p>
	<?php endif; ?>
</div>
