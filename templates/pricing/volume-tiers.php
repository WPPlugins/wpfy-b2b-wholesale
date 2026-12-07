<?php
/**
 * Volume breaks on the product page.
 *
 * Override by copying to `yourtheme/ofb-core/pricing/volume-tiers.php`.
 *
 * Prices here are what *this* customer would pay at each quantity — a company
 * on a negotiated price sees its own break prices, not the list ones.
 *
 * @package OFB\Core
 *
 * @var \WC_Product                                       $product The product.
 * @var array<int, array{min_qty: int, price: float}>      $tiers   Breaks, by quantity.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-volume-tiers">

	<h3 class="ofbcore-volume-tiers__heading"><?php esc_html_e( 'Buy more, pay less', 'wpfy-b2b-wholesale' ); ?></h3>

	<div class="ofbcore-table-wrap">
		<table class="ofbcore-table ofbcore-volume-tiers__table">
			<caption class="ofbcore-sr-only"><?php esc_html_e( 'Price per unit at each quantity', 'wpfy-b2b-wholesale' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Price each', 'wpfy-b2b-wholesale' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $tiers as $ofbcore_tier ) : ?>
					<tr>
						<th scope="row">
							<?php
							printf(
								/* translators: %d: the quantity a price break starts at. */
								esc_html__( '%d or more', 'wpfy-b2b-wholesale' ),
								(int) $ofbcore_tier['min_qty']
							);
							?>
						</th>
						<td><?php echo wp_kses_post( wc_price( (float) $ofbcore_tier['price'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

</div>
