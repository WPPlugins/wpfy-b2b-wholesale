<?php
/**
 * Company repository, custom table implementation.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Repositories;

use OFB\Core\Companies\Company;
use OFB\Core\Companies\Contracts\CompanyRepository;
use OFB\Core\Database\TableRegistry;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Methods that implement the repository interface carry {@inheritDoc};
// their parameters are documented once, on the contract.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

/**
 * Company storage backed by `{prefix}ofbcore_companies`.
 *
 * Every statement is prepared. Where a value cannot be a placeholder — an
 * ORDER BY column, the number of items in an IN list — it is resolved against a
 * hardcoded allowlist or generated from a count, never interpolated from
 * request data.
 *
 * Reads are cached in the object cache and invalidated by bumping a group-wide
 * `last_changed` marker, so a single write correctly retires every cached list
 * query without having to know which ones existed.
 */
final class WpdbCompanyRepository implements CompanyRepository {

	/**
	 * Object cache group.
	 */
	private const CACHE_GROUP = 'ofbcore_companies';

	/**
	 * Columns a query may be ordered by.
	 *
	 * @var string[]
	 */
	private const ORDERABLE = array( 'id', 'name', 'status', 'credit_limit', 'created_at', 'updated_at' );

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
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->tables->name( 'companies' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?Company {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$key    = 'company:' . $id;
		$cached = wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return Company::from_row( $cached );
		}

		if ( 'miss' === $cached ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; cached immediately below.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			wp_cache_set( $key, 'miss', self::CACHE_GROUP, MINUTE_IN_SECONDS );

			return null;
		}

		wp_cache_set( $key, $row, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return Company::from_row( $row );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$companies = array();

		foreach ( $this->query(
			array(
				'include'  => $ids,
				'per_page' => count( $ids ),
			)
		) as $company ) { // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
			$companies[ $company->id ] = $company;
		}

		return $companies;
	}

	/**
	 * {@inheritDoc}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args = $this->parse_args( $args );

		$cache_key = 'query:' . md5( (string) wp_json_encode( $args ) ) . ':' . $this->last_changed();
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return array_map( array( Company::class, 'from_row' ), $cached );
		}

		$search = (string) $args['search'];
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$status = implode( ',', $args['status'] );
		$include = implode( ',', $args['include'] );
		$exclude = implode( ',', $args['exclude'] );
		$order_by = in_array( $args['orderby'], self::ORDERABLE, true ) ? $args['orderby'] : 'name';
		$per_page = $args['per_page'] > 0 ? $args['per_page'] : PHP_INT_MAX;
		$offset = $args['per_page'] > 0 ? max( 0, ( $args['page'] - 1 ) * $args['per_page'] ) : 0;

		if ( 'DESC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; cached immediately below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE (%s = '' OR name LIKE %s OR tax_id LIKE %s) AND (%s = '' OR FIND_IN_SET(status, %s)) AND (%s = '' OR FIND_IN_SET(id, %s)) AND (%s = '' OR NOT FIND_IN_SET(id, %s)) ORDER BY %i DESC LIMIT %d OFFSET %d",
					$this->table(), $search, $like, $like, $status, $status, $include, $include, $exclude, $exclude, $order_by, $per_page, $offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; cached immediately below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE (%s = '' OR name LIKE %s OR tax_id LIKE %s) AND (%s = '' OR FIND_IN_SET(status, %s)) AND (%s = '' OR FIND_IN_SET(id, %s)) AND (%s = '' OR NOT FIND_IN_SET(id, %s)) ORDER BY %i ASC LIMIT %d OFFSET %d",
					$this->table(), $search, $like, $like, $status, $status, $include, $include, $exclude, $exclude, $order_by, $per_page, $offset
				),
				ARRAY_A
			);
		}
		$rows = is_array( $rows ) ? $rows : array();

		wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return array_map( array( Company::class, 'from_row' ), $rows );
	}

	/**
	 * {@inheritDoc}
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$args             = $this->parse_args( $args );
		$args['per_page'] = 0;
		$args['page']     = 1;

		$cache_key = 'count:' . md5( (string) wp_json_encode( $args ) ) . ':' . $this->last_changed();
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$search  = (string) $args['search'];
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$status  = implode( ',', $args['status'] );
		$include = implode( ',', $args['include'] );
		$exclude = implode( ',', $args['exclude'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate; cached immediately below.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (%s = '' OR name LIKE %s OR tax_id LIKE %s) AND (%s = '' OR FIND_IN_SET(status, %s)) AND (%s = '' OR FIND_IN_SET(id, %s)) AND (%s = '' OR NOT FIND_IN_SET(id, %s))",
				$this->table(), $search, $like, $like, $status, $status, $include, $include, $exclude, $exclude
			)
		);

		wp_cache_set( $cache_key, $total, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return $total;
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( Company $company ): int {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$company->created_at = '' !== $company->created_at ? $company->created_at : $now;
		$company->updated_at = $now;

		$row = $company->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->insert( $this->table(), $row, $this->formats( $row ) );

		if ( false === $result ) {
			$this->logger->error( 'Company insert failed.', array( 'error' => $wpdb->last_error ) );

			return 0;
		}

		$company->id = (int) $wpdb->insert_id;

		$this->invalidate();

		return $company->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( Company $company ): bool {
		global $wpdb;

		if ( $company->id <= 0 ) {
			return false;
		}

		$company->updated_at = current_time( 'mysql', true );

		$row = $company->to_row();

		unset( $row['created_at'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->update( $this->table(), $row, array( 'id' => $company->id ), $this->formats( $row ), array( '%d' ) );

		if ( false === $result ) {
			$this->logger->error(
				'Company update failed.',
				array(
					'company' => $company->id,
					'error'   => $wpdb->last_error,
				)
			);

			return false;
		}

		$this->invalidate( $company->id );

		return true;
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
		$result = $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );

		$this->invalidate( $id );

		return false !== $result && $result > 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function adjust_credit_used( int $company_id, float $delta, bool $enforce_limit = true ): bool {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return false;
		}

		// Nothing to do, and MySQL would report zero rows changed for it, which
		// this method's contract reads as a refusal.
		if ( abs( $delta ) < 0.00005 ) {
			return true;
		}

		$updated_at = current_time( 'mysql', true );

		// Only a charge can breach a limit. Giving credit back never can, and
		// checking would wrongly refuse to release a charge on a company whose
		// limit was lowered in the meantime — leaving credit consumed forever.
		if ( $enforce_limit && $delta > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; the whole point is that it is one statement.
			$result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET credit_used = GREATEST(0, credit_used + %f), updated_at = %s WHERE id = %d AND credit_limit - credit_used >= %f',
					$this->table(), $delta, $updated_at, $company_id, $delta
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; the whole point is that it is one statement.
			$result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET credit_used = GREATEST(0, credit_used + %f), updated_at = %s WHERE id = %d',
					$this->table(), $delta, $updated_at, $company_id
				)
			);
		}

		if ( false === $result ) {
			$this->logger->error(
				'Credit adjustment failed.',
				array(
					'company' => $company_id,
					'delta'   => $delta,
					'error'   => $wpdb->last_error,
				)
			);

			return false;
		}

		$this->invalidate( $company_id );

		return $result > 0;
	}

	/**
	 * Normalise query arguments.
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 * @return array<string, mixed>
	 */
	private function parse_args( array $args ): array {
		$args = wp_parse_args(
			$args,
			array(
				'search'   => '',
				'status'   => array(),
				'include'  => array(),
				'exclude'  => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This repository filters its custom SQL table, not WP_Query posts.
				'orderby'  => 'name',
				'order'    => 'ASC',
				'per_page' => 20,
				'page'     => 1,
			)
		);

		/**
		 * Filters the arguments of a company list query before it runs.
		 *
		 * The hook a client project uses to constrain what a given screen or
		 * endpoint is allowed to see, without forking the repository.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, mixed> $args Query arguments.
		 */
		$args = (array) apply_filters( 'ofbcore_company_query_args', $args );

		$args['search']   = sanitize_text_field( (string) $args['search'] );
		$args['status']   = array_values( array_filter( array_map( 'sanitize_key', (array) $args['status'] ) ) );
		$args['include']  = array_values( array_filter( array_map( 'intval', (array) $args['include'] ) ) );
		$args['exclude']  = array_values( array_filter( array_map( 'intval', (array) $args['exclude'] ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This repository filters its custom SQL table, not WP_Query posts.
		$args['orderby']  = sanitize_key( (string) $args['orderby'] );
		$args['order']    = sanitize_key( (string) $args['order'] );
		$args['per_page'] = (int) $args['per_page'];
		$args['page']     = max( 1, (int) $args['page'] );

		return $args;
	}

	/**
	 * `$wpdb` format specifiers for a row.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return string[]
	 */
	private function formats( array $row ): array {
		$numeric = array( 'credit_limit', 'credit_used' );

		return array_map(
			static fn( string $column ): string => in_array( $column, $numeric, true ) ? '%f' : '%s',
			array_keys( $row )
		);
	}

	/**
	 * The cache-busting marker for list queries.
	 *
	 * @return string
	 */
	private function last_changed(): string {
		return (string) wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Retire cached reads after a write.
	 *
	 * @param int $id Company id whose own cache entry should go, if any.
	 * @return void
	 */
	private function invalidate( int $id = 0 ): void {
		if ( $id > 0 ) {
			wp_cache_delete( 'company:' . $id, self::CACHE_GROUP );
		}

		wp_cache_set_last_changed( self::CACHE_GROUP );
	}
}
