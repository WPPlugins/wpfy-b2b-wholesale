<?php
/**
 * Internal notes on a company.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts\Migrations;

use OFB\Core\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

/**
 * Adds `admin_notes` to the companies table.
 *
 * A rejected registration has to carry the reason with it: the customer is
 * told it in an email, and the next person to look at the account needs to see
 * why it was turned down rather than guess. The column is general-purpose
 * beyond that — shop-side notes about an account that the customer never sees.
 */
final class Migration0002CompanyAdminNotes extends AbstractMigration {

	/**
	 * {@inheritDoc}
	 */
	public static function version(): int {
		return 2;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return 'Add admin_notes to ofbcore_companies.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		$this->add_column( 'companies', 'admin_notes', 'longtext NULL' );
	}
}
