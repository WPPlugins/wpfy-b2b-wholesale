<?php
/**
 * Who may see and act on a quote.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\CompanyPermissions;
use OFB\Core\Quotes\Repositories\WpdbQuoteRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that answers "may this person see this quote?"
 *
 * A quote carries prices negotiated for one buyer. Getting this wrong shows one
 * customer another customer's pricing, so every route into a quote — the
 * account page, the guest link, an attachment download — asks here, on every
 * request, rather than trusting that whatever produced the link did its job.
 *
 * Four ways in, and no others:
 *
 *   1. shop staff holding the manage capability
 *   2. the account that raised it
 *   3. a colleague at the same company who is allowed to see company orders
 *   4. a guest holding the key it was emailed
 */
final class QuoteAccess {

	/**
	 * Constructor.
	 *
	 * @param QuotesModule         $module    Quotes module.
	 * @param CompaniesModule|null $companies Companies module, if active.
	 */
	public function __construct(
		private readonly QuotesModule $module,
		private readonly ?CompaniesModule $companies
	) {
	}

	/**
	 * Whether the current request may see a quote.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Raw access key from the request, if there was one.
	 * @return bool
	 */
	public function can_view( Quote $quote, string $key = '' ): bool {
		$user_id = get_current_user_id();
		$allowed = false;

		if ( current_user_can( QuotesModule::CAP_MANAGE ) ) {
			$allowed = true;
		} elseif ( $user_id > 0 && (int) $quote->user_id === $user_id ) {
			$allowed = true;
		} elseif ( $this->is_colleague( $quote, $user_id, CompanyPermissions::VIEW_ORDERS ) ) {
			$allowed = true;
		} elseif ( '' !== $key && $this->key_matches( $quote, $key ) ) {
			$allowed = true;
		}

		/**
		 * Filters whether the current request may see a quote.
		 *
		 * @since 0.5.0
		 *
		 * @param bool  $allowed Whether it may.
		 * @param Quote $quote   The quote.
		 * @param int   $user_id Current user id, or 0.
		 */
		return (bool) apply_filters( 'ofbcore_can_view_quote', $allowed, $quote, $user_id );
	}

	/**
	 * Whether the current request may accept or decline a quote.
	 *
	 * Stricter than viewing: a colleague who can look at company orders is not
	 * necessarily someone who may commit the company to spending money, so this
	 * asks for the ordering permission instead.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Raw access key from the request, if there was one.
	 * @return bool
	 */
	public function can_act( Quote $quote, string $key = '' ): bool {
		$user_id = get_current_user_id();
		$allowed = false;

		if ( $user_id > 0 && (int) $quote->user_id === $user_id ) {
			$allowed = true;
		} elseif ( $this->is_colleague( $quote, $user_id, CompanyPermissions::PLACE_ORDER ) ) {
			$allowed = true;
		} elseif ( '' !== $key && $this->key_matches( $quote, $key ) ) {
			$allowed = true;
		}

		/**
		 * Filters whether the current request may accept or decline a quote.
		 *
		 * @since 0.5.0
		 *
		 * @param bool  $allowed Whether it may.
		 * @param Quote $quote   The quote.
		 * @param int   $user_id Current user id, or 0.
		 */
		return (bool) apply_filters( 'ofbcore_can_act_on_quote', $allowed, $quote, $user_id );
	}

	/**
	 * Whether a user is at the quote's company and holds a permission there.
	 *
	 * @param Quote  $quote      The quote.
	 * @param int    $user_id    User id.
	 * @param string $permission Company permission slug.
	 * @return bool
	 */
	private function is_colleague( Quote $quote, int $user_id, string $permission ): bool {
		if ( null === $this->companies || $user_id <= 0 || null === $quote->company_id || $quote->company_id <= 0 ) {
			return false;
		}

		$context = $this->companies->context();

		return $context->user_can_act_for_company( $user_id, (int) $quote->company_id )
			&& $context->user_can( $user_id, $permission, (int) $quote->company_id );
	}

	/**
	 * Whether a raw key matches the one stored against a quote.
	 *
	 * Compared with `hash_equals` so the comparison takes the same time
	 * whatever the key is, and against a stored hash so a database read is not
	 * a set of working links.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Raw key.
	 * @return bool
	 */
	private function key_matches( Quote $quote, string $key ): bool {
		if ( '' === $quote->guest_access_key ) {
			return false;
		}

		return hash_equals( $quote->guest_access_key, WpdbQuoteRepository::hash_key( $key ) );
	}

	/**
	 * The quotes module, for callers holding only this service.
	 *
	 * @return QuotesModule
	 */
	public function module(): QuotesModule {
		return $this->module;
	}
}
