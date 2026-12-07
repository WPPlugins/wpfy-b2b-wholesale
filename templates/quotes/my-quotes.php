<?php
/**
 * The customer's quotes, in the account area.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/my-quotes.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote[]           $quotes      Their quotes, newest first.
 * @var \OFB\Core\Quotes\QuotesModule      $module      For building links.
 * @var string                             $request_url Where to ask for something new.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-my-quotes ofbcore-stack">

	<?php if ( array() === $quotes ) : ?>

		<div class="ofbcore-notice">
			<p><?php esc_html_e( 'You have not asked us for a price yet.', 'wpfy-b2b-wholesale' ); ?></p>
		</div>

		<p><a class="button" href="<?php echo esc_url( $request_url ); ?>"><?php esc_html_e( 'Request a quote', 'wpfy-b2b-wholesale' ); ?></a></p>

		<?php return; ?>
	<?php endif; ?>

	<div class="ofbcore-table-wrap">
		<table class="ofbcore-table ofbcore-my-quotes__table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Quote', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Requested', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Lines', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Total', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wpfy-b2b-wholesale' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $quotes as $ofbcore_quote ) : ?>
					<tr>
						<td>
							<a href="<?php echo esc_url( $module->quote_url( $ofbcore_quote ) ); ?>">
								<?php echo esc_html( $ofbcore_quote->reference() ); ?>
							</a>
						</td>
						<td>
							<?php echo esc_html( \OFB\Core\Companies\Admin\CompanyAdmin::local_date( $ofbcore_quote->submitted_at ) ); ?>
						</td>
						<td><?php echo esc_html( (string) count( $ofbcore_quote->items ) ); ?></td>
						<td>
							<?php
							echo $ofbcore_quote->is_fully_priced()
								? wp_kses_post( wc_price( $ofbcore_quote->total() ) )
								: '<span class="ofbcore-muted">' . esc_html__( 'Awaiting a price', 'wpfy-b2b-wholesale' ) . '</span>';
							?>
						</td>
						<td>
							<span class="ofbcore-status ofbcore-status--<?php echo esc_attr( $ofbcore_quote->status ); ?>">
								<?php echo esc_html( $ofbcore_quote->status_label() ); ?>
							</span>
							<?php if ( $ofbcore_quote->is_actionable() ) : ?>
								<br /><a href="<?php echo esc_url( $module->quote_url( $ofbcore_quote ) ); ?>">
									<?php esc_html_e( 'Accept or decline', 'wpfy-b2b-wholesale' ); ?>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<p><a class="button" href="<?php echo esc_url( $request_url ); ?>"><?php esc_html_e( 'Request another quote', 'wpfy-b2b-wholesale' ); ?></a></p>

</div>
