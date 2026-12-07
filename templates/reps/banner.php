<?php
/**
 * The standing "you are ordering for…" banner.
 *
 * Override by copying to `yourtheme/ofb-core/reps/banner.php`.
 *
 * @package OFB\Core
 *
 * @var OFB\Core\Companies\Company $company      The company being ordered for.
 * @var string                     $nonce_action Nonce action.
 * @var string                     $form_action  Where the exit form posts to.
 * @var string                     $switch_url   The switcher screen.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-acting-banner" role="status">
	<div class="ofbcore-acting-banner__inner">
		<span class="ofbcore-acting-banner__text">
			<?php
			printf(
				/* translators: %s: a company name. */
				esc_html__( 'You are ordering on behalf of %s', 'wpfy-b2b-wholesale' ),
				'<strong>' . esc_html( $company->name ) . '</strong>'
			);
			?>
		</span>

		<span class="ofbcore-acting-banner__actions">
			<a href="<?php echo esc_url( $switch_url ); ?>"><?php esc_html_e( 'Change customer', 'wpfy-b2b-wholesale' ); ?></a>

			<form method="post" action="<?php echo esc_url( $form_action ); ?>">
				<?php wp_nonce_field( $nonce_action ); ?>
				<input type="hidden" name="ofbcore_rep_action" value="exit" />
				<button type="submit"><?php esc_html_e( 'Stop', 'wpfy-b2b-wholesale' ); ?></button>
			</form>
		</span>
	</div>
</div>
