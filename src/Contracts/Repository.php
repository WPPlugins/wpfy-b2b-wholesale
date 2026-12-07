<?php
/**
 * Repository marker contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Marker for the storage layer.
 *
 * Business logic never runs a `$wpdb` query or a `WP_Query` directly. Every
 * entity is reached through one repository interface (`CompanyRepository`,
 * `QuoteRepository`, `PriceRepository`), and only the concrete implementation
 * of that interface knows how the entity is stored. This is what allows
 * storage to change later — custom table versus post type — without touching
 * a single line of logic.
 *
 * Every repository implementation is responsible for preparing its own SQL and
 * for exposing its query arguments through a filter before running, so that a
 * client project can constrain or extend a list query without a fork.
 */
interface Repository {
}
