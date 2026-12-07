<?php
/**
 * Price rule repository, custom table implementation.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Repositories;

use OFB\Core\Database\TableRegistry;
use OFB\Core\Pricing\Contracts\PriceRuleRepository;
use OFB\Core\Pricing\PriceRule;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Methods that implement the repository interface carry {@inheritDoc};
// their parameters are documented once, on the contract.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

/**
 * Price rule storage backed by `{prefix}ofbcore_price_rules`.
 *
 * Every statement is prepared. Where a value cannot be a placeholder — an
 * ORDER BY column — it is resolved against a hardcoded allowlist.
 */
final class WpdbPriceRuleRepository implements PriceRuleRepository {

	/**
	 * Object cache group.
	 */
	public const CACHE_GROUP = 'ofbcore_price_rules';

	/**
	 * Columns a query may be ordered by.
	 *
	 * @var string[]
	 */
	private const ORDERABLE = array( 'id', 'priority', 'min_qty', 'price', 'created_at', 'updated_at' );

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
		return $this->tables->name( 'price_rules' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?PriceRule {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; single-row lookup by primary key.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? PriceRule::from_row( $row ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function all(): array {
		global $wpdb;

		$key    = 'all:' . $this->last_changed();
		$cached = wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return array_map( array( PriceRule::class, 'from_row' ), $cached );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; cached immediately below.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY priority ASC, id ASC', $this->table() ),
			ARRAY_A
		);

		$rows = is_array( $rows ) ? $rows : array();

		wp_cache_set( $key, $rows, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return array_map( array( PriceRule::class, 'from_row' ), $rows );
	}

	/**
	 * {@inheritDoc}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args = $this->parse_args( $args );
		$scope_types = implode( ',', $args['scope_type'] );
		$scope_id = (string) $args['scope_id'];
		$product_id = (int) $args['product_id'];
		$search = (string) $args['search'];
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$order_by = in_array( $args['orderby'], self::ORDERABLE, true ) ? $args['orderby'] : 'priority';
		$limit = $args['per_page'] > 0 ? $args['per_page'] : PHP_INT_MAX;
		$offset = $args['per_page'] > 0 ? max( 0, ( $args['page'] - 1 ) * $args['per_page'] ) : 0;
		if ( 'DESC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; admin list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR FIND_IN_SET(scope_type, %s)) AND (%s = '' OR scope_id = %s) AND (%d = 0 OR product_id = %d) AND (%s = '' OR scope_id LIKE %s) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d", $this->table(), $scope_types, $scope_types, $scope_id, $scope_id, $product_id, $product_id, $search, $like, $order_by, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; admin list query.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR FIND_IN_SET(scope_type, %s)) AND (%s = '' OR scope_id = %s) AND (%d = 0 OR product_id = %d) AND (%s = '' OR scope_id LIKE %s) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d", $this->table(), $scope_types, $scope_types, $scope_id, $scope_id, $product_id, $product_id, $search, $like, $order_by, $limit, $offset ), ARRAY_A );
		}

		return array_map( array( PriceRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$args = $this->parse_args( $args );
		$scope_types = implode( ',', $args['scope_type'] );
		$scope_id = (string) $args['scope_id'];
		$product_id = (int) $args['product_id'];
		$search = (string) $args['search'];
		$like = '%' . $wpdb->esc_like( $search ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%s = '' OR FIND_IN_SET(scope_type, %s)) AND (%s = '' OR scope_id = %s) AND (%d = 0 OR product_id = %d) AND (%s = '' OR scope_id LIKE %s)", $this->table(), $scope_types, $scope_types, $scope_id, $scope_id, $product_id, $product_id, $search, $like ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( PriceRule $rule ): int {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$rule->created_at = '' !== $rule->created_at ? $rule->created_at : $now;
		$rule->updated_at = $now;

		$row = $rule->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->insert( $this->table(), $row, $this->formats( $row ) );

		if ( false === $result ) {
			$this->logger->error( 'Price rule insert failed.', array( 'error' => $wpdb->last_error ) );

			return 0;
		}

		$rule->id = (int) $wpdb->insert_id;

		$this->invalidate();

		return $rule->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( PriceRule $rule ): bool {
		global $wpdb;

		if ( $rule->id <= 0 ) {
			return false;
		}

		$rule->updated_at = current_time( 'mysql', true );

		$row = $rule->to_row();

		unset( $row['created_at'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->update( $this->table(), $row, array( 'id' => $rule->id ), $this->formats( $row ), array( '%d' ) );

		if ( false === $result ) {
			$this->logger->error(
				'Price rule update failed.',
				array(
					'rule'  => $rule->id,
					'error' => $wpdb->last_error,
				)
			);

			return false;
		}

		$this->invalidate();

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

		$this->invalidate();

		return false !== $result && $result > 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete_by_scope( string $scope_type, string $scope_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->delete(
			$this->table(),
			array(
				'scope_type' => $scope_type,
				'scope_id'   => $scope_id,
			),
			array( '%s', '%s' )
		);

		$this->invalidate();

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * {@inheritDoc}
	 */
	public function last_changed(): string {
		return (string) wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Retire every cached read after a write.
	 *
	 * Bumping the group marker retires the rule index and every resolved price
	 * derived from it in one step, which is what makes "invalidated on rule
	 * change" true without having to know which prices were affected.
	 *
	 * @return void
	 */
	public function invalidate(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );

		/**
		 * Fires when the price rules have changed.
		 *
		 * @since 0.4.0
		 */
		do_action( 'ofbcore_price_rules_changed' );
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
				'scope_type' => array(),
				'scope_id'   => '',
				'product_id' => 0,
				'search'     => '',
				'orderby'    => 'priority',
				'order'      => 'ASC',
				'per_page'   => 20,
				'page'       => 1,
			)
		);

		/**
		 * Filters the arguments of a price rule list query before it runs.
		 *
		 * @since 0.4.0
		 *
		 * @param array<string, mixed> $args Query arguments.
		 */
		$args = (array) apply_filters( 'ofbcore_price_rule_query_args', $args );

		$args['scope_type'] = array_values( array_filter( array_map( 'sanitize_key', (array) $args['scope_type'] ) ) );
		$args['scope_id']   = sanitize_text_field( (string) $args['scope_id'] );
		$args['product_id'] = (int) $args['product_id'];
		$args['search']     = sanitize_text_field( (string) $args['search'] );
		$args['orderby']    = sanitize_key( (string) $args['orderby'] );
		$args['order']      = sanitize_key( (string) $args['order'] );
		$args['per_page']   = (int) $args['per_page'];
		$args['page']       = max( 1, (int) $args['page'] );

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

		// Seeded with a bound literal so every statement goes through prepare()
		// without a special case for "no filters".
		$where  = array( '%d = 1' );
		$params = array( 1 );

		if ( array() !== $args['scope_type'] ) {
			$where[] = 'scope_type IN ( ' . implode( ', ', array_fill( 0, count( $args['scope_type'] ), '%s' ) ) . ' )';
			$params  = array_merge( $params, $args['scope_type'] );
		}

		if ( '' !== $args['scope_id'] ) {
			$where[]  = 'scope_id = %s';
			$params[] = $args['scope_id'];
		}

		if ( $args['product_id'] > 0 ) {
			$where[]  = 'product_id = %d';
			$params[] = $args['product_id'];
		}

		if ( '' !== $args['search'] ) {
			$where[]  = 'scope_id LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * `$wpdb` format specifiers for a row.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return string[]
	 */
	private function formats( array $row ): array {
		$formats = array();

		foreach ( $row as $column => $value ) {
			$formats[] = match ( true ) {
				in_array( $column, array( 'product_id', 'category_id' ), true ) => null === $value ? '%s' : '%d',
				in_array( $column, array( 'min_qty', 'priority' ), true )       => '%d',
				'price' === $column                                             => '%f',
				default                                                         => '%s',
			};
		}

		return $formats;
	}
}
