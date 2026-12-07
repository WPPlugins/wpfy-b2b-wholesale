<?php
/**
 * Price rules schema.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Migrations;

use OFB\Core\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the single price rules table.
 *
 * One table, one resolver, four scopes. The alternative — a customer-price
 * system, a company-price system, a tier system and a volume system — is four
 * admin screens, four caches and four places for the same bug.
 *
 * Two axes, deliberately orthogonal:
 *
 *   - **What** a rule prices: one product, one category, or everything.
 *     `product_id` and `category_id` are both null for "everything".
 *   - **Who** it prices for: `scope_type` and `scope_id`.
 *
 * `scope_id` is a varchar because it holds three different kinds of thing
 * depending on the scope — a user id, a company id, or a price-tier slug.
 */
final class Migration0003PriceRules extends AbstractMigration {

	/**
	 * {@inheritDoc}
	 */
	public static function version(): int {
		return 3;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return 'Create ofbcore_price_rules.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		$this->create_table(
			'price_rules',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NULL DEFAULT NULL,
			category_id bigint(20) unsigned NULL DEFAULT NULL,
			scope_type varchar(20) NOT NULL DEFAULT 'everyone',
			scope_id varchar(100) NOT NULL DEFAULT '',
			min_qty int(10) unsigned NOT NULL DEFAULT 1,
			price decimal(19,4) NOT NULL DEFAULT 0.0000,
			price_type varchar(20) NOT NULL DEFAULT 'fixed',
			currency varchar(3) NOT NULL DEFAULT '',
			priority int(11) NOT NULL DEFAULT 10,
			starts_at datetime NULL DEFAULT NULL,
			ends_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY product_id (product_id),
			KEY category_id (category_id),
			KEY scope (scope_type,scope_id),
			KEY window_start (starts_at),
			KEY window_end (ends_at)"
		);
	}
}
