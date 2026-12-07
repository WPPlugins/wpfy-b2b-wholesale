<?php
/**
 * Shown when the account page is reached by someone with no company.
 *
 * Reached only by typing the URL directly: the menu item is never rendered for
 * a customer who belongs to no company.
 *
 * Override by copying to `yourtheme/ofb-core/company/no-company.php`.
 *
 * @package OFB\Core
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-notice">
	<p><?php esc_html_e( 'Your account is not linked to a company.', 'wpfy-b2b-wholesale' ); ?></p>
</div>
