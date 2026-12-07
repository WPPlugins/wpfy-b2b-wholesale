<?php
/**
 * Invite a colleague form.
 *
 * Override by copying to `yourtheme/ofb-core/company/invite-form.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company      The company.
 * @var array<string,string>        $roles        Role slug => label.
 * @var string                      $nonce_action Nonce action for the form.
 * @var string                      $form_action  Where the form posts to.
 */

defined( 'ABSPATH' ) || exit;
?>

<section class="ofbcore-panel ofbcore-invite ofbcore-stack">

	<h2><?php esc_html_e( 'Invite a colleague', 'wpfy-b2b-wholesale' ); ?></h2>

	<p class="ofbcore-muted">
		<?php esc_html_e( 'They get an email with a link that adds them to this company. The link only works for the address you send it to.', 'wpfy-b2b-wholesale' ); ?>
	</p>

	<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="ofbcore-invite__form">
		<?php wp_nonce_field( $nonce_action ); ?>
		<input type="hidden" name="ofbcore_company_action" value="invite" />
		<input type="hidden" name="company_id" value="<?php echo esc_attr( (string) $company->id ); ?>" />

		<p class="ofbcore-field">
			<label for="ofbcore-invite-email"><?php esc_html_e( 'Email address', 'wpfy-b2b-wholesale' ); ?></label>
			<input type="email" id="ofbcore-invite-email" name="invite_email" required autocomplete="email" />
		</p>

		<p class="ofbcore-field">
			<label for="ofbcore-invite-role"><?php esc_html_e( 'Role', 'wpfy-b2b-wholesale' ); ?></label>
			<select id="ofbcore-invite-role" name="role">
				<?php foreach ( $roles as $ofbcore_role => $ofbcore_label ) : ?>
					<option value="<?php echo esc_attr( $ofbcore_role ); ?>">
						<?php echo esc_html( $ofbcore_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>

		<p class="ofbcore-field">
			<label for="ofbcore-invite-limit"><?php esc_html_e( 'Spending limit', 'wpfy-b2b-wholesale' ); ?></label>
			<input
				type="number" step="0.01" min="0"
				id="ofbcore-invite-limit"
				name="spending_limit"
				placeholder="<?php esc_attr_e( 'No cap', 'wpfy-b2b-wholesale' ); ?>"
			/>
			<span class="ofbcore-muted"><?php esc_html_e( 'Optional. Leave empty for no personal cap.', 'wpfy-b2b-wholesale' ); ?></span>
		</p>

		<p>
			<button type="submit" class="button"><?php esc_html_e( 'Send invitation', 'wpfy-b2b-wholesale' ); ?></button>
		</p>
	</form>

</section>
