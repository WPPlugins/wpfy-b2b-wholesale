<?php
/**
 * One movement on a credit account.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

defined( 'ABSPATH' ) || exit;

/**
 * A single line of the credit ledger.
 *
 * Signed, so the ledger sums straight to `credit_used`: a charge is positive
 * because it consumes credit, and a payment or a release is negative because it
 * gives credit back. Sorting the special cases out at write time means every
 * read is one `SUM()` rather than a branch per kind of entry.
 */
final class CreditEntry {

	/**
	 * An order consumed credit.
	 */
	public const CHARGE = 'charge';

	/**
	 * The customer paid, and credit came back.
	 */
	public const PAYMENT = 'payment';

	/**
	 * An order was cancelled or refunded, and its charge was undone.
	 */
	public const RELEASE = 'release';

	/**
	 * The shop corrected the balance by hand.
	 */
	public const ADJUSTMENT = 'adjustment';

	/**
	 * Row id.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * The company whose account moved.
	 *
	 * @var int
	 */
	public int $company_id = 0;

	/**
	 * The order behind it, if there was one.
	 *
	 * @var int|null
	 */
	public ?int $order_id = null;

	/**
	 * What kind of movement this is.
	 *
	 * @var string
	 */
	public string $type = self::CHARGE;

	/**
	 * Signed amount. Positive consumes credit, negative returns it.
	 *
	 * @var float
	 */
	public float $amount = 0.0;

	/**
	 * Currency the movement was in.
	 *
	 * @var string
	 */
	public string $currency = '';

	/**
	 * How the customer paid, for a payment.
	 *
	 * @var string
	 */
	public string $method = '';

	/**
	 * The customer's reference — a cheque number, a transfer reference.
	 *
	 * @var string
	 */
	public string $reference = '';

	/**
	 * Anything the person recording it wanted to say.
	 *
	 * @var string
	 */
	public string $notes = '';

	/**
	 * Who recorded it. Null when the system did.
	 *
	 * @var int|null
	 */
	public ?int $recorded_by = null;

	/**
	 * When, as a MySQL datetime in UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$entry = new self();

		$entry->id          = (int) ( $row['id'] ?? 0 );
		$entry->company_id  = (int) ( $row['company_id'] ?? 0 );
		$entry->order_id    = isset( $row['order_id'] ) ? (int) $row['order_id'] : null;
		$entry->type        = (string) ( $row['type'] ?? self::CHARGE );
		$entry->amount      = (float) ( $row['amount'] ?? 0 );
		$entry->currency    = (string) ( $row['currency'] ?? '' );
		$entry->method      = (string) ( $row['method'] ?? '' );
		$entry->reference   = (string) ( $row['reference'] ?? '' );
		$entry->notes       = (string) ( $row['notes'] ?? '' );
		$entry->recorded_by = isset( $row['recorded_by'] ) ? (int) $row['recorded_by'] : null;
		$entry->created_at  = (string) ( $row['created_at'] ?? '' );

		return $entry;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'company_id'  => $this->company_id,
			'order_id'    => $this->order_id,
			'type'        => $this->type,
			'amount'      => $this->amount,
			'currency'    => $this->currency,
			'method'      => $this->method,
			'reference'   => $this->reference,
			'notes'       => $this->notes,
			'recorded_by' => $this->recorded_by,
			'created_at'  => $this->created_at,
		);
	}

	/**
	 * The kinds of movement, labelled.
	 *
	 * @return array<string, string>
	 */
	public static function types(): array {
		/**
		 * Filters the kinds of credit movement.
		 *
		 * @since 0.7.0
		 *
		 * @param array<string, string> $types Type slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_credit_entry_types',
			array(
				self::CHARGE     => __( 'Order placed', 'wpfy-b2b-wholesale' ),
				self::PAYMENT    => __( 'Payment received', 'wpfy-b2b-wholesale' ),
				self::RELEASE    => __( 'Order cancelled', 'wpfy-b2b-wholesale' ),
				self::ADJUSTMENT => __( 'Adjustment', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * This entry's kind, in words.
	 *
	 * @return string
	 */
	public function type_label(): string {
		return self::types()[ $this->type ] ?? $this->type;
	}

	/**
	 * Whether this entry gives credit back rather than consuming it.
	 *
	 * @return bool
	 */
	public function is_credit(): bool {
		return $this->amount < 0;
	}
}
