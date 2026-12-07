<?php
/**
 * "We have your request" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/quote-received.php`.
 *
 * For a guest this is the only route back to their quote, so the link is the
 * most important thing on it.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote $quote     The quote.
 * @var string                 $view_url  Link that opens it.
 * @var bool                   $is_guest  Whether they have no account.
 * @var string                 $site_name Store name.
 * @var string                 $site_url  Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'Thanks — we have your request', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: 1: a quote reference, 2: number of lines. */
		esc_html( _n( 'Your request %1$s is with us — %2$d line to price.', 'Your request %1$s is with us — %2$d lines to price.', count( $quote->items ), 'wpfy-b2b-wholesale' ) ),
		esc_html( $quote->reference() ),
		count( $quote->items )
	);
	?>
</p>

<p style="margin:0 0 24px;">
	<a
		href="<?php echo esc_url( $view_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'View your request', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<?php if ( $is_guest ) : ?>
	<p style="margin:0 0 16px;color:#646970;font-size:14px;">
		<?php esc_html_e( 'Keep this email — that link opens your quote at any time, without signing in. You can turn it into an account from that page whenever you like.', 'wpfy-b2b-wholesale' ); ?>
	</p>
<?php endif; ?>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 16px;border-top:1px solid #dcdcde;">
	<tr>
		<td style="padding:12px 0 0;">
			<?php foreach ( $quote->items as $ofbcore_item ) : ?>
				<div style="padding:4px 0;">
					<strong><?php echo esc_html( $ofbcore_item->name() ); ?></strong>
					<span style="color:#646970;">× <?php echo esc_html( (string) $ofbcore_item->qty ); ?></span>
				</div>
			<?php endforeach; ?>
		</td>
	</tr>
</table>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'We will email you as soon as it is priced.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
