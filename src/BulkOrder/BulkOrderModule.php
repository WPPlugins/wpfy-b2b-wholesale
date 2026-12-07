<?php
/**
 * Bulk order module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\BulkOrder;

use OFB\Core\Accounts\AccountsModule;
use OFB\Core\BulkOrder\Frontend\OrderPad;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Pricing\PricingModule;
use OFB\Core\Quotes\QuotesModule;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Ordering by part number, for people who already know what they want.
 *
 * A trade customer reordering their monthly consumables does not browse. They
 * have a list — in a spreadsheet, in their own ERP, or in their head — and
 * every click through a catalogue is friction between them and a repeat order.
 * This is the pad they type it into.
 *
 * Owns no data of its own, and adds no tables. Everything it does is composed
 * from modules that already exist: prices come from Phase 3's resolver,
 * over-threshold lines go to Phase 4's quote basket through Phase 4's own
 * router, and the rest goes in WooCommerce's cart. That is deliberate — a
 * second pricing path or a second threshold rule would be a second place for
 * the same bug.
 */
final class BulkOrderModule extends AbstractModule implements ProvidesSettings, ProvidesAssets {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'bulk_order';

	/**
	 * Open to anyone who can reach the page.
	 */
	public const ACCESS_EVERYONE = 'everyone';

	/**
	 * Signed-in customers only.
	 */
	public const ACCESS_LOGGED_IN = 'logged_in';

	/**
	 * Signed in, and allowed to order.
	 */
	public const ACCESS_APPROVED = 'approved';

	/**
	 * The page this module needs, as setting key => shortcode.
	 */
	private const PAGES = array( 'page_id' => 'ofbcore_bulk_order' );

	/**
	 * Line resolution.
	 *
	 * @var LineResolver|null
	 */
	private ?LineResolver $resolver = null;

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
		return __( 'Bulk order', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'A pad for ordering by part number — typed a row at a time or pasted in from a spreadsheet — priced as that customer would be priced, with over-threshold lines sent to a quote instead of the cart.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Nothing hard. Prices fall back to WooCommerce's own when Pricing is off,
	 * and a store with Quotes switched off simply has no thresholds to route
	 * on. Requiring either would stop a shop using the pad on its own.
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		( new OrderPad( $this ) )->register();

		add_action( 'admin_init', array( $this, 'ensure_pages' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function assets(): array {
		return array(
			'styles' => array(
				'src'       => 'css/bulk-order.css',
				'context'   => 'frontend',
				'deps'      => array( 'ofbcore-core' ),
				'condition' => array( $this, 'is_pad_request' ),
			),
			// Visual layer, dropped with the rest of the skin. Same condition
			// as the structural sheet, so it stays off every other page.
			'skin'   => array(
				'src'       => 'css/bulk-order-skin.css',
				'context'   => 'frontend',
				'deps'      => array( 'ofbcore-bulk_order-styles', 'ofbcore-skin' ),
				'skin'      => true,
				'condition' => array( $this, 'is_pad_request' ),
			),
			'script' => array(
				'src'       => 'js/bulk-order.js',
				'context'   => 'frontend',
				'deps'      => array( 'ofbcore-app' ),
				'condition' => array( $this, 'is_pad_request' ),
				'object'    => 'ofbCoreBulkOrder',
				'localize'  => array( $this, 'script_data' ),
			),
		);
	}

	/**
	 * Whether this request is the bulk order pad.
	 *
	 * The pad's assets are worthless on every other page of the site, and a
	 * shop that has switched the module on should not pay for them on its home
	 * page.
	 *
	 * @return bool
	 */
	public function is_pad_request(): bool {
		$page_id = (int) $this->setting( 'page_id', 0 );

		$is_pad = $page_id > 0 && is_page( $page_id );

		/**
		 * Filters whether the bulk order pad's assets load on this request.
		 *
		 * A theme that puts the shortcode somewhere else — a widget, a block
		 * template, its own page — says so here.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $is_pad Whether this request shows the pad.
		 */
		return (bool) apply_filters( 'ofbcore_is_bulk_order_request', $is_pad );
	}

	/**
	 * Data the pad's script needs.
	 *
	 * @return array<string, mixed>
	 */
	public function script_data(): array {
		return array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'action'    => OrderPad::LOOKUP_ACTION,
			'nonce'     => wp_create_nonce( OrderPad::LOOKUP_ACTION ),
			'maxRows'   => $this->max_rows(),
			'strings'   => array(
				'looking'  => __( 'Looking…', 'wpfy-b2b-wholesale' ),
				'addRow'   => __( 'Add another row', 'wpfy-b2b-wholesale' ),
				'rowLimit' => sprintf(
					/* translators: %s: the largest number of rows the pad takes. */
					__( 'This pad takes %s rows at a time.', 'wpfy-b2b-wholesale' ),
					number_format_i18n( $this->max_rows() )
				),
			),
			'quoteWord' => __( 'To be quoted', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'pad',
				__( 'The order pad', 'wpfy-b2b-wholesale' ),
				__( 'Where a customer types part numbers straight in. What a line costs, and whether it can be bought at all, is decided by Pricing and Quotes — this is only the way in.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'access',
						Field::TYPE_SELECT,
						__( 'Who can use it', 'wpfy-b2b-wholesale' ),
						__( 'Ordering by part number suits people who already have an account. Leaving it open to everyone is fine on a store that sells to the public too.', 'wpfy-b2b-wholesale' ),
						self::ACCESS_LOGGED_IN,
						self::access_modes()
					),
					new Field(
						'rows',
						Field::TYPE_NUMBER,
						__( 'Empty rows to start with', 'wpfy-b2b-wholesale' ),
						__( 'More appear as they are filled in.', 'wpfy-b2b-wholesale' ),
						5,
						array(),
						array(
							'min'  => 1,
							'max'  => 50,
							'step' => 1,
						)
					),
					new Field(
						'max_rows',
						Field::TYPE_NUMBER,
						__( 'Most rows in one go', 'wpfy-b2b-wholesale' ),
						__( 'Applies to typed rows and to uploaded files. A limit here is what stops one enormous spreadsheet tying up the site.', 'wpfy-b2b-wholesale' ),
						200,
						array(),
						array(
							'min'  => 1,
							'max'  => 2000,
							'step' => 1,
						)
					),
					new Field(
						'max_line_qty',
						Field::TYPE_NUMBER,
						__( 'Largest quantity on one line', 'wpfy-b2b-wholesale' ),
						__( 'Zero for no limit. A typo of an extra zero is common on a pad like this, and it is much cheaper to catch here than in the warehouse.', 'wpfy-b2b-wholesale' ),
						100000,
						array(),
						array(
							'min'  => 0,
							'step' => 1,
						)
					),
				)
			),
			new Section(
				'upload',
				__( 'Uploading a file', 'wpfy-b2b-wholesale' ),
				__( 'A purchasing department that already has its order in a spreadsheet should not have to retype it.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'allow_csv',
						Field::TYPE_CHECKBOX,
						__( 'Let customers upload a CSV', 'wpfy-b2b-wholesale' ),
						__( 'The file is read into the pad for checking, never straight into the cart, so nothing is bought that the customer has not seen priced.', 'wpfy-b2b-wholesale' ),
						true
					),
				)
			),
		);
	}

	/**
	 * The access modes, labelled.
	 *
	 * @return array<string, string>
	 */
	public static function access_modes(): array {
		return array(
			self::ACCESS_EVERYONE  => __( 'Anyone', 'wpfy-b2b-wholesale' ),
			self::ACCESS_LOGGED_IN => __( 'Signed-in customers', 'wpfy-b2b-wholesale' ),
			self::ACCESS_APPROVED  => __( 'Signed-in customers who are approved to order', 'wpfy-b2b-wholesale' ),
		);
	}

	/**
	 * The mode identifiers, without translating anything.
	 *
	 * @return string[]
	 */
	public static function access_keys(): array {
		return array( self::ACCESS_EVERYONE, self::ACCESS_LOGGED_IN, self::ACCESS_APPROVED );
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
				'access'       => self::ACCESS_LOGGED_IN,
				'rows'         => 5,
				'max_rows'     => 200,
				'max_line_qty' => 100000,
				'allow_csv'    => true,
				'page_id'      => 0,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Create the page this module needs, if it is not there.
	 *
	 * @return void
	 */
	public function ensure_pages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->plugin()->settings();
		$changed  = false;

		foreach ( self::PAGES as $key => $shortcode ) {
			$page_id = (int) $this->setting( $key, 0 );

			if ( $page_id > 0 && 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id ) ) {
				continue;
			}

			$new_id = wp_insert_post(
				array(
					'post_title'     => __( 'Quick order', 'wpfy-b2b-wholesale' ),
					'post_content'   => '[' . $shortcode . ']',
					'post_status'    => 'publish',
					'post_type'      => 'page',
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
				)
			);

			if ( is_wp_error( $new_id ) || 0 === $new_id ) {
				continue;
			}

			$settings->set( self::ID . '.' . $key, (int) $new_id );

			$changed = true;
		}

		if ( $changed ) {
			$settings->save();
			$settings->flush();
		}
	}

	/**
	 * The pad's page.
	 *
	 * @return string
	 */
	public function pad_url(): string {
		$page_id = (int) $this->setting( 'page_id', 0 );

		return $page_id > 0 ? (string) get_permalink( $page_id ) : home_url( '/' );
	}

	/**
	 * Whether the current visitor may use the pad.
	 *
	 * @return bool
	 */
	public function can_use(): bool {
		$mode    = $this->access_mode();
		$user_id = get_current_user_id();
		$allowed = true;

		if ( self::ACCESS_EVERYONE !== $mode ) {
			$allowed = $user_id > 0;

			if ( $allowed && self::ACCESS_APPROVED === $mode ) {
				$allowed = ! $this->ordering_blocked();
			}
		}

		/**
		 * Filters whether the current visitor may use the bulk order pad.
		 *
		 * @since 0.6.0
		 *
		 * @param bool   $allowed Whether they may.
		 * @param int    $user_id Current user id, or 0 for a guest.
		 * @param string $mode    The access mode in force.
		 */
		return (bool) apply_filters( 'ofbcore_can_bulk_order', $allowed, $user_id, $mode );
	}

	/**
	 * Why the pad is unavailable, for showing to the customer.
	 *
	 * @return string
	 */
	public function unavailable_reason(): string {
		$reason = get_current_user_id() > 0
			? __( 'Ordering by part number is available once your account is approved.', 'wpfy-b2b-wholesale' )
			: __( 'Please sign in to order by part number.', 'wpfy-b2b-wholesale' );

		if ( get_current_user_id() > 0 && $this->ordering_blocked() ) {
			$accounts = $this->accounts();

			if ( $accounts instanceof AccountsModule ) {
				$reason = $accounts->gate()->reason();
			}
		}

		/**
		 * Filters the message shown to someone who cannot use the pad.
		 *
		 * @since 0.6.0
		 *
		 * @param string $reason The message.
		 */
		return (string) apply_filters( 'ofbcore_bulk_order_unavailable_message', $reason );
	}

	/**
	 * The access mode in force.
	 *
	 * @return string
	 */
	public function access_mode(): string {
		$mode = (string) $this->setting( 'access', self::ACCESS_LOGGED_IN );

		return in_array( $mode, self::access_keys(), true ) ? $mode : self::ACCESS_LOGGED_IN;
	}

	/**
	 * Empty rows the pad starts with.
	 *
	 * @return int
	 */
	public function starting_rows(): int {
		return max( 1, min( 50, (int) $this->setting( 'rows', 5 ) ) );
	}

	/**
	 * Most rows accepted in one go.
	 *
	 * @return int
	 */
	public function max_rows(): int {
		return max( 1, (int) $this->setting( 'max_rows', 200 ) );
	}

	/**
	 * Largest quantity accepted on one line.
	 *
	 * @return int
	 */
	public function max_line_quantity(): int {
		return max( 0, (int) $this->setting( 'max_line_qty', 100000 ) );
	}

	/**
	 * Whether customers may upload a file.
	 *
	 * @return bool
	 */
	public function allows_csv(): bool {
		return (bool) $this->setting( 'allow_csv', true );
	}

	/**
	 * Whether prices are hidden from this visitor.
	 *
	 * @return bool
	 */
	public function prices_hidden(): bool {
		return function_exists( 'ofbcore_prices_hidden' ) && ofbcore_prices_hidden();
	}

	/**
	 * Whether this user is barred from ordering.
	 *
	 * @return bool
	 */
	private function ordering_blocked(): bool {
		$accounts = $this->accounts();

		return $accounts instanceof AccountsModule && $accounts->gate()->is_blocked();
	}

	/**
	 * Line resolution.
	 *
	 * @return LineResolver
	 */
	public function resolver(): LineResolver {
		if ( null === $this->resolver ) {
			$this->resolver = new LineResolver( $this );
		}

		return $this->resolver;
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
	 * The Pricing module, if it is active.
	 *
	 * @return PricingModule|null
	 */
	public function pricing(): ?PricingModule {
		$module = $this->plugin()->modules()->get( PricingModule::ID );

		if ( ! $module instanceof PricingModule || ! $this->plugin()->modules()->is_active( PricingModule::ID ) ) {
			return null;
		}

		return $module;
	}

	/**
	 * The Accounts module, if it is active.
	 *
	 * @return AccountsModule|null
	 */
	public function accounts(): ?AccountsModule {
		$module = $this->plugin()->modules()->get( AccountsModule::ID );

		if ( ! $module instanceof AccountsModule || ! $this->plugin()->modules()->is_active( AccountsModule::ID ) ) {
			return null;
		}

		return $module;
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
