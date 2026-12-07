<?php
/**
 * Company invitation email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/company-invite.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company     $company     The company.
 * @var \OFB\Core\Companies\CompanyUser $link        The invitation.
 * @var string                          $accept_url  Link that accepts the invitation.
 * @var string                          $role_label  Role they are being invited into.
 * @var string                          $site_name   Store name.
 * @var string                          $site_url    Store address.
 * @var int                             $expiry_days Days before the link stops working.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => sprintf(
			/* translators: %s: company name. */
			__( 'You have been invited to join %s', 'wpfy-b2b-wholesale' ),
			$company->name
		),
		'site_name'   => $site_name,
	)
);
?>

<p style="margin:0 0 16px;">
	<?php
	printf(
		/* translators: 1: company name, 2: store name, 3: role name. */
		esc_html__( '%1$s has invited you to buy on their account at %2$s as a %3$s.', 'wpfy-b2b-wholesale' ),
		esc_html( $company->name ),
		esc_html( $site_name ),
		esc_html( $role_label )
	);
	?>
</p>

<p style="margin:0 0 24px;">
	<a
		href="<?php echo esc_url( $accept_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'Accept the invitation', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<p style="margin:0 0 16px;color:#646970;font-size:14px;">
	<?php
	printf(
		/* translators: %s: the email address the invitation was sent to. */
		esc_html__( 'Sign in as %s to accept, or create an account with that address. The invitation only works for that address.', 'wpfy-b2b-wholesale' ),
		esc_html( $link->invite_email )
	);
	?>
</p>

<p style="margin:0 0 16px;color:#646970;font-size:14px;">
	<?php
	printf(
		/* translators: %d: number of days the invitation stays valid. */
		esc_html( _n( 'This link expires in %d day.', 'This link expires in %d days.', (int) $expiry_days, 'wpfy-b2b-wholesale' ) ),
		(int) $expiry_days
	);
	?>
</p>

<p style="margin:0;color:#646970;font-size:13px;">
	<?php esc_html_e( 'If you were not expecting this, you can ignore this email — nothing happens until you accept.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
