<?php
/**
 * Settings page markup. Rendered by Prodigi_Woo_Settings::render().
 *
 * @var Prodigi_Woo_Settings $this
 */

defined( 'ABSPATH' ) || exit;

$mode      = $this->get( 'mode' );
$is_sandbox = 'live' !== $mode;
$webhook   = esc_url( $this->webhook_url() );
?>
<div class="wrap prodigi-settings">
	<h1><?php esc_html_e( 'Prodigi for WooCommerce', 'prodigi-woo' ); ?></h1>

	<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'prodigi-woo' ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="prodigi_woo_save_settings" />
		<?php wp_nonce_field( 'prodigi_woo_save_settings' ); ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Environment', 'prodigi-woo' ); ?></th>
				<td>
					<label><input type="radio" name="mode" value="sandbox" <?php checked( $is_sandbox ); ?> /> <?php esc_html_e( 'Sandbox (testing)', 'prodigi-woo' ); ?></label><br />
					<label><input type="radio" name="mode" value="live" <?php checked( ! $is_sandbox ); ?> /> <?php esc_html_e( 'Live (real orders)', 'prodigi-woo' ); ?></label>
					<p class="description"><?php esc_html_e( 'Sandbox key works only on the sandbox API, live key only on live. They are not interchangeable.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sandbox_key"><?php esc_html_e( 'Sandbox API key', 'prodigi-woo' ); ?></label></th>
				<td>
					<input type="text" id="sandbox_key" name="sandbox_key" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $this->get( 'sandbox_key' ) ); ?>" />
					<p class="description"><?php esc_html_e( 'From sandbox-beta-dashboard.pwinty.com → Settings → API.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="live_key"><?php esc_html_e( 'Live API key', 'prodigi-woo' ); ?></label></th>
				<td>
					<input type="text" id="live_key" name="live_key" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $this->get( 'live_key' ) ); ?>" />
					<p class="description"><?php esc_html_e( 'From dashboard.prodigi.com → Settings → API.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="default_shipping"><?php esc_html_e( 'Default shipping method', 'prodigi-woo' ); ?></label></th>
				<td>
					<select id="default_shipping" name="default_shipping">
						<?php
						foreach ( array( 'Budget', 'Standard', 'StandardPlus', 'Express', 'Overnight' ) as $opt ) {
							printf( '<option value="%1$s" %2$s>%1$s</option>', esc_attr( $opt ), selected( $this->get( 'default_shipping' ), $opt, false ) );
						}
						?>
					</select>
					<p class="description"><?php esc_html_e( 'Used when live quotes are off or unavailable.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="default_sizing"><?php esc_html_e( 'Default sizing', 'prodigi-woo' ); ?></label></th>
				<td>
					<select id="default_sizing" name="default_sizing">
						<?php
						foreach ( array( 'fillPrintArea', 'fitPrintArea', 'stretchToPrintArea' ) as $opt ) {
							printf( '<option value="%1$s" %2$s>%1$s</option>', esc_attr( $opt ), selected( $this->get( 'default_sizing' ), $opt, false ) );
						}
						?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="artist_name"><?php esc_html_e( 'Artist name', 'prodigi-woo' ); ?></label></th>
				<td>
					<input type="text" id="artist_name" name="artist_name" class="regular-text" value="<?php echo esc_attr( $this->get( 'artist_name' ) ); ?>" />
					<p class="description"><?php esc_html_e( 'Shown under the title on the print product page.', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="artist_location"><?php esc_html_e( 'Artist location', 'prodigi-woo' ); ?></label></th>
				<td>
					<input type="text" id="artist_location" name="artist_location" class="regular-text" value="<?php echo esc_attr( $this->get( 'artist_location' ) ); ?>" />
					<p class="description"><?php esc_html_e( 'Shown beneath the artist name (e.g. country).', 'prodigi-woo' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Live shipping quotes', 'prodigi-woo' ); ?></th>
				<td>
					<label><input type="checkbox" name="enable_quotes" value="yes" <?php checked( 'yes', $this->get( 'enable_quotes' ) ); ?> /> <?php esc_html_e( 'Show real-time Prodigi rates at checkout (requires the "Prodigi live rates" method added to a shipping zone).', 'prodigi-woo' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook URL', 'prodigi-woo' ); ?></th>
				<td>
					<code style="user-select:all;"><?php echo esc_html( $webhook ); ?></code>
					<p class="description"><?php esc_html_e( 'Paste this into the Prodigi dashboard → Settings → API → Webhook URL (both sandbox and live dashboards). The token authenticates incoming callbacks.', 'prodigi-woo' ); ?></p>
					<label><input type="checkbox" name="rotate_webhook_secret" value="1" /> <?php esc_html_e( 'Rotate webhook secret on save (invalidates the URL above — re-paste afterwards)', 'prodigi-woo' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Asset signing secret', 'prodigi-woo' ); ?></th>
				<td>
					<label><input type="checkbox" name="rotate_asset_secret" value="1" /> <?php esc_html_e( 'Rotate asset secret on save (invalidates any outstanding signed print-file URLs)', 'prodigi-woo' ); ?></label>
				</td>
			</tr>
		</table>

		<?php submit_button(); ?>
	</form>
</div>
