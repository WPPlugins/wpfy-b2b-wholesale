<?php
/**
 * Company context resolution.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use OFB\Core\Companies\Contracts\CompanyRepository;
use OFB\Core\Companies\Contracts\CompanyUserRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "which company is this person acting for, and what may they do?"
 *
 * Every later module asks this rather than reading the tables. Write these
 * checks once, carefully, and every permission check downstream is one line.
 *
 * Two distinct questions live here, and conflating them is how B2B plugins leak
 * data between customers:
 *
 *   - **Membership** — is this user attached to this company? Checked against
 *     storage on every call, never cached in a session and never trusted from a
 *     request parameter.
 *   - **Permission** — given that they are, does their role allow this action?
 *     Answered by the admin-configurable {@see PermissionMatrix}.
 */
final class CompanyContext {

	/**
	 * Capability that lets a user order on another company's behalf.
	 *
	 * The rep switcher proper arrives in Phase 7; the capability and the
	 * resolution rules exist now so that phase adds a screen rather than
	 * reworking how identity is decided.
	 */
	public const CAP_ORDER_AS_CUSTOMER = 'ofbcore_order_as_customer';

	/**
	 * User meta holding the company a rep has switched into.
	 *
	 * @var string
	 */
	public const ACTING_COMPANY_META = '_ofbcore_acting_company';

	/**
	 * Order meta naming the company an order was placed for.
	 *
	 * Canonical here rather than in whichever module happened to need it first:
	 * three of them write it and a fourth queries on it, and a meta key that is
	 * a literal string in four files is a meta key that will eventually be a
	 * different literal string in one of them.
	 *
	 * @var string
	 */
	public const ORDER_COMPANY_META = '_ofbcore_company_id';

	/**
	 * Constructor.
	 *
	 * @param CompanyRepository     $companies   Company repository.
	 * @param CompanyUserRepository $memberships Membership repository.
	 * @param PermissionMatrix      $matrix      Permission matrix.
	 */
	public function __construct(
		private readonly CompanyRepository $companies,
		private readonly CompanyUserRepository $memberships,
		private readonly PermissionMatrix $matrix
	) {
	}

	/**
	 * Every company a user actively belongs to.
	 *
	 * @param int $user_id User id.
	 * @return Company[]
	 */
	public function companies_for_user( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$ids = array();

		foreach ( $this->memberships->for_user( $user_id ) as $link ) {
			$ids[] = $link->company_id;
		}

		$companies = array_values( $this->companies->find_many( $ids ) );

		/**
		 * Filters the companies a user belongs to.
		 *
		 * @since 0.2.0
		 *
		 * @param Company[] $companies Companies.
		 * @param int       $user_id   User id.
		 */
		return (array) apply_filters( 'ofbcore_companies_for_user', $companies, $user_id );
	}

	/**
	 * The company a user belongs to.
	 *
	 * A user may in principle belong to several; this returns the first, which
	 * is the answer for every case that exists today. Callers that genuinely
	 * need to handle multiple use {@see companies_for_user()}.
	 *
	 * @param int $user_id User id.
	 * @return Company|null
	 */
	public function company_for_user( int $user_id ): ?Company {
		$companies = $this->companies_for_user( $user_id );

		$company = $companies[0] ?? null;

		/**
		 * Filters the company resolved for a user.
		 *
		 * @since 0.2.0
		 *
		 * @param Company|null $company The company, or null if they belong to none.
		 * @param int          $user_id User id.
		 */
		return apply_filters( 'ofbcore_company_for_user', $company, $user_id );
	}

	/**
	 * The membership linking a user to a company.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return CompanyUser|null
	 */
	public function membership( int $user_id, int $company_id ): ?CompanyUser {
		if ( $user_id <= 0 || $company_id <= 0 ) {
			return null;
		}

		$link = $this->memberships->find_link( $company_id, $user_id );

		return ( $link instanceof CompanyUser && $link->is_active() ) ? $link : null;
	}

	/**
	 * A user's role within a company.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id. Zero resolves to their own company.
	 * @return string Role slug, or an empty string if they are not a member.
	 */
	public function role_for_user( int $user_id, int $company_id = 0 ): string {
		$company_id = $company_id > 0 ? $company_id : (int) ( $this->company_for_user( $user_id )->id ?? 0 );
		$link       = $this->membership( $user_id, $company_id );

		return $link instanceof CompanyUser ? $link->role : '';
	}

	/**
	 * Whether a user may act for a company at all.
	 *
	 * True for an active member, and for a rep who holds
	 * {@see CAP_ORDER_AS_CUSTOMER} and has switched into that company. Nothing
	 * else — in particular, holding an administrative capability does not by
	 * itself let someone transact as a company.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return bool
	 */
	public function user_can_act_for_company( int $user_id, int $company_id ): bool {
		$can = false;

		if ( $user_id > 0 && $company_id > 0 ) {
			$company = $this->companies->find( $company_id );

			if ( $company instanceof Company ) {
				$can = $this->membership( $user_id, $company_id ) instanceof CompanyUser
					|| $this->is_acting_as( $user_id, $company_id );
			}
		}

		/**
		 * Filters whether a user may act for a company.
		 *
		 * @since 0.2.0
		 *
		 * @param bool $can        Whether the user may act for the company.
		 * @param int  $user_id    User id.
		 * @param int  $company_id Company id.
		 */
		return (bool) apply_filters( 'ofbcore_user_can_act_for_company', $can, $user_id, $company_id );
	}

	/**
	 * Whether a user holds a company permission.
	 *
	 * @param int    $user_id    User id.
	 * @param string $permission Permission slug.
	 * @param int    $company_id Company id. Zero resolves to the acting company.
	 * @return bool
	 */
	public function user_can( int $user_id, string $permission, int $company_id = 0 ): bool {
		if ( $company_id <= 0 ) {
			$company_id = (int) ( $this->acting_company_for( $user_id )->id ?? 0 );
		}

		$can = false;

		if ( $user_id > 0 && $company_id > 0 && CompanyPermissions::exists( $permission ) ) {
			$company = $this->companies->find( $company_id );

			if ( $company instanceof Company ) {
				$link = $this->membership( $user_id, $company_id );

				if ( $link instanceof CompanyUser ) {
					$can = $this->matrix->allows( $link->role, $permission );
				} elseif ( $this->is_acting_as( $user_id, $company_id ) ) {
					$can = in_array( $permission, self::rep_context_permissions(), true );
				}
			}
		}

		/**
		 * Filters a company permission decision for a user.
		 *
		 * @since 0.2.0
		 *
		 * @param bool   $can        Whether the user holds the permission.
		 * @param int    $user_id    User id.
		 * @param string $permission Permission slug.
		 * @param int    $company_id Company id.
		 */
		return (bool) apply_filters( 'ofbcore_user_can_in_company', $can, $user_id, $permission, $company_id );
	}

	/**
	 * The company the current request is acting for.
	 *
	 * @return Company|null
	 */
	public function current_company(): ?Company {
		return $this->acting_company_for( get_current_user_id() );
	}

	/**
	 * The company a user is acting for, honouring a rep's switched context.
	 *
	 * @param int $user_id User id.
	 * @return Company|null
	 */
	public function acting_company_for( int $user_id ): ?Company {
		$company = null;

		$acting_id = $this->acting_company_id( $user_id );

		if ( $acting_id > 0 ) {
			$company = $this->companies->find( $acting_id );
		}

		if ( ! $company instanceof Company ) {
			$company = $this->company_for_user( $user_id );
		}

		/**
		 * Filters the company the request is acting for.
		 *
		 * @since 0.2.0
		 *
		 * @param Company|null $company The company.
		 * @param int          $user_id User id.
		 */
		return apply_filters( 'ofbcore_acting_company', $company, $user_id );
	}

	/**
	 * The company id a rep has switched into, if any.
	 *
	 * @param int $user_id User id.
	 * @return int
	 */
	public function acting_company_id( int $user_id ): int {
		if ( $user_id <= 0 || ! user_can( $user_id, self::CAP_ORDER_AS_CUSTOMER ) ) {
			return 0;
		}

		/**
		 * Filters whether rep context switching is available at all.
		 *
		 * Defaults to **false**, and deliberately so. This class stores the
		 * state but does not own the feature: without a module answering here,
		 * a rep left switched in when that module was turned off would carry on
		 * seeing another company's prices with no banner saying so and no
		 * control to get out — the exact silent failure the switcher exists to
		 * prevent. Failing closed makes turning the module off mean what an
		 * administrator expects it to mean.
		 *
		 * @since 0.8.0
		 *
		 * @param bool $available Whether a switched context should be honoured.
		 * @param int  $user_id   The user.
		 */
		if ( ! apply_filters( 'ofbcore_rep_switching_available', false, $user_id ) ) {
			return 0;
		}

		return max( 0, (int) get_user_meta( $user_id, self::ACTING_COMPANY_META, true ) );
	}

	/**
	 * Whether a user is currently switched into a given company as a rep.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return bool
	 */
	public function is_acting_as( int $user_id, int $company_id ): bool {
		return $company_id > 0 && $this->acting_company_id( $user_id ) === $company_id;
	}

	/**
	 * Whether the user is currently viewing the site as another company.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public function is_switched( int $user_id ): bool {
		return $this->acting_company_id( $user_id ) > 0;
	}

	/**
	 * Switch a rep into a company.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return bool Whether the switch was made.
	 */
	public function switch_to( int $user_id, int $company_id ): bool {
		if ( $user_id <= 0 || ! user_can( $user_id, self::CAP_ORDER_AS_CUSTOMER ) ) {
			return false;
		}

		if ( ! $this->companies->find( $company_id ) instanceof Company ) {
			return false;
		}

		update_user_meta( $user_id, self::ACTING_COMPANY_META, $company_id );

		/**
		 * Fires when a rep switches into a company.
		 *
		 * @since 0.2.0
		 *
		 * @param int $user_id    User id.
		 * @param int $company_id Company switched into.
		 */
		do_action( 'ofbcore_after_company_context_switch', $user_id, $company_id );

		return true;
	}

	/**
	 * Return a rep to their own identity.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public function exit_context( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$previous = $this->acting_company_id( $user_id );

		delete_user_meta( $user_id, self::ACTING_COMPANY_META );

		/**
		 * Fires when a rep leaves a switched company context.
		 *
		 * @since 0.2.0
		 *
		 * @param int $user_id  User id.
		 * @param int $previous Company they were acting for.
		 */
		do_action( 'ofbcore_after_company_context_exit', $user_id, $previous );
	}

	/**
	 * What a rep is allowed to do while switched into a company.
	 *
	 * Ordering, not administration: switching context must never hand a rep the
	 * company's own user management. Phase 7 builds the switcher on top of this
	 * boundary rather than defining a new one.
	 *
	 * @return string[]
	 */
	public static function rep_context_permissions(): array {
		/**
		 * Filters the permissions a rep holds while acting for a company.
		 *
		 * @since 0.2.0
		 *
		 * @param string[] $permissions Permission slugs.
		 */
		return (array) apply_filters(
			'ofbcore_rep_context_permissions',
			array(
				CompanyPermissions::PLACE_ORDER,
				CompanyPermissions::REQUEST_QUOTE,
				CompanyPermissions::VIEW_ORDERS,
				CompanyPermissions::VIEW_INVOICES,
			)
		);
	}

	/**
	 * The spending cap that applies to a member, if any.
	 *
	 * Null means no personal cap — which is not the same as unlimited, since the
	 * company's own credit limit still applies at checkout.
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id. Zero resolves to the acting company.
	 * @return float|null
	 */
	public function spending_limit( int $user_id, int $company_id = 0 ): ?float {
		if ( $company_id <= 0 ) {
			$company_id = (int) ( $this->acting_company_for( $user_id )->id ?? 0 );
		}

		$link  = $this->membership( $user_id, $company_id );
		$limit = $link instanceof CompanyUser ? $link->spending_limit : null;

		// An owner is never capped: they are the person who sets the caps.
		if ( $link instanceof CompanyUser && CompanyRoles::OWNER === $link->role ) {
			$limit = null;
		}

		/**
		 * Filters the spending limit that applies to a company member.
		 *
		 * @since 0.2.0
		 *
		 * @param float|null $limit      Spending limit, or null for none.
		 * @param int        $user_id    User id.
		 * @param int        $company_id Company id.
		 */
		return apply_filters( 'ofbcore_member_spending_limit', $limit, $user_id, $company_id );
	}
}
