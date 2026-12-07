<?php
/**
 * Shown in place of a price the visitor may not see.
 *
 * Override by copying to `yourtheme/ofb-core/pricing/price-hidden.php`.
 *
 * The wording comes in as `$message` and is filterable on its own through
 * `ofbcore_price_hidden_message`, so changing what it says does not mean
 * touching the logic that decides who sees what.
 *
 * @package OFB\Core
 *
 * @var \WC_Product|null $product   The product, if there is one.
 * @var string           $login_url Where the prompt links to.
 * @var string           $message   The prompt.
 */

defined( 'ABSPATH' ) || exit;
?>
<span class="ofbcore-price-hidden">
	<?php if ( is_user_logged_in() ) : ?>
		<?php echo esc_html( $message ); ?>
	<?php else : ?>
		<a href="<?php echo esc_url( $login_url ); ?>" class="ofbcore-price-hidden__link">
			<?php echo esc_html( $message ); ?>
		</a>
	<?php endif; ?>
</span>
