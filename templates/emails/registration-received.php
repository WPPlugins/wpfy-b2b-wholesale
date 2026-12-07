<?php
/**
 * "We have your application" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/registration-received.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company   The company that registered.
 * @var \WP_User                    $user      The person who registered.
 * @var string                      $site_name Store name.
 * @var string                      $site_url  Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'Thanks — we have your application', 'wpfy-b2b-wholesale' ),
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
		esc_html__( 'We have received your application to open a trade account for %1$s at %2$s.', 'wpfy-b2b-wholesale' ),
		esc_html( $company->name ),
		esc_html( $site_name )
	);
	?>
</p>

<p style="margin:0 0 16px;">
	<?php esc_html_e( 'Someone will review it shortly. In the meantime you can sign in and browse the catalogue — ordering opens as soon as your account is approved, and we will email you the moment it is.', 'wpfy-b2b-wholesale' ); ?>
</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 16px;border-top:1px solid #dcdcde;">
	<tr>
		<td style="padding:12px 0 0;color:#646970;font-size:14px;">
			<strong style="color:#1d2327;"><?php esc_html_e( 'Company', 'wpfy-b2b-wholesale' ); ?>:</strong>
			<?php echo esc_html( $company->name ); ?><br />
			<?php if ( '' !== $company->tax_id ) : ?>
				<strong style="color:#1d2327;"><?php esc_html_e( 'Tax / VAT number', 'wpfy-b2b-wholesale' ); ?>:</strong>
				<?php echo esc_html( $company->tax_id ); ?>
			<?php endif; ?>
		</td>
	</tr>
</table>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'If any of that is wrong, just reply to this email and we will put it right.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
