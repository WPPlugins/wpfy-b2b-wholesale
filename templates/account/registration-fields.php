<?php
/**
 * Customer type fields on the registration form.
 *
 * Override by copying to `yourtheme/ofb-core/account/registration-fields.php`.
 *
 * The company fields are shown and hidden by CSS driven off the radio, so the
 * form still works with JavaScript unavailable — everything is present in the
 * markup and validation happens on the server either way.
 *
 * @package OFB\Core
 *
 * @var array<string,string> $types          Customer type slug => label.
 * @var string               $selected       Type selected by default.
 * @var bool                 $require_tax_id Whether a tax number is mandatory.
 * @var string               $invite_token   Invitation token, if the visitor arrived on one.
 * @var string               $invite_field   Form field name for the token.
 */

defined( 'ABSPATH' ) || exit;

if ( '' !== $invite_token ) :
	?>
	<input type="hidden" name="<?php echo esc_attr( $invite_field ); ?>" value="<?php echo esc_attr( $invite_token ); ?>" />
	<?php
	// Someone joining on an invitation is not registering a company; the
	// company they are joining was vetted when it registered.
	return;
endif;
?>

<fieldset class="ofbcore-customer-type">
	<legend><?php esc_html_e( 'Who is this account for?', 'wpfy-b2b-wholesale' ); ?></legend>

	<?php foreach ( $types as $ofbcore_type => $ofbcore_label ) : ?>
		<p class="ofbcore-customer-type__option">
			<label>
				<input
					type="radio"
					name="ofbcore_customer_type"
					value="<?php echo esc_attr( $ofbcore_type ); ?>"
					<?php checked( $selected, $ofbcore_type ); ?>
				/>
				<?php echo esc_html( $ofbcore_label ); ?>
			</label>
		</p>
	<?php endforeach; ?>
</fieldset>

<div class="ofbcore-company-fields">

	<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
		<label for="ofbcore_company_name">
			<?php esc_html_e( 'Company name', 'wpfy-b2b-wholesale' ); ?>
			<span class="required" aria-hidden="true">*</span>
		</label>
		<input
			type="text"
			class="woocommerce-Input woocommerce-Input--text input-text"
			name="ofbcore_company_name"
			id="ofbcore_company_name"
			autocomplete="organization"
			value=""
		/>
	</p>

	<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
		<label for="ofbcore_tax_id">
			<?php esc_html_e( 'Tax / VAT registration number', 'wpfy-b2b-wholesale' ); ?>
			<?php if ( $require_tax_id ) : ?>
				<span class="required" aria-hidden="true">*</span>
			<?php endif; ?>
		</label>
		<input
			type="text"
			class="woocommerce-Input woocommerce-Input--text input-text"
			name="ofbcore_tax_id"
			id="ofbcore_tax_id"
			value=""
		/>
	</p>

	<p class="ofbcore-muted">
		<?php esc_html_e( 'We check company accounts before activating them. You can sign in and browse straight away; ordering opens once we have approved you.', 'wpfy-b2b-wholesale' ); ?>
	</p>

</div>
