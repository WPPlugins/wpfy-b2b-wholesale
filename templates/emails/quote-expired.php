<?php
/**
 * "Your quote has expired" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/quote-expired.php`.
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
		'email_title' => __( 'Your quote has expired', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: %s: a quote reference. */
		esc_html__( 'The price we gave you on %s has now lapsed.', 'wpfy-b2b-wholesale' ),
		esc_html( $quote->reference() )
	);
	?>
</p>

<p style="margin:0 0 16px;">
	<?php esc_html_e( 'Nothing is lost — reply to this email and we will price it again at today’s costs.', 'wpfy-b2b-wholesale' ); ?>
</p>

<p style="margin:0;color:#646970;font-size:14px;">
	<a href="<?php echo esc_url( $view_url ); ?>" style="color:#2271b1;">
		<?php esc_html_e( 'See what was on it', 'wpfy-b2b-wholesale' ); ?>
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
