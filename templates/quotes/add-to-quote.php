<?php
/**
 * The Add to Quote button.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/add-to-quote.php`.
 *
 * @package OFB\Core
 *
 * @var \WC_Product $product       The product.
 * @var int         $threshold     Quantity at which this routes to a quote.
 * @var bool        $quote_only    Whether it is never sold from the shelf.
 * @var bool        $with_quantity Whether to offer a quantity field.
 * @var string      $field         Form field naming the product.
 * @var string      $nonce_action  Nonce action.
 */

defined( 'ABSPATH' ) || exit;
?>

<form method="post" class="ofbcore-add-to-quote">
	<?php wp_nonce_field( $nonce_action ); ?>
	<input type="hidden" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( (string) $product->get_id() ); ?>" />

	<?php if ( $with_quantity ) : ?>
		<label class="ofbcore-sr-only" for="ofbcore-quote-qty-<?php echo esc_attr( (string) $product->get_id() ); ?>">
			<?php esc_html_e( 'Quantity to quote', 'wpfy-b2b-wholesale' ); ?>
		</label>
		<input
			type="number" min="1" step="1"
			id="ofbcore-quote-qty-<?php echo esc_attr( (string) $product->get_id() ); ?>"
			name="quantity"
			value="<?php echo esc_attr( (string) max( 1, $threshold ) ); ?>"
			class="ofbcore-add-to-quote__qty"
		/>
	<?php endif; ?>

	<button type="submit" class="button ofbcore-add-to-quote__button">
		<?php echo $quote_only ? esc_html__( 'Request a price', 'wpfy-b2b-wholesale' ) : esc_html__( 'Add to quote', 'wpfy-b2b-wholesale' ); ?>
	</button>

	<?php if ( ! $quote_only && $threshold > 1 && $with_quantity ) : ?>
		<span class="ofbcore-muted ofbcore-add-to-quote__hint">
			<?php
			printf(
				/* translators: %d: the quantity at which orders are quoted. */
				esc_html__( 'Ordering %d or more? We quote those.', 'wpfy-b2b-wholesale' ),
				(int) $threshold
			);
			?>
		</span>
	<?php endif; ?>
</form>
