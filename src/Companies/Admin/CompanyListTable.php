<?php
/**
 * Companies list table.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Admin;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyUser;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The Companies admin list.
 *
 * Uses the core list table so the screen behaves the way every other admin
 * list does — search, sorting, pagination and status views all work the way a
 * shop manager already expects them to.
 */
final class CompanyListTable extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 20;

	/**
	 * Member counts per company, keyed by company id.
	 *
	 * @var array<int, int>
	 */
	private array $member_counts = array();

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
		parent::__construct(
			array(
				'singular' => 'company',
				'plural'   => 'companies',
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
			'name'       => __( 'Company', 'wpfy-b2b-wholesale' ),
			'status'     => __( 'Status', 'wpfy-b2b-wholesale' ),
			'members'    => __( 'People', 'wpfy-b2b-wholesale' ),
			'tax_id'     => __( 'Tax ID', 'wpfy-b2b-wholesale' ),
			'credit'     => __( 'Credit', 'wpfy-b2b-wholesale' ),
			'updated_at' => __( 'Last updated', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function get_sortable_columns(): array {
		return array(
			'name'       => array( 'name', true ),
			'status'     => array( 'status', false ),
			'credit'     => array( 'credit_limit', false ),
			'updated_at' => array( 'updated_at', false ),
		);
	}

	/**
	 * Status filter links.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$repository = $this->module->companies();
		$current    = $this->current_status();
		$base       = admin_url( 'admin.php?page=' . CompanyAdmin::PAGE_SLUG );

		$views = array(
			'all' => sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( $base ),
				'' === $current ? 'current' : '',
				esc_html__( 'All', 'wpfy-b2b-wholesale' ),
				$repository->count()
			),
		);

		foreach ( Company::statuses() as $status => $label ) {
			$views[ $status ] = sprintf(
				'<a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a>',
				esc_url( add_query_arg( 'status', $status, $base ) ),
				$status === $current ? 'current' : '',
				esc_html( $label ),
				$repository->count( array( 'status' => $status ) )
			);
		}

		return $views;
	}

	/**
	 * Load the rows for this screen.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'name' );

		// Read-only list state. Nonces are not appropriate for navigation, and
		// every value is validated against an allowlist before it reaches SQL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) : '';
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'name';
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'asc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$status = $this->current_status();

		$args = array(
			'search'   => $search,
			'status'   => '' === $status ? array() : array( $status ),
			'orderby'  => $orderby,
			'order'    => $order,
			'per_page' => self::PER_PAGE,
			'page'     => $this->get_pagenum(),
		);

		$this->items = $this->module->companies()->query( $args );

		foreach ( $this->items as $company ) {
			$this->member_counts[ $company->id ] = $this->module->memberships()->count_for_company(
				$company->id,
				array( 'status' => array( CompanyUser::STATUS_ACTIVE, CompanyUser::STATUS_INVITED ) )
			);
		}

		$this->set_pagination_args(
			array(
				'total_items' => $this->module->companies()->count( $args ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The status currently being filtered on.
	 *
	 * @return string Status slug, or an empty string for all.
	 */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state, validated below.
		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ) : '';

		return array_key_exists( $status, Company::statuses() ) ? $status : '';
	}

	/**
	 * The name column, with its row actions.
	 *
	 * @param Company $item Company.
	 * @return string
	 */
	public function column_name( $item ): string {
		$edit_url    = CompanyAdmin::url( 'edit', $item->id );
		$members_url = CompanyAdmin::url( 'members', $item->id );

		$actions = array(
			'edit'    => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edit', 'wpfy-b2b-wholesale' ) ),
			'members' => sprintf( '<a href="%s">%s</a>', esc_url( $members_url ), esc_html__( 'People', 'wpfy-b2b-wholesale' ) ),
		);

		if ( current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			$actions['delete'] = sprintf(
				'<a href="%s" class="submitdelete">%s</a>',
				esc_url( CompanyAdmin::url( 'delete', $item->id ) ),
				esc_html__( 'Delete', 'wpfy-b2b-wholesale' )
			);
		}

		return sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s</a></strong>%3$s',
			esc_url( $edit_url ),
			esc_html( $item->name ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Every other column.
	 *
	 * @param Company $item        Company.
	 * @param string  $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'status':
				return sprintf(
					'<span class="ofbcore-status ofbcore-status--%1$s">%2$s</span>',
					esc_attr( $item->status ),
					esc_html( $item->status_label() )
				);

			case 'members':
				$count = $this->member_counts[ $item->id ] ?? 0;

				return sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( CompanyAdmin::url( 'members', $item->id ) ),
					esc_html(
						sprintf(
							/* translators: %d: number of people attached to the company. */
							_n( '%d person', '%d people', $count, 'wpfy-b2b-wholesale' ),
							$count
						)
					)
				);

			case 'tax_id':
				return '' !== $item->tax_id ? esc_html( $item->tax_id ) : '<span aria-hidden="true">—</span>';

			case 'credit':
				if ( ! $item->has_credit_account() ) {
					return '<span class="ofbcore-muted">' . esc_html__( 'No account', 'wpfy-b2b-wholesale' ) . '</span>';
				}

				return esc_html(
					sprintf(
						/* translators: 1: credit remaining, 2: credit limit. */
						__( '%1$s of %2$s left', 'wpfy-b2b-wholesale' ),
						CompanyAdmin::money( $item->available_credit() ),
						CompanyAdmin::money( $item->credit_limit )
					)
				);

			case 'updated_at':
				return '' === $item->updated_at
					? '<span aria-hidden="true">—</span>'
					: esc_html( CompanyAdmin::local_date( $item->updated_at ) );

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
		esc_html_e( 'No companies yet.', 'wpfy-b2b-wholesale' );
	}
}
