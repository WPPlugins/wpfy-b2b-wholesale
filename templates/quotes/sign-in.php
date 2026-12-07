<?php
/**
 * Shown to a signed-out visitor on a store that does not quote for guests.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/sign-in.php`.
 *
 * @package OFB\Core
 *
 * @var string $message   Why they cannot go on.
 * @var string $login_url Where to sign in.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="ofbcore-quote-request ofbcore-stack">
	<div class="ofbcore-notice">
		<p><?php echo esc_html( $message ); ?></p>
	</div>

	<p class="ofbcore-cluster">
		<a class="button" href="<?php echo esc_url( $login_url ); ?>"><?php esc_html_e( 'Sign in', 'wpfy-b2b-wholesale' ); ?></a>
	</p>
</div>
