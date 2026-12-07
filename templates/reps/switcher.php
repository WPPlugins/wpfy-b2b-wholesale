<?php
/**
 * The rep's company switcher.
 *
 * Override by copying to `yourtheme/ofb-core/reps/switcher.php`.
 *
 * @package OFB\Core
 *
 * @var OFB\Core\Companies\Company|null $acting       The company being ordered for, if any.
 * @var OFB\Core\Companies\Company[]    $recent       Recently used companies.
 * @var OFB\Core\Companies\Company[]    $results      Search results.
 * @var string                          $search       The search term.
 * @var bool                            $searched     Whether a search was run.
 * @var string[]                        $allowed      What a switched rep may do.
 * @var string[]                        $withheld     What they do not gain.
 * @var string                          $nonce_action Nonce action.
 * @var string                          $form_action  Where the forms post to.
 * @var string                          $shop_url     The catalogue.
 */

defined( 'ABSPATH' ) || exit;

// A GET form replaces the action URL's query string. Keep the account endpoint
// and page ID when this site uses plain permalinks.
parse_str( (string) wp_parse_url( $form_action, PHP_URL_QUERY ), $ofbcore_search_args );

/**
 * One row of the company list, with its switch button.
 *
 * @param OFB\Core\Companies\Company      $company The company.
 * @param OFB\Core\Companies\Company|null $acting  The company currently acted for.
 * @param string                          $action  Form action URL.
 * @param string                          $nonce   Nonce action.
 * @return void
 */
$ofbcore_render_row = static function ( $company, $acting, string $action, string $nonce ): void {
	$is_current = $acting instanceof OFB\Core\Companies\Company && $acting->id === $company->id;
	?>
	<li class="ofbcore-rep-switcher__item<?php echo $is_current ? ' is-current' : ''; ?>">
		<span class="ofbcore-rep-switcher__name">
			<strong><?php echo esc_html( $company->name ); ?></strong>
			<?php if ( '' !== $company->billing_address->get( 'city' ) ) : ?>
				<span class="ofbcore-muted"><?php echo esc_html( $company->billing_address->get( 'city' ) ); ?></span>
			<?php endif; ?>
		</span>

		<?php if ( $is_current ) : ?>
			<span class="ofbcore-rep-switcher__current"><?php esc_html_e( 'Currently ordering for', 'wpfy-b2b-wholesale' ); ?></span>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<?php wp_nonce_field( $nonce ); ?>
				<input type="hidden" name="ofbcore_rep_action" value="switch" />
				<input type="hidden" name="company_id" value="<?php echo esc_attr( (string) $company->id ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Order for them', 'wpfy-b2b-wholesale' ); ?></button>
			</form>
		<?php endif; ?>
	</li>
	<?php
};
?>

<div class="ofbcore-rep-switcher ofbcore-stack">

	<?php if ( $acting instanceof OFB\Core\Companies\Company ) : ?>
		<div class="ofbcore-panel ofbcore-rep-switcher__acting">
			<h3>
				<?php
				printf(
					/* translators: %s: a company name. */
					esc_html__( 'You are ordering for %s', 'wpfy-b2b-wholesale' ),
					'<strong>' . esc_html( $acting->name ) . '</strong>'
				);
				?>
			</h3>

			<p class="ofbcore-muted">
				<?php esc_html_e( 'Prices, quotes and credit are theirs. Every order you place will record your name alongside the company’s.', 'wpfy-b2b-wholesale' ); ?>
			</p>

			<div class="ofbcore-cluster">
				<a class="button alt" href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Start ordering', 'wpfy-b2b-wholesale' ); ?></a>

				<form method="post" action="<?php echo esc_url( $form_action ); ?>">
					<?php wp_nonce_field( $nonce_action ); ?>
					<input type="hidden" name="ofbcore_rep_action" value="exit" />
					<button type="submit" class="button"><?php esc_html_e( 'Stop ordering for them', 'wpfy-b2b-wholesale' ); ?></button>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<div class="ofbcore-panel">
		<h3><?php esc_html_e( 'What you can and cannot do', 'wpfy-b2b-wholesale' ); ?></h3>

		<div class="ofbcore-grid">
			<div>
				<h4><?php esc_html_e( 'While ordering for a customer you can', 'wpfy-b2b-wholesale' ); ?></h4>
				<ul class="ofbcore-rep-switcher__can">
					<?php foreach ( $allowed as $ofbcore_label ) : ?>
						<li><?php echo esc_html( $ofbcore_label ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>

			<div>
				<h4><?php esc_html_e( 'You still cannot', 'wpfy-b2b-wholesale' ); ?></h4>
				<ul class="ofbcore-rep-switcher__cannot">
					<?php foreach ( $withheld as $ofbcore_label ) : ?>
						<li><?php echo esc_html( $ofbcore_label ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p class="ofbcore-muted">
					<?php esc_html_e( 'Switching lets you buy for a customer. It never gives you their account management.', 'wpfy-b2b-wholesale' ); ?>
				</p>
			</div>
		</div>
	</div>

	<div class="ofbcore-panel ofbcore-rep-switcher__search">
		<h3><?php esc_html_e( 'Find a customer', 'wpfy-b2b-wholesale' ); ?></h3>

		<form class="ofbcore-cluster" method="get" action="<?php echo esc_url( $form_action ); ?>">
			<?php foreach ( $ofbcore_search_args as $ofbcore_arg => $ofbcore_value ) : ?>
				<?php if ( 'company_search' !== $ofbcore_arg && is_string( $ofbcore_value ) ) : ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $ofbcore_arg ); ?>" value="<?php echo esc_attr( $ofbcore_value ); ?>" />
				<?php endif; ?>
			<?php endforeach; ?>
			<label class="ofbcore-sr-only" for="ofbcore-company-search"><?php esc_html_e( 'Company name', 'wpfy-b2b-wholesale' ); ?></label>
			<input type="search" id="ofbcore-company-search" name="company_search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Company name…', 'wpfy-b2b-wholesale' ); ?>" />
			<button type="submit" class="button"><?php esc_html_e( 'Search', 'wpfy-b2b-wholesale' ); ?></button>
		</form>

		<?php if ( $searched ) : ?>
			<?php if ( array() === $results ) : ?>
				<p><?php esc_html_e( 'No active company matches that.', 'wpfy-b2b-wholesale' ); ?></p>
			<?php else : ?>
				<ul class="ofbcore-rep-switcher__list">
					<?php foreach ( $results as $ofbcore_company ) : ?>
						<?php $ofbcore_render_row( $ofbcore_company, $acting, $form_action, $nonce_action ); ?>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		<?php endif; ?>
	</div>

	<?php if ( array() !== $recent ) : ?>
		<div class="ofbcore-panel">
			<h3><?php esc_html_e( 'Recently ordered for', 'wpfy-b2b-wholesale' ); ?></h3>

			<ul class="ofbcore-rep-switcher__list">
				<?php foreach ( $recent as $ofbcore_company ) : ?>
					<?php $ofbcore_render_row( $ofbcore_company, $acting, $form_action, $nonce_action ); ?>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

</div>
