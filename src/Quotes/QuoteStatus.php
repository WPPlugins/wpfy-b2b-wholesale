<?php
/**
 * Quote status and its state machine.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

defined( 'ABSPATH' ) || exit;

/**
 * The statuses a quote moves through, and the moves that are allowed.
 *
 * The flow, in one picture:
 *
 *     requested → quoted → accepted → ordered
 *                   ↘ declined
 *                   ↘ expired
 *
 * The seller quotes; the buyer accepts. Declined and expired are terminal.
 *
 * ## Why this is not a settings screen
 *
 * A no-code workflow builder is a large feature in its own right — the
 * WooCommerce order-status customisers are entire products — and it is not
 * worth building when the person changing it is always going to be a
 * developer, at the start of a new project. So the status list is a filtered
 * array and the transition map lives here behind one more filter. A project
 * with a different quote flow swaps both from its own theme or a small
 * companion plugin, and OFB Core is never touched.
 *
 * Every move goes through {@see can_transition()}. Nothing writes the status
 * column directly, which is what stops a quote reaching `ordered` without ever
 * having been accepted.
 */
final class QuoteStatus {

	public const REQUESTED = 'requested';
	public const QUOTED    = 'quoted';
	public const ACCEPTED  = 'accepted';
	public const DECLINED  = 'declined';
	public const EXPIRED   = 'expired';
	public const ORDERED   = 'ordered';

	/**
	 * Every status, with its label.
	 *
	 * @return array<string, string> Status slug => translated label.
	 */
	public static function all(): array {
		/**
		 * Filters the quote status list.
		 *
		 * Developer-level. A status added here also needs somewhere to go in
		 * {@see transitions()}, or nothing will ever be able to leave it.
		 *
		 * @since 0.5.0
		 *
		 * @param array<string, string> $statuses Status slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_quote_statuses',
			array(
				self::REQUESTED => __( 'Awaiting a price', 'wpfy-b2b-wholesale' ),
				self::QUOTED    => __( 'Quoted', 'wpfy-b2b-wholesale' ),
				self::ACCEPTED  => __( 'Accepted', 'wpfy-b2b-wholesale' ),
				self::DECLINED  => __( 'Declined', 'wpfy-b2b-wholesale' ),
				self::EXPIRED   => __( 'Expired', 'wpfy-b2b-wholesale' ),
				self::ORDERED   => __( 'Ordered', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * Status slugs only, without translating anything.
	 *
	 * Used on paths that run while hooks are being wired, where asking for a
	 * translation would be too early.
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		return array( self::REQUESTED, self::QUOTED, self::ACCEPTED, self::DECLINED, self::EXPIRED, self::ORDERED );
	}

	/**
	 * Where each status may go next.
	 *
	 * @return array<string, string[]>
	 */
	public static function transitions(): array {
		/**
		 * Filters the allowed quote status transitions.
		 *
		 * The whole state machine in one array. A project with a different flow
		 * replaces it here.
		 *
		 * @since 0.5.0
		 *
		 * @param array<string, string[]> $transitions Status slug => statuses it may move to.
		 */
		return (array) apply_filters(
			'ofbcore_quote_transitions',
			array(
				self::REQUESTED => array( self::QUOTED, self::DECLINED, self::EXPIRED ),
				self::QUOTED    => array( self::ACCEPTED, self::DECLINED, self::EXPIRED ),
				self::ACCEPTED  => array( self::ORDERED ),
				self::DECLINED  => array(),
				self::EXPIRED   => array(),
				self::ORDERED   => array(),
			)
		);
	}

	/**
	 * Whether a move is allowed.
	 *
	 * @param string $from Current status.
	 * @param string $to   Proposed status.
	 * @return bool
	 */
	public static function can_transition( string $from, string $to ): bool {
		if ( $from === $to ) {
			return false;
		}

		$allowed = in_array( $to, self::transitions()[ $from ] ?? array(), true );

		/**
		 * Filters a single transition decision.
		 *
		 * @since 0.5.0
		 *
		 * @param bool   $allowed Whether the move is allowed.
		 * @param string $from    Current status.
		 * @param string $to      Proposed status.
		 */
		return (bool) apply_filters( 'ofbcore_quote_can_transition', $allowed, $from, $to );
	}

	/**
	 * Whether a status is one a quote can never leave.
	 *
	 * @param string $status Status slug.
	 * @return bool
	 */
	public static function is_terminal( string $status ): bool {
		return array() === ( self::transitions()[ $status ] ?? array() );
	}

	/**
	 * Whether a status exists.
	 *
	 * @param string $status Status slug.
	 * @return bool
	 */
	public static function exists( string $status ): bool {
		return in_array( $status, self::slugs(), true ) || array_key_exists( $status, self::all() );
	}

	/**
	 * Translated label for a status, falling back to the raw slug.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	public static function label( string $status ): string {
		return self::all()[ $status ] ?? $status;
	}

	/**
	 * The statuses a customer is still waiting on.
	 *
	 * @return string[]
	 */
	public static function open(): array {
		return array( self::REQUESTED, self::QUOTED );
	}
}
