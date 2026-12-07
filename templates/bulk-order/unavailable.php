<?php
/**
 * Shown to someone who cannot use the order pad.
 *
 * Override by copying to `yourtheme/ofb-core/bulk-order/unavailable.php`.
 *
 * @package OFB\Core
 *
 * @var string $reason    Why they cannot.
 * @var string $login_url Where to sign in.
 * @var bool   $logged_in Whether they are signed in already.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-bulk-order ofbcore-stack">

	<div class="ofbcore-notice">
		<p><?php echo esc_html( $reason ); ?></p>
	</div>

	<?php if ( ! $logged_in ) : ?>
		<p class="ofbcore-cluster">
			<a class="button" href="<?php echo esc_url( $login_url ); ?>"><?php esc_html_e( 'Sign in', 'wpfy-b2b-wholesale' ); ?></a>
		</p>
	<?php endif; ?>

</div>
