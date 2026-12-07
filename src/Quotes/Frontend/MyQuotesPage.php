<?php
/**
 * Quotes in the customer account area.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Frontend;

use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyPermissions;
use OFB\Core\Quotes\QuotesModule;

defined( 'ABSPATH' ) || exit;

/**
 * The customer's own list of quotes, alongside their orders.
 *
 * Shows their own, plus their company's when their role lets them see company
 * orders — a buyer and their approver working from the same list is the whole
 * point of quoting to a company rather than to a person.
 */
final class MyQuotesPage {

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * The account endpoint slug.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		/**
		 * Filters the quotes account endpoint slug.
		 *
		 * @since 0.5.0
		 *
		 * @param string $endpoint Endpoint slug.
		 */
		return (string) apply_filters( 'ofbcore_quotes_endpoint', 'quotes' );
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_action( 'woocommerce_account_' . self::endpoint() . '_endpoint', array( $this, 'render' ) );
	}

	/**
	 * Register the rewrite endpoint.
	 *
	 * @return void
	 */
	public function add_endpoint(): void {
		add_rewrite_endpoint( self::endpoint(), EP_ROOT | EP_PAGES );
	}

	/**
	 * Teach WooCommerce about the endpoint's query var.
	 *
	 * @param array<string, string> $vars Query vars.
	 * @return array<string, string>
	 */
	public function add_query_var( array $vars ): array {
		$vars[ self::endpoint() ] = self::endpoint();

		return $vars;
	}

	/**
	 * Render the list.
	 *
	 * @return void
	 */
	public function render(): void {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$quotes = $this->module->quotes()->query(
			array(
				'user_id'  => $user_id,
				'per_page' => 25,
			)
		);

		foreach ( $this->company_quotes( $user_id ) as $quote ) {
			$quotes[ $quote->id ] = $quote;
		}

		// Keyed by id above so a quote that is both theirs and their company's
		// appears once, then re-sorted because merging lost the ordering.
		usort( $quotes, static fn( $a, $b ): int => $b->id <=> $a->id );

		$this->module->templates()->render(
			'quotes/my-quotes.php',
			array(
				'quotes'      => $quotes,
				'module'      => $this->module,
				'request_url' => $this->module->request_url(),
			)
		);
	}

	/**
	 * The company's quotes, when this person is allowed to see them.
	 *
	 * @param int $user_id User id.
	 * @return array<int, \OFB\Core\Quotes\Quote>
	 */
	private function company_quotes( int $user_id ): array {
		$companies = $this->module->companies();

		if ( null === $companies ) {
			return array();
		}

		$company = $companies->context()->acting_company_for( $user_id );

		if ( ! $company instanceof Company ) {
			return array();
		}

		if ( ! $companies->context()->user_can( $user_id, CompanyPermissions::VIEW_ORDERS, $company->id ) ) {
			return array();
		}

		$found = array();

		foreach ( $this->module->quotes()->query(
			array(
				'company_id' => $company->id,
				'per_page'   => 25,
			)
		) as $quote ) { // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
			$found[ $quote->id ] = $quote;
		}

		return $found;
	}
}
