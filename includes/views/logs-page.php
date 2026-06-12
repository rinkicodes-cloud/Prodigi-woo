<?php
/**
 * View: Prodigi communication log.
 *
 * @var array $rows  Log rows (newest first).
 * @var int   $total Total rows.
 * @var int   $paged Current page.
 * @var int   $pages Total pages.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap prodigi-logs">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Prodigi Logs', 'prodigi-woo' ); ?></h1>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-left:10px;" onsubmit="return confirm('<?php echo esc_js( __( 'Clear the entire Prodigi log?', 'prodigi-woo' ) ); ?>');">
		<input type="hidden" name="action" value="prodigi_woo_clear_logs" />
		<?php wp_nonce_field( 'prodigi_woo_clear_logs' ); ?>
		<button type="submit" class="page-title-action"><?php esc_html_e( 'Clear log', 'prodigi-woo' ); ?></button>
	</form>

	<?php if ( isset( $_GET['cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Log cleared.', 'prodigi-woo' ); ?></p></div>
	<?php endif; ?>

	<p class="description">
		<?php esc_html_e( 'Every outbound Prodigi API call (SKU validation, shipping quotes, order submissions) and every inbound status webhook is recorded here. API keys are never logged.', 'prodigi-woo' ); ?>
	</p>

	<?php if ( empty( $rows ) ) : ?>
		<div class="notice notice-info inline"><p>
			<?php esc_html_e( 'No Prodigi activity logged yet. Validate a SKU, request a checkout quote, or set an order to Processing to generate entries.', 'prodigi-woo' ); ?>
		</p></div>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th style="width:140px;"><?php esc_html_e( 'Time', 'prodigi-woo' ); ?></th>
					<th style="width:55px;"><?php esc_html_e( 'Dir', 'prodigi-woo' ); ?></th>
					<th style="width:90px;"><?php esc_html_e( 'Context', 'prodigi-woo' ); ?></th>
					<th><?php esc_html_e( 'Endpoint', 'prodigi-woo' ); ?></th>
					<th style="width:70px;"><?php esc_html_e( 'Status', 'prodigi-woo' ); ?></th>
					<th style="width:70px;"><?php esc_html_e( 'Order', 'prodigi-woo' ); ?></th>
					<th><?php esc_html_e( 'Message', 'prodigi-woo' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row['created_at'] ); ?></td>
					<td><?php echo wp_kses_post( Prodigi_Woo_Logs_Page::badge( $row ) ); ?></td>
					<td><code><?php echo esc_html( $row['context'] ); ?></code></td>
					<td><code><?php echo esc_html( $row['method'] . ' ' . $row['endpoint'] ); ?></code></td>
					<td class="<?php echo esc_attr( Prodigi_Woo_Logs_Page::status_class( $row ) ); ?>">
						<?php echo (int) $row['ok'] === 1 ? '✓' : '✕'; ?>
						<?php echo $row['http_status'] ? esc_html( ' ' . $row['http_status'] ) : ''; ?>
					</td>
					<td>
						<?php if ( (int) $row['order_id'] ) : ?>
							<a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $row['order_id'] . '&action=edit' ) ); ?>">#<?php echo (int) $row['order_id']; ?></a>
						<?php else : ?>—<?php endif; ?>
					</td>
					<td>
						<?php echo esc_html( $row['message'] ); ?>
						<?php if ( $row['request_body'] || $row['response_body'] ) : ?>
							<details class="prodigi-log-detail">
								<summary><?php esc_html_e( 'View payload', 'prodigi-woo' ); ?></summary>
								<?php if ( $row['request_body'] ) : ?>
									<strong><?php esc_html_e( 'Request', 'prodigi-woo' ); ?></strong>
									<pre><?php echo esc_html( Prodigi_Woo_Logs_Page::pretty( $row['request_body'] ) ); ?></pre>
								<?php endif; ?>
								<?php if ( $row['response_body'] ) : ?>
									<strong><?php esc_html_e( 'Response', 'prodigi-woo' ); ?></strong>
									<pre><?php echo esc_html( Prodigi_Woo_Logs_Page::pretty( $row['response_body'] ) ); ?></pre>
								<?php endif; ?>
							</details>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $pages > 1 ) : ?>
			<div class="tablenav"><div class="tablenav-pages">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg( 'paged', '%#%' ),
							'format'    => '',
							'current'   => $paged,
							'total'     => $pages,
							'prev_text' => '‹',
							'next_text' => '›',
						)
					)
				);
				?>
			</div></div>
		<?php endif; ?>
	<?php endif; ?>
</div>
