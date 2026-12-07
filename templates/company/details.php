<?php
/**
 * Company details panel.
 *
 * Override by copying to `yourtheme/ofb-core/company/details.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company        The company.
 * @var string                      $role_label     Viewer's role, translated.
 * @var float|null                  $spending_limit Viewer's personal cap, if any.
 * @var string[]                    $permissions    Permissions the viewer holds.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_money = static function ( float $amount ): string {
	return function_exists( 'wc_price' )
		? wc_price( $amount )
		: number_format_i18n( $amount, 2 );
};
?>

<section class="ofbcore-panel ofbcore-company-details">

	<h2 class="ofbcore-company-details__name"><?php echo esc_html( $company->name ); ?></h2>

	<?php if ( ! $company->is_active() ) : ?>
		<p class="ofbcore-notice ofbcore-notice--warning">
			<?php
			printf(
				/* translators: %s: company status, e.g. "Pending approval". */
				esc_html__( 'This account is currently %s. Ordering is unavailable until it is active.', 'wpfy-b2b-wholesale' ),
				esc_html( strtolower( $company->status_label() ) )
			);
			?>
		</p>
	<?php endif; ?>

	<dl class="ofbcore-company-details__list">

		<dt><?php esc_html_e( 'Your role', 'wpfy-b2b-wholesale' ); ?></dt>
		<dd><?php echo esc_html( $role_label ); ?></dd>

		<?php if ( '' !== $company->tax_id ) : ?>
			<dt><?php esc_html_e( 'Tax / VAT number', 'wpfy-b2b-wholesale' ); ?></dt>
			<dd><?php echo esc_html( $company->tax_id ); ?></dd>
		<?php endif; ?>

		<?php if ( null !== $spending_limit ) : ?>
			<dt><?php esc_html_e( 'Your spending limit', 'wpfy-b2b-wholesale' ); ?></dt>
			<dd><?php echo wp_kses_post( $ofbcore_money( (float) $spending_limit ) ); ?></dd>
		<?php endif; ?>

		<?php if ( $company->has_credit_account() && in_array( \OFB\Core\Companies\CompanyPermissions::VIEW_INVOICES, (array) $permissions, true ) ) : ?>
			<dt><?php esc_html_e( 'Credit available', 'wpfy-b2b-wholesale' ); ?></dt>
			<dd>
				<?php
				printf(
					/* translators: 1: credit remaining, 2: total credit limit. */
					esc_html__( '%1$s of %2$s', 'wpfy-b2b-wholesale' ),
					wp_kses_post( $ofbcore_money( $company->available_credit() ) ),
					wp_kses_post( $ofbcore_money( $company->credit_limit ) )
				);
				?>
			</dd>
		<?php endif; ?>

		<?php if ( ! $company->billing_address->is_empty() ) : ?>
			<dt><?php esc_html_e( 'Billing address', 'wpfy-b2b-wholesale' ); ?></dt>
			<dd><?php echo esc_html( $company->billing_address->to_string() ); ?></dd>
		<?php endif; ?>

		<?php foreach ( $company->shipping_addresses as $ofbcore_address ) : ?>
			<dt>
				<?php
				$ofbcore_label = $ofbcore_address->get( 'label' );

				echo esc_html( '' !== $ofbcore_label ? $ofbcore_label : __( 'Shipping address', 'wpfy-b2b-wholesale' ) );
				?>
			</dt>
			<dd><?php echo esc_html( $ofbcore_address->to_string() ); ?></dd>
		<?php endforeach; ?>

	</dl>

</section>
