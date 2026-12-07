<?php
/**
 * Accounts and registration module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Accounts\Admin\RegistrationsScreen;
use OFB\Core\Accounts\Migrations\Migration0002CompanyAdminNotes;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Contracts\ProvidesRoles;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Support\Mailer;
use OFB\Core\Template\TemplateLoader;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * How a company gets an account in the first place.
 *
 * Registration with a customer-type choice, a holding state for anyone whose
 * company has not been vetted yet, and the screen a shop manager uses to let
 * them in or turn them away.
 *
 * Someone invited into an existing company never passes through any of it: the
 * company was vetted when it registered, so there is nothing left to approve.
 */
final class AccountsModule extends AbstractModule implements ProvidesCapabilities, ProvidesRoles, ProvidesSettings, ProvidesMigrations {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'accounts';

	/**
	 * Capability required to approve or reject a registration.
	 */
	public const CAP_APPROVE = 'ofbcore_approve_registrations';

	/**
	 * The role a company user holds while their company is unapproved.
	 */
	public const PENDING_ROLE = 'ofbcore_pending_customer';

	/**
	 * Registration emails.
	 *
	 * @var AccountMailer|null
	 */
	private ?AccountMailer $mailer = null;

	/**
	 * Approval service.
	 *
	 * @var ApprovalManager|null
	 */
	private ?ApprovalManager $approvals = null;

	/**
	 * Ordering gate.
	 *
	 * @var OrderingGate|null
	 */
	private ?OrderingGate $gate = null;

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
		return __( 'Accounts and registration', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Lets a company register for an account, holds it until someone approves it, and stops it ordering in the meantime.', 'wpfy-b2b-wholesale' );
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

		( new RegistrationForm( $this ) )->register();
		( new RegistrationHandler( $this ) )->register();
		$this->gate()->register();

		if ( is_admin() ) {
			( new RegistrationsScreen( $this ) )->register();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function capabilities(): array {
		return array(
			self::CAP_APPROVE              => array( 'administrator', 'shop_manager' ),

			// Everybody who is allowed to buy, which is everybody except the
			// holding role below. Guests are unaffected: they have no role at
			// all and the gate never looks at them.
			OrderingGate::CAP_PLACE_ORDERS => array( 'administrator', 'shop_manager', 'customer', 'subscriber', 'contributor', 'author', 'editor' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function roles(): array {
		return array(
			self::PENDING_ROLE => array(
				'label'        => __( 'Customer (pending approval)', 'wpfy-b2b-wholesale' ),
				'clone'        => 'customer',
				'fallback'     => 'customer',
				'capabilities' => array(
					// The whole point of the role: everything a customer can
					// do, except buy.
					OrderingGate::CAP_PLACE_ORDERS => false,
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array( Migration0002CompanyAdminNotes::class );
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'registration',
				__( 'Company registration', 'wpfy-b2b-wholesale' ),
				__( 'These apply to someone registering a new company. A person invited into a company that already exists never sees any of it.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'require_tax_id',
						Field::TYPE_CHECKBOX,
						__( 'Require a tax or VAT number', 'wpfy-b2b-wholesale' ),
						__( 'Turn this off if you trade with companies that will not have one.', 'wpfy-b2b-wholesale' ),
						true
					),
					new Field(
						'auto_approve',
						Field::TYPE_CHECKBOX,
						__( 'Approve new companies automatically', 'wpfy-b2b-wholesale' ),
						__( 'Off by default. With this on, anyone who fills in the form can order immediately and on your terms — only use it if something else is vetting them.', 'wpfy-b2b-wholesale' ),
						false
					),
				)
			),
			new Section(
				'notifications',
				__( 'Notifications', 'wpfy-b2b-wholesale' ),
				__( 'The applicant is always told when their registration is received, approved or rejected.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'notify_admin',
						Field::TYPE_CHECKBOX,
						__( 'Email the shop when a company registers', 'wpfy-b2b-wholesale' ),
						__( 'Otherwise nothing tells you a registration is waiting.', 'wpfy-b2b-wholesale' ),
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
				'require_tax_id' => true,
				'auto_approve'   => false,
				'notify_admin'   => true,
				'admin_email'    => '',
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Put an account into the holding role.
	 *
	 * Their existing roles are replaced, not added to, so nothing they held
	 * before can still carry the ordering capability.
	 *
	 * @param WP_User $user The account.
	 * @return void
	 */
	public function hold_account( WP_User $user ): void {
		if ( null === get_role( self::PENDING_ROLE ) ) {
			$this->logger()->error( 'Cannot hold account: the pending role does not exist.', array( 'user' => $user->ID ) );

			return;
		}

		// An administrator who registers a company is not demoted out of their
		// own site. That would be a spectacular way to lock someone out.
		if ( user_can( $user->ID, 'manage_options' ) ) {
			return;
		}

		$user->set_role( self::PENDING_ROLE );

		/**
		 * Fires when an account is put on hold pending approval.
		 *
		 * @since 0.3.0
		 *
		 * @param WP_User $user The account.
		 */
		do_action( 'ofbcore_account_held', $user );
	}

	/**
	 * Return a held account to a normal customer role.
	 *
	 * @param WP_User $user The account.
	 * @return void
	 */
	public function release_account( WP_User $user ): void {
		/**
		 * Filters the role a released account is given.
		 *
		 * @since 0.3.0
		 *
		 * @param string  $role Role slug.
		 * @param WP_User $user The account.
		 */
		$role = (string) apply_filters( 'ofbcore_released_account_role', 'customer', $user );

		if ( null === get_role( $role ) ) {
			$role = 'customer';
		}

		$user->set_role( $role );

		/**
		 * Fires when a held account is released.
		 *
		 * @since 0.3.0
		 *
		 * @param WP_User $user The account.
		 */
		do_action( 'ofbcore_account_released', $user );
	}

	/**
	 * Whether a tax number is required at registration.
	 *
	 * @return bool
	 */
	public function tax_id_required(): bool {
		return (bool) $this->setting( 'require_tax_id', true );
	}

	/**
	 * Whether new companies skip the approval queue.
	 *
	 * @return bool
	 */
	public function auto_approve(): bool {
		return (bool) $this->setting( 'auto_approve', false );
	}

	/**
	 * Whether the shop is emailed about new registrations.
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
		 * Filters the address registration notifications are sent to.
		 *
		 * @since 0.3.0
		 *
		 * @param string $address Email address.
		 */
		return (string) apply_filters( 'ofbcore_registration_admin_email', $address );
	}

	/**
	 * The Companies module, if it is active.
	 *
	 * This module declares Companies as a dependency, so it will be — but a
	 * filter can still deactivate one module and not the other, and a null
	 * check is cheaper than a fatal on a client's storefront.
	 *
	 * @return CompaniesModule|null
	 */
	public function companies(): ?CompaniesModule {
		$module = $this->plugin()->modules()->get( CompaniesModule::ID );

		return $module instanceof CompaniesModule ? $module : null;
	}

	/**
	 * Registration emails.
	 *
	 * @return AccountMailer
	 */
	public function mailer(): AccountMailer {
		if ( null === $this->mailer ) {
			$this->mailer = new AccountMailer( $this->plugin()->mailer() );
		}

		return $this->mailer;
	}

	/**
	 * Approval service.
	 *
	 * @return ApprovalManager|null
	 */
	public function approvals(): ?ApprovalManager {
		$companies = $this->companies();

		if ( null === $companies ) {
			return null;
		}

		if ( null === $this->approvals ) {
			$this->approvals = new ApprovalManager( $this, $companies );
		}

		return $this->approvals;
	}

	/**
	 * Ordering gate.
	 *
	 * @return OrderingGate
	 */
	public function gate(): OrderingGate {
		if ( null === $this->gate ) {
			$this->gate = new OrderingGate( $this->companies(), $this->templates() );
		}

		return $this->gate;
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

	/**
	 * Outgoing mail.
	 *
	 * @return Mailer
	 */
	public function post(): Mailer {
		return $this->plugin()->mailer();
	}
}
