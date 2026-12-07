<?php
/**
 * What the last bulk order submission did.
 *
 * Override by copying to `yourtheme/ofb-core/bulk-order/summary.php`.
 *
 * @package OFB\Core
 *
 * @var array<string, mixed> $summary   Counts, and a row per line.
 * @var string               $cart_url  The cart.
 * @var string               $quote_url The quote basket, or '' when quotes are off.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_labels = array(
	'cart'     => __( 'In your cart', 'wpfy-b2b-wholesale' ),
	'quote'    => __( 'To be quoted', 'wpfy-b2b-wholesale' ),
	'rejected' => __( 'Not added', 'wpfy-b2b-wholesale' ),
);
?>

<div class="ofbcore-bulk-order__summary ofbcore-panel">

	<h3><?php esc_html_e( 'What happened to your last list', 'wpfy-b2b-wholesale' ); ?></h3>

	<div class="ofbcore-table-wrap">
	<table class="ofbcore-table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Part number', 'wpfy-b2b-wholesale' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Item', 'wpfy-b2b-wholesale' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Where it went', 'wpfy-b2b-wholesale' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( (array) $summary['lines'] as $ofbcore_line ) : ?>
				<?php $ofbcore_where = (string) ( $ofbcore_line['destination'] ?? 'rejected' ); ?>
				<tr class="ofbcore-bulk-order__summary-row">
					<td><code><?php echo esc_html( (string) $ofbcore_line['sku'] ); ?></code></td>
					<td><?php echo esc_html( (string) $ofbcore_line['name'] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $ofbcore_line['qty'] ) ); ?></td>
					<td>
						<strong class="ofbcore-bulk-order__where ofbcore-bulk-order__where--<?php echo esc_attr( $ofbcore_where ); ?>">
							<?php echo esc_html( $ofbcore_labels[ $ofbcore_where ] ?? $ofbcore_where ); ?>
						</strong>

						<?php if ( '' !== (string) ( $ofbcore_line['reason'] ?? '' ) ) : ?>
							<span class="ofbcore-bulk-order__reason"><?php echo esc_html( (string) $ofbcore_line['reason'] ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	</div>

	<p class="ofbcore-cluster">
		<?php if ( (int) $summary['cart'] > 0 ) : ?>
			<a class="button" href="<?php echo esc_url( $cart_url ); ?>"><?php esc_html_e( 'Go to the cart', 'wpfy-b2b-wholesale' ); ?></a>
		<?php endif; ?>

		<?php if ( (int) $summary['quote'] > 0 && '' !== $quote_url ) : ?>
			<a class="button" href="<?php echo esc_url( $quote_url ); ?>"><?php esc_html_e( 'Review your quote basket', 'wpfy-b2b-wholesale' ); ?></a>
		<?php endif; ?>
	</p>

</div>
