<?php
/**
 * Quote repository, custom table implementation.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Repositories;

use OFB\Core\Database\TableRegistry;
use OFB\Core\Quotes\Contracts\QuoteRepository;
use OFB\Core\Quotes\Quote;
use OFB\Core\Quotes\QuoteItem;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Methods that implement the repository interface carry {@inheritDoc};
// their parameters are documented once, on the contract.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

/**
 * Quote storage backed by `{prefix}ofbcore_quotes` and its line table.
 *
 * Not cached. A quote is read on a screen someone is looking at, one at a time,
 * and its status changes under them — an admin pricing it, a cron expiring it.
 * Serving a stale one would show a customer a price that is no longer on offer,
 * which is worth far more than the query it saves.
 */
final class WpdbQuoteRepository implements QuoteRepository {

	/**
	 * Columns a query may be ordered by.
	 *
	 * @var string[]
	 */
	private const ORDERABLE = array( 'id', 'status', 'submitted_at', 'quoted_at', 'expires_at', 'updated_at' );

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
	 * Quotes table.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->tables->name( 'quotes' );
	}

	/**
	 * Quote lines table.
	 *
	 * @return string
	 */
	private function items_table(): string {
		return $this->tables->name( 'quote_items' );
	}

	/**
	 * Hash an access key for storage.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	public static function hash_key( string $key ): string {
		return hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?Quote {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; a quote's status changes under the person reading it.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$quote = Quote::from_row( $row );

		$quote->items = $this->items_for( $quote->id );

		return $quote;
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_by_access_key( string $key ): ?Quote {
		global $wpdb;

		$key = trim( $key );

		if ( '' === $key ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; an access lookup must never be served from cache.
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE guest_access_key = %s LIMIT 1',
				$this->table(),
				self::hash_key( $key )
			)
		);

		return $id > 0 ? $this->find( $id ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args = $this->parse_args( $args );
		$status = implode( ',', $args['status'] );
		$search = (string) $args['search'];
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$expired = (string) $args['expired_before'];
		$expiry_date = '' !== $expired ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $expired ) : false;
		$date_errors = \DateTimeImmutable::getLastErrors();
		if ( false === $expiry_date || ( false !== $date_errors && ( 0 < $date_errors['warning_count'] || 0 < $date_errors['error_count'] ) ) || $expiry_date->format( 'Y-m-d H:i:s' ) !== $expired ) {
			$expired = '';
		}
		$expiry_enabled = '' !== $expired ? 1 : 0;
		// Even when the filter is off, bind a valid DATETIME. Some database engines
		// validate the comparison before evaluating the optional-filter condition.
		$expiry_value = $expiry_enabled ? $expired : '9999-12-31 23:59:59';
		$order_by = in_array( $args['orderby'], self::ORDERABLE, true ) ? $args['orderby'] : 'id';
		$limit = $args['per_page'] > 0 ? $args['per_page'] : PHP_INT_MAX;
		$offset = $args['per_page'] > 0 ? max( 0, ( $args['page'] - 1 ) * $args['per_page'] ) : 0;

		if ( 'ASC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR FIND_IN_SET(status, %s)) AND (%d = 0 OR user_id = %d) AND (%d = 0 OR company_id = %d) AND (%s = '' OR guest_email LIKE %s) AND (%d = 0 OR (expires_at IS NOT NULL AND expires_at < %s)) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d", $this->table(), $status, $status, $args['user_id'], $args['user_id'], $args['company_id'], $args['company_id'], $search, $like, $expiry_enabled, $expiry_value, $order_by, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR FIND_IN_SET(status, %s)) AND (%d = 0 OR user_id = %d) AND (%d = 0 OR company_id = %d) AND (%s = '' OR guest_email LIKE %s) AND (%d = 0 OR (expires_at IS NOT NULL AND expires_at < %s)) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d", $this->table(), $status, $status, $args['user_id'], $args['user_id'], $args['company_id'], $args['company_id'], $search, $like, $expiry_enabled, $expiry_value, $order_by, $limit, $offset ), ARRAY_A );
		}

		$quotes = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$quote        = Quote::from_row( $row );
			$quote->items = $this->items_for( $quote->id );
			$quotes[]     = $quote;
		}

		return $quotes;
	}

	/**
	 * {@inheritDoc}
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$args = $this->parse_args( $args );
		$status = implode( ',', $args['status'] );
		$search = (string) $args['search'];
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$expired = (string) $args['expired_before'];
		$expiry_date = '' !== $expired ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $expired ) : false;
		$date_errors = \DateTimeImmutable::getLastErrors();
		if ( false === $expiry_date || ( false !== $date_errors && ( 0 < $date_errors['warning_count'] || 0 < $date_errors['error_count'] ) ) || $expiry_date->format( 'Y-m-d H:i:s' ) !== $expired ) {
			$expired = '';
		}
		$expiry_enabled = '' !== $expired ? 1 : 0;
		// Even when the filter is off, bind a valid DATETIME. Some database engines
		// validate the comparison before evaluating the optional-filter condition.
		$expiry_value = $expiry_enabled ? $expired : '9999-12-31 23:59:59';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%s = '' OR FIND_IN_SET(status, %s)) AND (%d = 0 OR user_id = %d) AND (%d = 0 OR company_id = %d) AND (%s = '' OR guest_email LIKE %s) AND (%d = 0 OR (expires_at IS NOT NULL AND expires_at < %s))", $this->table(), $status, $status, $args['user_id'], $args['user_id'], $args['company_id'], $args['company_id'], $search, $like, $expiry_enabled, $expiry_value ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( Quote $quote ): int {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$quote->created_at = '' !== $quote->created_at ? $quote->created_at : $now;
		$quote->updated_at = $now;

		$row = $quote->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->insert( $this->table(), $row, $this->formats( $row ) );

		if ( false === $result ) {
			$this->logger->error( 'Quote insert failed.', array( 'error' => $wpdb->last_error ) );

			return 0;
		}

		$quote->id = (int) $wpdb->insert_id;

		$this->replace_items( $quote );

		return $quote->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( Quote $quote ): bool {
		global $wpdb;

		if ( $quote->id <= 0 ) {
			return false;
		}

		$quote->updated_at = current_time( 'mysql', true );

		$row = $quote->to_row();

		unset( $row['created_at'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->update( $this->table(), $row, array( 'id' => $quote->id ), $this->formats( $row ), array( '%d' ) );

		if ( false === $result ) {
			$this->logger->error(
				'Quote update failed.',
				array(
					'quote' => $quote->id,
					'error' => $wpdb->last_error,
				)
			);

			return false;
		}

		$this->replace_items( $quote );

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
		$wpdb->delete( $this->items_table(), array( 'quote_id' => $id ), array( '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );

		return false !== $result && $result > 0;
	}

	/**
	 * The lines of a quote.
	 *
	 * @param int $quote_id Quote id.
	 * @return QuoteItem[]
	 */
	private function items_for( int $quote_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; read with its quote.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE quote_id = %d ORDER BY id ASC', $this->items_table(), $quote_id ),
			ARRAY_A
		);

		return array_map( array( QuoteItem::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Replace a quote's lines with the ones it is carrying.
	 *
	 * Delete-and-reinsert rather than a diff. Lines are few, they are only ever
	 * written by one person at a time, and a diff would be more code doing the
	 * same job with more ways to leave an orphan behind.
	 *
	 * @param Quote $quote The quote.
	 * @return void
	 */
	private function replace_items( Quote $quote ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->delete( $this->items_table(), array( 'quote_id' => $quote->id ), array( '%d' ) );

		$now = current_time( 'mysql', true );

		foreach ( $quote->items as $item ) {
			$item->quote_id   = $quote->id;
			$item->created_at = '' !== $item->created_at ? $item->created_at : $now;

			$item->recalculate();

			$row = $item->to_row();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
			$inserted = $wpdb->insert( $this->items_table(), $row, $this->item_formats( $row ) );

			if ( false === $inserted ) {
				$this->logger->error(
					'Quote line insert failed.',
					array(
						'quote' => $quote->id,
						'error' => $wpdb->last_error,
					)
				);

				continue;
			}

			$item->id = (int) $wpdb->insert_id;
		}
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
				'status'         => array(),
				'user_id'        => 0,
				'company_id'     => 0,
				'search'         => '',
				'expired_before' => '',
				'orderby'        => 'id',
				'order'          => 'DESC',
				'per_page'       => 20,
				'page'           => 1,
			)
		);

		/**
		 * Filters the arguments of a quote list query before it runs.
		 *
		 * @since 0.5.0
		 *
		 * @param array<string, mixed> $args Query arguments.
		 */
		$args = (array) apply_filters( 'ofbcore_quote_query_args', $args );

		$args['status']         = array_values( array_filter( array_map( 'sanitize_key', (array) $args['status'] ) ) );
		$args['user_id']        = (int) $args['user_id'];
		$args['company_id']     = (int) $args['company_id'];
		$args['search']         = sanitize_text_field( (string) $args['search'] );
		$args['expired_before'] = sanitize_text_field( (string) $args['expired_before'] );
		$args['orderby']        = sanitize_key( (string) $args['orderby'] );
		$args['order']          = sanitize_key( (string) $args['order'] );
		$args['per_page']       = (int) $args['per_page'];
		$args['page']           = max( 1, (int) $args['page'] );

		return $args;
	}

	/**
	 * Build the WHERE clause and its bound parameters.
	 *
	 * @param array<string, mixed> $args Parsed arguments.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function build_where( array $args ): array {
		global $wpdb;

		// Seeded with a bound literal so every statement goes through prepare().
		$where  = array( '%d = 1' );
		$params = array( 1 );

		if ( array() !== $args['status'] ) {
			$where[] = 'status IN ( ' . implode( ', ', array_fill( 0, count( $args['status'] ), '%s' ) ) . ' )';
			$params  = array_merge( $params, $args['status'] );
		}

		if ( $args['user_id'] > 0 ) {
			$where[]  = 'user_id = %d';
			$params[] = $args['user_id'];
		}

		if ( $args['company_id'] > 0 ) {
			$where[]  = 'company_id = %d';
			$params[] = $args['company_id'];
		}

		if ( '' !== $args['search'] ) {
			$where[]  = 'guest_email LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		}

		if ( '' !== $args['expired_before'] ) {
			$where[]  = 'expires_at IS NOT NULL AND expires_at < %s';
			$params[] = $args['expired_before'];
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * `$wpdb` format specifiers for a quote row.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return string[]
	 */
	private function formats( array $row ): array {
		$formats = array();

		foreach ( $row as $column => $value ) {
			$formats[] = ( in_array( $column, array( 'company_id', 'user_id', 'order_id' ), true ) && null !== $value ) ? '%d' : '%s';
		}

		return $formats;
	}

	/**
	 * `$wpdb` format specifiers for a line row.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return string[]
	 */
	private function item_formats( array $row ): array {
		$formats = array();

		foreach ( $row as $column => $value ) {
			$formats[] = match ( true ) {
				in_array( $column, array( 'quote_id', 'qty' ), true )                       => '%d',
				'product_id' === $column                                                    => null === $value ? '%s' : '%d',
				in_array( $column, array( 'quoted_unit_price', 'line_total' ), true )       => null === $value ? '%s' : '%f',
				default                                                                     => '%s',
			};
		}

		return $formats;
	}
}
