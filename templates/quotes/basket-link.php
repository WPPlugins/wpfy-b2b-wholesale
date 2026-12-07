<?php
/**
 * A link to the quote basket, with its count.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/basket-link.php`.
 *
 * @package OFB\Core
 *
 * @var string $label The link text.
 * @var int    $count How many items are in it.
 * @var string $url   Where it goes.
 */

defined( 'ABSPATH' ) || exit;
?>
<a href="<?php echo esc_url( $url ); ?>" class="ofbcore-basket-link">
	<span class="ofbcore-basket-link__label"><?php echo esc_html( $label ); ?></span>
	<?php if ( $count > 0 ) : ?>
		<span class="ofbcore-basket-link__count" aria-hidden="true"><?php echo esc_html( (string) $count ); ?></span>
		<span class="ofbcore-sr-only">
			<?php
			printf(
				/* translators: %d: number of items awaiting a quote request. */
				esc_html( _n( '%d item in your quote basket', '%d items in your quote basket', $count, 'wpfy-b2b-wholesale' ) ),
				(int) $count
			);
			?>
		</span>
	<?php endif; ?>
</a>
