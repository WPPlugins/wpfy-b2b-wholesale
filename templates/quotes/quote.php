<?php
/**
 * A quote, as the customer sees it.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/quote.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote           $quote        The quote.
 * @var array<int, array<string, mixed>> $attachments  Files they sent, with download URLs.
 * @var bool                             $can_act      Whether they may accept or decline.
 * @var bool                             $can_claim            Whether this guest quote may be linked to an account.
 * @var bool                             $claim_signed_in      Whether the visitor is signed in.
 * @var bool                             $claim_email_matches  Whether the signed-in account email matches the quote.
 * @var bool                             $registration_enabled Whether WooCommerce account-page registration is enabled.
 * @var string                           $account_url          The store's account page.
 * @var string                           $access_key          The guest key, if they arrived on one.
 * @var string                           $nonce_action Nonce action.
 * @var string                           $form_action  Where the forms post to.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_priced = $quote->is_fully_priced();
?>

<div class="ofbcore-quote ofbcore-stack">

	<header class="ofbcore-quote__header">
		<h2><?php echo esc_html( $quote->reference() ); ?></h2>
		<p>
			<span class="ofbcore-status ofbcore-status--<?php echo esc_attr( $quote->status ); ?>">
				<?php echo esc_html( $quote->status_label() ); ?>
			</span>
			<?php if ( '' !== $quote->expires_at && $quote->is_actionable() ) : ?>
				<span class="ofbcore-muted">
					<?php
					printf(
						/* translators: %s: a date. */
						esc_html__( 'Good until %s', 'wpfy-b2b-wholesale' ),
						esc_html( \OFB\Core\Companies\Admin\CompanyAdmin::local_date( $quote->expires_at ) )
					);
					?>
				</span>
			<?php endif; ?>
		</p>
	</header>

	<?php if ( \OFB\Core\Quotes\QuoteStatus::REQUESTED === $quote->status ) : ?>
		<p class="ofbcore-notice">
			<?php esc_html_e( 'We have your request and are working out a price. You will get an email as soon as it is ready.', 'wpfy-b2b-wholesale' ); ?>
		</p>
	<?php elseif ( $quote->has_expired() && ! in_array( $quote->status, array( 'accepted', 'ordered' ), true ) ) : ?>
		<p class="ofbcore-notice ofbcore-notice--warning">
			<?php esc_html_e( 'This quote has passed its expiry date. Get in touch and we will price it again.', 'wpfy-b2b-wholesale' ); ?>
		</p>
	<?php endif; ?>

	<div class="ofbcore-table-wrap">
		<table class="ofbcore-table ofbcore-quote__table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Item', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></th>
					<?php if ( $ofbcore_priced ) : ?>
						<th scope="col"><?php esc_html_e( 'Price each', 'wpfy-b2b-wholesale' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Total', 'wpfy-b2b-wholesale' ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $quote->items as $ofbcore_item ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( $ofbcore_item->name() ); ?></strong>
							<?php if ( '' !== $ofbcore_item->sku() ) : ?>
								<br /><span class="ofbcore-muted"><?php echo esc_html( $ofbcore_item->sku() ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $ofbcore_item->qty ); ?></td>
						<?php if ( $ofbcore_priced ) : ?>
							<td><?php echo wp_kses_post( wc_price( (float) $ofbcore_item->quoted_unit_price ) ); ?></td>
							<td><?php echo wp_kses_post( wc_price( (float) $ofbcore_item->line_total ) ); ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
			<?php if ( $ofbcore_priced ) : ?>
				<tfoot>
					<tr>
						<th scope="row" colspan="3" style="text-align:end;"><?php esc_html_e( 'Total', 'wpfy-b2b-wholesale' ); ?></th>
						<td><strong><?php echo wp_kses_post( wc_price( $quote->total() ) ); ?></strong></td>
					</tr>
				</tfoot>
			<?php endif; ?>
		</table>
	</div>

	<?php if ( '' !== trim( $quote->notes ) ) : ?>
		<section>
			<h3><?php esc_html_e( 'What you told us', 'wpfy-b2b-wholesale' ); ?></h3>
			<p><?php echo nl2br( esc_html( $quote->notes ) ); ?></p>
		</section>
	<?php endif; ?>

	<?php if ( array() !== $attachments ) : ?>
		<section>
			<h3><?php esc_html_e( 'Your attachments', 'wpfy-b2b-wholesale' ); ?></h3>
			<ul>
				<?php foreach ( $attachments as $ofbcore_file ) : ?>
					<li>
						<a href="<?php echo esc_url( (string) $ofbcore_file['url'] ); ?>">
							<?php echo esc_html( (string) $ofbcore_file['name'] ); ?>
						</a>
						<span class="ofbcore-muted">(<?php echo esc_html( size_format( (int) $ofbcore_file['size'] ) ); ?>)</span>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>

	<?php if ( $can_act ) : ?>
		<section class="ofbcore-panel ofbcore-quote__decision ofbcore-stack">
			<h3><?php esc_html_e( 'Ready to go ahead?', 'wpfy-b2b-wholesale' ); ?></h3>

			<p class="ofbcore-muted">
				<?php esc_html_e( 'Accepting turns this into an order at exactly these prices, and takes you to payment.', 'wpfy-b2b-wholesale' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( $form_action ); ?>">
				<?php wp_nonce_field( $nonce_action ); ?>
				<input type="hidden" name="ofbcore_quote_action" value="accept" />
				<input type="hidden" name="quote" value="<?php echo esc_attr( (string) $quote->id ); ?>" />
				<input type="hidden" name="key" value="<?php echo esc_attr( $access_key ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Accept this quote', 'wpfy-b2b-wholesale' ); ?></button>
			</form>

			<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="ofbcore-stack">
				<?php wp_nonce_field( $nonce_action ); ?>
				<input type="hidden" name="ofbcore_quote_action" value="decline" />
				<input type="hidden" name="quote" value="<?php echo esc_attr( (string) $quote->id ); ?>" />
				<input type="hidden" name="key" value="<?php echo esc_attr( $access_key ); ?>" />

				<p class="ofbcore-field">
					<label for="ofbcore-decline-reason"><?php esc_html_e( 'Not this time? Tell us why, if you like.', 'wpfy-b2b-wholesale' ); ?></label>
					<textarea id="ofbcore-decline-reason" name="reason" rows="2"></textarea>
				</p>

				<p><button type="submit" class="button ofbcore-button--danger"><?php esc_html_e( 'Decline', 'wpfy-b2b-wholesale' ); ?></button></p>
			</form>
		</section>
	<?php endif; ?>

	<?php if ( $can_claim ) : ?>
		<section class="ofbcore-panel ofbcore-quote__claim ofbcore-stack">
			<h3><?php esc_html_e( 'Save this to an account', 'wpfy-b2b-wholesale' ); ?></h3>

			<?php if ( ! $claim_signed_in ) : ?>
				<p class="ofbcore-muted">
					<?php
					if ( $registration_enabled ) {
						printf(
							/* translators: %s: the email address the quote was sent to. */
							esc_html__( 'Sign in or register on the store account page using %s, then return to this quote to save it.', 'wpfy-b2b-wholesale' ),
							esc_html( $quote->guest_email )
						);
					} else {
						printf(
							/* translators: %s: the email address the quote was sent to. */
							esc_html__( 'Sign in on the store account page using %s, then return to this quote. If you do not have an account, contact the store.', 'wpfy-b2b-wholesale' ),
							esc_html( $quote->guest_email )
						);
					}
					?>
				</p>
				<p><a class="button" href="<?php echo esc_url( $account_url ); ?>"><?php esc_html_e( 'Go to My Account', 'wpfy-b2b-wholesale' ); ?></a></p>
			<?php elseif ( ! $claim_email_matches ) : ?>
				<p class="ofbcore-muted">
					<?php
					printf(
						/* translators: %s: the email address the quote was sent to. */
						 esc_html__( 'This account uses a different email. Sign out and sign in with %s to save this quote. If you do not have an account for that email, contact the store.', 'wpfy-b2b-wholesale' ),
						esc_html( $quote->guest_email )
					);
					?>
				</p>
			<?php else : ?>
				<p class="ofbcore-muted">
					<?php esc_html_e( 'Your signed-in account uses the email address for this quote.', 'wpfy-b2b-wholesale' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="ofbcore-stack">
					<?php wp_nonce_field( $nonce_action ); ?>
					<input type="hidden" name="ofbcore_quote_action" value="claim" />
					<input type="hidden" name="quote" value="<?php echo esc_attr( (string) $quote->id ); ?>" />
					<input type="hidden" name="key" value="<?php echo esc_attr( $access_key ); ?>" />
					<p><button type="submit" class="button"><?php esc_html_e( 'Save quote to my account', 'wpfy-b2b-wholesale' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
	<?php endif; ?>

</div>
