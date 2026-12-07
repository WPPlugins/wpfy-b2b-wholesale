<?php
/**
 * Who may have which document.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Catalog;

use OFB\Core\Companies\Company;

defined( 'ABSPATH' ) || exit;

/**
 * The one place the question "may this visitor have this file?" is answered.
 *
 * Asked twice for every document and answered identically both times: once when
 * the product page decides whether to render a link or a lock, and again when
 * the download route runs. The second is the one that matters — a link that is
 * merely absent from the page is not a gate, because the URL is guessable by
 * anyone who has seen it once — and the first exists only so the customer is
 * told rather than refused.
 *
 * ## Failing closed
 *
 * Every path that is not an explicit yes is a no. An unrecognised gate, a
 * missing tier, a company that has been suspended since the file was linked —
 * all refuse. Getting this backwards would leak exactly the documents a shop
 * cared enough about to gate.
 */
final class AccessGate {

	/**
	 * Constructor.
	 *
	 * @param CatalogModule $module Catalog module.
	 */
	public function __construct( private readonly CatalogModule $module ) {
	}

	/**
	 * Whether the current visitor can see a product's documents at all.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public function can_view_product( int $product_id ): bool {
		return 'product' === get_post_type( $product_id )
			&& ( current_user_can( 'edit_post', $product_id )
				|| ( is_post_publicly_viewable( $product_id ) && ! post_password_required( $product_id ) ) );
	}

	/**
	 * Whether a visitor may have a document.
	 *
	 * @param Document $document The document.
	 * @param int      $user_id  User id. Defaults to the current user.
	 * @return bool
	 */
	public function allows( Document $document, int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		$allowed = $this->decide( $document, $user_id );

		/**
		 * Filters whether a visitor may have a catalogue document.
		 *
		 * @since 0.9.0
		 *
		 * @param bool     $allowed  Whether they may.
		 * @param Document $document The document.
		 * @param int      $user_id  User id, or 0 for a guest.
		 */
		return (bool) apply_filters( 'ofbcore_can_access_document', $allowed, $document, $user_id );
	}

	/**
	 * Work the answer out.
	 *
	 * @param Document $document The document.
	 * @param int      $user_id  User id.
	 * @return bool
	 */
	private function decide( Document $document, int $user_id ): bool {
		if ( Document::OPEN === $document->gate ) {
			return true;
		}

		// Staff who administer the catalogue see everything in it, or they
		// could not check what they had just uploaded.
		if ( $user_id > 0 && user_can( $user_id, 'edit_products' ) ) {
			return true;
		}

		if ( $user_id <= 0 ) {
			return false;
		}

		return match ( $document->gate ) {
			Document::LOGGED_IN => true,
			Document::APPROVED  => $this->is_approved( $user_id ),
			Document::TIER      => $this->is_approved( $user_id ) && $this->on_a_named_tier( $document, $user_id ),
			// Anything else is a gate this version does not understand, and the
			// safe reading of "I do not know" is no.
			default             => false,
		};
	}

	/**
	 * Whether a user is a customer in good standing.
	 *
	 * Reuses Phase 2's ordering gate rather than asking the question a second
	 * way, so a suspended company loses its documents at the same moment it
	 * loses its ability to order.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private function is_approved( int $user_id ): bool {
		$accounts = $this->module->accounts();

		if ( null !== $accounts ) {
			return ! $accounts->gate()->is_blocked();
		}

		// Without that module, a company's own standing is the next best
		// answer, and a customer with no company at all is simply signed in.
		$company = $this->module->companies()?->context()->acting_company_for( $user_id );

		return ! $company instanceof Company || $company->is_active();
	}

	/**
	 * Whether a user's company is on one of a document's named tiers.
	 *
	 * @param Document $document The document.
	 * @param int      $user_id  User id.
	 * @return bool
	 */
	private function on_a_named_tier( Document $document, int $user_id ): bool {
		if ( array() === $document->tiers ) {
			// Gated to a tier, with no tier named. Nobody qualifies, which is
			// the honest reading — and the admin screen says so rather than
			// letting it look like a working rule.
			return false;
		}

		return in_array( $this->tier_for( $user_id ), $document->tiers, true );
	}

	/**
	 * The price tier a user buys on, if any.
	 *
	 * @param int $user_id User id.
	 * @return string Empty when they are on none.
	 */
	public function tier_for( int $user_id ): string {
		$company = $this->module->companies()?->context()->acting_company_for( $user_id );

		if ( ! $company instanceof Company || ! $company->is_active() ) {
			return '';
		}

		/**
		 * Filters the price tier a user counts as being on for document access.
		 *
		 * Tiers come from the company by default. A project that assigns them
		 * per person rather than per company answers here.
		 *
		 * @since 0.9.0
		 *
		 * @param string       $tier    Tier slug, or an empty string.
		 * @param int          $user_id User id.
		 * @param Company|null $company Their company.
		 */
		return (string) apply_filters( 'ofbcore_document_tier_for_user', $company->default_price_tier_id, $user_id, $company );
	}

	/**
	 * Why a visitor cannot have a document, for showing them.
	 *
	 * Deliberately not an accusation. Somebody looking at a locked datasheet is
	 * a prospect reading about a product, and the message is the shop's best
	 * chance to turn them into an account rather than a bounce.
	 *
	 * @param Document $document The document.
	 * @param int      $user_id  User id. Defaults to the current user.
	 * @return string
	 */
	public function reason( Document $document, int $user_id = 0 ): string {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		if ( $user_id <= 0 ) {
			$message = __( 'Sign in to your trade account to download this.', 'wpfy-b2b-wholesale' );
		} elseif ( Document::TIER === $document->gate ) {
			$message = __( 'This document is available to certain accounts only. Get in touch if you need it.', 'wpfy-b2b-wholesale' );
		} else {
			$message = __( 'This document is available once your trade account is approved.', 'wpfy-b2b-wholesale' );
		}

		/**
		 * Filters the message shown against a locked document.
		 *
		 * @since 0.9.0
		 *
		 * @param string   $message  The message.
		 * @param Document $document The document.
		 * @param int      $user_id  User id, or 0 for a guest.
		 */
		return (string) apply_filters( 'ofbcore_document_locked_message', $message, $document, $user_id );
	}
}
