<?php
/**
 * Persistent notice shown to an account that cannot order yet.
 *
 * Override by copying to `yourtheme/ofb-core/account/pending-notice.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company $company The company.
 * @var string                      $reason  Why ordering is unavailable.
 * @var string                      $status  The company's status slug.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_tone = 'rejected' === $status ? 'danger' : 'warning';
?>

<div
	class="ofbcore-account-notice ofbcore-notice ofbcore-notice--<?php echo esc_attr( $ofbcore_tone ); ?>"
	role="status"
>
	<p>
		<strong><?php echo esc_html( $company->name ); ?></strong>
		— <?php echo esc_html( $reason ); ?>
	</p>
</div>
