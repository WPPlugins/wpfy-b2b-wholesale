<?php
/**
 * Public function surface.
 *
 * The small, stable set of global functions a theme or a client-specific plugin
 * is expected to call. Everything else is reached through the container.
 *
 * These signatures are part of the plugin's public API: changing one is a major
 * version bump.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ofbcore' ) ) {
	/**
	 * The plugin container.
	 *
	 * @since 0.1.0
	 *
	 * @return OFB\Core\Plugin
	 */
	function ofbcore(): OFB\Core\Plugin {
		return OFB\Core\Plugin::instance();
	}
}

if ( ! function_exists( 'ofbcore_log' ) ) {
	/**
	 * Record a message in the plugin's log.
	 *
	 * The only logging path in the codebase. Never pass credentials, tokens or
	 * raw request bodies.
	 *
	 * @since 0.1.0
	 *
	 * @param string              $message Message.
	 * @param string              $level   One of debug, info, warning, error, critical.
	 * @param array<string,mixed> $context Structured context.
	 * @return void
	 */
	function ofbcore_log( string $message, string $level = 'info', array $context = array() ): void {
		ofbcore()->logger()->log( $level, $message, $context );
	}
}

if ( ! function_exists( 'ofbcore_setting' ) ) {
	/**
	 * Read a setting by dot path, e.g. `general.debug_logging`.
	 *
	 * @since 0.1.0
	 *
	 * @param string $path     Dot-separated path.
	 * @param mixed  $fallback Returned when nothing is stored and no default exists.
	 * @return mixed
	 */
	function ofbcore_setting( string $path, mixed $fallback = null ): mixed {
		return ofbcore()->settings()->get( $path, $fallback );
	}
}

if ( ! function_exists( 'ofbcore_is_module_active' ) ) {
	/**
	 * Whether a module is enabled and its dependencies are satisfied.
	 *
	 * Use this before calling into a module's API from a theme, so a site with
	 * that module switched off degrades rather than fatals.
	 *
	 * @since 0.1.0
	 *
	 * @param string $module_id Module identifier.
	 * @return bool
	 */
	function ofbcore_is_module_active( string $module_id ): bool {
		return ofbcore()->modules()->is_active( $module_id );
	}
}

if ( ! function_exists( 'ofbcore_template' ) ) {
	/**
	 * Render a template through the override-aware loader.
	 *
	 * Resolution order is `child theme/ofb-core/…`, then the parent theme, then
	 * the plugin's own `templates/` directory.
	 *
	 * @since 0.1.0
	 *
	 * @param string              $template Template path, e.g. `company/my-company.php`.
	 * @param array<string,mixed> $args     Variables made available to the template.
	 * @return void
	 */
	function ofbcore_template( string $template, array $args = array() ): void {
		ofbcore()->templates()->render( $template, $args );
	}
}

if ( ! function_exists( 'ofbcore_get_template' ) ) {
	/**
	 * Render a template and return its markup.
	 *
	 * @since 0.1.0
	 *
	 * @param string              $template Template path.
	 * @param array<string,mixed> $args     Variables made available to the template.
	 * @return string
	 */
	function ofbcore_get_template( string $template, array $args = array() ): string {
		return ofbcore()->templates()->get( $template, $args );
	}
}

if ( ! function_exists( 'ofbcore_companies' ) ) {
	/**
	 * The Companies module, if it is active.
	 *
	 * Returns null when the module is switched off, so every company function
	 * below degrades to "this user has no company" rather than fataling on a
	 * site that does not use companies at all.
	 *
	 * @since 0.2.0
	 *
	 * @return OFB\Core\Companies\CompaniesModule|null
	 */
	function ofbcore_companies(): ?OFB\Core\Companies\CompaniesModule {
		$module = ofbcore()->modules()->get( OFB\Core\Companies\CompaniesModule::ID );

		if ( ! $module instanceof OFB\Core\Companies\CompaniesModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\Companies\CompaniesModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_get_company' ) ) {
	/**
	 * Fetch a company by id.
	 *
	 * This does not check whether the current user may see it. Pair it with
	 * {@see ofbcore_user_can_act_for_company()} before showing anything.
	 *
	 * @since 0.2.0
	 *
	 * @param int $company_id Company id.
	 * @return OFB\Core\Companies\Company|null
	 */
	function ofbcore_get_company( int $company_id ): ?OFB\Core\Companies\Company {
		return ofbcore_companies()?->companies()->find( $company_id );
	}
}

if ( ! function_exists( 'ofbcore_get_company_for_user' ) ) {
	/**
	 * The company a user belongs to.
	 *
	 * The first of the two functions every later module calls. A user with no
	 * company gets null, and a caller that treats null as "ordinary retail
	 * customer" is behaving correctly.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return OFB\Core\Companies\Company|null
	 */
	function ofbcore_get_company_for_user( int $user_id = 0 ): ?OFB\Core\Companies\Company {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		return ofbcore_companies()?->context()->company_for_user( $user_id );
	}
}

if ( ! function_exists( 'ofbcore_get_companies_for_user' ) ) {
	/**
	 * Every company a user belongs to.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return OFB\Core\Companies\Company[]
	 */
	function ofbcore_get_companies_for_user( int $user_id = 0 ): array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		return ofbcore_companies()?->context()->companies_for_user( $user_id ) ?? array();
	}
}

if ( ! function_exists( 'ofbcore_get_current_company' ) ) {
	/**
	 * The company the current request is acting for.
	 *
	 * The same as {@see ofbcore_get_company_for_user()} for an ordinary
	 * customer, and the company a rep has switched into for a rep.
	 *
	 * @since 0.2.0
	 *
	 * @return OFB\Core\Companies\Company|null
	 */
	function ofbcore_get_current_company(): ?OFB\Core\Companies\Company {
		return ofbcore_companies()?->context()->current_company();
	}
}

if ( ! function_exists( 'ofbcore_user_can_act_for_company' ) ) {
	/**
	 * Whether a user may act for a company at all.
	 *
	 * The second of the two functions every later module calls. Check this on
	 * every read of company-scoped data, not only on write, and not only once
	 * at sign-in — a membership can be revoked between one request and the next.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id.
	 * @return bool
	 */
	function ofbcore_user_can_act_for_company( int $user_id, int $company_id ): bool {
		return (bool) ofbcore_companies()?->context()->user_can_act_for_company( $user_id, $company_id );
	}
}

if ( ! function_exists( 'ofbcore_user_can_in_company' ) ) {
	/**
	 * Whether a user holds a company permission.
	 *
	 * Reads the admin-configurable permission grid, so a store that has decided
	 * its Buyers may not request quotes is respected without the caller knowing
	 * anything about roles.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    User id.
	 * @param string $permission Permission slug, e.g. `place_order`.
	 * @param int    $company_id Company id. Zero resolves to the acting company.
	 * @return bool
	 */
	function ofbcore_user_can_in_company( int $user_id, string $permission, int $company_id = 0 ): bool {
		return (bool) ofbcore_companies()?->context()->user_can( $user_id, $permission, $company_id );
	}
}

if ( ! function_exists( 'ofbcore_get_company_role' ) ) {
	/**
	 * A user's role within a company.
	 *
	 * For display. Never branch on the return value to decide a permission —
	 * use {@see ofbcore_user_can_in_company()}, which respects the grid.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id. Zero resolves to their own company.
	 * @return string Role slug, or an empty string.
	 */
	function ofbcore_get_company_role( int $user_id, int $company_id = 0 ): string {
		return (string) ( ofbcore_companies()?->context()->role_for_user( $user_id, $company_id ) ?? '' );
	}
}

if ( ! function_exists( 'ofbcore_get_spending_limit' ) ) {
	/**
	 * The spending cap that applies to a company member.
	 *
	 * Null means no personal cap, which is not the same as unlimited: the
	 * company's own credit limit still applies.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    User id.
	 * @param int $company_id Company id. Zero resolves to the acting company.
	 * @return float|null
	 */
	function ofbcore_get_spending_limit( int $user_id, int $company_id = 0 ): ?float {
		return ofbcore_companies()?->context()->spending_limit( $user_id, $company_id );
	}
}

if ( ! function_exists( 'ofbcore_pricing' ) ) {
	/**
	 * The Pricing module, if it is active.
	 *
	 * @since 0.4.0
	 *
	 * @return OFB\Core\Pricing\PricingModule|null
	 */
	function ofbcore_pricing(): ?OFB\Core\Pricing\PricingModule {
		$module = ofbcore()->modules()->get( OFB\Core\Pricing\PricingModule::ID );

		if ( ! $module instanceof OFB\Core\Pricing\PricingModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\Pricing\PricingModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_get_price' ) ) {
	/**
	 * What a person pays for a product at a quantity.
	 *
	 * The single entry point to the pricing engine. Returns WooCommerce's own
	 * price when no rule matches, and when the module is switched off — so a
	 * caller never has to ask whether pricing is in play.
	 *
	 * @since 0.4.0
	 *
	 * @param int $product_id Product or variation id.
	 * @param int $user_id    User id. Defaults to the current user; 0 for a guest.
	 * @param int $qty        Quantity being priced.
	 * @return float
	 */
	function ofbcore_get_price( int $product_id, int $user_id = -1, int $qty = 1 ): float {
		$user_id = $user_id < 0 ? get_current_user_id() : $user_id;
		$pricing = ofbcore_pricing();

		if ( null === $pricing ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

			return $product ? (float) $product->get_price( 'edit' ) : 0.0;
		}

		return $pricing->resolver()->resolve( $product_id, $user_id, $qty );
	}
}

if ( ! function_exists( 'ofbcore_get_volume_tiers' ) ) {
	/**
	 * The volume breaks defined for a product, priced for one person.
	 *
	 * @since 0.4.0
	 *
	 * @param int $product_id Product id.
	 * @param int $user_id    User id. Defaults to the current user.
	 * @return array<int, array{min_qty: int, price: float}>
	 */
	function ofbcore_get_volume_tiers( int $product_id, int $user_id = -1 ): array {
		$user_id = $user_id < 0 ? get_current_user_id() : $user_id;

		return ofbcore_pricing()?->resolver()->volume_tiers( $product_id, $user_id ) ?? array();
	}
}

if ( ! function_exists( 'ofbcore_prices_hidden' ) ) {
	/**
	 * Whether prices are hidden from the current visitor.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	function ofbcore_prices_hidden(): bool {
		$pricing = ofbcore_pricing();

		if ( null === $pricing ) {
			return false;
		}

		return ( new OFB\Core\Pricing\PriceGate( $pricing, ofbcore()->templates() ) )->is_hidden();
	}
}

if ( ! function_exists( 'ofbcore_quotes' ) ) {
	/**
	 * The Quotes module, if it is active.
	 *
	 * @since 0.5.0
	 *
	 * @return OFB\Core\Quotes\QuotesModule|null
	 */
	function ofbcore_quotes(): ?OFB\Core\Quotes\QuotesModule {
		$module = ofbcore()->modules()->get( OFB\Core\Quotes\QuotesModule::ID );

		if ( ! $module instanceof OFB\Core\Quotes\QuotesModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\Quotes\QuotesModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_get_quote' ) ) {
	/**
	 * Fetch a quote by id.
	 *
	 * This does not check whether the current visitor may see it. Never render
	 * anything from the result without asking the access rules first.
	 *
	 * @since 0.5.0
	 *
	 * @param int $quote_id Quote id.
	 * @return OFB\Core\Quotes\Quote|null
	 */
	function ofbcore_get_quote( int $quote_id ): ?OFB\Core\Quotes\Quote {
		return ofbcore_quotes()?->quotes()->find( $quote_id );
	}
}

if ( ! function_exists( 'ofbcore_can_view_quote' ) ) {
	/**
	 * Whether the current visitor may see a quote.
	 *
	 * @since 0.5.0
	 *
	 * @param OFB\Core\Quotes\Quote $quote The quote.
	 * @param string                $key   Guest access key from the request, if any.
	 * @return bool
	 */
	function ofbcore_can_view_quote( OFB\Core\Quotes\Quote $quote, string $key = '' ): bool {
		return (bool) ofbcore_quotes()?->access()->can_view( $quote, $key );
	}
}

if ( ! function_exists( 'ofbcore_quote_basket_count' ) ) {
	/**
	 * How many items are waiting in the quote basket.
	 *
	 * For a header badge. Returns 0 when the module is switched off.
	 *
	 * @since 0.5.0
	 *
	 * @return int
	 */
	function ofbcore_quote_basket_count(): int {
		return (int) ( ofbcore_quotes()?->basket()->quantity() ?? 0 );
	}
}

if ( ! function_exists( 'ofbcore_product_requires_quote' ) ) {
	/**
	 * Whether a quantity of a product has to go through a quote.
	 *
	 * @since 0.5.0
	 *
	 * @param int $product_id Product id.
	 * @param int $qty        Quantity.
	 * @return bool
	 */
	function ofbcore_product_requires_quote( int $product_id, int $qty = 1 ): bool {
		return (bool) ofbcore_quotes()?->router()->requires_quote( $product_id, $qty );
	}
}

if ( ! function_exists( 'ofbcore_bulk_order' ) ) {
	/**
	 * The Bulk order module, if it is switched on.
	 *
	 * @since 0.6.0
	 *
	 * @return OFB\Core\BulkOrder\BulkOrderModule|null
	 */
	function ofbcore_bulk_order(): ?OFB\Core\BulkOrder\BulkOrderModule {
		$module = ofbcore()->modules()->get( OFB\Core\BulkOrder\BulkOrderModule::ID );

		if ( ! $module instanceof OFB\Core\BulkOrder\BulkOrderModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\BulkOrder\BulkOrderModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_resolve_order_line' ) ) {
	/**
	 * Work out what a part number and a quantity mean for the current customer.
	 *
	 * The same call the order pad makes: it says what the SKU is, what that
	 * customer pays for it at that quantity, and whether it goes to the cart or
	 * to a quote. Useful for a theme building its own reorder screen.
	 *
	 * @since 0.6.0
	 *
	 * @param string $sku Part number, as a human would type it.
	 * @param int    $qty Quantity.
	 * @return OFB\Core\BulkOrder\ResolvedLine|null Null when the module is off.
	 */
	function ofbcore_resolve_order_line( string $sku, int $qty = 1 ): ?OFB\Core\BulkOrder\ResolvedLine {
		return ofbcore_bulk_order()?->resolver()->resolve( $sku, $qty );
	}
}

if ( ! function_exists( 'ofbcore_product_id_by_sku' ) ) {
	/**
	 * Find a product by SKU, surviving a stale WooCommerce lookup table.
	 *
	 * @since 0.6.0
	 *
	 * @param string $sku The SKU.
	 * @return int Product or variation id, or 0.
	 */
	function ofbcore_product_id_by_sku( string $sku ): int {
		return OFB\Core\Support\Sku::id( $sku );
	}
}

if ( ! function_exists( 'ofbcore_net_terms' ) ) {
	/**
	 * The Net terms module, if it is switched on.
	 *
	 * @since 0.7.0
	 *
	 * @return OFB\Core\NetTerms\NetTermsModule|null
	 */
	function ofbcore_net_terms(): ?OFB\Core\NetTerms\NetTermsModule {
		$module = ofbcore()->modules()->get( OFB\Core\NetTerms\NetTermsModule::ID );

		if ( ! $module instanceof OFB\Core\NetTerms\NetTermsModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\NetTerms\NetTermsModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_available_credit' ) ) {
	/**
	 * Credit still available to a company.
	 *
	 * @since 0.7.0
	 *
	 * @param int $company_id Company id, or 0 for the current visitor's company.
	 * @return float Zero when there is no credit account.
	 */
	function ofbcore_available_credit( int $company_id = 0 ): float {
		$module = ofbcore_net_terms();

		if ( null === $module ) {
			return 0.0;
		}

		$company = $company_id > 0
			? $module->companies()?->companies()->find( $company_id )
			: $module->current_company();

		return $company instanceof OFB\Core\Companies\Company ? $module->credit()->available( $company ) : 0.0;
	}
}

if ( ! function_exists( 'ofbcore_order_invoice_number' ) ) {
	/**
	 * The invoice number on an order, if it has one.
	 *
	 * @since 0.7.0
	 *
	 * @param int $order_id Order id.
	 * @return string Empty when the order has not been invoiced.
	 */
	function ofbcore_order_invoice_number( int $order_id ): string {
		$module = ofbcore_net_terms();
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( null === $module || ! $order instanceof WC_Order ) {
			return '';
		}

		return $module->invoices()->number( $order );
	}
}

if ( ! function_exists( 'ofbcore_order_outstanding' ) ) {
	/**
	 * What is still owed on an order placed on account.
	 *
	 * @since 0.7.0
	 *
	 * @param int $order_id Order id.
	 * @return float
	 */
	function ofbcore_order_outstanding( int $order_id ): float {
		$module = ofbcore_net_terms();
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( null === $module || ! $order instanceof WC_Order ) {
			return 0.0;
		}

		return $module->credit()->outstanding_on( $order );
	}
}

if ( ! function_exists( 'ofbcore_reps' ) ) {
	/**
	 * The Rep ordering module, if it is switched on.
	 *
	 * @since 0.8.0
	 *
	 * @return OFB\Core\Reps\RepsModule|null
	 */
	function ofbcore_reps(): ?OFB\Core\Reps\RepsModule {
		$module = ofbcore()->modules()->get( OFB\Core\Reps\RepsModule::ID );

		if ( ! $module instanceof OFB\Core\Reps\RepsModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\Reps\RepsModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_is_ordering_for_customer' ) ) {
	/**
	 * Whether the current user is ordering on a company's behalf.
	 *
	 * For a theme that wants to change what it renders while a rep is switched
	 * in — a different header, a warning on the checkout, a hidden upsell.
	 *
	 * @since 0.8.0
	 *
	 * @param int $user_id User id. Defaults to the current user.
	 * @return bool
	 */
	function ofbcore_is_ordering_for_customer( int $user_id = 0 ): bool {
		return (bool) ofbcore_reps()?->session()->is_switched( $user_id );
	}
}

if ( ! function_exists( 'ofbcore_order_placed_by_rep' ) ) {
	/**
	 * The rep who placed an order, if one did.
	 *
	 * @since 0.8.0
	 *
	 * @param int $order_id Order id.
	 * @return array{id: int, name: string}|null Null when the customer placed it themselves.
	 */
	function ofbcore_order_placed_by_rep( int $order_id ): ?array {
		$module = ofbcore_reps();
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( null === $module || ! $order instanceof WC_Order ) {
			return null;
		}

		return $module->attribution()->rep_for( $order );
	}
}

if ( ! function_exists( 'ofbcore_catalog' ) ) {
	/**
	 * The Catalogue documents module, if it is switched on.
	 *
	 * @since 0.9.0
	 *
	 * @return OFB\Core\Catalog\CatalogModule|null
	 */
	function ofbcore_catalog(): ?OFB\Core\Catalog\CatalogModule {
		$module = ofbcore()->modules()->get( OFB\Core\Catalog\CatalogModule::ID );

		if ( ! $module instanceof OFB\Core\Catalog\CatalogModule ) {
			return null;
		}

		return ofbcore()->modules()->is_active( OFB\Core\Catalog\CatalogModule::ID ) ? $module : null;
	}
}

if ( ! function_exists( 'ofbcore_product_documents' ) ) {
	/**
	 * The documents on a product that the current visitor may download.
	 *
	 * Already filtered by the access gate, so anything returned is safe to link
	 * to. Use {@see ofbcore_catalog()} directly if you need the locked ones too.
	 *
	 * @since 0.9.0
	 *
	 * @param int $product_id Product id.
	 * @return OFB\Core\Catalog\Document[]
	 */
	function ofbcore_product_documents( int $product_id ): array {
		return ofbcore_catalog()?->documents()->visible_to( $product_id ) ?? array();
	}
}

if ( ! function_exists( 'ofbcore_can_access_document' ) ) {
	/**
	 * Whether the current visitor may download a document.
	 *
	 * @since 0.9.0
	 *
	 * @param OFB\Core\Catalog\Document $document The document.
	 * @return bool
	 */
	function ofbcore_can_access_document( OFB\Core\Catalog\Document $document ): bool {
		return (bool) ofbcore_catalog()?->gate()->allows( $document );
	}
}
