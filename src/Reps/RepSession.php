<?php
/**
 * Switching a rep into a company, and back out.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Reps;

use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyContext;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The rep's side of the context switch.
 *
 * {@see CompanyContext} already answers "which company is this person acting
 * for" — Phase 1 built that, and every module since asks it rather than reading
 * the tables. This class is the part that was deliberately left out: the act of
 * switching, with the checks and the record-keeping around it.
 *
 * The distinction matters. Resolution has to be cheap and is called on every
 * price lookup; switching happens once and can afford to be careful. Keeping
 * them apart is why turning this on required no change to pricing, quotes or
 * net terms — they were already asking the right question.
 *
 * ## What a switch is not
 *
 * It is not impersonation. The rep stays signed in as themselves: their user
 * id never changes, their capabilities never change, and every order they place
 * carries their name as well as the company's. A rep who could become the
 * customer would be a rep who could quietly place an order nobody could trace,
 * and an audit that cannot answer "who did this" is not an audit.
 */
final class RepSession {

	/**
	 * User meta holding the companies a rep switched into most recently.
	 */
	private const RECENT_META = '_ofbcore_recent_companies';

	/**
	 * How many recent companies to remember.
	 */
	private const RECENT_LIMIT = 8;

	/**
	 * Constructor.
	 *
	 * @param RepsModule $module Reps module.
	 */
	public function __construct( private readonly RepsModule $module ) {
	}

	/**
	 * Whether a user may order on another company's behalf at all.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return bool
	 */
	public function is_rep( int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		// A real capability check, never a role-name comparison: a project that
		// invents its own "sales rep" role gets this by granting the capability.
		return $user_id > 0 && user_can( $user_id, CompanyContext::CAP_ORDER_AS_CUSTOMER );
	}

	/**
	 * The company the current user has switched into, if any.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return Company|null
	 */
	public function acting_company( int $user_id = 0 ): ?Company {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$context = $this->module->context();

		if ( null === $context ) {
			return null;
		}

		$company_id = $context->acting_company_id( $user_id );

		return $company_id > 0 ? $this->module->companies()?->companies()->find( $company_id ) : null;
	}

	/**
	 * Whether the current user is switched into somebody else's company.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return bool
	 */
	public function is_switched( int $user_id = 0 ): bool {
		return $this->acting_company( $user_id ) instanceof Company;
	}

	/**
	 * Switch a rep into a company.
	 *
	 * @param int $company_id Company id.
	 * @param int $user_id    User id. Defaults to the current user.
	 * @return Company|WP_Error
	 */
	public function switch_to( int $company_id, int $user_id = 0 ): Company|WP_Error {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		if ( ! $this->is_rep( $user_id ) ) {
			return new WP_Error(
				'ofbcore_not_a_rep',
				__( 'You do not have permission to order on a company’s behalf.', 'wpfy-b2b-wholesale' )
			);
		}

		$company = $this->module->companies()?->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company could not be found.', 'wpfy-b2b-wholesale' ) );
		}

		// A suspended or rejected company cannot buy through its own people, so
		// it must not be able to buy through a rep either — otherwise the
		// switcher is a way around the account status.
		if ( ! $company->is_active() ) {
			return new WP_Error(
				'ofbcore_company_inactive',
				sprintf(
					/* translators: 1: a company name, 2: its status, e.g. "Suspended". */
					__( '%1$s is %2$s, so orders cannot be placed for it.', 'wpfy-b2b-wholesale' ),
					$company->name,
					strtolower( $company->status_label() )
				)
			);
		}

		/**
		 * Filters whether a rep may switch into a particular company.
		 *
		 * Where a project restricts reps to their own territory, their own
		 * accounts, or a named list.
		 *
		 * @since 0.8.0
		 *
		 * @param bool    $allowed Whether the switch is allowed.
		 * @param int     $user_id The rep.
		 * @param Company $company The company.
		 */
		if ( ! apply_filters( 'ofbcore_rep_can_switch_to', true, $user_id, $company ) ) {
			return new WP_Error(
				'ofbcore_switch_refused',
				__( 'You cannot order for that company.', 'wpfy-b2b-wholesale' )
			);
		}

		$previous = $this->module->context()?->acting_company_id( $user_id ) ?? 0;

		if ( ! $this->module->context()->switch_to( $user_id, $company->id ) ) {
			return new WP_Error( 'ofbcore_switch_failed', __( 'That switch could not be made.', 'wpfy-b2b-wholesale' ) );
		}

		$this->remember( $user_id, $company->id );

		// Both baskets belong to whoever they were built for. Carrying either
		// across a switch would price one company's basket at another's rates,
		// or worse, let a rep check out somebody else's items against this
		// company's credit.
		$this->clear_baskets();

		$this->module->logger()->info(
			'Rep switched company context.',
			array(
				'rep'      => $user_id,
				'company'  => $company->id,
				'previous' => $previous,
			)
		);

		return $company;
	}

	/**
	 * Return a rep to their own identity.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return void
	 */
	public function exit_context( int $user_id = 0 ): void {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$previous = $this->module->context()?->acting_company_id( $user_id ) ?? 0;

		if ( $previous <= 0 ) {
			return;
		}

		$this->module->context()->exit_context( $user_id );

		$this->clear_baskets();

		$this->module->logger()->info(
			'Rep left company context.',
			array(
				'rep'      => $user_id,
				'previous' => $previous,
			)
		);
	}

	/**
	 * Companies a rep may switch into, matching a search term.
	 *
	 * @param string $search Search term.
	 * @param int    $limit  Most to return.
	 * @return Company[]
	 */
	public function searchable( string $search = '', int $limit = 20 ): array {
		$companies = $this->module->companies()?->companies()->query(
			array(
				'search'   => $search,
				'status'   => array( Company::STATUS_ACTIVE ),
				'per_page' => max( 1, $limit ),
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		) ?? array();

		$user_id = get_current_user_id();

		return array_values(
			array_filter(
				$companies,
				static fn( Company $company ): bool => (bool) apply_filters( 'ofbcore_rep_can_switch_to', true, $user_id, $company )
			)
		);
	}

	/**
	 * The companies this rep switched into most recently.
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return Company[]
	 */
	public function recent( int $user_id = 0 ): array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		$ids = get_user_meta( $user_id, self::RECENT_META, true );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		if ( array() === $ids ) {
			return array();
		}

		$found = $this->module->companies()?->companies()->find_many( $ids ) ?? array();

		// Re-ordered to match the stored list: find_many() answers in whatever
		// order the database felt like, and "recent" that is not in order is
		// not recent.
		$ordered = array();

		foreach ( $ids as $id ) {
			foreach ( $found as $company ) {
				if ( $company->id === $id && $company->is_active() ) {
					$ordered[] = $company;

					break;
				}
			}
		}

		return $ordered;
	}

	/**
	 * Add a company to the front of the recent list.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return void
	 */
	private function remember( int $user_id, int $company_id ): void {
		$ids = get_user_meta( $user_id, self::RECENT_META, true );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id !== $company_id ) );

		array_unshift( $ids, $company_id );

		update_user_meta( $user_id, self::RECENT_META, array_slice( $ids, 0, self::RECENT_LIMIT ) );
	}

	/**
	 * Empty everything the previous context had gathered.
	 *
	 * The quote basket matters as much as the cart and is easier to forget:
	 * it is user meta rather than a session, so it survives anything that does
	 * not delete it explicitly, and a quote submitted after a switch would go
	 * out under the new company carrying lines gathered for someone else.
	 *
	 * @return void
	 */
	private function clear_baskets(): void {
		if ( ! $this->module->clears_cart() ) {
			return;
		}

		if ( function_exists( 'WC' ) && null !== WC()->cart ) {
			WC()->cart->empty_cart();
		}

		$this->module->quotes()?->basket()->clear();
	}
}
