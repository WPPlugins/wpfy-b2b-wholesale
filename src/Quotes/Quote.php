<?php
/**
 * Quote entity.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One request for a price, and the price that came back.
 *
 * Belongs to a company and a user, or to neither. A guest quote carries only an
 * email address and the hash of a signed key; the key itself lives in the email
 * and nowhere else, so a database read cannot be turned into access to somebody
 * else's prices.
 */
final class Quote {

	/**
	 * Primary key. Zero for a quote that has not been stored yet.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Company this quote is for, if the requester belongs to one.
	 *
	 * @var int|null
	 */
	public ?int $company_id = null;

	/**
	 * Account that raised it, if there was one.
	 *
	 * @var int|null
	 */
	public ?int $user_id = null;

	/**
	 * Email a guest gave.
	 *
	 * @var string
	 */
	public string $guest_email = '';

	/**
	 * Hash of the signed key that opens this quote without signing in. The key
	 * itself is emailed and never stored.
	 *
	 * @var string
	 */
	public string $guest_access_key = '';

	/**
	 * One of {@see QuoteStatus}.
	 *
	 * @var string
	 */
	public string $status = QuoteStatus::REQUESTED;

	/**
	 * The WooCommerce order this quote became, once accepted.
	 *
	 * @var int|null
	 */
	public ?int $order_id = null;

	/**
	 * Uploaded files, as stored records.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $attachments = array();

	/**
	 * What the customer told us.
	 *
	 * @var string
	 */
	public string $notes = '';

	/**
	 * Notes the customer never sees.
	 *
	 * @var string
	 */
	public string $admin_notes = '';

	/**
	 * When the customer sent it, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $submitted_at = '';

	/**
	 * When the seller priced it.
	 *
	 * @var string
	 */
	public string $quoted_at = '';

	/**
	 * When the quoted price stops being good for.
	 *
	 * @var string
	 */
	public string $expires_at = '';

	/**
	 * Creation timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Last modification timestamp, MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $updated_at = '';

	/**
	 * The lines, once loaded.
	 *
	 * @var QuoteItem[]
	 */
	public array $items = array();

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by the repository.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$quote = new self();

		$quote->id               = (int) ( $row['id'] ?? 0 );
		$quote->company_id       = isset( $row['company_id'] ) ? (int) $row['company_id'] : null;
		$quote->user_id          = isset( $row['user_id'] ) ? (int) $row['user_id'] : null;
		$quote->guest_email      = (string) ( $row['guest_email'] ?? '' );
		$quote->guest_access_key = (string) ( $row['guest_access_key'] ?? '' );
		$quote->status           = (string) ( $row['status'] ?? QuoteStatus::REQUESTED );
		$quote->order_id         = isset( $row['order_id'] ) ? (int) $row['order_id'] : null;
		$quote->notes            = (string) ( $row['notes'] ?? '' );
		$quote->admin_notes      = (string) ( $row['admin_notes'] ?? '' );
		$quote->submitted_at     = (string) ( $row['submitted_at'] ?? '' );
		$quote->quoted_at        = (string) ( $row['quoted_at'] ?? '' );
		$quote->expires_at       = (string) ( $row['expires_at'] ?? '' );
		$quote->created_at       = (string) ( $row['created_at'] ?? '' );
		$quote->updated_at       = (string) ( $row['updated_at'] ?? '' );

		$attachments = json_decode( (string) ( $row['attachments'] ?? '' ), true );

		$quote->attachments = is_array( $attachments ) ? $attachments : array();

		return $quote;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'company_id'       => $this->company_id,
			'user_id'          => $this->user_id,
			'guest_email'      => $this->guest_email,
			'guest_access_key' => $this->guest_access_key,
			'status'           => $this->status,
			'order_id'         => $this->order_id,
			'attachments'      => (string) wp_json_encode( array_values( $this->attachments ) ),
			'notes'            => $this->notes,
			'admin_notes'      => $this->admin_notes,
			'submitted_at'     => '' === $this->submitted_at ? null : $this->submitted_at,
			'quoted_at'        => '' === $this->quoted_at ? null : $this->quoted_at,
			'expires_at'       => '' === $this->expires_at ? null : $this->expires_at,
			'created_at'       => $this->created_at,
			'updated_at'       => $this->updated_at,
		);
	}

	/**
	 * A human reference for this quote.
	 *
	 * @return string
	 */
	public function reference(): string {
		/**
		 * Filters the reference shown for a quote.
		 *
		 * @since 0.5.0
		 *
		 * @param string $reference The reference.
		 * @param Quote  $quote     The quote.
		 */
		return (string) apply_filters( 'ofbcore_quote_reference', sprintf( 'Q-%05d', $this->id ), $this );
	}

	/**
	 * Translated label for this quote's status.
	 *
	 * @return string
	 */
	public function status_label(): string {
		return QuoteStatus::label( $this->status );
	}

	/**
	 * Whether this quote belongs to a guest rather than an account.
	 *
	 * @return bool
	 */
	public function is_guest(): bool {
		return null === $this->user_id || $this->user_id <= 0;
	}

	/**
	 * Whether every line has been priced.
	 *
	 * @return bool
	 */
	public function is_fully_priced(): bool {
		if ( array() === $this->items ) {
			return false;
		}

		foreach ( $this->items as $item ) {
			if ( ! $item->is_priced() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The quoted total.
	 *
	 * @return float
	 */
	public function total(): float {
		$total = 0.0;

		foreach ( $this->items as $item ) {
			$total += (float) ( $item->line_total ?? 0 );
		}

		/**
		 * Filters a quote's total.
		 *
		 * @since 0.5.0
		 *
		 * @param float $total The total.
		 * @param Quote $quote The quote.
		 */
		return (float) apply_filters( 'ofbcore_quote_total', $total, $this );
	}

	/**
	 * Whether the quoted price has passed its expiry.
	 *
	 * Answered from the date rather than the status, so a quote whose cron has
	 * not run yet is still treated as expired rather than accepted.
	 *
	 * @return bool
	 */
	public function has_expired(): bool {
		if ( '' === $this->expires_at ) {
			return false;
		}

		$expires = strtotime( $this->expires_at . ' UTC' );

		return false !== $expires && time() > $expires;
	}

	/**
	 * Whether the customer can still act on this quote.
	 *
	 * @return bool
	 */
	public function is_actionable(): bool {
		return QuoteStatus::QUOTED === $this->status && ! $this->has_expired();
	}

	/**
	 * The email to reach the requester at.
	 *
	 * @return string
	 */
	public function email(): string {
		$user = $this->user();

		return $user instanceof WP_User ? $user->user_email : $this->guest_email;
	}

	/**
	 * The account that raised this quote, if any.
	 *
	 * @return WP_User|null
	 */
	public function user(): ?WP_User {
		if ( $this->is_guest() ) {
			return null;
		}

		$user = get_user_by( 'id', (int) $this->user_id );

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * A name for whoever raised it.
	 *
	 * @return string
	 */
	public function requester_name(): string {
		$user = $this->user();

		if ( $user instanceof WP_User ) {
			return '' !== $user->display_name ? $user->display_name : $user->user_login;
		}

		return '' !== $this->guest_email ? $this->guest_email : __( 'Guest', 'wpfy-b2b-wholesale' );
	}
}
