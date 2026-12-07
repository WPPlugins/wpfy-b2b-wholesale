<?php
/**
 * Company entity.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

defined( 'ABSPATH' ) || exit;

/**
 * One company record.
 *
 * A plain entity: it holds state and knows how to convert itself to and from a
 * database row. It does not query, and it does not decide who is allowed to do
 * what — that is the permission matrix's job.
 */
final class Company {

	public const STATUS_ACTIVE    = 'active';
	public const STATUS_PENDING   = 'pending';
	public const STATUS_SUSPENDED = 'suspended';
	public const STATUS_REJECTED  = 'rejected';

	/**
	 * Primary key. Zero for a company that has not been stored yet.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Company name.
	 *
	 * @var string
	 */
	public string $name = '';

	/**
	 * One of the STATUS_* constants.
	 *
	 * @var string
	 */
	public string $status = self::STATUS_ACTIVE;

	/**
	 * Tax or VAT registration number.
	 *
	 * @var string
	 */
	public string $tax_id = '';

	/**
	 * Billing address.
	 *
	 * @var Address
	 */
	public Address $billing_address;

	/**
	 * Shipping addresses. A company may deliver to several sites.
	 *
	 * @var Address[]
	 */
	public array $shipping_addresses = array();

	/**
	 * Credit ceiling for net-terms ordering. Zero means no credit account.
	 *
	 * @var float
	 */
	public float $credit_limit = 0.0;

	/**
	 * Credit currently consumed by unpaid orders.
	 *
	 * @var float
	 */
	public float $credit_used = 0.0;

	/**
	 * Identifier of the price tier this company defaults to.
	 *
	 * Holds a tier identifier rather than a foreign key, because Phase 3 scopes
	 * a price rule by role slug. Empty means "no tier; fall through to the
	 * next rule in the resolution order".
	 *
	 * @var string
	 */
	public string $default_price_tier_id = '';

	/**
	 * Whether this company's orders must carry a purchase order reference.
	 *
	 * A property of the customer rather than the shop: some buyers' finance
	 * departments will not pay an invoice without a PO number, and plenty of
	 * others have no PO system at all.
	 *
	 * @var bool
	 */
	public bool $po_required = false;

	/**
	 * Days this company has to pay an invoice. Zero means the store default.
	 *
	 * @var int
	 */
	public int $payment_terms_days = 0;

	/**
	 * Internal notes, never shown to the customer.
	 *
	 * Carries the reason a registration was rejected, among anything else a
	 * shop manager wants to record against the account.
	 *
	 * @var string
	 */
	public string $admin_notes = '';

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
	 * Constructor.
	 */
	public function __construct() {
		$this->billing_address = new Address();
	}

	/**
	 * Build an entity from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by the repository.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$company = new self();

		$company->id                    = (int) ( $row['id'] ?? 0 );
		$company->name                  = (string) ( $row['name'] ?? '' );
		$company->status                = (string) ( $row['status'] ?? self::STATUS_ACTIVE );
		$company->tax_id                = (string) ( $row['tax_id'] ?? '' );
		$company->credit_limit          = (float) ( $row['credit_limit'] ?? 0 );
		$company->credit_used           = (float) ( $row['credit_used'] ?? 0 );
		$company->default_price_tier_id = (string) ( $row['default_price_tier_id'] ?? '' );
		$company->po_required           = (bool) ( $row['po_required'] ?? false );
		$company->payment_terms_days    = (int) ( $row['payment_terms_days'] ?? 0 );
		$company->admin_notes           = (string) ( $row['admin_notes'] ?? '' );
		$company->created_at            = (string) ( $row['created_at'] ?? '' );
		$company->updated_at            = (string) ( $row['updated_at'] ?? '' );

		$company->billing_address    = Address::from( json_decode( (string) ( $row['billing_address'] ?? '' ), true ) );
		$company->shipping_addresses = Address::list_from( json_decode( (string) ( $row['shipping_addresses'] ?? '' ), true ) );

		return $company;
	}

	/**
	 * Convert to a database row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'name'                  => $this->name,
			'status'                => $this->status,
			'tax_id'                => $this->tax_id,
			'billing_address'       => (string) wp_json_encode( $this->billing_address->to_array() ),
			'shipping_addresses'    => (string) wp_json_encode( array_map( static fn( Address $a ): array => $a->to_array(), $this->shipping_addresses ) ),
			'credit_limit'          => $this->credit_limit,
			'credit_used'           => $this->credit_used,
			'default_price_tier_id' => $this->default_price_tier_id,
			'po_required'           => $this->po_required ? 1 : 0,
			'payment_terms_days'    => $this->payment_terms_days,
			'admin_notes'           => $this->admin_notes,
			'created_at'            => $this->created_at,
			'updated_at'            => $this->updated_at,
		);
	}

	/**
	 * Whether the company may transact.
	 *
	 * A pending company has registered but not been approved; a suspended one
	 * has been stopped. Neither may order, and both keep every record intact.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		/**
		 * Filters whether a company is considered active.
		 *
		 * @since 0.2.0
		 *
		 * @param bool    $active  Whether the company may transact.
		 * @param Company $company The company.
		 */
		return (bool) apply_filters( 'ofbcore_company_is_active', self::STATUS_ACTIVE === $this->status, $this );
	}

	/**
	 * Credit still available on the account.
	 *
	 * @return float
	 */
	public function available_credit(): float {
		/**
		 * Filters a company's remaining credit.
		 *
		 * @since 0.2.0
		 *
		 * @param float   $available Remaining credit.
		 * @param Company $company   The company.
		 */
		return (float) apply_filters( 'ofbcore_company_available_credit', max( 0.0, $this->credit_limit - $this->credit_used ), $this );
	}

	/**
	 * Whether the company has a credit account at all.
	 *
	 * @return bool
	 */
	public function has_credit_account(): bool {
		return $this->credit_limit > 0;
	}

	/**
	 * The statuses a company may hold.
	 *
	 * Developer-level, not admin-UI: adding a status without teaching the rest
	 * of the plugin what it means would silently strand every company given it.
	 *
	 * @return array<string, string> Status slug => translated label.
	 */
	public static function statuses(): array {
		/**
		 * Filters the company status list.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $statuses Status slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_company_statuses',
			array(
				self::STATUS_ACTIVE    => __( 'Active', 'wpfy-b2b-wholesale' ),
				self::STATUS_PENDING   => __( 'Pending approval', 'wpfy-b2b-wholesale' ),
				self::STATUS_SUSPENDED => __( 'Suspended', 'wpfy-b2b-wholesale' ),
				self::STATUS_REJECTED  => __( 'Rejected', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * Translated label for this company's status.
	 *
	 * @return string
	 */
	public function status_label(): string {
		return self::statuses()[ $this->status ] ?? $this->status;
	}
}
