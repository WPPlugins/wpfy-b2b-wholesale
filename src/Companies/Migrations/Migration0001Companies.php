<?php
/**
 * Companies schema.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Migrations;

use OFB\Core\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the company and company-membership tables.
 *
 * Custom tables rather than a post type: companies are relational records that
 * are joined against on nearly every price resolution and permission check, and
 * a post type would put that behind three meta queries per lookup. The
 * repository interface is what keeps that decision reversible.
 */
final class Migration0001Companies extends AbstractMigration {

	/**
	 * {@inheritDoc}
	 */
	public static function version(): int {
		return 1;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return 'Create ofbcore_companies and ofbcore_company_users.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): void {
		$this->create_table(
			'companies',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'active',
			tax_id varchar(100) NOT NULL DEFAULT '',
			billing_address longtext NULL,
			shipping_addresses longtext NULL,
			credit_limit decimal(19,4) NOT NULL DEFAULT 0.0000,
			credit_used decimal(19,4) NOT NULL DEFAULT 0.0000,
			default_price_tier_id varchar(100) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY name (name)"
		);

		// `user_id` is 0 while an invitation is outstanding, so the pairing of
		// company and user cannot be a UNIQUE key — several open invitations to
		// one company would collide on (company_id, 0). Uniqueness of a real
		// membership is enforced in the repository instead.
		$this->create_table(
			'company_users',
			"id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			company_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			role varchar(50) NOT NULL DEFAULT 'buyer',
			spending_limit decimal(19,4) NULL DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			invite_email varchar(191) NOT NULL DEFAULT '',
			invite_key varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY company_user (company_id,user_id),
			KEY user_id (user_id),
			KEY company_status (company_id,status),
			KEY invite_email (invite_email)"
		);
	}
}
