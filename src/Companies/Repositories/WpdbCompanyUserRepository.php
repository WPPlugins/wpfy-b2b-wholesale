<?php
/**
 * Company membership repository, custom table implementation.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Repositories;

use OFB\Core\Companies\CompanyUser;
use OFB\Core\Companies\Contracts\CompanyUserRepository;
use OFB\Core\Database\TableRegistry;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Methods that implement the repository interface carry {@inheritDoc};
// their parameters are documented once, on the contract.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

/**
 * Membership storage backed by `{prefix}ofbcore_company_users`.
 *
 * Membership is the answer to "may this person act for this company", so it is
 * read on nearly every request a logged-in B2B user makes. `for_user()` is
 * cached per user for that reason.
 */
final class WpdbCompanyUserRepository implements CompanyUserRepository {

	/**
	 * Object cache group.
	 */
	private const CACHE_GROUP = 'ofbcore_company_users';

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
		return $this->tables->name( 'company_users' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?CompanyUser {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; single-row lookup by primary key.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? CompanyUser::from_row( $row ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_link( int $company_id, int $user_id ): ?CompanyUser {
		if ( $company_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		foreach ( $this->for_user( $user_id, false ) as $link ) {
			if ( $link->company_id === $company_id ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_by_invite_token( string $token ): ?CompanyUser {
		global $wpdb;

		$token = trim( $token );

		if ( '' === $token ) {
			return null;
		}

		$hash = self::hash_token( $token );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; an invitation lookup must not be served from cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE invite_key = %s AND status = %s LIMIT 1',
				$this->table(),
				$hash,
				CompanyUser::STATUS_INVITED
			),
			ARRAY_A
		);

		return is_array( $row ) ? CompanyUser::from_row( $row ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function for_user( int $user_id, bool $active_only = true ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$key    = 'user:' . $user_id;
		$cached = wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			$rows = $cached;
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; cached immediately below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC',
					$this->table(),
					$user_id
				),
				ARRAY_A
			);

			$rows = is_array( $rows ) ? $rows : array();

			wp_cache_set( $key, $rows, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}

		$links = array_map( array( CompanyUser::class, 'from_row' ), $rows );

		if ( $active_only ) {
			$links = array_values( array_filter( $links, static fn( CompanyUser $link ): bool => $link->is_active() ) );
		}

		return $links;
	}

	/**
	 * {@inheritDoc}
	 */
	public function for_company( int $company_id, array $args = array() ): array {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return array();
		}

		$args = $this->parse_args( $args );
		$status = implode( ',', $args['status'] );
		$role = implode( ',', $args['role'] );
		$limit = $args['per_page'] > 0 ? $args['per_page'] : PHP_INT_MAX;
		$offset = $args['per_page'] > 0 ? max( 0, ( $args['page'] - 1 ) * $args['per_page'] ) : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; membership lists change on every invite and must stay current.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company_id = %d AND (%s = '' OR FIND_IN_SET(status, %s)) AND (%s = '' OR FIND_IN_SET(role, %s)) ORDER BY id ASC LIMIT %d OFFSET %d", $this->table(), $company_id, $status, $status, $role, $role, $limit, $offset ), ARRAY_A );

		return array_map( array( CompanyUser::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function count_for_company( int $company_id, array $args = array() ): int {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return 0;
		}

		$args = $this->parse_args( $args );
		$status = implode( ',', $args['status'] );
		$role = implode( ',', $args['role'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE company_id = %d AND (%s = '' OR FIND_IN_SET(status, %s)) AND (%s = '' OR FIND_IN_SET(role, %s))", $this->table(), $company_id, $status, $status, $role, $role ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function count_by_role( int $company_id, string $status = CompanyUser::STATUS_ACTIVE ): array {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return array();
		}

		$status = sanitize_key( $status );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT role, COUNT(*) AS total FROM %i WHERE company_id = %d AND (%s = '' OR status = %s) GROUP BY role", $this->table(), $company_id, $status, $status ),
			ARRAY_A
		);

		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['role'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( CompanyUser $link ): int {
		global $wpdb;

		// A person is a member of a company once, not twice. The table cannot
		// enforce this with a UNIQUE key because outstanding invitations all
		// share `user_id = 0`, so the rule lives here.
		if ( $link->user_id > 0 && $this->find_link( $link->company_id, $link->user_id ) instanceof CompanyUser ) {
			$this->logger->warning(
				'Membership insert refused: the user already belongs to this company.',
				array(
					'company' => $link->company_id,
					'user'    => $link->user_id,
				)
			);

			return 0;
		}

		$link->created_at = '' !== $link->created_at ? $link->created_at : current_time( 'mysql', true );

		$row = $link->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->insert( $this->table(), $row, $this->formats( $row ) );

		if ( false === $result ) {
			$this->logger->error( 'Membership insert failed.', array( 'error' => $wpdb->last_error ) );

			return 0;
		}

		$link->id = (int) $wpdb->insert_id;

		$this->invalidate( $link->user_id );

		return $link->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( CompanyUser $link ): bool {
		global $wpdb;

		if ( $link->id <= 0 ) {
			return false;
		}

		$previous = $this->find( $link->id );
		$row      = $link->to_row();

		unset( $row['created_at'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->update( $this->table(), $row, array( 'id' => $link->id ), $this->formats( $row ), array( '%d' ) );

		if ( false === $result ) {
			$this->logger->error(
				'Membership update failed.',
				array(
					'membership' => $link->id,
					'error'      => $wpdb->last_error,
				)
			);

			return false;
		}

		$this->invalidate( $link->user_id );

		// An accepted invitation moves the row from user 0 to a real user, so
		// the previous owner's cached list has to go too.
		if ( $previous instanceof CompanyUser && $previous->user_id !== $link->user_id ) {
			$this->invalidate( $previous->user_id );
		}

		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$link = $this->find( $id );

		if ( ! $link instanceof CompanyUser ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );

		$this->invalidate( $link->user_id );

		return false !== $result && $result > 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete_for_company( int $company_id ): int {
		global $wpdb;

		if ( $company_id <= 0 ) {
			return 0;
		}

		$members = $this->for_company( $company_id, array( 'per_page' => 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$result = $wpdb->delete( $this->table(), array( 'company_id' => $company_id ), array( '%d' ) );

		foreach ( $members as $member ) {
			$this->invalidate( $member->user_id );
		}

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Hash an invitation token for storage.
	 *
	 * The raw token only ever exists in the email. Storing a hash means a leaked
	 * database backup cannot be used to accept outstanding invitations.
	 *
	 * @param string $token Raw token.
	 * @return string
	 */
	public static function hash_token( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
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
				'status'   => array(),
				'role'     => array(),
				'per_page' => 0,
				'page'     => 1,
			)
		);

		/**
		 * Filters the arguments of a company membership query before it runs.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, mixed> $args Query arguments.
		 */
		$args = (array) apply_filters( 'ofbcore_company_user_query_args', $args );

		$args['status']   = array_values( array_filter( array_map( 'sanitize_key', (array) $args['status'] ) ) );
		$args['role']     = array_values( array_filter( array_map( 'sanitize_key', (array) $args['role'] ) ) );
		$args['per_page'] = (int) $args['per_page'];
		$args['page']     = max( 1, (int) $args['page'] );

		return $args;
	}

	/**
	 * Build the WHERE clause and its bound parameters.
	 *
	 * @param int                  $company_id Company id.
	 * @param array<string, mixed> $args       Parsed arguments.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function build_where( int $company_id, array $args ): array {
		$where  = array( 'company_id = %d' );
		$params = array( $company_id );

		if ( array() !== $args['status'] ) {
			$where[] = 'status IN ( ' . implode( ', ', array_fill( 0, count( $args['status'] ), '%s' ) ) . ' )';
			$params  = array_merge( $params, $args['status'] );
		}

		if ( array() !== $args['role'] ) {
			$where[] = 'role IN ( ' . implode( ', ', array_fill( 0, count( $args['role'] ), '%s' ) ) . ' )';
			$params  = array_merge( $params, $args['role'] );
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
				in_array( $column, array( 'company_id', 'user_id' ), true ) => '%d',
				'spending_limit' === $column                               => null === $value ? '%s' : '%f',
				default                                                    => '%s',
			};
		}

		return $formats;
	}

	/**
	 * Retire a user's cached membership list.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	private function invalidate( int $user_id ): void {
		if ( $user_id > 0 ) {
			wp_cache_delete( 'user:' . $user_id, self::CACHE_GROUP );
		}

		wp_cache_set_last_changed( self::CACHE_GROUP );
	}
}
