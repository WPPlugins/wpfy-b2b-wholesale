<?php
/**
 * The bulk order pad.
 *
 * Override by copying to `yourtheme/ofb-core/bulk-order/pad.php`.
 *
 * @package OFB\Core
 *
 * @var OFB\Core\BulkOrder\ResolvedLine[] $rows          Rows already on the pad.
 * @var int                               $blank_rows    Empty rows to add under them.
 * @var array<string, mixed>              $summary       What the last submission did.
 * @var array<int, string>                $rejected      Rows the file reader threw out, line => reason.
 * @var bool                              $allow_csv     Whether uploading is offered.
 * @var int                               $max_rows      Most rows accepted in one go.
 * @var bool                              $prices_hidden Whether prices may be shown at all.
 * @var string                            $nonce_action  Nonce action.
 * @var string                            $form_action   Where the forms post to.
 * @var string                            $template_url  The CSV template.
 * @var string                            $cart_url      The cart.
 * @var string                            $quote_url     The quote basket, or '' when quotes are off.
 * @var string                            $shop_url      Back to the catalogue.
 */

defined( 'ABSPATH' ) || exit;

use OFB\Core\BulkOrder\ResolvedLine;

$ofbcore_columns = $prices_hidden ? 4 : 6;
?>

<div class="ofbcore-bulk-order ofbcore-stack">

	<?php if ( array() !== $rejected ) : ?>
		<div class="ofbcore-notice ofbcore-notice--warning">
			<p><strong><?php esc_html_e( 'Some rows of that file could not be read:', 'wpfy-b2b-wholesale' ); ?></strong></p>
			<ul class="ofbcore-bulk-order__rejected">
				<?php foreach ( $rejected as $ofbcore_line => $ofbcore_reason ) : ?>
					<li>
						<?php
						printf(
							/* translators: 1: a line number in the uploaded file, 2: the reason. */
							esc_html__( 'Line %1$d — %2$s', 'wpfy-b2b-wholesale' ),
							(int) $ofbcore_line,
							esc_html( $ofbcore_reason )
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $summary['lines'] ) ) : ?>
		<?php
		ofbcore_template(
			'bulk-order/summary.php',
			array(
				'summary'   => $summary,
				'cart_url'  => $cart_url,
				'quote_url' => $quote_url,
			)
		);
		?>
	<?php endif; ?>

	<?php if ( $allow_csv ) : ?>
		<form class="ofbcore-bulk-order__upload ofbcore-panel" method="post" action="<?php echo esc_url( $form_action ); ?>" enctype="multipart/form-data">
			<?php wp_nonce_field( $nonce_action ); ?>
			<input type="hidden" name="ofbcore_bulk_action" value="upload" />

			<h3><?php esc_html_e( 'Already have it in a spreadsheet?', 'wpfy-b2b-wholesale' ); ?></h3>

			<p class="ofbcore-muted">
				<?php esc_html_e( 'Upload a CSV with a part-number column and a quantity column. We will read it into the pad below so you can check it before anything is added.', 'wpfy-b2b-wholesale' ); ?>
			</p>

			<p class="ofbcore-cluster">
				<label class="ofbcore-sr-only" for="ofbcore-order-file"><?php esc_html_e( 'Order file', 'wpfy-b2b-wholesale' ); ?></label>
				<input type="file" id="ofbcore-order-file" name="order_file" accept=".csv,text/csv,text/plain" required="required" />
				<button type="submit" class="button"><?php esc_html_e( 'Read the file', 'wpfy-b2b-wholesale' ); ?></button>
				<a href="<?php echo esc_url( $template_url ); ?>"><?php esc_html_e( 'Download a template', 'wpfy-b2b-wholesale' ); ?></a>
			</p>
		</form>
	<?php endif; ?>

	<form class="ofbcore-bulk-order__pad" method="post" action="<?php echo esc_url( $form_action ); ?>">
		<?php wp_nonce_field( $nonce_action ); ?>
		<input type="hidden" name="ofbcore_bulk_action" value="add" />

		<div class="ofbcore-table-wrap">
		<table class="ofbcore-table ofbcore-bulk-order__table" data-ofbcore-bulk-table="1" data-max-rows="<?php echo esc_attr( (string) $max_rows ); ?>">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Part number', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Item', 'wpfy-b2b-wholesale' ); ?></th>
					<?php if ( ! $prices_hidden ) : ?>
						<th scope="col"><?php esc_html_e( 'Price each', 'wpfy-b2b-wholesale' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Total', 'wpfy-b2b-wholesale' ); ?></th>
					<?php endif; ?>
					<th scope="col"><span class="ofbcore-sr-only"><?php esc_html_e( 'Remove', 'wpfy-b2b-wholesale' ); ?></span></th>
				</tr>
			</thead>

			<tbody data-ofbcore-bulk-rows="1">
				<?php foreach ( $rows as $ofbcore_row ) : ?>
					<tr class="ofbcore-bulk-order__row<?php echo $ofbcore_row->is_accepted() ? '' : ' ofbcore-bulk-order__row--error'; ?>" data-ofbcore-bulk-row="1">
						<td>
							<label class="ofbcore-sr-only"><?php esc_html_e( 'Part number', 'wpfy-b2b-wholesale' ); ?></label>
							<input type="text" name="sku[]" value="<?php echo esc_attr( $ofbcore_row->input ); ?>" autocomplete="off" data-ofbcore-sku="1" />
						</td>
						<td>
							<label class="ofbcore-sr-only"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></label>
							<input type="number" name="qty[]" value="<?php echo esc_attr( (string) max( 1, $ofbcore_row->qty ) ); ?>" min="1" step="1" inputmode="numeric" data-ofbcore-qty="1" />
						</td>
						<td data-ofbcore-name="1">
							<?php if ( $ofbcore_row->is_accepted() ) : ?>
								<strong><?php echo esc_html( $ofbcore_row->name() ); ?></strong>
							<?php endif; ?>

							<?php if ( '' !== $ofbcore_row->reason ) : ?>
								<span class="ofbcore-bulk-order__reason"><?php echo esc_html( $ofbcore_row->reason ); ?></span>
							<?php endif; ?>
						</td>
						<?php if ( ! $prices_hidden ) : ?>
							<td data-ofbcore-price="1">
								<?php
								if ( ResolvedLine::QUOTE === $ofbcore_row->destination ) {
									esc_html_e( 'To be quoted', 'wpfy-b2b-wholesale' );
								} elseif ( $ofbcore_row->is_accepted() ) {
									echo wp_kses_post( wc_price( $ofbcore_row->unit_price ) );
								}
								?>
							</td>
							<td data-ofbcore-total="1">
								<?php
								if ( $ofbcore_row->is_accepted() && ResolvedLine::QUOTE !== $ofbcore_row->destination ) {
									echo wp_kses_post( wc_price( $ofbcore_row->total() ) );
								}
								?>
							</td>
						<?php endif; ?>
						<td>
							<button type="button" class="ofbcore-bulk-order__remove" data-ofbcore-remove="1">
								<span aria-hidden="true">&times;</span>
								<span class="ofbcore-sr-only"><?php esc_html_e( 'Remove this row', 'wpfy-b2b-wholesale' ); ?></span>
							</button>
						</td>
					</tr>
				<?php endforeach; ?>

				<?php for ( $ofbcore_i = 0; $ofbcore_i < $blank_rows; $ofbcore_i++ ) : ?>
					<tr class="ofbcore-bulk-order__row" data-ofbcore-bulk-row="1">
						<td>
							<label class="ofbcore-sr-only"><?php esc_html_e( 'Part number', 'wpfy-b2b-wholesale' ); ?></label>
							<input type="text" name="sku[]" value="" autocomplete="off" data-ofbcore-sku="1" />
						</td>
						<td>
							<label class="ofbcore-sr-only"><?php esc_html_e( 'Quantity', 'wpfy-b2b-wholesale' ); ?></label>
							<input type="number" name="qty[]" value="1" min="1" step="1" inputmode="numeric" data-ofbcore-qty="1" />
						</td>
						<td data-ofbcore-name="1"></td>
						<?php if ( ! $prices_hidden ) : ?>
							<td data-ofbcore-price="1"></td>
							<td data-ofbcore-total="1"></td>
						<?php endif; ?>
						<td>
							<button type="button" class="ofbcore-bulk-order__remove" data-ofbcore-remove="1">
								<span aria-hidden="true">&times;</span>
								<span class="ofbcore-sr-only"><?php esc_html_e( 'Remove this row', 'wpfy-b2b-wholesale' ); ?></span>
							</button>
						</td>
					</tr>
				<?php endfor; ?>
			</tbody>

			<tfoot>
				<tr>
					<td colspan="<?php echo esc_attr( (string) $ofbcore_columns ); ?>">
						<button type="button" class="button" data-ofbcore-add-row="1"><?php esc_html_e( 'Add another row', 'wpfy-b2b-wholesale' ); ?></button>
					</td>
				</tr>
			</tfoot>
		</table>
		</div>

		<p class="ofbcore-cluster">
			<button type="submit" class="button alt"><?php esc_html_e( 'Add all to my order', 'wpfy-b2b-wholesale' ); ?></button>
			<a href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Browse the catalogue instead', 'wpfy-b2b-wholesale' ); ?></a>
		</p>

		<p class="ofbcore-muted">
			<?php esc_html_e( 'Lines above a quantity we quote rather than sell from the shelf go to your quote basket instead of your cart. We will tell you which ones.', 'wpfy-b2b-wholesale' ); ?>
		</p>
	</form>

</div>
