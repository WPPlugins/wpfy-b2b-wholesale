<?php
/**
 * The free-text request form.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/request-form.php`.
 *
 * @package OFB\Core
 *
 * @var string $nonce_action Nonce action.
 * @var string $form_action  Where the form posts to.
 * @var string $basket_url   The quote basket.
 * @var int    $basket_count How many lines are already gathered.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-quote-request ofbcore-stack">

	<p class="ofbcore-muted">
		<?php esc_html_e( 'Not in the catalogue? Describe what you need and we will price it. A drawing or a part number helps, but neither is required.', 'wpfy-b2b-wholesale' ); ?>
	</p>

	<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="ofbcore-stack">
		<?php wp_nonce_field( $nonce_action ); ?>
		<input type="hidden" name="ofbcore_request_action" value="add" />

		<p class="ofbcore-field">
			<label for="ofbcore-request-description"><?php esc_html_e( 'What do you need?', 'wpfy-b2b-wholesale' ); ?></label>
			<textarea id="ofbcore-request-description" name="description" rows="5" required></textarea>
			<span class="ofbcore-muted">
				<?php esc_html_e( 'Sizes, materials, finishes, the machine it goes in — anything you know.', 'wpfy-b2b-wholesale' ); ?>
			</span>
		</p>

		<p class="ofbcore-field">
			<label for="ofbcore-request-sku"><?php esc_html_e( 'Part number', 'wpfy-b2b-wholesale' ); ?></label>
			<input type="text" id="ofbcore-request-sku" name="sku_text" />
			<span class="ofbcore-muted"><?php esc_html_e( 'Yours or someone else’s — we will work out what it matches.', 'wpfy-b2b-wholesale' ); ?></span>
		</p>

		<p class="ofbcore-field">
			<label for="ofbcore-request-qty"><?php esc_html_e( 'How many?', 'wpfy-b2b-wholesale' ); ?></label>
			<input type="number" id="ofbcore-request-qty" name="qty" min="1" step="1" value="1" />
		</p>

		<p><button type="submit" class="button"><?php esc_html_e( 'Add to my quote request', 'wpfy-b2b-wholesale' ); ?></button></p>
	</form>

	<?php if ( $basket_count > 0 ) : ?>
		<p class="ofbcore-notice">
			<?php
			printf(
				/* translators: 1: number of lines gathered so far, 2: opening link tag, 3: closing link tag. */
				esc_html( _n( 'You have %1$d line ready to send. %2$sReview and send it%3$s', 'You have %1$d lines ready to send. %2$sReview and send them%3$s', $basket_count, 'wpfy-b2b-wholesale' ) ),
				(int) $basket_count,
				'<a href="' . esc_url( $basket_url ) . '">',
				'</a>'
			);
			?>
		</p>
	<?php endif; ?>

</div>
