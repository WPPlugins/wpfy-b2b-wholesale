<?php
/**
 * Quotes schema.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Migrations;

use OFB\Core\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the quote and quote-line tables.
 *
 * A quote belongs to a company and a user, or to neither — a guest who gave
 * only an email address. Both are nullable for that reason, and the guest
 * route is a first-class case rather than an afterthought: a great many trade
 * enquiries arrive from someone who will not make an account until they have a
 * price.
 *
 * A line may name a product or describe one in free text. `product_id` is
 * nullable so a request for something not in the catalogue is the same kind of
 * row as a request for something that is.
 */
final class Migration0004Quotes extends AbstractMigration {

	/**
	 * {@inheritDoc}
	 */
	public static function version(): int {
		return 4;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return 'Create ofbcore_quotes and ofbcore_quote_items.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		$this->create_table(
			'quotes',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			company_id bigint(20) unsigned NULL DEFAULT NULL,
			user_id bigint(20) unsigned NULL DEFAULT NULL,
			guest_email varchar(191) NOT NULL DEFAULT '',
			guest_access_key varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'requested',
			order_id bigint(20) unsigned NULL DEFAULT NULL,
			attachments longtext NULL,
			notes longtext NULL,
			admin_notes longtext NULL,
			submitted_at datetime NULL DEFAULT NULL,
			quoted_at datetime NULL DEFAULT NULL,
			expires_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY company_id (company_id),
			KEY user_id (user_id),
			KEY guest_email (guest_email),
			KEY expires_at (expires_at)"
		);

		$this->create_table(
			'quote_items',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			quote_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_id bigint(20) unsigned NULL DEFAULT NULL,
			description text NULL,
			sku_text varchar(191) NOT NULL DEFAULT '',
			qty int(10) unsigned NOT NULL DEFAULT 1,
			quoted_unit_price decimal(19,4) NULL DEFAULT NULL,
			line_total decimal(19,4) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY quote_id (quote_id),
			KEY product_id (product_id)"
		);
	}
}
