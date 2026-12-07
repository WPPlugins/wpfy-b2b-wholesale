<?php
/**
 * "Your quote is ready" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/quote-sent.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote $quote     The quote.
 * @var string                 $view_url  Link that opens it.
 * @var string                 $site_name Store name.
 * @var string                 $site_url  Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'Your quote is ready', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: %s: a quote reference. */
		esc_html__( 'We have priced %s for you.', 'wpfy-b2b-wholesale' ),
		esc_html( $quote->reference() )
	);
	?>
</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 16px;">
	<?php foreach ( $quote->items as $ofbcore_item ) : ?>
		<tr>
			<td style="padding:6px 0;border-bottom:1px solid #f0f0f1;">
				<?php echo esc_html( $ofbcore_item->name() ); ?>
				<span style="color:#646970;">× <?php echo esc_html( (string) $ofbcore_item->qty ); ?></span>
			</td>
			<td style="padding:6px 0;border-bottom:1px solid #f0f0f1;text-align:right;white-space:nowrap;">
				<?php echo wp_kses_post( wc_price( (float) $ofbcore_item->line_total ) ); ?>
			</td>
		</tr>
	<?php endforeach; ?>
	<tr>
		<td style="padding:10px 0;font-weight:600;"><?php esc_html_e( 'Total', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:10px 0;text-align:right;font-weight:600;white-space:nowrap;">
			<?php echo wp_kses_post( wc_price( $quote->total() ) ); ?>
		</td>
	</tr>
</table>

<?php if ( '' !== $quote->expires_at ) : ?>
	<p style="margin:0 0 16px;color:#646970;font-size:14px;">
		<?php
		printf(
			/* translators: %s: a date. */
			esc_html__( 'This price is good until %s.', 'wpfy-b2b-wholesale' ),
			esc_html( \OFB\Core\Companies\Admin\CompanyAdmin::local_date( $quote->expires_at ) )
		);
		?>
	</p>
<?php endif; ?>

<p style="margin:0 0 24px;">
	<a
		href="<?php echo esc_url( $view_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'View and accept your quote', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'Accepting turns it into an order at exactly these prices. If anything is not right, just reply to this email.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
