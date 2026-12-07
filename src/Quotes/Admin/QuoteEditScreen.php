<?php
/**
 * The screen where a request becomes a price.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Companies\Company;
use OFB\Core\Quotes\Quote;
use OFB\Core\Quotes\QuotesModule;
use OFB\Core\Quotes\QuoteStatus;

defined( 'ABSPATH' ) || exit;

/**
 * One quote, open for pricing.
 *
 * Each line's price field is pre-filled with what this customer would pay today
 * — their negotiated price, not the list price — because that is where a seller
 * starts from far more often than from a blank box. It is only a starting
 * point; nothing is stored until they save.
 */
final class QuoteEditScreen {

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * Render the screen.
	 *
	 * @param int $quote_id Quote id.
	 * @return void
	 */
	public function render( int $quote_id ): void {
		$quote = $this->module->quotes()->find( $quote_id );

		if ( ! $quote instanceof Quote ) {
			wp_die( esc_html__( 'That quote no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$editable = QuoteStatus::can_transition( $quote->status, QuoteStatus::QUOTED )
			|| QuoteStatus::QUOTED === $quote->status;

		echo '<div class="wrap ofbcore-admin">';

		printf(
			'<h1>%s <span class="ofbcore-status ofbcore-status--%s">%s</span></h1>',
			esc_html( $quote->reference() ),
			esc_attr( $quote->status ),
			esc_html( $quote->status_label() )
		);

		$this->render_summary( $quote );

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( QuoteAdmin::nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_save_quote" />';
		printf( '<input type="hidden" name="quote_id" value="%d" />', (int) $quote->id );

		$this->render_lines( $quote, $editable );

		if ( $editable ) {
			$this->render_terms( $quote );

			submit_button( __( 'Save without sending', 'wpfy-b2b-wholesale' ), 'secondary', 'submit', false );

			echo ' ';

			submit_button( __( 'Save and send to the customer', 'wpfy-b2b-wholesale' ), 'primary', 'send', false );
		}

		echo '</form>';

		printf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( QuoteAdmin::url() ),
			esc_html__( '← Back to quotes', 'wpfy-b2b-wholesale' )
		);

		echo '</div>';
	}

	/**
	 * Who it is from and what they said.
	 *
	 * @param Quote $quote The quote.
	 * @return void
	 */
	private function render_summary( Quote $quote ): void {
		$company = null !== $quote->company_id ? $this->module->companies()?->companies()->find( (int) $quote->company_id ) : null;

		echo '<div class="ofbcore-card"><table class="widefat striped"><tbody>';

		$this->row( __( 'From', 'wpfy-b2b-wholesale' ), $quote->requester_name() . ( '' !== $quote->email() ? ' <' . $quote->email() . '>' : '' ) );

		if ( $company instanceof Company ) {
			$this->row( __( 'Company', 'wpfy-b2b-wholesale' ), $company->name );
		} elseif ( $quote->is_guest() ) {
			$this->row( __( 'Account', 'wpfy-b2b-wholesale' ), __( 'Guest — no account yet', 'wpfy-b2b-wholesale' ) );
		}

		$this->row( __( 'Requested', 'wpfy-b2b-wholesale' ), CompanyAdmin::local_date( $quote->submitted_at ) );

		if ( '' !== $quote->quoted_at ) {
			$this->row( __( 'Priced', 'wpfy-b2b-wholesale' ), CompanyAdmin::local_date( $quote->quoted_at ) );
		}

		if ( null !== $quote->order_id ) {
			$this->row(
				__( 'Order', 'wpfy-b2b-wholesale' ),
				sprintf(
					'<a href="%s">#%d</a>',
					esc_url( (string) get_edit_post_link( $quote->order_id ) ),
					(int) $quote->order_id
				),
				false
			);
		}

		if ( '' !== trim( $quote->notes ) ) {
			$this->row( __( 'What they said', 'wpfy-b2b-wholesale' ), $quote->notes );
		}

		if ( array() !== $quote->attachments ) {
			$links = array();

			foreach ( $quote->attachments as $record ) {
				$links[] = sprintf(
					'<a href="%1$s">%2$s</a> <span class="ofbcore-muted">(%3$s)</span>',
					esc_url( $this->module->attachments()->url( $quote, $record ) ),
					esc_html( (string) ( $record['name'] ?? '' ) ),
					esc_html( size_format( (int) ( $record['size'] ?? 0 ) ) )
				);
			}

			$this->row( __( 'Attachments', 'wpfy-b2b-wholesale' ), implode( '<br />', $links ), false );
		}

		echo '</tbody></table></div>';
	}

	/**
	 * The lines, with a price field each.
	 *
	 * @param Quote $quote    The quote.
	 * @param bool  $editable Whether prices can still be changed.
	 * @return void
	 */
	private function render_lines( Quote $quote, bool $editable ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Lines', 'wpfy-b2b-wholesale' ) );

		echo '<table class="widefat striped"><thead><tr>';
		printf( '<th scope="col">%s</th>', esc_html__( 'Item', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col" style="width:6rem;">%s</th>', esc_html__( 'Qty', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col" style="width:12rem;">%s</th>', esc_html__( 'Price each', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col" style="width:10rem;">%s</th>', esc_html__( 'Line total', 'wpfy-b2b-wholesale' ) );
		echo '</tr></thead><tbody>';

		foreach ( $quote->items as $item ) {
			$suggested = $item->quoted_unit_price;

			// Nothing quoted yet: start from what this customer would pay today.
			if ( null === $suggested && null !== $item->product_id ) {
				$pricing = $this->module->pricing();

				$suggested = null !== $pricing
					? $pricing->resolver()->resolve( (int) $item->product_id, (int) ( $quote->user_id ?? 0 ), $item->qty )
					: null;
			}

			echo '<tr><td>';
			printf( '<strong>%s</strong>', esc_html( $item->name() ) );

			if ( '' !== $item->sku() ) {
				printf( '<br /><span class="ofbcore-muted">%s</span>', esc_html( $item->sku() ) );
			}

			if ( $item->is_non_catalogue() ) {
				printf( '<br /><em>%s</em>', esc_html__( 'Not in the catalogue', 'wpfy-b2b-wholesale' ) );
			}

			if ( '' !== $item->description && $item->description !== $item->name() ) {
				printf( '<br /><span class="ofbcore-muted">%s</span>', esc_html( $item->description ) );
			}

			echo '</td>';

			printf( '<td>%d</td>', (int) $item->qty );

			echo '<td>';

			if ( $editable ) {
				printf(
					'<input type="number" step="0.0001" min="0" name="price[%1$d]" value="%2$s" class="regular-text" />',
					(int) $item->id,
					esc_attr( null === $suggested ? '' : (string) round( $suggested, 4 ) )
				);

				if ( null === $item->quoted_unit_price && null !== $suggested ) {
					printf( '<br /><span class="ofbcore-muted">%s</span>', esc_html__( 'suggested from their pricing', 'wpfy-b2b-wholesale' ) );
				}
			} else {
				echo esc_html( null === $item->quoted_unit_price ? '—' : CompanyAdmin::money( $item->quoted_unit_price ) );
			}

			echo '</td>';

			printf(
				'<td>%s</td>',
				esc_html( null === $item->line_total ? '—' : CompanyAdmin::money( $item->line_total ) )
			);

			echo '</tr>';
		}

		echo '</tbody><tfoot><tr>';
		printf( '<th colspan="3" style="text-align:right;">%s</th>', esc_html__( 'Total', 'wpfy-b2b-wholesale' ) );
		printf( '<th>%s</th>', esc_html( $quote->is_fully_priced() ? CompanyAdmin::money( $quote->total() ) : '—' ) );
		echo '</tr></tfoot></table>';
	}

	/**
	 * Expiry and internal notes.
	 *
	 * @param Quote $quote The quote.
	 * @return void
	 */
	private function render_terms( Quote $quote ): void {
		$expires = $quote->expires_at;

		if ( '' === $expires ) {
			$expires = gmdate( 'Y-m-d H:i:s', time() + ( $this->module->expiry_days() * DAY_IN_SECONDS ) );
		}

		$timestamp = strtotime( $expires . ' UTC' );

		printf( '<h2>%s</h2>', esc_html__( 'Terms', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-expires">%1$s</label></th><td><input type="date" id="ofbcore-expires" name="expires_at" value="%2$s" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Good until', 'wpfy-b2b-wholesale' ),
			esc_attr( false === $timestamp ? '' : (string) wp_date( 'Y-m-d', $timestamp ) ),
			esc_html__( 'Required before a quote can be sent. After this date the customer can no longer accept it, and a daily job marks it expired.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-admin-notes">%1$s</label></th><td><textarea id="ofbcore-admin-notes" name="admin_notes" rows="4" class="large-text">%2$s</textarea><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Internal notes', 'wpfy-b2b-wholesale' ),
			esc_textarea( $quote->admin_notes ),
			esc_html__( 'The customer never sees these.', 'wpfy-b2b-wholesale' )
		);

		echo '</tbody></table>';
	}

	/**
	 * One label/value row.
	 *
	 * @param string $label  Row label.
	 * @param string $value  Row value.
	 * @param bool   $escape Whether the value still needs escaping.
	 * @return void
	 */
	private function row( string $label, string $value, bool $escape = true ): void {
		printf(
			'<tr><th scope="row" style="width:12rem;">%1$s</th><td>%2$s</td></tr>',
			esc_html( $label ),
			$escape ? nl2br( esc_html( $value ) ) : wp_kses_post( $value )
		);
	}
}
