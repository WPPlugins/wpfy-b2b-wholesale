<?php
/**
 * Credit ledger, custom table implementation.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Repositories;

use OFB\Core\Database\TableRegistry;
use OFB\Core\NetTerms\Contracts\CreditEntryRepository;
use OFB\Core\NetTerms\CreditEntry;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Methods that implement the repository interface carry {@inheritDoc};
// their parameters are documented once, on the contract.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

/**
 * Ledger storage backed by `{prefix}ofbcore_credit_entries`.
 *
 * Uncached, on purpose and without regret. This is money: the balance changes
 * under whoever is reading it — a colleague checking out on another machine,
 * the shop recording a cheque — and a stale answer here either blocks an order
 * that should go through or lets one through that should not. The query costs
 * a millisecond and is only ever run on a checkout or an admin screen.
 */
final class WpdbCreditEntryRepository implements CreditEntryRepository {

	/**
	 * Columns a query may be ordered by.
	 *
	 * @var string[]
	 */
	private const ORDERABLE = array( 'id', 'company_id', 'order_id', 'type', 'amount', 'created_at' );

	/**
	 * Constructor.
	 *
	 * @param TableRegistry $tables Table registry.
	 * @param Logger        $logger Logger.
	 */
	public function __construct(
		private readonly TableRegistry $tables,
		private readonly Logger $logger
	) {
	}

	/**
	 * The ledger table.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->tables->name( 'credit_entries' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?CreditEntry {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; balances are never served from cache.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? CreditEntry::from_row( $row ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args = $this->parse_args( $args );
		$order_by = in_array( $args['orderby'], self::ORDERABLE, true ) ? $args['orderby'] : 'created_at';
		$limit = $args['per_page'] > 0 ? $args['per_page'] : PHP_INT_MAX;
		$offset = $args['per_page'] > 0 ? max( 0, ( $args['page'] - 1 ) * $args['per_page'] ) : 0;
		$type = (string) $args['type'];
		if ( 'ASC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%d = 0 OR company_id = %d) AND (%d = 0 OR order_id = %d) AND (%s = '' OR type = %s) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d", $this->table(), $args['company_id'], $args['company_id'], $args['order_id'], $args['order_id'], $type, $type, $order_by, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%d = 0 OR company_id = %d) AND (%d = 0 OR order_id = %d) AND (%s = '' OR type = %s) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d", $this->table(), $args['company_id'], $args['company_id'], $args['order_id'], $args['order_id'], $type, $type, $order_by, $limit, $offset ), ARRAY_A );
		}

		return array_map(
			static fn( array $row ): CreditEntry => CreditEntry::from_row( $row ),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$args = $this->parse_args( $args );
		$type = (string) $args['type'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%d = 0 OR company_id = %d) AND (%d = 0 OR order_id = %d) AND (%s = '' OR type = %s)", $this->table(), $args['company_id'], $args['company_id'], $args['order_id'], $args['order_id'], $type, $type ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function balance( int $company_id ): float {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return 0.0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate; a cached balance is a wrong balance.
		return (float) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE company_id = %d', $this->table(), $company_id )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function order_balance( int $order_id ): float {
		global $wpdb;

		if ( $order_id <= 0 ) {
			return 0.0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate; a cached balance is a wrong balance.
		return (float) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE order_id = %d', $this->table(), $order_id )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( CreditEntry $entry ): int {
		global $wpdb;

		$entry->created_at = '' !== $entry->created_at ? $entry->created_at : current_time( 'mysql', true );

		$row = $entry->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->insert( $this->table(), $row, $this->formats( $row ) );

		if ( false === $result ) {
			$this->logger->error(
				'Credit ledger write failed.',
				array(
					'company' => $entry->company_id,
					'error'   => $wpdb->last_error,
				)
			);

			return 0;
		}

		$entry->id = (int) $wpdb->insert_id;

		return $entry->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		return (bool) $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete_for_company( int $company_id ): int {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		return (int) $wpdb->delete( $this->table(), array( 'company_id' => $company_id ), array( '%d' ) );
	}

	/**
	 * Fill in a query's defaults.
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 * @return array<string, mixed>
	 */
	private function parse_args( array $args ): array {
		$args = array_merge(
			array(
				'company_id' => 0,
				'order_id'   => 0,
				'type'       => '',
				'orderby'    => 'created_at',
				'order'      => 'DESC',
				'per_page'   => 0,
				'page'       => 1,
			),
			$args
		);

		/**
		 * Filters the arguments a credit ledger query runs with.
		 *
		 * @since 0.7.0
		 *
		 * @param array<string, mixed> $args Query arguments.
		 */
		return (array) apply_filters( 'ofbcore_credit_entry_query_args', $args );
	}

	/**
	 * Build the WHERE clause and its parameters.
	 *
	 * @param array<string, mixed> $args Parsed arguments.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function build_where( array $args ): array {
		$clauses = array( '1=%d' );
		$params  = array( 1 );

		if ( (int) $args['company_id'] > 0 ) {
			$clauses[] = 'company_id = %d';
			$params[]  = (int) $args['company_id'];
		}

		if ( (int) $args['order_id'] > 0 ) {
			$clauses[] = 'order_id = %d';
			$params[]  = (int) $args['order_id'];
		}

		if ( '' !== (string) $args['type'] ) {
			$clauses[] = 'type = %s';
			$params[]  = (string) $args['type'];
		}

		return array( implode( ' AND ', $clauses ), $params );
	}

	/**
	 * `$wpdb` format specifiers for a row.
	 *
	 * @param array<string, mixed> $row The row.
	 * @return string[]
	 */
	private function formats( array $row ): array {
		$map = array(
			'company_id'  => '%d',
			'order_id'    => '%d',
			'type'        => '%s',
			'amount'      => '%f',
			'currency'    => '%s',
			'method'      => '%s',
			'reference'   => '%s',
			'notes'       => '%s',
			'recorded_by' => '%d',
			'created_at'  => '%s',
		);

		$formats = array();

		foreach ( array_keys( $row ) as $column ) {
			$formats[] = $map[ $column ] ?? '%s';
		}

		return $formats;
	}
}
