<?php
/**
 * "The customer has decided" email, to the shop.
 *
 * Override by copying to `yourtheme/ofb-core/emails/quote-decision.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Quotes\Quote $quote      The quote.
 * @var string                 $decision   The status they moved it to.
 * @var string                 $review_url Admin link to it.
 * @var string                 $site_name  Store name.
 * @var string                 $site_url   Store address.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_accepted = \OFB\Core\Quotes\QuoteStatus::ACCEPTED === $decision;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => $ofbcore_accepted
			? __( 'A quote was accepted', 'wpfy-b2b-wholesale' )
			: __( 'A quote was declined', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: 1: a quote reference, 2: the requester's name. */
		esc_html__( '%1$s, from %2$s.', 'wpfy-b2b-wholesale' ),
		esc_html( $quote->reference() ),
		esc_html( $quote->requester_name() )
	);
	?>
</p>

<?php if ( $ofbcore_accepted ) : ?>
	<p style="margin:0 0 16px;">
		<?php
		printf(
			/* translators: %s: the quoted total. */
			esc_html__( 'It is now an order for %s, awaiting payment.', 'wpfy-b2b-wholesale' ),
			esc_html( wp_strip_all_tags( wc_price( $quote->total() ) ) )
		);
		?>
	</p>
<?php elseif ( '' !== trim( $quote->admin_notes ) ) : ?>
	<p style="margin:0 0 16px;padding:12px 16px;background:#f6f7f7;border-left:3px solid #b32d2e;border-radius:4px;">
		<?php echo nl2br( esc_html( $quote->admin_notes ) ); ?>
	</p>
<?php endif; ?>

<p style="margin:0;">
	<a href="<?php echo esc_url( $review_url ); ?>" style="color:#2271b1;">
		<?php esc_html_e( 'Open the quote', 'wpfy-b2b-wholesale' ); ?>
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
