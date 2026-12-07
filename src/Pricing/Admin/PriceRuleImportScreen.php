<?php
/**
 * Price rule CSV import screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Admin;

use OFB\Core\Pricing\Csv\RuleImporter;

defined( 'ABSPATH' ) || exit;

/**
 * Upload a spreadsheet of negotiated prices.
 *
 * Offers a check-only pass first, because the realistic file is forty rows
 * from a client's purchasing department and the realistic outcome is that
 * three of them have a SKU that does not exist. Finding that out before
 * anything is written is worth one extra click.
 */
final class PriceRuleImportScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		echo '<div class="wrap ofbcore-admin">';

		printf( '<h1>%s</h1>', esc_html__( 'Import price rules', 'wpfy-b2b-wholesale' ) );

		$this->render_last_result();

		echo '<div class="ofbcore-card">';

		printf( '<h2>%s</h2>', esc_html__( 'Upload a file', 'wpfy-b2b-wholesale' ) );

		printf(
			'<form method="post" enctype="multipart/form-data" action="%s">',
			esc_url( admin_url( 'admin-post.php' ) )
		);

		wp_nonce_field( PriceRuleAdmin::import_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_import_price_rules" />';

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-rules-csv">%1$s</label></th><td><input type="file" id="ofbcore-rules-csv" name="rules_csv" accept=".csv,text/csv" required /></td></tr>',
			esc_html__( 'CSV file', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="dry_run" value="1" checked="checked" /> %2$s</label><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Check first', 'wpfy-b2b-wholesale' ),
			esc_html__( 'Check the file without saving anything', 'wpfy-b2b-wholesale' ),
			esc_html__( 'Leave this ticked the first time. Untick it once the report comes back clean.', 'wpfy-b2b-wholesale' )
		);

		echo '</tbody></table>';

		submit_button( __( 'Upload', 'wpfy-b2b-wholesale' ) );

		echo '</form></div>';

		$this->render_reference();

		echo '</div>';
	}

	/**
	 * Show the report from the last upload.
	 *
	 * @return void
	 */
	private function render_last_result(): void {
		$key    = 'ofbcore_price_import_' . get_current_user_id();
		$result = get_transient( $key );

		if ( ! is_array( $result ) ) {
			return;
		}

		delete_transient( $key );

		$rejected = is_array( $result['rejected'] ?? null ) ? $result['rejected'] : array();

		echo '<div class="ofbcore-card">';

		printf( '<h2>%s</h2>', esc_html__( 'Last upload', 'wpfy-b2b-wholesale' ) );

		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: rows accepted, 2: rows in the file, 3: rows rejected. */
					__( '%1$d of %2$d rows accepted, %3$d rejected.', 'wpfy-b2b-wholesale' ),
					(int) ( $result['imported'] ?? 0 ),
					(int) ( $result['total'] ?? 0 ),
					count( $rejected )
				)
			)
		);

		if ( ! empty( $result['dry_run'] ) ) {
			printf(
				'<p class="description"><strong>%s</strong></p>',
				esc_html__( 'Nothing was saved — this was a check only.', 'wpfy-b2b-wholesale' )
			);
		}

		if ( array() === $rejected ) {
			echo '</div>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		printf( '<th scope="col" style="width:8rem;">%s</th>', esc_html__( 'Line', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Why it was rejected', 'wpfy-b2b-wholesale' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rejected as $line => $reason ) {
			printf(
				'<tr><td>%1$d</td><td>%2$s</td></tr>',
				(int) $line,
				esc_html( (string) $reason )
			);
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Explain the file format.
	 *
	 * @return void
	 */
	private function render_reference(): void {
		echo '<div class="ofbcore-card">';

		printf( '<h2>%s</h2>', esc_html__( 'What the file should look like', 'wpfy-b2b-wholesale' ) );

		printf(
			'<form method="post" action="%s" class="ofbcore-inline-form">',
			esc_url( admin_url( 'admin-post.php' ) )
		);

		wp_nonce_field( PriceRuleAdmin::import_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_price_rule_template" />';

		submit_button( __( 'Download the template', 'wpfy-b2b-wholesale' ), 'secondary', 'submit', false );

		echo '</form>';

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Columns can be in any order, and any you leave out take their default. Identifiers accept the human form: a SKU rather than a product ID, a company name rather than its ID, an email address rather than a user ID.', 'wpfy-b2b-wholesale' )
		);

		$rows = array(
			'product'    => __( 'A product SKU, or its numeric ID. Leave empty for a category rule or a rule on everything.', 'wpfy-b2b-wholesale' ),
			'category'   => __( 'A product category slug, name or ID. Leave empty unless this is a category rule.', 'wpfy-b2b-wholesale' ),
			'scope_type' => __( 'everyone, customer, company, role, or volume. Defaults to everyone.', 'wpfy-b2b-wholesale' ),
			'scope'      => __( 'Who it prices for: an email address, a company name, or a price tier slug. Leave empty for everyone and volume.', 'wpfy-b2b-wholesale' ),
			'min_qty'    => __( 'The quantity the rule starts at. Defaults to 1. A volume rule needs 2 or more.', 'wpfy-b2b-wholesale' ),
			'price'      => __( 'The amount, or the percentage when price_type is percentage.', 'wpfy-b2b-wholesale' ),
			'price_type' => __( 'fixed or percentage. Defaults to fixed.', 'wpfy-b2b-wholesale' ),
			'currency'   => __( 'A three-letter code, or empty for any currency.', 'wpfy-b2b-wholesale' ),
			'priority'   => __( 'Tie-break between equally specific rules. Lower wins. Defaults to 10.', 'wpfy-b2b-wholesale' ),
			'starts_at'  => __( 'YYYY-MM-DD, or empty.', 'wpfy-b2b-wholesale' ),
			'ends_at'    => __( 'YYYY-MM-DD, or empty.', 'wpfy-b2b-wholesale' ),
		);

		echo '<table class="widefat striped"><thead><tr>';
		printf( '<th scope="col" style="width:10rem;">%s</th>', esc_html__( 'Column', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'What goes in it', 'wpfy-b2b-wholesale' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $column => $description ) {
			printf(
				'<tr><td><code>%1$s</code></td><td>%2$s</td></tr>',
				esc_html( $column ),
				esc_html( $description )
			);
		}

		echo '</tbody></table>';

		printf( '<h3>%s</h3>', esc_html__( 'Example', 'wpfy-b2b-wholesale' ) );
		printf( '<pre class="ofbcore-csv-sample">%s</pre>', esc_html( RuleImporter::template() ) );

		echo '</div>';
	}
}
