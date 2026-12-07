<?php
/**
 * Price rule add/edit screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Admin;

use OFB\Core\Pricing\PriceRule;
use OFB\Core\Pricing\PricingModule;

defined( 'ABSPATH' ) || exit;

/**
 * The form for one price rule.
 *
 * Every control is present in the markup regardless of which scope is chosen;
 * the irrelevant ones are hidden with CSS driven off the select. That means the
 * screen still works with JavaScript unavailable, and the handler validates
 * server-side either way.
 */
final class PriceRuleEditScreen {

	/**
	 * Constructor.
	 *
	 * @param PricingModule $module Pricing module.
	 */
	public function __construct( private readonly PricingModule $module ) {
	}

	/**
	 * Render the screen.
	 *
	 * @param int $rule_id Rule id, or 0 for a new rule.
	 * @return void
	 */
	public function render( int $rule_id ): void {
		$rule = $rule_id > 0 ? $this->module->rules()->find( $rule_id ) : new PriceRule();

		if ( ! $rule instanceof PriceRule ) {
			wp_die( esc_html__( 'That rule no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$is_new = $rule->id <= 0;

		echo '<div class="wrap ofbcore-admin">';

		printf(
			'<h1>%s</h1>',
			esc_html( $is_new ? __( 'Add price rule', 'wpfy-b2b-wholesale' ) : __( 'Edit price rule', 'wpfy-b2b-wholesale' ) )
		);

		printf( '<form method="post" action="%s" class="ofbcore-price-rule-form">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( PriceRuleAdmin::rule_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_save_price_rule" />';
		printf( '<input type="hidden" name="rule_id" value="%d" />', (int) $rule->id );

		$this->render_target( $rule );
		$this->render_scope( $rule );
		$this->render_price( $rule );
		$this->render_window( $rule );

		submit_button( $is_new ? __( 'Create rule', 'wpfy-b2b-wholesale' ) : __( 'Save rule', 'wpfy-b2b-wholesale' ) );

		printf(
			'<a class="button button-secondary" href="%1$s">%2$s</a>',
			esc_url( PriceRuleAdmin::url() ),
			esc_html__( 'Cancel', 'wpfy-b2b-wholesale' )
		);

		echo '</form></div>';
	}

	/**
	 * What the rule prices.
	 *
	 * @param PriceRule $rule The rule.
	 * @return void
	 */
	private function render_target( PriceRule $rule ): void {
		$target = null !== $rule->product_id ? 'product' : ( null !== $rule->category_id ? 'category' : 'all' );

		printf( '<h2>%s</h2>', esc_html__( 'What it prices', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ofbcore-target">' . esc_html__( 'Applies to', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-target" name="target_type" data-ofbcore-toggle="target">';

		foreach ( array(
			'all'      => __( 'Every product', 'wpfy-b2b-wholesale' ),
			'product'  => __( 'One product', 'wpfy-b2b-wholesale' ),
			'category' => __( 'One product category', 'wpfy-b2b-wholesale' ),
		) as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $target, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select></td></tr>';

		printf(
			'<tr class="ofbcore-when-target-product"><th scope="row"><label for="ofbcore-product">%1$s</label></th><td><input type="number" min="0" id="ofbcore-product" name="product_id" value="%2$s" class="regular-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Product ID', 'wpfy-b2b-wholesale' ),
			esc_attr( null === $rule->product_id ? '' : (string) $rule->product_id ),
			esc_html__( 'The numeric ID of the product. The CSV importer accepts SKUs instead, which is usually easier.', 'wpfy-b2b-wholesale' )
		);

		echo '<tr class="ofbcore-when-target-category"><th scope="row"><label for="ofbcore-category">' . esc_html__( 'Category', 'wpfy-b2b-wholesale' ) . '</label></th><td>';

		wp_dropdown_categories(
			array(
				'taxonomy'          => 'product_cat',
				'name'              => 'category_id',
				'id'                => 'ofbcore-category',
				'selected'          => (int) $rule->category_id,
				'show_option_none'  => __( 'Choose a category', 'wpfy-b2b-wholesale' ),
				'option_none_value' => '0',
				'hide_empty'        => false,
				'hierarchical'      => true,
			)
		);

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'A rule on a parent category prices everything beneath it too.', 'wpfy-b2b-wholesale' )
		);

		echo '</td></tr></tbody></table>';
	}

	/**
	 * Who the rule prices for.
	 *
	 * @param PriceRule $rule The rule.
	 * @return void
	 */
	private function render_scope( PriceRule $rule ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Who it prices for', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ofbcore-scope">' . esc_html__( 'Scope', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-scope" name="scope_type" data-ofbcore-toggle="scope">';

		foreach ( PriceRule::scopes() as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $rule->scope_type, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select>';

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Most specific wins. A customer rule beats a company rule, which beats a tier rule. A volume break applies on top of whichever of those won.', 'wpfy-b2b-wholesale' )
		);

		echo '</td></tr>';

		printf(
			'<tr class="ofbcore-when-scope-customer"><th scope="row"><label for="ofbcore-scope-customer">%1$s</label></th><td><input type="number" min="0" id="ofbcore-scope-customer" name="scope_customer" value="%2$s" class="regular-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Customer ID', 'wpfy-b2b-wholesale' ),
			esc_attr( PriceRule::SCOPE_CUSTOMER === $rule->scope_type ? $rule->scope_id : '' ),
			esc_html__( 'The WordPress user ID. The CSV importer accepts email addresses instead.', 'wpfy-b2b-wholesale' )
		);

		echo '<tr class="ofbcore-when-scope-company"><th scope="row"><label for="ofbcore-scope-company">' . esc_html__( 'Company', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-scope-company" name="scope_company">';
		printf( '<option value="0">%s</option>', esc_html__( 'Choose a company', 'wpfy-b2b-wholesale' ) );

		$companies = $this->module->companies();

		if ( null !== $companies ) {
			foreach ( $companies->companies()->query( array( 'per_page' => 0 ) ) as $company ) {
				printf(
					'<option value="%1$d" %2$s>%3$s</option>',
					(int) $company->id,
					selected( PriceRule::SCOPE_COMPANY === $rule->scope_type ? (int) $rule->scope_id : 0, $company->id, false ),
					esc_html( $company->name )
				);
			}
		}

		echo '</select></td></tr>';

		echo '<tr class="ofbcore-when-scope-role"><th scope="row"><label for="ofbcore-scope-tier">' . esc_html__( 'Price tier', 'wpfy-b2b-wholesale' ) . '</label></th><td>';

		$tiers = $this->module->tiers()->all();

		if ( array() === $tiers ) {
			printf(
				'<p class="description">%s</p>',
				esc_html__( 'No price tiers are defined yet. Add some under wpfy B2B Wholesale → Settings → Pricing.', 'wpfy-b2b-wholesale' )
			);
		} else {
			echo '<select id="ofbcore-scope-tier" name="scope_tier">';

			foreach ( $tiers as $slug => $label ) {
				printf(
					'<option value="%1$s" %2$s>%3$s</option>',
					esc_attr( $slug ),
					selected( PriceRule::SCOPE_ROLE === $rule->scope_type ? $rule->scope_id : '', $slug, false ),
					esc_html( $label )
				);
			}

			echo '</select>';
		}

		echo '</td></tr></tbody></table>';
	}

	/**
	 * The price itself.
	 *
	 * @param PriceRule $rule The rule.
	 * @return void
	 */
	private function render_price( PriceRule $rule ): void {
		printf( '<h2>%s</h2>', esc_html__( 'The price', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ofbcore-price-type">' . esc_html__( 'Kind', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-price-type" name="price_type">';

		foreach ( PriceRule::price_types() as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $rule->price_type, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select>';

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'A fixed price replaces whatever else applied. A percentage comes off it — which is how a volume break stacks on a negotiated company price rather than throwing it away.', 'wpfy-b2b-wholesale' )
		);

		echo '</td></tr>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-price">%1$s</label></th><td><input type="number" step="0.0001" min="0" id="ofbcore-price" name="price" value="%2$s" class="regular-text" required /></td></tr>',
			esc_html__( 'Value', 'wpfy-b2b-wholesale' ),
			esc_attr( (string) $rule->price )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-min-qty">%1$s</label></th><td><input type="number" min="1" id="ofbcore-min-qty" name="min_qty" value="%2$d" class="small-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'From quantity', 'wpfy-b2b-wholesale' ),
			(int) $rule->min_qty,
			esc_html__( 'The rule starts applying at this quantity. Leave at 1 for a rule that always applies.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-priority">%1$s</label></th><td><input type="number" id="ofbcore-priority" name="priority" value="%2$d" class="small-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Priority', 'wpfy-b2b-wholesale' ),
			(int) $rule->priority,
			esc_html__( 'Only used to break a tie between two rules that are equally specific. Lower wins.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-currency">%1$s</label></th><td><input type="text" maxlength="3" id="ofbcore-currency" name="currency" value="%2$s" class="small-text" placeholder="%3$s" /><p class="description">%4$s</p></td></tr>',
			esc_html__( 'Currency', 'wpfy-b2b-wholesale' ),
			esc_attr( $rule->currency ),
			esc_attr( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
			esc_html__( 'Leave empty to apply in any currency.', 'wpfy-b2b-wholesale' )
		);

		echo '</tbody></table>';
	}

	/**
	 * When the rule is live.
	 *
	 * @param PriceRule $rule The rule.
	 * @return void
	 */
	private function render_window( PriceRule $rule ): void {
		printf( '<h2>%s</h2>', esc_html__( 'When it is live', 'wpfy-b2b-wholesale' ) );

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Leave both empty for a rule with no end date. Dates are read in your site’s timezone.', 'wpfy-b2b-wholesale' )
		);

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( array(
			'starts_at' => __( 'Starts', 'wpfy-b2b-wholesale' ),
			'ends_at'   => __( 'Ends', 'wpfy-b2b-wholesale' ),
		) as $field => $label ) {
			$stored = $rule->$field;
			$value  = '';

			if ( '' !== $stored ) {
				$timestamp = strtotime( $stored . ' UTC' );
				$value     = false === $timestamp ? '' : (string) wp_date( 'Y-m-d', $timestamp );
			}

			printf(
				'<tr><th scope="row"><label for="ofbcore-%1$s">%2$s</label></th><td><input type="date" id="ofbcore-%1$s" name="%1$s" value="%3$s" /></td></tr>',
				esc_attr( $field ),
				esc_html( $label ),
				esc_attr( $value )
			);
		}

		echo '</tbody></table>';
	}
}
