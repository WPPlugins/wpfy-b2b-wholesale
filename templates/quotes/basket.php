<?php
/**
 * The quote basket.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/basket.php`.
 *
 * @package OFB\Core
 *
 * @var array<int, array<string, mixed>> $lines        The lines.
 * @var bool                             $is_empty     Whether there is nothing in it.
 * @var bool                             $allow_guests Whether people without accounts may ask.
 * @var bool                             $logged_in    Whether the visitor is signed in.
 * @var string                           $request_url  The free-text request form.
 * @var string                           $shop_url     Back to the catalogue.
 * @var string                           $nonce_action Nonce action.
 * @var string                           $form_action  Where the forms post to.
 * @var int                              $max_upload   Largest accepted attachment, in bytes.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-quote-basket ofbcore-stack">

	<?php if ( $is_empty ) : ?>

		<div class="ofbcore-notice">
			<p><?php esc_html_e( 'There is nothing in your quote basket yet.', 'wpfy-b2b-wholesale' ); ?></p>
		</div>

		<p class="ofbcore-cluster">
			<a class="button" href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Browse the catalogue', 'wpfy-b2b-wholesale' ); ?></a>
			<a class="button" href="<?php echo esc_url( $request_url ); ?>"><?php esc_html_e( 'Ask about something else', 'wpfy-b2b-wholesale' ); ?></a>
		</p>

		<?php return; ?>
	<?php endif; ?>

	<?php foreach ( $lines as $ofbcore_line ) : ?>
		<form
			method="post"
			action="<?php echo esc_url( $form_action ); ?>"
			id="ofbcore-remove-<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>"
		>
			<?php wp_nonce_field( $nonce_action ); ?>
			<input type="hidden" name="ofbcore_basket_action" value="remove" />
			<input type="hidden" name="line" value="<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>" />
		</form>
	<?php endforeach; ?>

	<form method="post" action="<?php echo esc_url( $form_action ); ?>">
		<?php wp_nonce_field( $nonce_action ); ?>
		<input type="hidden" name="ofbcore_basket_action" value="update" />

		<div class="ofbcore-table-wrap">
			<table class="ofbcore-table ofbcore-quote-basket__table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Item', 'wpfy-b2b-wholesale' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></th>
						<th scope="col"><span class="ofbcore-sr-only"><?php esc_html_e( 'Actions', 'wpfy-b2b-wholesale' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $lines as $ofbcore_line ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) $ofbcore_line['name'] ); ?></strong>
								<?php if ( '' !== (string) $ofbcore_line['sku'] ) : ?>
									<br /><span class="ofbcore-muted"><?php echo esc_html( (string) $ofbcore_line['sku'] ); ?></span>
								<?php endif; ?>
								<?php if ( null === $ofbcore_line['product'] ) : ?>
									<br /><span class="ofbcore-muted"><?php esc_html_e( 'Not in the catalogue — we will price it for you.', 'wpfy-b2b-wholesale' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<label class="ofbcore-sr-only" for="ofbcore-qty-<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>">
									<?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?>
								</label>
								<input
									type="number" min="1" step="1"
									id="ofbcore-qty-<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>"
									name="qty[<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>]"
									value="<?php echo esc_attr( (string) $ofbcore_line['qty'] ); ?>"
								/>
							</td>
							<td>
								<button
									type="submit"
									class="button ofbcore-button--danger"
									form="ofbcore-remove-<?php echo esc_attr( (string) $ofbcore_line['index'] ); ?>"
								>
									<?php esc_html_e( 'Remove', 'wpfy-b2b-wholesale' ); ?>
									<span class="ofbcore-sr-only"><?php echo esc_html( (string) $ofbcore_line['name'] ); ?></span>
								</button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<p><button type="submit" class="button"><?php esc_html_e( 'Update quantities', 'wpfy-b2b-wholesale' ); ?></button></p>
	</form>

	<section class="ofbcore-panel ofbcore-stack">
		<h2><?php esc_html_e( 'Send it to us', 'wpfy-b2b-wholesale' ); ?></h2>

		<form method="post" action="<?php echo esc_url( $form_action ); ?>" enctype="multipart/form-data" class="ofbcore-stack">
			<?php wp_nonce_field( $nonce_action ); ?>
			<input type="hidden" name="ofbcore_basket_action" value="submit" />

			<?php if ( ! $logged_in ) : ?>
				<?php if ( ! $allow_guests ) : ?>
					<p class="ofbcore-notice ofbcore-notice--warning">
						<?php esc_html_e( 'Please sign in to request a quote.', 'wpfy-b2b-wholesale' ); ?>
					</p>
				<?php else : ?>
					<p class="ofbcore-field">
						<label for="ofbcore-guest-email"><?php esc_html_e( 'Your email address', 'wpfy-b2b-wholesale' ); ?></label>
						<input type="email" id="ofbcore-guest-email" name="guest_email" required autocomplete="email" />
						<span class="ofbcore-muted">
							<?php esc_html_e( 'We send your quote here, with a link that opens it any time. No account needed.', 'wpfy-b2b-wholesale' ); ?>
						</span>
					</p>
				<?php endif; ?>
			<?php endif; ?>

			<p class="ofbcore-field">
				<label for="ofbcore-notes"><?php esc_html_e( 'Anything we should know?', 'wpfy-b2b-wholesale' ); ?></label>
				<textarea id="ofbcore-notes" name="notes" rows="4"></textarea>
				<span class="ofbcore-muted"><?php esc_html_e( 'Delivery dates, tolerances, a project reference — whatever helps us price it properly.', 'wpfy-b2b-wholesale' ); ?></span>
			</p>

			<p class="ofbcore-field">
				<label for="ofbcore-attachments"><?php esc_html_e( 'Drawings or specifications', 'wpfy-b2b-wholesale' ); ?></label>
				<input type="file" id="ofbcore-attachments" name="attachments[]" multiple />
				<span class="ofbcore-muted">
					<?php
					printf(
						/* translators: %s: the largest accepted file size. */
						esc_html__( 'PDFs, images, drawings or spreadsheets, up to %s each. Only we can see them.', 'wpfy-b2b-wholesale' ),
						esc_html( size_format( $max_upload ) )
					);
					?>
				</span>
			</p>

			<?php if ( $logged_in || $allow_guests ) : ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Request a price', 'wpfy-b2b-wholesale' ); ?></button></p>
			<?php endif; ?>
		</form>
	</section>

	<p class="ofbcore-cluster">
		<a class="button" href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Keep browsing', 'wpfy-b2b-wholesale' ); ?></a>
		<a class="button" href="<?php echo esc_url( $request_url ); ?>"><?php esc_html_e( 'Add something not in the catalogue', 'wpfy-b2b-wholesale' ); ?></a>
	</p>

</div>
