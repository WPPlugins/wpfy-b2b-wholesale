<?php
/**
 * "You are approved" email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/registration-approved.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company     The company.
 * @var \WP_User                    $user        Recipient.
 * @var string                      $account_url The customer's account page.
 * @var string                      $site_name   Store name.
 * @var string                      $site_url    Store address.
 */

defined( 'ABSPATH' ) || exit;

ofbcore_template(
	'emails/header.php',
	array(
		'email_title' => __( 'Your account is open', 'wpfy-b2b-wholesale' ),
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
		esc_html__( 'Good news — the trade account for %1$s at %2$s has been approved. You can place orders straight away.', 'wpfy-b2b-wholesale' ),
		esc_html( $company->name ),
		esc_html( $site_name )
	);
	?>
</p>

<p style="margin:0 0 24px;">
	<a
		href="<?php echo esc_url( $account_url ); ?>"
		style="display:inline-block;padding:12px 20px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;"
	>
		<?php esc_html_e( 'Go to your account', 'wpfy-b2b-wholesale' ); ?>
	</a>
</p>

<p style="margin:0;color:#646970;font-size:14px;">
	<?php esc_html_e( 'Your colleagues can be added from the “My Company” page in your account, so they order on the same terms.', 'wpfy-b2b-wholesale' ); ?>
</p>

<?php
ofbcore_template(
	'emails/footer.php',
	array(
		'site_name' => $site_name,
		'site_url'  => $site_url,
	)
);
