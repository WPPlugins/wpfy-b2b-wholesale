<?php
/**
 * Shown when a quote cannot be reached.
 *
 * Deliberately the same message whether the quote does not exist or the visitor
 * simply may not see it — telling them apart would let someone confirm that a
 * quote exists by trying ids.
 *
 * Override by copying to `yourtheme/ofb-core/quotes/not-found.php`.
 *
 * @package OFB\Core
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="ofbcore-notice ofbcore-notice--warning">
	<p><?php esc_html_e( 'That quote is not available. If you followed a link from an email, it may have been replaced by a newer one.', 'wpfy-b2b-wholesale' ); ?></p>
</div>
