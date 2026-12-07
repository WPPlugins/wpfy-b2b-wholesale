<?php
/**
 * "We could not approve this" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/registration-rejected.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company   The company.
 * @var \WP_User                    $user      Recipient.
 * @var string                      $reason    Reason given by the shop. May be empty.
 * @var string                      $site_name Store name.
 * @var string                      $site_url  Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'About your account application', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: %s: the recipient's first name or login. */
		esc_html__( 'Hello %s,', 'wpfy-b2b-wholesale' ),
		esc_html( '' !== $user->first_name ? $user->first_name : $user->display_name )
	);
	?>
</p>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: 1: company name, 2: store name. */
		esc_html__( 'Thank you for applying for a trade account for %1$s at %2$s. We are not able to open it at the moment.', 'wpfy-b2b-wholesale' ),
		esc_html( $company->name ),
		esc_html( $site_name )
	);
	?>
</p>

<?php if ( '' !== trim( (string) $reason ) ) : ?>
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 16px;">
		<tr>
			<td style="padding:12px 16px;background:#f6f7f7;border-left:3px solid #b32d2e;border-radius:4px;">
				<strong style="display:block;margin-bottom:4px;"><?php esc_html_e( 'Why', 'wpfy-b2b-wholesale' ); ?></strong>
				<?php echo nl2br( esc_html( (string) $reason ) ); ?>
			</td>
		</tr>
	</table>
<?php endif; ?>

<p style="margin:0 0 16px;">
	<?php esc_html_e( 'If you think we have got this wrong, or you can send us what is missing, reply to this email and we will take another look. Your details are kept, so nothing has to be filled in twice.', 'wpfy-b2b-wholesale' ); ?>
</p>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'You can still sign in and browse; only ordering on account is unavailable.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
