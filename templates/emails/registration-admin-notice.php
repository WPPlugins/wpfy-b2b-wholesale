<?php
/**
 * "A company has registered" email, to the shop.
 *
 * Override by copying to
 * `yourtheme/ofb-core/emails/registration-admin-notice.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company    The company that registered.
 * @var \WP_User                    $user       The applicant.
 * @var string                      $review_url Admin URL for the pending queue.
 * @var string                      $site_name  Store name.
 * @var string                      $site_url   Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'A company has registered', 'wpfy-b2b-wholesale' ),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php esc_html_e( 'A new trade account is waiting to be reviewed.', 'wpfy-b2b-wholesale' ); ?>
</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
	<tr>
		<td style="padding:4px 0;color:#646970;width:9rem;"><?php esc_html_e( 'Company', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><strong><?php echo esc_html( $company->name ); ?></strong></td>
	</tr>
	<tr>
		<td style="padding:4px 0;color:#646970;"><?php esc_html_e( 'Tax / VAT', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><?php echo esc_html( '' !== $company->tax_id ? $company->tax_id : __( 'Not given', 'wpfy-b2b-wholesale' ) ); ?></td>
	</tr>
	<tr>
		<td style="padding:4px 0;color:#646970;"><?php esc_html_e( 'Applicant', 'wpfy-b2b-wholesale' ); ?></td>
		<td style="padding:4px 0;"><?php echo esc_html( $user->display_name ); ?> &lt;<?php echo esc_html( $user->user_email ); ?>&gt;</td>
	</tr>
</table>

<p style="margin:0 0 16px;">
	<a
		href="<?php echo esc_url( $review_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'Review the application', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'Until it is approved, this account can browse but cannot order.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
