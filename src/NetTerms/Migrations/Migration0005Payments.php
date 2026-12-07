<?php
/**
 * Net terms schema.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Migrations;

use OFB\Core\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the payments ledger, and the two company columns net terms needs.
 *
 * ## Why a ledger and not just a number
 *
 * `credit_used` on the company is a running balance, and a running balance with
 * no history behind it is unauditable. When a customer rings up asking why they
 * are 400 short of their limit, "the number says so" is not an answer. Every
 * movement — an order consuming credit, a payment releasing it, a cancellation
 * putting it back — is a row here, and the balance is the sum of them.
 *
 * Amounts are signed: a charge is positive, a payment or a release is negative,
 * so the ledger sums straight to `credit_used` and reconciling is one query
 * rather than a special case per kind of entry.
 *
 * `order_id` is nullable because not every movement has an order behind it. A
 * customer who pays 5,000 off their account generally is not paying an invoice,
 * they are paying down a balance, and forcing that into an order would be a
 * lie about what happened.
 */
final class Migration0005Payments extends AbstractMigration {

	/**
	 * {@inheritDoc}
	 */
	public static function version(): int {
		return 5;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return 'Create ofbcore_credit_entries; add po_required and payment_terms_days to ofbcore_companies.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		$this->create_table(
			'credit_entries',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			company_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NULL DEFAULT NULL,
			type varchar(20) NOT NULL DEFAULT 'charge',
			amount decimal(19,4) NOT NULL DEFAULT 0.0000,
			currency varchar(10) NOT NULL DEFAULT '',
			method varchar(50) NOT NULL DEFAULT '',
			reference varchar(191) NOT NULL DEFAULT '',
			notes text NULL,
			recorded_by bigint(20) unsigned NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY company_id (company_id),
			KEY order_id (order_id),
			KEY type (type),
			KEY created_at (created_at)"
		);

		// Whether a purchase order reference is compulsory is a property of the
		// customer, not of the shop: some buyers' finance departments will not
		// pay an invoice without one, and plenty of others have no PO system at
		// all. A store-wide setting would be wrong for one of them.
		$this->add_column( 'companies', 'po_required', 'tinyint(1) NOT NULL DEFAULT 0' );

		// Zero means "fall back to the store default", so an existing company
		// keeps working without anyone editing it.
		$this->add_column( 'companies', 'payment_terms_days', 'int(10) unsigned NOT NULL DEFAULT 0' );
	}
}
