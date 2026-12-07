<?php
/**
 * Quotes list table.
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
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The quote queue.
 *
 * Ordered oldest first within "awaiting a price", because the point of a queue
 * is that the thing which has been waiting longest gets answered next.
 */
final class QuoteListTable extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
		parent::__construct(
			array(
				'singular' => 'quote',
				'plural'   => 'quotes',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'reference' => __( 'Quote', 'wpfy-b2b-wholesale' ),
			'requester' => __( 'From', 'wpfy-b2b-wholesale' ),
			'lines'     => __( 'Lines', 'wpfy-b2b-wholesale' ),
			'total'     => __( 'Total', 'wpfy-b2b-wholesale' ),
			'status'    => __( 'Status', 'wpfy-b2b-wholesale' ),
			'dates'     => __( 'Dates', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * Status filter links.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$base    = admin_url( 'admin.php?page=' . QuoteAdmin::PAGE_SLUG );
		$current = $this->current_status();

		$views = array(
			'all' => sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( $base ),
				'' === $current ? 'current' : '',
				esc_html__( 'All', 'wpfy-b2b-wholesale' ),
				$this->module->quotes()->count()
			),
		);

		foreach ( QuoteStatus::all() as $status => $label ) {
			$views[ $status ] = sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( add_query_arg( 'status', $status, $base ) ),
				$status === $current ? 'current' : '',
				esc_html( $label ),
				$this->module->quotes()->count( array( 'status' => $status ) )
			);
		}

		return $views;
	}

	/**
	 * Load the rows.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'reference' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list state, validated below.
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) : '';

		$status = $this->current_status();

		$args = array(
			'search'   => $search,
			'status'   => '' === $status ? array() : array( $status ),
			// The oldest unanswered request is the one that should be answered
			// next; everything else reads better newest first.
			'orderby'  => QuoteStatus::REQUESTED === $status ? 'submitted_at' : 'id',
			'order'    => QuoteStatus::REQUESTED === $status ? 'ASC' : 'DESC',
			'per_page' => self::PER_PAGE,
			'page'     => $this->get_pagenum(),
		);

		$this->items = $this->module->quotes()->query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $this->module->quotes()->count( $args ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The status currently being filtered on.
	 *
	 * @return string
	 */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, validated below.
		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ) : '';

		return QuoteStatus::exists( $status ) ? $status : '';
	}

	/**
	 * The reference column, with its row actions.
	 *
	 * @param Quote $item The quote.
	 * @return string
	 */
	public function column_reference( $item ): string {
		return sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s</a></strong>%3$s',
			esc_url( QuoteAdmin::url( 'edit', $item->id ) ),
			esc_html( $item->reference() ),
			$this->row_actions(
				array(
					'edit' => sprintf(
						'<a href="%s">%s</a>',
						esc_url( QuoteAdmin::url( 'edit', $item->id ) ),
						esc_html( QuoteStatus::REQUESTED === $item->status ? __( 'Price it', 'wpfy-b2b-wholesale' ) : __( 'Open', 'wpfy-b2b-wholesale' ) )
					),
				)
			)
		);
	}

	/**
	 * Every other column.
	 *
	 * @param Quote  $item        The quote.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'requester':
				$company = null !== $item->company_id
					? $this->module->companies()?->companies()->find( (int) $item->company_id )
					: null;

				$out = esc_html( $item->requester_name() );

				if ( $company instanceof Company ) {
					$out .= '<br /><span class="ofbcore-muted">' . esc_html( $company->name ) . '</span>';
				} elseif ( $item->is_guest() ) {
					$out .= '<br /><span class="ofbcore-muted">' . esc_html__( 'Guest', 'wpfy-b2b-wholesale' ) . '</span>';
				}

				return $out;

			case 'lines':
				return esc_html( (string) count( $item->items ) );

			case 'total':
				return $item->is_fully_priced()
					? esc_html( CompanyAdmin::money( $item->total() ) )
					: '<span class="ofbcore-muted">' . esc_html__( 'Not priced', 'wpfy-b2b-wholesale' ) . '</span>';

			case 'status':
				$out = sprintf(
					'<span class="ofbcore-status ofbcore-status--%1$s">%2$s</span>',
					esc_attr( $item->status ),
					esc_html( $item->status_label() )
				);

				if ( $item->has_expired() && QuoteStatus::EXPIRED !== $item->status ) {
					$out .= '<br /><span class="ofbcore-muted">' . esc_html__( 'past its expiry', 'wpfy-b2b-wholesale' ) . '</span>';
				}

				return $out;

			case 'dates':
				$parts = array();

				if ( '' !== $item->submitted_at ) {
					/* translators: %s: a date. */
					$parts[] = sprintf( __( 'Asked %s', 'wpfy-b2b-wholesale' ), CompanyAdmin::local_date( $item->submitted_at ) );
				}

				if ( '' !== $item->expires_at ) {
					/* translators: %s: a date. */
					$parts[] = sprintf( __( 'Expires %s', 'wpfy-b2b-wholesale' ), CompanyAdmin::local_date( $item->expires_at ) );
				}

				return esc_html( implode( ' · ', $parts ) );

			default:
				return '';
		}
	}

	/**
	 * Message shown when there is nothing to list.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'No quote requests yet.', 'wpfy-b2b-wholesale' );
	}
}
