<?php
/**
 * Companies module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Companies\Contracts\CompanyRepository;
use OFB\Core\Companies\Contracts\CompanyUserRepository;
use OFB\Core\Companies\Frontend\CompanyOrders;
use OFB\Core\Companies\Frontend\InviteHandler;
use OFB\Core\Companies\Frontend\MyCompanyPage;
use OFB\Core\Companies\Migrations\Migration0001Companies;
use OFB\Core\Companies\Repositories\WpdbCompanyRepository;
use OFB\Core\Companies\Repositories\WpdbCompanyUserRepository;
use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;

defined( 'ABSPATH' ) || exit;

/**
 * The foundation module. Every later phase reads from this one.
 *
 * Companies, the people attached to them, what those people are allowed to do,
 * and the two questions — "whose company is this?" and "may they act for it?" —
 * that every other module asks before it does anything.
 */
final class CompaniesModule extends AbstractModule implements ProvidesCapabilities, ProvidesSettings, ProvidesMigrations, ProvidesAssets {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'companies';

	public const CAP_MANAGE = 'ofbcore_manage_companies';
	public const CAP_VIEW   = 'ofbcore_view_companies';

	/**
	 * Company repository.
	 *
	 * @var CompanyRepository|null
	 */
	private ?CompanyRepository $companies = null;

	/**
	 * Membership repository.
	 *
	 * @var CompanyUserRepository|null
	 */
	private ?CompanyUserRepository $memberships = null;

	/**
	 * Permission matrix.
	 *
	 * @var PermissionMatrix|null
	 */
	private ?PermissionMatrix $matrix = null;

	/**
	 * Context resolver.
	 *
	 * @var CompanyContext|null
	 */
	private ?CompanyContext $context = null;

	/**
	 * Write-side service.
	 *
	 * @var CompanyManager|null
	 */
	private ?CompanyManager $manager = null;

	/**
	 * Invitation mailer.
	 *
	 * @var InviteMailer|null
	 */
	private ?InviteMailer $mailer = null;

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
		return __( 'Companies', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Company records, the people attached to them, and what each of those people is allowed to do. Every other OFB module builds on this one.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		// A deleted WordPress account must not leave a membership behind that
		// still answers "yes" to a company permission check.
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ) );

		// The permission grid changes what the account area offers, so a save
		// has to drop the memoised copy rather than serve the old one.
		add_action( 'ofbcore_after_settings_save', array( $this, 'flush_matrix' ) );

		if ( is_admin() ) {
			( new CompanyAdmin( $this ) )->register();
		}

		( new MyCompanyPage( $this ) )->register();
		( new CompanyOrders( $this ) )->register();
		( new InviteHandler( $this ) )->register();
	}

	/**
	 * {@inheritDoc}
	 */
	public function capabilities(): array {
		return array(
			self::CAP_MANAGE                      => array( 'administrator', 'shop_manager' ),
			self::CAP_VIEW                        => array( 'administrator', 'shop_manager' ),
			CompanyContext::CAP_ORDER_AS_CUSTOMER => array( 'administrator', 'shop_manager' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array( Migration0001Companies::class );
	}

	/**
	 * {@inheritDoc}
	 */
	public function assets(): array {
		return array(
			'styles' => array(
				'src'     => 'css/companies.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-core' ),
			),
			// Visual layer, dropped with the rest of the skin.
			'skin'   => array(
				'src'     => 'css/companies-skin.css',
				'context' => 'frontend',
				'deps'    => array( 'ofbcore-companies-styles', 'ofbcore-skin' ),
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
				'permissions',
				__( 'What each company role may do', 'wpfy-b2b-wholesale' ),
				__( 'Every permission check reads this grid at runtime, so a change here takes effect immediately and everywhere. The roles themselves are fixed in code; only what they are allowed to do is set here.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						PermissionMatrix::SETTING_KEY,
						'matrix',
						__( 'Role permissions', 'wpfy-b2b-wholesale' ),
						'',
						CompanyPermissions::defaults(),
						array(),
						array(),
						array( PermissionMatrix::class, 'sanitize_grid' ),
						array( $this, 'render_permission_grid' )
					),
				)
			),
			new Section(
				'account',
				__( 'Account area', 'wpfy-b2b-wholesale' ),
				__( 'A customer who does not belong to a company never sees any of this, whatever these settings say.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'show_my_company_page',
						Field::TYPE_CHECKBOX,
						__( 'Show a “My Company” page in the customer account area', 'wpfy-b2b-wholesale' ),
						__( 'Lists the company’s people and their roles. Owners can manage members from it.', 'wpfy-b2b-wholesale' ),
						true
					),
					new Field(
						'allow_owner_invites',
						Field::TYPE_CHECKBOX,
						__( 'Let company owners invite their own colleagues', 'wpfy-b2b-wholesale' ),
						__( 'Turn this off if you would rather add every company user yourself from the admin.', 'wpfy-b2b-wholesale' ),
						true
					),
				)
			),
		);
	}

	/**
	 * Render the role/permission grid.
	 *
	 * Supplied to the settings field as a custom renderer, so this module gets
	 * the control it needs without core growing a field type for it.
	 *
	 * @param string $name_prefix Form field name prefix.
	 * @param mixed  $value       Current grid.
	 * @return void
	 */
	public function render_permission_grid( string $name_prefix, mixed $value ): void {
		$name   = $name_prefix . '[' . PermissionMatrix::SETTING_KEY . ']';
		$matrix = $this->matrix()->all();

		echo '<div class="ofbcore-table-wrap"><table class="widefat striped ofbcore-permission-grid"><thead><tr>';
		printf( '<th scope="col">%s</th>', esc_html__( 'Permission', 'wpfy-b2b-wholesale' ) );

		foreach ( CompanyRoles::all() as $role_slug => $role ) {
			printf(
				'<th scope="col" style="text-align:center;"><span title="%1$s">%2$s</span></th>',
				esc_attr( CompanyRoles::description( $role_slug ) ),
				esc_html( (string) $role['label'] )
			);
		}

		echo '</tr></thead><tbody>';

		foreach ( CompanyPermissions::all() as $permission => $label ) {
			echo '<tr>';
			printf( '<th scope="row">%s</th>', esc_html( $label ) );

			foreach ( CompanyRoles::slugs() as $role_slug ) {
				$locked  = CompanyPermissions::is_locked( $role_slug, $permission );
				$checked = $locked || ! empty( $matrix[ $role_slug ][ $permission ] );

				echo '<td style="text-align:center;">';

				printf(
					'<input type="checkbox" name="%1$s[%2$s][%3$s]" value="1" %4$s %5$s aria-label="%6$s" />',
					esc_attr( $name ),
					esc_attr( $role_slug ),
					esc_attr( $permission ),
					checked( $checked, true, false ),
					$locked ? 'disabled' : '',
					esc_attr(
						sprintf(
							/* translators: 1: permission label, 2: role label. */
							__( '%1$s for %2$s', 'wpfy-b2b-wholesale' ),
							$label,
							CompanyRoles::label( $role_slug )
						)
					)
				);

				if ( $locked ) {
					printf(
						'<span class="ofbcore-sr-only">%s</span>',
						esc_html__( 'Always allowed', 'wpfy-b2b-wholesale' )
					);
				}

				echo '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody></table></div>';

		// A grid with every box unticked submits nothing at all, and an absent
		// key would be read as "leave the stored value alone" rather than as
		// "everything is off". This guarantees the key is always present.
		printf( '<input type="hidden" name="%s[__present]" value="1" />', esc_attr( $name ) );

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Greyed-out boxes cannot be changed: an owner who could not manage their own company would have no way back in.', 'wpfy-b2b-wholesale' )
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
				PermissionMatrix::SETTING_KEY => CompanyPermissions::defaults(),
				'show_my_company_page'        => true,
				'allow_owner_invites'         => true,
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Drop the memoised permission grid after a settings save.
	 *
	 * @return void
	 */
	public function flush_matrix(): void {
		$this->plugin()->settings()->flush();
		$this->matrix()->flush();
	}

	/**
	 * Remove a deleted account's memberships.
	 *
	 * @param int $user_id Deleted user id.
	 * @return void
	 */
	public function on_user_deleted( int $user_id ): void {
		foreach ( $this->memberships()->for_user( $user_id, false ) as $link ) {
			$this->memberships()->delete( $link->id );

			$this->plugin()->logger()->info(
				'Membership removed with its deleted user account.',
				array(
					'company' => $link->company_id,
					'user'    => $user_id,
				)
			);
		}
	}

	/**
	 * Whether the account area should offer the My Company page.
	 *
	 * @return bool
	 */
	public function account_page_enabled(): bool {
		return (bool) $this->setting( 'show_my_company_page', true );
	}

	/**
	 * Whether owners may invite their own colleagues.
	 *
	 * @return bool
	 */
	public function owner_invites_enabled(): bool {
		return (bool) $this->setting( 'allow_owner_invites', true );
	}

	/**
	 * Company repository.
	 *
	 * @return CompanyRepository
	 */
	public function companies(): CompanyRepository {
		if ( null === $this->companies ) {
			/**
			 * Filters the company repository implementation.
			 *
			 * Swapping storage — a custom table for something else — happens
			 * here and nowhere else.
			 *
			 * @since 0.2.0
			 *
			 * @param CompanyRepository $repository Repository instance.
			 */
			$this->companies = apply_filters(
				'ofbcore_company_repository',
				new WpdbCompanyRepository( $this->plugin()->tables(), $this->plugin()->logger() )
			);
		}

		return $this->companies;
	}

	/**
	 * Membership repository.
	 *
	 * @return CompanyUserRepository
	 */
	public function memberships(): CompanyUserRepository {
		if ( null === $this->memberships ) {
			/**
			 * Filters the company membership repository implementation.
			 *
			 * @since 0.2.0
			 *
			 * @param CompanyUserRepository $repository Repository instance.
			 */
			$this->memberships = apply_filters(
				'ofbcore_company_user_repository',
				new WpdbCompanyUserRepository( $this->plugin()->tables(), $this->plugin()->logger() )
			);
		}

		return $this->memberships;
	}

	/**
	 * Permission matrix.
	 *
	 * @return PermissionMatrix
	 */
	public function matrix(): PermissionMatrix {
		if ( null === $this->matrix ) {
			$this->matrix = new PermissionMatrix( $this->plugin()->settings() );
		}

		return $this->matrix;
	}

	/**
	 * Context resolver.
	 *
	 * @return CompanyContext
	 */
	public function context(): CompanyContext {
		if ( null === $this->context ) {
			$this->context = new CompanyContext( $this->companies(), $this->memberships(), $this->matrix() );
		}

		return $this->context;
	}

	/**
	 * Write-side service.
	 *
	 * @return CompanyManager
	 */
	public function manager(): CompanyManager {
		if ( null === $this->manager ) {
			$this->manager = new CompanyManager( $this->companies(), $this->memberships(), $this->plugin()->logger() );
		}

		return $this->manager;
	}

	/**
	 * Template loader.
	 *
	 * Exposed so this module's screens can render without reaching into the
	 * container, which is not theirs to hold.
	 *
	 * @return \OFB\Core\Template\TemplateLoader
	 */
	public function templates(): \OFB\Core\Template\TemplateLoader {
		return $this->plugin()->templates();
	}

	/**
	 * Logger.
	 *
	 * @return \OFB\Core\Support\Logger
	 */
	public function logger(): \OFB\Core\Support\Logger {
		return $this->plugin()->logger();
	}

	/**
	 * Outgoing mail.
	 *
	 * @return \OFB\Core\Support\Mailer
	 */
	public function post(): \OFB\Core\Support\Mailer {
		return $this->plugin()->mailer();
	}

	/**
	 * Invitation mailer.
	 *
	 * @return InviteMailer
	 */
	public function mailer(): InviteMailer {
		if ( null === $this->mailer ) {
			$this->mailer = new InviteMailer( $this->plugin()->mailer() );
		}

		return $this->mailer;
	}
}
