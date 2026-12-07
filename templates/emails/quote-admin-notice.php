<?php
/**
 * "A quote request is waiting" email, to the shop.
 *
 * Override by copying to `yourtheme/ofb-core/emails/quote-admin-notice.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote $quote      The quote.
 * @var string                 $review_url Admin link to price it.
 * @var string                 $site_name  Store name.
 * @var string                 $site_url   Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'A quote request is waiting', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px;">
	<tr>
		<td style="padding:4px 0;color:#646970;width:8rem;"><?php esc_html_e( 'Reference', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><strong><?php echo esc_html( $quote->reference() ); ?></strong></td>
	</tr>
	<tr>
		<td style="padding:4px 0;color:#646970;"><?php esc_html_e( 'From', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><?php echo esc_html( $quote->requester_name() ); ?></td>
	</tr>
	<tr>
		<td style="padding:4px 0;color:#646970;"><?php esc_html_e( 'Lines', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><?php echo esc_html( (string) count( $quote->items ) ); ?></td>
	</tr>
	<?php if ( array() !== $quote->attachments ) : ?>
		<tr>
			<td style="padding:4px 0;color:#646970;"><?php esc_html_e( 'Attachments', 'wpfy-b2b-wholesale' ); ?></td>
			<td style="padding:4px 0;"><?php echo esc_html( (string) count( $quote->attachments ) ); ?></td>
		</tr>
	<?php endif; ?>
</table>

<?php if ( '' !== trim( $quote->notes ) ) : ?>
	<p style="margin:0 0 20px;padding:12px 16px;background:#f6f7f7;border-left:3px solid #2271b1;border-radius:4px;">
		<?php echo nl2br( esc_html( $quote->notes ) ); ?>
	</p>
<?php endif; ?>

<p style="margin:0 0 16px;">
	<a
		href="<?php echo esc_url( $review_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'Price it', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
