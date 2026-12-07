<?php
/**
 * Shown to someone who cannot order on a customer's behalf.
 *
 * Override by copying to `yourtheme/ofb-core/reps/no-access.php`.
 *
 * @package OFB\Core
 *
 * @var string $message Why not.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-rep-switcher ofbcore-stack">
	<div class="ofbcore-notice">
		<p><?php echo esc_html( $message ); ?></p>
	</div>
</div>
