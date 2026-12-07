<?php
/**
 * Pricing module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing;

use OFB\Core\Accounts\AccountsModule;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Pricing\Admin\PriceRuleAdmin;
use OFB\Core\Pricing\Contracts\PriceRuleRepository;
use OFB\Core\Pricing\Migrations\Migration0003PriceRules;
use OFB\Core\Pricing\Repositories\WpdbPriceRuleRepository;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Negotiated pricing: one rule table, one resolver, four scopes.
 *
 * The highest-value module and the highest-risk one, because everything it does
 * ends up on an invoice. Two things follow from that and are worth stating
 * plainly:
 *
 *   - The resolution order is code, not a setting. See {@see PriceResolver}.
 *   - Caching is not optional. Without it a category page runs a rule scan per
 *     product per request. See {@see RuleIndex}.
 */
final class PricingModule extends AbstractModule implements ProvidesCapabilities, ProvidesSettings, ProvidesMigrations {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'pricing';

	/**
	 * Capability required to manage price rules.
	 */
	public const CAP_MANAGE = 'ofbcore_manage_prices';

	/**
	 * Rule repository.
	 *
	 * @var PriceRuleRepository|null
	 */
	private ?PriceRuleRepository $rules = null;

	/**
	 * Cached rule index.
	 *
	 * @var RuleIndex|null
	 */
	private ?RuleIndex $index = null;

	/**
	 * Price resolver.
	 *
	 * @var PriceResolver|null
	 */
	private ?PriceResolver $resolver = null;

	/**
	 * Price tier registry.
	 *
	 * @var PriceTiers|null
	 */
	private ?PriceTiers $tiers = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Pricing', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Negotiated prices per customer, per company and per price tier, with volume breaks and optional price gating.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( CompaniesModule::ID );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		$this->tiers()->register();

		( new WooIntegration( $this, $this->resolver(), $this->templates() ) )->register();
		( new PriceGate( $this, $this->templates() ) )->register();

		// A negotiated price that outlives the company it was negotiated with
		// would silently attach to whatever company is created next.
		add_action( 'ofbcore_after_company_delete', array( $this, 'on_company_deleted' ) );
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ) );

		// Editing a product can change which categories price it.
		add_action( 'woocommerce_update_product', array( $this, 'flush_prices' ) );
		add_action( 'ofbcore_after_settings_save', array( $this, 'flush_prices' ) );

		// The repository announces every write, and the resolver's in-request
		// memo listens rather than trusting each caller to remember. Anything
		// that writes a rule — the admin screens, the importer, a client
		// project going straight to the repository — retires the memo.
		add_action( 'ofbcore_price_rules_changed', array( $this, 'flush_memo' ) );

		if ( is_admin() ) {
			( new PriceRuleAdmin( $this ) )->register();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function capabilities(): array {
		return array(
			self::CAP_MANAGE => array( 'administrator', 'shop_manager' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array( Migration0003PriceRules::class );
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'tiers',
				__( 'Price tiers', 'wpfy-b2b-wholesale' ),
				__( 'The named bands a company can sit on. A company is put on one from its own edit screen, and a rule scoped to a tier prices everyone on it.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						PriceTiers::SETTING_KEY,
						Field::TYPE_TEXTAREA,
						__( 'Tiers', 'wpfy-b2b-wholesale' ),
						__( 'One per line, as <code>slug|Label</code> — for example <code>trade|Trade</code>. Removing a tier does not delete rules that name it; those simply stop matching.', 'wpfy-b2b-wholesale' ),
						'',
						array(),
						array( 'placeholder' => "trade|Trade\ngold|Gold\noem|OEM" ),
						array( PriceTiers::class, 'sanitize_setting' )
					),
				)
			),
			new Section(
				'visibility',
				__( 'Price visibility', 'wpfy-b2b-wholesale' ),
				__( 'Trade stores often show the catalogue publicly but not the prices. This is off by default so switching the module on never changes what your existing visitors see.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'gate_mode',
						Field::TYPE_RADIO,
						__( 'Who can see prices', 'wpfy-b2b-wholesale' ),
						__( 'A product whose price is hidden cannot be added to the cart either.', 'wpfy-b2b-wholesale' ),
						PriceGate::MODE_EVERYONE,
						PriceGate::modes()
					),
					new Field(
						'show_volume_tiers',
						Field::TYPE_CHECKBOX,
						__( 'Show volume breaks on the product page', 'wpfy-b2b-wholesale' ),
						__( 'Lists the quantities at which the price drops, at the prices this customer would actually pay.', 'wpfy-b2b-wholesale' ),
						true
					),
				)
			),
		);
	}

	/**
	 * Contribute this module's defaults so they resolve on the front end too.
	 *
	 * @param array<string, mixed> $defaults Existing defaults.
	 * @return array<string, mixed>
	 */
	public function settings_defaults( array $defaults ): array {
		$defaults[ self::ID ] = array_merge(
			array(
				PriceTiers::SETTING_KEY => '',
				'gate_mode'             => PriceGate::MODE_EVERYONE,
				'show_volume_tiers'     => true,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Whether volume breaks are listed on the product page.
	 *
	 * @return bool
	 */
	public function show_volume_tiers(): bool {
		return (bool) $this->setting( 'show_volume_tiers', true );
	}

	/**
	 * Whether Phase 2's ordering gate is blocking this user.
	 *
	 * Asked rather than reimplemented, so "cannot buy" and "may not see prices"
	 * can never drift apart.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public function ordering_blocked( int $user_id ): bool {
		$accounts = $this->plugin()->modules()->get( AccountsModule::ID );

		if ( $accounts instanceof AccountsModule && $this->plugin()->modules()->is_active( AccountsModule::ID ) ) {
			return $accounts->gate()->is_blocked();
		}

		// Without that module, fall back to the company's own standing.
		$company = $this->companies()?->context()->acting_company_for( $user_id );

		return $company instanceof Company && ! $company->is_active();
	}

	/**
	 * Say in words who a rule prices for.
	 *
	 * A list of rules that reads as "company 3" is a list nobody audits, and
	 * the whole point of the admin screen is that a shop manager can check what
	 * their customers are being charged.
	 *
	 * @param PriceRule $rule The rule.
	 * @return string
	 */
	public function describe_scope( PriceRule $rule ): string {
		$description = match ( $rule->scope_type ) {
			PriceRule::SCOPE_EVERYONE => __( 'Everyone', 'wpfy-b2b-wholesale' ),
			PriceRule::SCOPE_VOLUME   => __( 'Everyone, at quantity', 'wpfy-b2b-wholesale' ),
			PriceRule::SCOPE_ROLE     => sprintf(
				/* translators: %s: a price tier name. */
				__( 'Tier: %s', 'wpfy-b2b-wholesale' ),
				$this->tiers()->label( $rule->scope_id )
			),
			PriceRule::SCOPE_CUSTOMER => $this->describe_customer( $rule->scope_id ),
			PriceRule::SCOPE_COMPANY  => $this->describe_company( $rule->scope_id ),
			default                   => $rule->scope_type,
		};

		/**
		 * Filters the human description of a rule's scope.
		 *
		 * @since 0.4.0
		 *
		 * @param string    $description The description.
		 * @param PriceRule $rule        The rule.
		 */
		return (string) apply_filters( 'ofbcore_price_rule_scope_description', $description, $rule );
	}

	/**
	 * Name a customer, or say the account has gone.
	 *
	 * @param string $scope_id Stored scope id.
	 * @return string
	 */
	private function describe_customer( string $scope_id ): string {
		$user = get_user_by( 'id', (int) $scope_id );

		return $user
			? $user->display_name . ' <' . $user->user_email . '>'
			: sprintf( /* translators: %s: a user id that no longer resolves. */ __( 'Missing customer #%s', 'wpfy-b2b-wholesale' ), $scope_id );
	}

	/**
	 * Name a company, or say the record has gone.
	 *
	 * @param string $scope_id Stored scope id.
	 * @return string
	 */
	private function describe_company( string $scope_id ): string {
		$company = $this->companies()?->companies()->find( (int) $scope_id );

		return $company instanceof Company
			? $company->name
			: sprintf( /* translators: %s: a company id that no longer resolves. */ __( 'Missing company #%s', 'wpfy-b2b-wholesale' ), $scope_id );
	}

	/**
	 * Forget every cached price.
	 *
	 * @return void
	 */
	public function flush_prices(): void {
		// `invalidate()` fires `ofbcore_price_rules_changed`, which flushes the
		// resolver's memo through the listener above. Doing it here as well
		// would only be a second route to the same place.
		$this->rules()->invalidate();
	}

	/**
	 * Drop the resolver's per-request memo.
	 *
	 * @return void
	 */
	public function flush_memo(): void {
		$this->resolver()->flush();
	}

	/**
	 * Remove a deleted company's negotiated prices.
	 *
	 * @param Company $company The company that was removed.
	 * @return void
	 */
	public function on_company_deleted( Company $company ): void {
		$removed = $this->rules()->delete_by_scope( PriceRule::SCOPE_COMPANY, (string) $company->id );

		if ( $removed > 0 ) {
			$this->logger()->info(
				'Price rules removed with their company.',
				array(
					'company' => $company->id,
					'rules'   => $removed,
				)
			);
		}
	}

	/**
	 * Remove a deleted account's negotiated prices.
	 *
	 * @param int $user_id Deleted user id.
	 * @return void
	 */
	public function on_user_deleted( int $user_id ): void {
		$this->rules()->delete_by_scope( PriceRule::SCOPE_CUSTOMER, (string) $user_id );
	}

	/**
	 * Rule repository.
	 *
	 * @return PriceRuleRepository
	 */
	public function rules(): PriceRuleRepository {
		if ( null === $this->rules ) {
			/**
			 * Filters the price rule repository implementation.
			 *
			 * @since 0.4.0
			 *
			 * @param PriceRuleRepository $repository Repository instance.
			 */
			$this->rules = apply_filters(
				'ofbcore_price_rule_repository',
				new WpdbPriceRuleRepository( $this->plugin()->tables(), $this->plugin()->logger() )
			);
		}

		return $this->rules;
	}

	/**
	 * Cached rule index.
	 *
	 * @return RuleIndex
	 */
	public function index(): RuleIndex {
		if ( null === $this->index ) {
			$this->index = new RuleIndex( $this->rules(), $this->plugin()->logger() );
		}

		return $this->index;
	}

	/**
	 * Price resolver.
	 *
	 * @return PriceResolver
	 */
	public function resolver(): PriceResolver {
		if ( null === $this->resolver ) {
			$this->resolver = new PriceResolver( $this->index(), $this->tiers(), $this->companies() );
		}

		return $this->resolver;
	}

	/**
	 * Price tier registry.
	 *
	 * @return PriceTiers
	 */
	public function tiers(): PriceTiers {
		if ( null === $this->tiers ) {
			$this->tiers = new PriceTiers( $this->plugin()->settings() );
		}

		return $this->tiers;
	}

	/**
	 * The Companies module, if it is active.
	 *
	 * @return CompaniesModule|null
	 */
	public function companies(): ?CompaniesModule {
		$module = $this->plugin()->modules()->get( CompaniesModule::ID );

		return $module instanceof CompaniesModule ? $module : null;
	}

	/**
	 * Template loader.
	 *
	 * @return TemplateLoader
	 */
	public function templates(): TemplateLoader {
		return $this->plugin()->templates();
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->plugin()->logger();
	}
}
