<?php
/**
 * Price rule CSV import.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Csv;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Pricing\PriceRule;
use OFB\Core\Pricing\PricingModule;
use OFB\Core\Support\Sku;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a spreadsheet of negotiated prices into rules.
 *
 * Written around what a client actually sends: a sheet with SKUs, company
 * names and email addresses in it, not internal database ids. Every identifier
 * column accepts the human form first and the id as a fallback, because
 * nobody's purchasing department knows what `company_id = 7` means.
 *
 * Every row is validated before anything is written, and the result names each
 * rejected row and why. A partial import that silently dropped a third of the
 * prices would be worse than no import at all.
 */
final class RuleImporter {

	/**
	 * Columns of the import file, in the order the template writes them.
	 *
	 * @var string[]
	 */
	public const COLUMNS = array(
		'product',
		'category',
		'scope_type',
		'scope',
		'min_qty',
		'price',
		'price_type',
		'currency',
		'priority',
		'starts_at',
		'ends_at',
	);

	/**
	 * Rows accepted so far.
	 *
	 * @var int
	 */
	private int $imported = 0;

	/**
	 * Rejections, as line number => reason.
	 *
	 * @var array<int, string>
	 */
	private array $rejected = array();

	/**
	 * Constructor.
	 *
	 * @param PricingModule $module Pricing module.
	 */
	public function __construct( private readonly PricingModule $module ) {
	}

	/**
	 * Import a CSV file.
	 *
	 * @param string $path      Absolute path to the uploaded file.
	 * @param bool   $dry_run   Validate without writing anything.
	 * @return array{imported: int, rejected: array<int, string>, total: int}
	 */
	public function import( string $path, bool $dry_run = false ): array {
		$this->imported = 0;
		$this->rejected = array();

		$total = 0;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a possibly large upload; WP_Filesystem reads whole files into memory.
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return array(
				'imported' => 0,
				'rejected' => array( 0 => __( 'The file could not be opened.', 'wpfy-b2b-wholesale' ) ),
				'total'    => 0,
			);
		}

		$header = fgetcsv( $handle, 0, ',', '"', '\\' );
		$map    = $this->map_header( is_array( $header ) ? $header : array() );

		if ( array() === $map ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Matching the fopen above.
			fclose( $handle );

			return array(
				'imported' => 0,
				'rejected' => array( 1 => __( 'The header row does not name any columns this importer understands. Download the template and start from that.', 'wpfy-b2b-wholesale' ) ),
				'total'    => 0,
			);
		}

		$line = 1;

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading the next row is the loop's condition; that is the idiom for streaming a file.
		while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) {
			++$line;

			if ( array() === array_filter( array_map( 'trim', array_map( 'strval', $row ) ) ) ) {
				continue;
			}

			++$total;

			$this->handle_row( $this->associate( $row, $map ), $line, $dry_run );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Matching the fopen above.
		fclose( $handle );

		if ( ! $dry_run && $this->imported > 0 ) {
			$this->module->flush_prices();
		}

		return array(
			'imported' => $this->imported,
			'rejected' => $this->rejected,
			'total'    => $total,
		);
	}

	/**
	 * Validate one row and, unless this is a dry run, store it.
	 *
	 * @param array<string, string> $row     Row keyed by column.
	 * @param int                   $line    Line number, for the report.
	 * @param bool                  $dry_run Whether to write.
	 * @return void
	 */
	private function handle_row( array $row, int $line, bool $dry_run ): void {
		$rule = new PriceRule();

		$scope_type = sanitize_key( $row['scope_type'] ?? '' );
		$scope_type = '' === $scope_type ? PriceRule::SCOPE_EVERYONE : $scope_type;

		if ( ! array_key_exists( $scope_type, PriceRule::scopes() ) ) {
			$this->reject( $line, sprintf( /* translators: %s: the value found in the file. */ __( '“%s” is not a scope this store knows about.', 'wpfy-b2b-wholesale' ), $scope_type ) );

			return;
		}

		$rule->scope_type = $scope_type;

		$scope_id = $this->resolve_scope( $scope_type, trim( $row['scope'] ?? '' ) );

		if ( $scope_id instanceof \WP_Error ) {
			$this->reject( $line, $scope_id->get_error_message() );

			return;
		}

		$rule->scope_id = $scope_id;

		$target = $this->resolve_target( trim( $row['product'] ?? '' ), trim( $row['category'] ?? '' ) );

		if ( $target instanceof \WP_Error ) {
			$this->reject( $line, $target->get_error_message() );

			return;
		}

		$rule->product_id  = $target['product_id'];
		$rule->category_id = $target['category_id'];

		$price = trim( $row['price'] ?? '' );

		if ( '' === $price || ! is_numeric( $price ) ) {
			$this->reject( $line, __( 'The price is missing or is not a number.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		$rule->price      = (float) $price;
		$rule->price_type = PriceRule::TYPE_PERCENTAGE === sanitize_key( $row['price_type'] ?? '' ) ? PriceRule::TYPE_PERCENTAGE : PriceRule::TYPE_FIXED;

		if ( PriceRule::TYPE_PERCENTAGE === $rule->price_type && ( $rule->price < 0 || $rule->price > 100 ) ) {
			$this->reject( $line, __( 'A percentage has to be between 0 and 100.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		if ( PriceRule::TYPE_FIXED === $rule->price_type && $rule->price < 0 ) {
			$this->reject( $line, __( 'A price cannot be negative.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		$rule->min_qty  = max( 1, (int) ( $row['min_qty'] ?? 1 ) );
		$rule->priority = '' === trim( $row['priority'] ?? '' ) ? 10 : (int) $row['priority'];
		$rule->currency = strtoupper( substr( sanitize_text_field( $row['currency'] ?? '' ), 0, 3 ) );

		foreach ( array( 'starts_at', 'ends_at' ) as $field ) {
			$date = $this->parse_date( trim( $row[ $field ] ?? '' ) );

			if ( $date instanceof \WP_Error ) {
				$this->reject( $line, $date->get_error_message() );

				return;
			}

			$rule->$field = $date;
		}

		if ( '' !== $rule->starts_at && '' !== $rule->ends_at && $rule->starts_at > $rule->ends_at ) {
			$this->reject( $line, __( 'The end date is before the start date.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		if ( $dry_run ) {
			++$this->imported;

			return;
		}

		if ( $this->module->rules()->insert( $rule ) > 0 ) {
			++$this->imported;

			return;
		}

		$this->reject( $line, __( 'The rule could not be saved.', 'wpfy-b2b-wholesale' ) );
	}

	/**
	 * Turn a scope column into a stored scope id.
	 *
	 * @param string $scope_type Scope slug.
	 * @param string $value      Whatever the file said.
	 * @return string|\WP_Error
	 */
	private function resolve_scope( string $scope_type, string $value ): string|\WP_Error {
		if ( in_array( $scope_type, array( PriceRule::SCOPE_EVERYONE, PriceRule::SCOPE_VOLUME ), true ) ) {
			return '';
		}

		if ( '' === $value ) {
			return new \WP_Error( 'ofbcore_scope_missing', __( 'This scope needs something in the “scope” column.', 'wpfy-b2b-wholesale' ) );
		}

		if ( PriceRule::SCOPE_ROLE === $scope_type ) {
			$slug = sanitize_key( $value );

			if ( ! $this->module->tiers()->exists( $slug ) ) {
				return new \WP_Error(
					'ofbcore_tier_unknown',
					sprintf( /* translators: %s: the tier named in the file. */ __( 'There is no price tier called “%s”. Add it under Settings first.', 'wpfy-b2b-wholesale' ), $value )
				);
			}

			return $slug;
		}

		if ( PriceRule::SCOPE_CUSTOMER === $scope_type ) {
			$user = is_email( $value ) ? get_user_by( 'email', $value ) : get_user_by( 'login', $value );

			if ( ! $user instanceof WP_User && ctype_digit( $value ) ) {
				$user = get_user_by( 'id', (int) $value );
			}

			if ( ! $user instanceof WP_User ) {
				return new \WP_Error(
					'ofbcore_customer_unknown',
					sprintf( /* translators: %s: the customer named in the file. */ __( 'No customer matches “%s”.', 'wpfy-b2b-wholesale' ), $value )
				);
			}

			return (string) $user->ID;
		}

		return $this->resolve_company( $value );
	}

	/**
	 * Find a company by id or by name.
	 *
	 * @param string $value Whatever the file said.
	 * @return string|\WP_Error
	 */
	private function resolve_company( string $value ): string|\WP_Error {
		$companies = $this->module->companies();

		if ( null === $companies ) {
			return new \WP_Error( 'ofbcore_companies_inactive', __( 'Company-scoped rules need the Companies module switched on.', 'wpfy-b2b-wholesale' ) );
		}

		if ( ctype_digit( $value ) && $companies->companies()->find( (int) $value ) ) {
			return $value;
		}

		$matches = $companies->companies()->query(
			array(
				'search'   => $value,
				'per_page' => 5,
			)
		);

		$exact = array_values(
			array_filter(
				$matches,
				static fn( $company ): bool => strcasecmp( $company->name, $value ) === 0
			)
		);

		if ( 1 === count( $exact ) ) {
			return (string) $exact[0]->id;
		}

		if ( count( $exact ) > 1 ) {
			return new \WP_Error(
				'ofbcore_company_ambiguous',
				sprintf( /* translators: %s: the company named in the file. */ __( 'More than one company is called “%s”. Use its numeric id instead.', 'wpfy-b2b-wholesale' ), $value )
			);
		}

		return new \WP_Error(
			'ofbcore_company_unknown',
			sprintf( /* translators: %s: the company named in the file. */ __( 'No company matches “%s”.', 'wpfy-b2b-wholesale' ), $value )
		);
	}

	/**
	 * Turn the product and category columns into rule targets.
	 *
	 * @param string $product  SKU, id or empty.
	 * @param string $category Slug, name, id or empty.
	 * @return array{product_id: int|null, category_id: int|null}|\WP_Error
	 */
	private function resolve_target( string $product, string $category ): array|\WP_Error {
		if ( '' !== $product && '' !== $category ) {
			return new \WP_Error( 'ofbcore_target_ambiguous', __( 'Give a product or a category, not both.', 'wpfy-b2b-wholesale' ) );
		}

		if ( '' !== $product ) {
			$product_id = $this->product_id_by_sku( $product );

			if ( $product_id <= 0 && ctype_digit( $product ) && wc_get_product( (int) $product ) ) {
				$product_id = (int) $product;
			}

			if ( $product_id <= 0 ) {
				return new \WP_Error(
					'ofbcore_product_unknown',
					sprintf( /* translators: %s: the SKU or id named in the file. */ __( 'No product matches “%s”.', 'wpfy-b2b-wholesale' ), $product )
				);
			}

			return array(
				'product_id'  => $product_id,
				'category_id' => null,
			);
		}

		if ( '' !== $category ) {
			$term = get_term_by( 'slug', sanitize_title( $category ), 'product_cat' );

			if ( ! $term ) {
				$term = get_term_by( 'name', $category, 'product_cat' );
			}

			if ( ! $term && ctype_digit( $category ) ) {
				$term = get_term_by( 'id', (int) $category, 'product_cat' );
			}

			if ( ! $term ) {
				return new \WP_Error(
					'ofbcore_category_unknown',
					sprintf( /* translators: %s: the category named in the file. */ __( 'No product category matches “%s”.', 'wpfy-b2b-wholesale' ), $category )
				);
			}

			return array(
				'product_id'  => null,
				'category_id' => (int) $term->term_id,
			);
		}

		// Neither: the rule prices the whole catalogue.
		return array(
			'product_id'  => null,
			'category_id' => null,
		);
	}

	/**
	 * Find a product by SKU.
	 *
	 * Shared with the bulk order pad, so a part number that resolves when a
	 * customer types it resolves identically when it arrives on a price sheet.
	 *
	 * @param string $sku The SKU from the file.
	 * @return int Product id, or 0.
	 */
	private function product_id_by_sku( string $sku ): int {
		return Sku::id( $sku );
	}

	/**
	 * Parse a date column into a stored UTC datetime.
	 *
	 * @param string $value Whatever the file said.
	 * @return string|\WP_Error
	 */
	private function parse_date( string $value ): string|\WP_Error {
		if ( '' === $value ) {
			return '';
		}

		$timestamp = strtotime( $value );

		if ( false === $timestamp ) {
			return new \WP_Error(
				'ofbcore_date_invalid',
				sprintf( /* translators: %s: the date found in the file. */ __( '“%s” is not a date this importer can read. Use YYYY-MM-DD.', 'wpfy-b2b-wholesale' ), $value )
			);
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Match the file's header row to the columns we know.
	 *
	 * @param array<int, mixed> $header Header row.
	 * @return array<int, string> Position => column name.
	 */
	private function map_header( array $header ): array {
		$map = array();

		foreach ( $header as $position => $label ) {
			$key = sanitize_key( str_replace( array( ' ', '-' ), '_', trim( (string) $label ) ) );

			if ( in_array( $key, self::COLUMNS, true ) ) {
				$map[ (int) $position ] = $key;
			}
		}

		return $map;
	}

	/**
	 * Key a row by column name.
	 *
	 * @param array<int, mixed>  $row Raw row.
	 * @param array<int, string> $map Position => column name.
	 * @return array<string, string>
	 */
	private function associate( array $row, array $map ): array {
		$associated = array();

		foreach ( $map as $position => $column ) {
			$associated[ $column ] = isset( $row[ $position ] ) ? (string) $row[ $position ] : '';
		}

		return $associated;
	}

	/**
	 * Record a rejection.
	 *
	 * @param int    $line   Line number.
	 * @param string $reason Why.
	 * @return void
	 */
	private function reject( int $line, string $reason ): void {
		$this->rejected[ $line ] = $reason;
	}

	/**
	 * The template file's contents.
	 *
	 * @return string
	 */
	public static function template(): string {
		$rows = array(
			self::COLUMNS,
			array( 'WIDGET-01', '', 'company', 'Northwind Trading', '1', '8.50', 'fixed', '', '10', '', '' ),
			array( '', 'fasteners', 'company', 'Northwind Trading', '1', '22', 'percentage', '', '10', '', '' ),
			array( 'WIDGET-01', '', 'volume', '', '100', '5', 'percentage', '', '10', '', '' ),
			array( '', '', 'role', 'trade', '1', '10', 'percentage', '', '20', '2026-01-01', '2026-12-31' ),
		);

		$out = '';

		foreach ( $rows as $row ) {
			$out .= implode( ',', array_map( static fn( string $cell ): string => '"' . str_replace( '"', '""', $cell ) . '"', $row ) ) . "\n";
		}

		return $out;
	}
}
