<?php
/**
 * Quotes module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Pricing\PricingModule;
use OFB\Core\Quotes\Admin\QuoteAdmin;
use OFB\Core\Quotes\Contracts\QuoteRepository;
use OFB\Core\Quotes\Frontend\BasketPage;
use OFB\Core\Quotes\Frontend\MyQuotesPage;
use OFB\Core\Quotes\Frontend\ProductButtons;
use OFB\Core\Quotes\Frontend\QuoteViewPage;
use OFB\Core\Quotes\Frontend\RequestPage;
use OFB\Core\Quotes\Migrations\Migration0004Quotes;
use OFB\Core\Quotes\Repositories\WpdbQuoteRepository;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Requests for a price, and the prices that come back.
 *
 * Line-item and non-catalogue requests, guest access by signed link, admin
 * quoting, and accept-to-order conversion. Deliberately not a negotiation
 * thread and not a BOQ parser: those are separate products, and the shape of
 * this one is "the seller quotes, the buyer accepts".
 */
final class QuotesModule extends AbstractModule implements ProvidesCapabilities, ProvidesSettings, ProvidesMigrations, ProvidesAssets {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'quotes';

	/**
	 * Capability required to work the quote queue.
	 */
	public const CAP_MANAGE = 'ofbcore_manage_quotes';

	/**
	 * Cron hook that expires quotes whose date has passed.
	 */
	public const EXPIRY_HOOK = 'ofbcore_expire_quotes';

	/**
	 * The pages this module needs, as setting key => shortcode.
	 */
	private const PAGES = array(
		'basket_page_id'  => 'ofbcore_quote_basket',
		'request_page_id' => 'ofbcore_quote_request',
		'view_page_id'    => 'ofbcore_quote',
	);

	/**
	 * Quote repository.
	 *
	 * @var QuoteRepository|null
	 */
	private ?QuoteRepository $quotes = null;

	/**
	 * The basket.
	 *
	 * @var QuoteBasket|null
	 */
	private ?QuoteBasket $basket = null;

	/**
	 * Write-side service.
	 *
	 * @var QuoteManager|null
	 */
	private ?QuoteManager $manager = null;

	/**
	 * Access rules.
	 *
	 * @var QuoteAccess|null
	 */
	private ?QuoteAccess $access = null;

	/**
	 * Emails.
	 *
	 * @var QuoteMailer|null
	 */
	private ?QuoteMailer $mailer = null;

	/**
	 * Threshold routing.
	 *
	 * @var ThresholdRouter|null
	 */
	private ?ThresholdRouter $router = null;

	/**
	 * Attachment storage.
	 *
	 * @var Attachments|null
	 */
	private ?Attachments $attachments = null;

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
		return __( 'Quotes', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Requests for a price — from the catalogue or in free text, from customers or guests — priced by you and accepted into a real order.', 'wpfy-b2b-wholesale' );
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

		$this->basket()->register();
		$this->attachments()->register();

		( new BasketPage( $this ) )->register();
		( new RequestPage( $this ) )->register();
		( new QuoteViewPage( $this ) )->register();
		( new MyQuotesPage( $this ) )->register();
		( new ProductButtons( $this ) )->register();

		add_action( self::EXPIRY_HOOK, array( $this, 'run_expiry_sweep' ) );
		add_action( 'admin_init', array( $this, 'ensure_pages' ) );
		add_action( 'admin_init', array( $this, 'ensure_cron' ) );

		if ( is_admin() ) {
			( new QuoteAdmin( $this ) )->register();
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
		return array( Migration0004Quotes::class );
	}

	/**
	 * {@inheritDoc}
	 */
	public function assets(): array {
		return array(
			'styles' => array(
				'src'     => 'css/quotes.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-core' ),
			),
			// Visual layer, dropped with the rest of the skin.
			'skin'   => array(
				'src'     => 'css/quotes-skin.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-quotes-styles', 'ofbcore-skin' ),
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
				'flow',
				__( 'How quoting works here', 'wpfy-b2b-wholesale' ),
				__( 'The statuses a quote moves through are fixed in code, because a wrong move here would strand real requests. What is set below is everything around them.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'expiry_days',
						Field::TYPE_NUMBER,
						__( 'Quotes are good for', 'wpfy-b2b-wholesale' ),
						__( 'Days. Used to fill in the expiry date when you price a quote; you can always change it on the quote itself.', 'wpfy-b2b-wholesale' ),
						14,
						array(),
						array(
							'min'  => 1,
							'max'  => 365,
							'step' => 1,
						)
					),
					new Field(
						'default_threshold',
						Field::TYPE_NUMBER,
						__( 'Quote anything ordered in quantities of', 'wpfy-b2b-wholesale' ),
						__( 'Store-wide. Zero turns it off. A product or a category can set its own, and the most specific wins.', 'wpfy-b2b-wholesale' ),
						0,
						array(),
						array(
							'min'  => 0,
							'step' => 1,
						)
					),
					new Field(
						'allow_guests',
						Field::TYPE_CHECKBOX,
						__( 'Let people request a quote without an account', 'wpfy-b2b-wholesale' ),
						__( 'They give an email address and get a link back to their quote. They can turn it into an account later, from that page.', 'wpfy-b2b-wholesale' ),
						true
					),
				)
			),
			new Section(
				'notifications',
				__( 'Notifications', 'wpfy-b2b-wholesale' ),
				__( 'The customer is always told when their request arrives, when it is priced, and when it expires.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'notify_admin',
						Field::TYPE_CHECKBOX,
						__( 'Email the shop about new requests and decisions', 'wpfy-b2b-wholesale' ),
						__( 'Otherwise nothing tells you a request is waiting.', 'wpfy-b2b-wholesale' ),
						true
					),
					new Field(
						'admin_email',
						Field::TYPE_EMAIL,
						__( 'Send those to', 'wpfy-b2b-wholesale' ),
						__( 'Leave empty to use the site’s own admin address.', 'wpfy-b2b-wholesale' ),
						''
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
				'expiry_days'       => 14,
				'default_threshold' => 0,
				'allow_guests'      => true,
				'notify_admin'      => true,
				'admin_email'       => '',
				'basket_page_id'    => 0,
				'request_page_id'   => 0,
				'view_page_id'      => 0,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Create the pages this module needs, if they are not there.
	 *
	 * Self-healing on purpose: a page deleted by accident stops the whole
	 * feature working, and the shop has no obvious way to tell why.
	 *
	 * @return void
	 */
	public function ensure_pages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$titles = array(
			'basket_page_id'  => __( 'Quote basket', 'wpfy-b2b-wholesale' ),
			'request_page_id' => __( 'Request a quote', 'wpfy-b2b-wholesale' ),
			'view_page_id'    => __( 'Your quote', 'wpfy-b2b-wholesale' ),
		);

		$settings = $this->plugin()->settings();
		$changed  = false;

		foreach ( self::PAGES as $key => $shortcode ) {
			$page_id = (int) $this->setting( $key, 0 );

			if ( $page_id > 0 && 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id ) ) {
				continue;
			}

			$new_id = wp_insert_post(
				array(
					'post_title'     => $titles[ $key ],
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
	 * Make sure the daily expiry sweep is scheduled.
	 *
	 * @return void
	 */
	public function ensure_cron(): void {
		if ( ! wp_next_scheduled( self::EXPIRY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::EXPIRY_HOOK );
		}
	}

	/**
	 * Expire everything that is past its date.
	 *
	 * @return void
	 */
	public function run_expiry_sweep(): void {
		$this->manager()->run_expiry_sweep();
	}

	/**
	 * The URL that shows a quote.
	 *
	 * @param Quote  $quote   The quote.
	 * @param string $raw_key A guest key, when the link is for somebody without an account.
	 * @return string
	 */
	public function quote_url( Quote $quote, string $raw_key = '' ): string {
		$page_id = (int) $this->setting( 'view_page_id', 0 );
		$base    = $page_id > 0 ? get_permalink( $page_id ) : home_url( '/' );

		$args = array( 'quote' => $quote->id );

		if ( '' !== $raw_key ) {
			$args['key'] = rawurlencode( $raw_key );
		}

		/**
		 * Filters the URL that shows a quote.
		 *
		 * @since 0.5.0
		 *
		 * @param string $url   The URL.
		 * @param Quote  $quote The quote.
		 */
		return (string) apply_filters( 'ofbcore_quote_url', add_query_arg( $args, (string) $base ), $quote );
	}

	/**
	 * The quote basket page.
	 *
	 * @return string
	 */
	public function basket_url(): string {
		$page_id = (int) $this->setting( 'basket_page_id', 0 );

		return $page_id > 0 ? (string) get_permalink( $page_id ) : home_url( '/' );
	}

	/**
	 * The non-catalogue request page.
	 *
	 * @return string
	 */
	public function request_url(): string {
		$page_id = (int) $this->setting( 'request_page_id', 0 );

		return $page_id > 0 ? (string) get_permalink( $page_id ) : home_url( '/' );
	}

	/**
	 * How long a quote is good for, in days.
	 *
	 * @return int
	 */
	public function expiry_days(): int {
		return max( 1, (int) $this->setting( 'expiry_days', 14 ) );
	}

	/**
	 * The store-wide quantity threshold.
	 *
	 * @return int
	 */
	public function default_threshold(): int {
		return max( 0, (int) $this->setting( 'default_threshold', 0 ) );
	}

	/**
	 * Whether people without an account may ask for a price.
	 *
	 * @return bool
	 */
	public function allows_guests(): bool {
		return (bool) $this->setting( 'allow_guests', true );
	}

	/**
	 * Whether this visitor may gather a quote basket at all.
	 *
	 * Asked before the button is drawn as well as before a line is accepted.
	 * Without it a signed-out visitor on a store with guest quoting switched off
	 * is invited to fill a basket, add free-text lines, and only discover at the
	 * very end that they were never allowed to send it — which reads as a broken
	 * shop rather than a closed door.
	 *
	 * @return bool
	 */
	public function can_gather(): bool {
		$can = is_user_logged_in() || $this->allows_guests();

		/**
		 * Filters whether the current visitor may build a quote basket.
		 *
		 * @since 0.10.0
		 *
		 * @param bool $can Whether they may.
		 */
		return (bool) apply_filters( 'ofbcore_can_gather_quote', $can );
	}

	/**
	 * Whether the shop hears about requests and decisions.
	 *
	 * @return bool
	 */
	public function notify_admin(): bool {
		return (bool) $this->setting( 'notify_admin', true );
	}

	/**
	 * Where shop notifications go.
	 *
	 * @return string
	 */
	public function admin_notification_address(): string {
		$address = sanitize_email( (string) $this->setting( 'admin_email', '' ) );

		if ( '' === $address || ! is_email( $address ) ) {
			$address = (string) get_option( 'admin_email' );
		}

		/**
		 * Filters the address quote notifications are sent to.
		 *
		 * @since 0.5.0
		 *
		 * @param string $address Email address.
		 */
		return (string) apply_filters( 'ofbcore_quote_admin_email', $address );
	}

	/**
	 * Quote repository.
	 *
	 * @return QuoteRepository
	 */
	public function quotes(): QuoteRepository {
		if ( null === $this->quotes ) {
			/**
			 * Filters the quote repository implementation.
			 *
			 * @since 0.5.0
			 *
			 * @param QuoteRepository $repository Repository instance.
			 */
			$this->quotes = apply_filters(
				'ofbcore_quote_repository',
				new WpdbQuoteRepository( $this->plugin()->tables(), $this->plugin()->logger() )
			);
		}

		return $this->quotes;
	}

	/**
	 * The basket.
	 *
	 * @return QuoteBasket
	 */
	public function basket(): QuoteBasket {
		if ( null === $this->basket ) {
			$this->basket = new QuoteBasket();
		}

		return $this->basket;
	}

	/**
	 * Write-side service.
	 *
	 * @return QuoteManager
	 */
	public function manager(): QuoteManager {
		if ( null === $this->manager ) {
			$this->manager = new QuoteManager( $this, $this->quotes(), $this->plugin()->logger() );
		}

		return $this->manager;
	}

	/**
	 * Access rules.
	 *
	 * @return QuoteAccess
	 */
	public function access(): QuoteAccess {
		if ( null === $this->access ) {
			$this->access = new QuoteAccess( $this, $this->companies() );
		}

		return $this->access;
	}

	/**
	 * Emails.
	 *
	 * @return QuoteMailer
	 */
	public function mailer(): QuoteMailer {
		if ( null === $this->mailer ) {
			$this->mailer = new QuoteMailer( $this, $this->plugin()->mailer() );
		}

		return $this->mailer;
	}

	/**
	 * Threshold routing.
	 *
	 * @return ThresholdRouter
	 */
	public function router(): ThresholdRouter {
		if ( null === $this->router ) {
			$this->router = new ThresholdRouter( $this );
		}

		return $this->router;
	}

	/**
	 * Attachment storage.
	 *
	 * @return Attachments
	 */
	public function attachments(): Attachments {
		if ( null === $this->attachments ) {
			$this->attachments = new Attachments( $this, $this->plugin()->logger() );
		}

		return $this->attachments;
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
	 * The Pricing module, if it is active.
	 *
	 * Used to pre-fill a quote with what the customer would pay today, which
	 * is where a seller starts from far more often than from a blank field.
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
