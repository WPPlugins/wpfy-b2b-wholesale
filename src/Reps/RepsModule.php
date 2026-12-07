<?php
/**
 * Rep ordering module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Reps;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\CompanyContext;
use OFB\Core\Companies\CompanyPermissions;
use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Quotes\QuotesModule;
use OFB\Core\Reps\Frontend\Banner;
use OFB\Core\Reps\Frontend\Switcher;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Ordering on a customer's behalf.
 *
 * A trade counter runs on the telephone. The customer rings, the rep types the
 * order in, and it has to end up priced at that customer's rates, against that
 * customer's credit, in that customer's order history — while still being
 * traceable to the person who typed it.
 *
 * Almost none of that is built here. {@see CompanyContext} answered "which
 * company is this person acting for" in Phase 1, and every module since has
 * asked it rather than reading the tables — so pricing, quotes, the order pad
 * and net terms all followed a rep into a switched context without a line of
 * change. What this module adds is the switch itself, a reminder that it is on,
 * and the record of who did what.
 *
 * The permission boundary is likewise inherited rather than invented:
 * {@see CompanyContext::rep_context_permissions()} lists what a switched rep
 * may do, and company administration is deliberately not in it.
 */
final class RepsModule extends AbstractModule implements ProvidesSettings, ProvidesAssets {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'reps';

	/**
	 * Whether the banner has already been rendered this request.
	 *
	 * @var bool
	 */
	private bool $banner_rendered = false;

	/**
	 * The switching service.
	 *
	 * @var RepSession|null
	 */
	private ?RepSession $session = null;

	/**
	 * The switcher screen.
	 *
	 * @var Switcher|null
	 */
	private ?Switcher $switcher = null;

	/**
	 * Order attribution.
	 *
	 * @var Attribution|null
	 */
	private ?Attribution $attribution = null;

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
		return __( 'Rep ordering', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Lets staff order on a customer’s behalf at that customer’s prices, with a standing reminder of whose account they are in and both names on every order.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * A rep switches into a company; without that module there is nothing to
	 * switch into.
	 */
	public function dependencies(): array {
		return array( CompaniesModule::ID );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		// CompanyContext stores the switched context but fails closed without
		// this: a rep left switched in when this module is turned off would
		// otherwise keep seeing another company's prices, with no banner and
		// no way out.
		add_filter( 'ofbcore_rep_switching_available', '__return_true' );

		$this->switcher()->register();
		$this->attribution()->register();

		( new Banner( $this ) )->register();
	}

	/**
	 * {@inheritDoc}
	 */
	public function assets(): array {
		return array(
			'styles' => array(
				'src'     => 'css/reps.css',
				'context' => 'both',
				'deps'    => array( 'ofbcore-core' ),
			),
			// Visual layer, dropped with the rest of the skin. The banner's
			// visibility floor stays in reps.css and is unaffected.
			'skin'   => array(
				'src'     => 'css/reps-skin.css',
				'context' => 'both',
				'deps'    => array( 'ofbcore-reps-styles' ),
				'skin'    => true,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'switching',
				__( 'Ordering for a customer', 'wpfy-b2b-wholesale' ),
				__( 'Who may do it is a capability — ofbcore_order_as_customer — held by administrators and shop managers by default, and grantable to any role a project invents. What a rep may do once switched is fixed in code, because a switch that could hand over account management would be a way around the company’s own permission grid.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'clear_cart',
						Field::TYPE_CHECKBOX,
						__( 'Empty the basket when switching', 'wpfy-b2b-wholesale' ),
						__( 'Strongly recommended. A basket carried across a switch is priced for the wrong customer and can be checked out against the wrong credit account.', 'wpfy-b2b-wholesale' ),
						true
					),
					new Field(
						'note_on_order',
						Field::TYPE_CHECKBOX,
						__( 'Add an order note naming the rep', 'wpfy-b2b-wholesale' ),
						__( 'The attribution is stored on the order either way; this also writes it into the order’s notes, where it shows in the customer-facing history.', 'wpfy-b2b-wholesale' ),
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
				'clear_cart'    => true,
				'note_on_order' => true,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Whether the basket is emptied on a switch.
	 *
	 * @return bool
	 */
	public function clears_cart(): bool {
		return (bool) $this->setting( 'clear_cart', true );
	}

	/**
	 * Whether an order note records the rep.
	 *
	 * @return bool
	 */
	public function notes_on_order(): bool {
		return (bool) $this->setting( 'note_on_order', true );
	}

	/**
	 * Note that the banner has already gone out this request.
	 *
	 * @param bool|null $rendered Set when writing.
	 * @return bool
	 */
	public function rendered_banner( ?bool $rendered = null ): bool {
		if ( null !== $rendered ) {
			$this->banner_rendered = $rendered;
		}

		return $this->banner_rendered;
	}

	/**
	 * What a switched rep may do, in words.
	 *
	 * @return string[]
	 */
	public function allowed_labels(): array {
		$labels = CompanyPermissions::all();

		return array_values(
			array_map(
				static fn( string $slug ): string => (string) ( $labels[ $slug ] ?? $slug ),
				CompanyContext::rep_context_permissions()
			)
		);
	}

	/**
	 * What a switched rep does not gain, in words.
	 *
	 * @return string[]
	 */
	public function withheld_labels(): array {
		$labels = CompanyPermissions::all();

		return array_values(
			array_map(
				static fn( string $slug ): string => (string) ( $labels[ $slug ] ?? $slug ),
				Attribution::withheld_permissions()
			)
		);
	}

	/**
	 * The switching service.
	 *
	 * @return RepSession
	 */
	public function session(): RepSession {
		if ( null === $this->session ) {
			$this->session = new RepSession( $this );
		}

		return $this->session;
	}

	/**
	 * The switcher screen.
	 *
	 * @return Switcher
	 */
	public function switcher(): Switcher {
		if ( null === $this->switcher ) {
			$this->switcher = new Switcher( $this );
		}

		return $this->switcher;
	}

	/**
	 * Order attribution.
	 *
	 * @return Attribution
	 */
	public function attribution(): Attribution {
		if ( null === $this->attribution ) {
			$this->attribution = new Attribution( $this );
		}

		return $this->attribution;
	}

	/**
	 * Company context resolution.
	 *
	 * @return CompanyContext|null
	 */
	public function context(): ?CompanyContext {
		return $this->companies()?->context();
	}

	/**
	 * The Companies module.
	 *
	 * @return CompaniesModule|null
	 */
	public function companies(): ?CompaniesModule {
		$module = $this->plugin()->modules()->get( CompaniesModule::ID );

		return $module instanceof CompaniesModule ? $module : null;
	}

	/**
	 * The Quotes module, if it is active.
	 *
	 * @return QuotesModule|null
	 */
	public function quotes(): ?QuotesModule {
		$module = $this->plugin()->modules()->get( QuotesModule::ID );

		if ( ! $module instanceof QuotesModule || ! $this->plugin()->modules()->is_active( QuotesModule::ID ) ) {
			return null;
		}

		return $module;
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
