<?php
/**
 * Companies admin screens.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Admin;

use OFB\Core\Admin\Menu;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyUser;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Routing, form handling and notices for the Companies admin.
 *
 * Screens render; this decides which one, checks the capability and the nonce
 * before anything is written, and hands the actual work to
 * {@see \OFB\Core\Companies\CompanyManager}. No screen writes to a repository.
 */
final class CompanyAdmin {

	/**
	 * Submenu slug.
	 */
	public const PAGE_SLUG = 'ofb-core-companies';

	/**
	 * Nonce action for company writes.
	 */
	private const NONCE_COMPANY = 'ofbcore_company';

	/**
	 * Nonce action for membership writes.
	 */
	private const NONCE_MEMBER = 'ofbcore_company_member';

	/**
	 * Transient prefix for one-shot admin notices.
	 */
	private const NOTICE_TRANSIENT = 'ofbcore_notices_';

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * Wire the admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ofbcore_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );

		add_action( 'admin_post_ofbcore_save_company', array( $this, 'handle_save_company' ) );
		add_action( 'admin_post_ofbcore_delete_company', array( $this, 'handle_delete_company' ) );
		add_action( 'admin_post_ofbcore_company_member', array( $this, 'handle_member_action' ) );
	}

	/**
	 * Register the Companies submenu.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @return void
	 */
	public function add_page( string $parent_slug ): void {
		add_submenu_page(
			$parent_slug,
			__( 'Companies', 'wpfy-b2b-wholesale' ),
			__( 'Companies', 'wpfy-b2b-wholesale' ),
			CompaniesModule::CAP_VIEW,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Load this module's admin assets, on its own screens only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		$is_settings_page = 'toplevel_page_' . Menu::PARENT_SLUG === $hook_suffix;

		if ( ! str_contains( $hook_suffix, self::PAGE_SLUG ) && ! $is_settings_page ) {
			return;
		}

		wp_enqueue_style(
			'ofbcore-companies-admin',
			OFBCORE_URL . 'assets/css/companies-admin.css',
			array(),
			OFBCORE_VERSION
		);

		if ( $is_settings_page ) {
			return;
		}

		wp_enqueue_script(
			'ofbcore-companies-admin',
			OFBCORE_URL . 'assets/js/companies-admin.js',
			array(),
			OFBCORE_VERSION,
			array( 'in_footer' => true )
		);

		wp_localize_script(
			'ofbcore-companies-admin',
			'ofbCoreCompaniesAdmin',
			array(
				'confirmRemoveAddress' => __( 'Remove this shipping address?', 'wpfy-b2b-wholesale' ),
				'confirmRemoveMember'  => __( 'Remove this person from the company? Their orders are kept.', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * Render the current screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( CompaniesModule::CAP_VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		switch ( self::current_action() ) {
			case 'edit':
			case 'new':
				( new CompanyEditScreen( $this->module ) )->render( self::current_company_id() );
				break;

			case 'members':
				( new CompanyMembersScreen( $this->module ) )->render( self::current_company_id() );
				break;

			case 'delete':
				$this->render_delete_confirmation( self::current_company_id() );
				break;

			default:
				$this->render_list();
				break;
		}
	}

	/**
	 * Render the companies list.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$table = new CompanyListTable( $this->module );

		$table->prepare_items();

		echo '<div class="wrap ofbcore-admin">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Companies', 'wpfy-b2b-wholesale' ) );

		if ( current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			printf(
				' <a href="%1$s" class="page-title-action">%2$s</a>',
				esc_url( self::url( 'new' ) ),
				esc_html__( 'Add company', 'wpfy-b2b-wholesale' )
			);
		}

		echo '<hr class="wp-header-end" />';

		$table->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE_SLUG ) );

		$table->search_box( __( 'Search companies', 'wpfy-b2b-wholesale' ), 'ofbcore-company-search' );
		$table->display();

		echo '</form></div>';
	}

	/**
	 * Ask before destroying a company.
	 *
	 * Deleting a company takes its people and its negotiated terms with it, so
	 * it gets a confirmation screen and a POST rather than a link that acts on
	 * being followed.
	 *
	 * @param int $company_id Company id.
	 * @return void
	 */
	private function render_delete_confirmation( int $company_id ): void {
		if ( ! current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to delete companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_COMPANY . '_delete_' . $company_id );

		$company = $this->module->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			wp_die( esc_html__( 'That company no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$members = $this->module->memberships()->count_for_company( $company_id );

		echo '<div class="wrap ofbcore-admin">';
		printf( '<h1>%s</h1>', esc_html__( 'Delete company', 'wpfy-b2b-wholesale' ) );

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: company name, 2: number of people attached. */
					_n(
						'Deleting %1$s also removes %2$d person from it. Orders already placed are kept.',
						'Deleting %1$s also removes %2$d people from it. Orders already placed are kept.',
						$members,
						'wpfy-b2b-wholesale'
					),
					$company->name,
					$members
				)
			)
		);

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( self::NONCE_COMPANY );

		printf( '<input type="hidden" name="action" value="ofbcore_delete_company" />' );
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company_id );

		submit_button( __( 'Delete permanently', 'wpfy-b2b-wholesale' ), 'delete', 'submit', false );

		printf(
			' <a class="button button-secondary" href="%1$s">%2$s</a>',
			esc_url( self::url() ),
			esc_html__( 'Cancel', 'wpfy-b2b-wholesale' )
		);

		echo '</form></div>';
	}

	/**
	 * Store a company from the edit form.
	 *
	 * @return void
	 */
	public function handle_save_company(): void {
		if ( ! current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_COMPANY );

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;

		$company = $company_id > 0
			? $this->module->companies()->find( $company_id )
			: new Company();

		if ( ! $company instanceof Company ) {
			$this->redirect_with_error( new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) ), self::url() );
		}

		$company->name                  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$company->status                = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : Company::STATUS_ACTIVE;
		$company->tax_id                = isset( $_POST['tax_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['tax_id'] ) ) : '';
		$company->credit_limit          = isset( $_POST['credit_limit'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_POST['credit_limit'] ) ) : 0.0;
		$company->credit_used           = isset( $_POST['credit_used'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_POST['credit_used'] ) ) : 0.0;
		$company->default_price_tier_id = isset( $_POST['default_price_tier_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['default_price_tier_id'] ) ) : '';
		$company->payment_terms_days    = isset( $_POST['payment_terms_days'] ) ? absint( wp_unslash( $_POST['payment_terms_days'] ) ) : 0;
		$company->po_required           = ! empty( $_POST['po_required'] );

		// Sanitise each submitted address value at the boundary. Address then
		// validates field-specific values and discards unrecognised keys.
		$billing_address = isset( $_POST['billing_address'] ) && is_array( $_POST['billing_address'] )
			? map_deep( wp_unslash( $_POST['billing_address'] ), 'sanitize_text_field' )
			: array();

		$shipping_addresses = isset( $_POST['shipping_addresses'] ) && is_array( $_POST['shipping_addresses'] )
			? map_deep( wp_unslash( $_POST['shipping_addresses'] ), 'sanitize_text_field' )
			: array();

		$company->billing_address    = \OFB\Core\Companies\Address::from( $billing_address );
		$company->shipping_addresses = \OFB\Core\Companies\Address::list_from( $shipping_addresses );

		$result = $company_id > 0
			? $this->module->manager()->update_company( $company )
			: $this->module->manager()->create_company( $company );

		if ( $result instanceof WP_Error ) {
			$this->redirect_with_error( $result, self::url( $company_id > 0 ? 'edit' : 'new', $company_id ) );
		}

		$saved_id = $company_id > 0 ? $company_id : (int) $result;

		self::add_notice( 'success', __( 'Company saved.', 'wpfy-b2b-wholesale' ) );

		wp_safe_redirect( self::url( 'edit', $saved_id ) );

		exit;
	}

	/**
	 * Delete a company.
	 *
	 * @return void
	 */
	public function handle_delete_company(): void {
		if ( ! current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_COMPANY );

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;

		$result = $this->module->manager()->delete_company( $company_id );

		if ( $result instanceof WP_Error ) {
			$this->redirect_with_error( $result, self::url() );
		}

		self::add_notice( 'success', __( 'Company deleted.', 'wpfy-b2b-wholesale' ) );

		wp_safe_redirect( self::url() );

		exit;
	}

	/**
	 * Add, invite, update or remove a company member.
	 *
	 * @return void
	 */
	public function handle_member_action(): void {
		if ( ! current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_MEMBER );

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$sub_action = isset( $_POST['member_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['member_action'] ) ) : '';
		$redirect   = self::url( 'members', $company_id );

		$role  = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( (string) $_POST['role'] ) ) : '';
		$limit = self::parse_spending_limit( isset( $_POST['spending_limit'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['spending_limit'] ) ) : '' );

		$manager = $this->module->manager();

		switch ( $sub_action ) {
			case 'add':
				$identifier = isset( $_POST['user_identifier'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['user_identifier'] ) ) : '';
				$user       = self::find_user( $identifier );

				if ( ! $user instanceof WP_User ) {
					$this->redirect_with_error(
						new WP_Error( 'ofbcore_user_not_found', __( 'No account matches that email address or username.', 'wpfy-b2b-wholesale' ) ),
						$redirect
					);
				}

				$result  = $manager->add_member( $company_id, $user->ID, $role, $limit );
				$success = __( 'That person was added to the company.', 'wpfy-b2b-wholesale' );
				break;

			case 'invite':
				$email  = isset( $_POST['invite_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['invite_email'] ) ) : '';
				$result = $manager->invite( $company_id, $email, $role, $limit );

				if ( is_array( $result ) ) {
					$company = $this->module->companies()->find( $company_id );

					if ( $company instanceof Company ) {
						$this->module->mailer()->send( $result['link'], $company, $result['token'] );
					}
				}

				$success = __( 'Invitation sent.', 'wpfy-b2b-wholesale' );
				break;

			case 'resend':
				$membership_id = isset( $_POST['membership_id'] ) ? absint( wp_unslash( $_POST['membership_id'] ) ) : 0;
				$result        = $manager->resend_invite( $membership_id );

				if ( is_array( $result ) ) {
					$this->module->mailer()->send( $result['link'], $result['company'], $result['token'] );
				}

				$success = __( 'A fresh invitation has been sent. The previous link no longer works.', 'wpfy-b2b-wholesale' );
				break;

			case 'update':
				$membership_id = isset( $_POST['membership_id'] ) ? absint( wp_unslash( $_POST['membership_id'] ) ) : 0;
				$link          = $this->module->memberships()->find( $membership_id );

				if ( ! $link instanceof CompanyUser || $link->company_id !== $company_id ) {
					$this->redirect_with_error(
						new WP_Error( 'ofbcore_member_not_found', __( 'That membership no longer exists.', 'wpfy-b2b-wholesale' ) ),
						$redirect
					);
				}

				$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : $link->status;

				$link->role           = $role;
				$link->spending_limit = $limit;
				$link->status         = array_key_exists( $status, CompanyUser::statuses() ) ? $status : $link->status;

				$result  = $manager->update_member( $link );
				$success = __( 'Membership updated.', 'wpfy-b2b-wholesale' );
				break;

			case 'remove':
				$membership_id = isset( $_POST['membership_id'] ) ? absint( wp_unslash( $_POST['membership_id'] ) ) : 0;
				$link          = $this->module->memberships()->find( $membership_id );

				if ( ! $link instanceof CompanyUser || $link->company_id !== $company_id ) {
					$this->redirect_with_error(
						new WP_Error( 'ofbcore_member_not_found', __( 'That membership no longer exists.', 'wpfy-b2b-wholesale' ) ),
						$redirect
					);
				}

				$result  = $manager->remove_member( $membership_id );
				$success = __( 'That person was removed from the company.', 'wpfy-b2b-wholesale' );
				break;

			default:
				$this->redirect_with_error(
					new WP_Error( 'ofbcore_unknown_action', __( 'That action is not recognised.', 'wpfy-b2b-wholesale' ) ),
					$redirect
				);
		}

		if ( $result instanceof WP_Error ) {
			$this->redirect_with_error( $result, $redirect );
		}

		self::add_notice( 'success', $success );

		wp_safe_redirect( $redirect );

		exit;
	}

	/**
	 * Record an error and send the user back to a screen that can show it.
	 *
	 * @param WP_Error $error    The failure.
	 * @param string   $redirect Where to go.
	 * @return never
	 */
	private function redirect_with_error( WP_Error $error, string $redirect ): never {
		self::add_notice( 'error', $error->get_error_message() );

		wp_safe_redirect( $redirect );

		exit;
	}

	/**
	 * Queue a notice for the next admin page load.
	 *
	 * Kept per user rather than in the URL, so a message never survives a
	 * bookmark or gets replayed by a refresh.
	 *
	 * @param string $type    `success`, `error`, `warning` or `info`.
	 * @param string $message Message text.
	 * @param string $page    Admin page that should show it.
	 * @return void
	 */
	public static function add_notice( string $type, string $message, string $page = self::PAGE_SLUG ): void {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$key     = self::NOTICE_TRANSIENT . $user_id . '_' . $page;
		$notices = get_transient( $key );
		$notices = is_array( $notices ) ? $notices : array();

		$notices[] = array(
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
			'message' => $message,
		);

		set_transient( $key, $notices, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Show and clear queued notices.
	 *
	 * @return void
	 */
	public function render_notices(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selector for the current user's notices.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( ! $screen || '' === $page || ! str_ends_with( $screen->id, '_page_' . $page ) ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$key     = self::NOTICE_TRANSIENT . $user_id . '_' . $page;
		$notices = get_transient( $key );

		if ( ! is_array( $notices ) || array() === $notices ) {
			return;
		}

		delete_transient( $key );

		foreach ( $notices as $notice ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( (string) ( $notice['type'] ?? 'info' ) ),
				esc_html( (string) ( $notice['message'] ?? '' ) )
			);
		}
	}

	/**
	 * Build a URL into this screen.
	 *
	 * @param string $action     Screen action.
	 * @param int    $company_id Company id.
	 * @return string
	 */
	public static function url( string $action = '', int $company_id = 0 ): string {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( '' !== $action ) {
			$args['action'] = $action;
		}

		if ( $company_id > 0 ) {
			$args['company'] = $company_id;
		}

		$url = add_query_arg( $args, admin_url( 'admin.php' ) );

		// Reaching the delete screen is itself gated, so that a stray link
		// cannot walk a logged-in administrator onto a destructive form.
		if ( 'delete' === $action ) {
			$url = wp_nonce_url( $url, self::NONCE_COMPANY . '_delete_' . $company_id );
		} elseif ( $company_id > 0 ) {
			// Every other screen that names a company carries a nonce bound to
			// that company, checked again by current_company_id().
			// Not wp_nonce_url(): this URL is also used in redirects, where its
			// HTML-escaped ampersands would corrupt the query string.
			$url = add_query_arg( '_wpnonce', wp_create_nonce( self::NONCE_COMPANY . '_view_' . $company_id ), $url );
		}

		return $url;
	}

	/**
	 * The screen action being requested.
	 *
	 * @return string
	 */
	public static function current_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses which screen to render; each screen does its own checks.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';

		return in_array( $action, array( 'new', 'edit', 'members', 'delete' ), true ) ? $action : '';
	}

	/**
	 * The company id being requested.
	 *
	 * @return int
	 */
	public static function current_company_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cast to an integer, then verified against a nonce bound to it on the next lines.
		$company_id = isset( $_GET['company'] ) ? absint( wp_unslash( $_GET['company'] ) ) : 0;

		if ( $company_id <= 0 ) {
			return 0;
		}

		// The delete screen's link carries its own, stricter nonce.
		$kind = 'delete' === self::current_action() ? '_delete_' : '_view_';

		check_admin_referer( self::NONCE_COMPANY . $kind . $company_id );

		return $company_id;
	}

	/**
	 * Nonce action for company writes.
	 *
	 * @return string
	 */
	public static function company_nonce(): string {
		return self::NONCE_COMPANY;
	}

	/**
	 * Nonce action for membership writes.
	 *
	 * @return string
	 */
	public static function member_nonce(): string {
		return self::NONCE_MEMBER;
	}

	/**
	 * Turn a submitted spending limit into a float, or null for "no cap".
	 *
	 * An empty field means no personal cap, which is a different thing from a
	 * cap of zero — zero would stop the member ordering at all.
	 *
	 * @param string $raw Submitted value.
	 * @return float|null
	 */
	public static function parse_spending_limit( string $raw ): ?float {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		return max( 0.0, (float) $raw );
	}

	/**
	 * Find a user by email address, username or numeric id.
	 *
	 * @param string $identifier Submitted identifier.
	 * @return WP_User|null
	 */
	public static function find_user( string $identifier ): ?WP_User {
		$identifier = trim( $identifier );

		if ( '' === $identifier ) {
			return null;
		}

		$user = is_email( $identifier )
			? get_user_by( 'email', $identifier )
			: get_user_by( 'login', $identifier );

		if ( ! $user instanceof WP_User && ctype_digit( $identifier ) ) {
			$user = get_user_by( 'id', (int) $identifier );
		}

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * Format an amount as plain text in the shop's currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
		}

		return number_format_i18n( $amount, 2 );
	}

	/**
	 * Render a stored UTC datetime in the site's timezone and format.
	 *
	 * @param string $mysql_datetime MySQL datetime in UTC.
	 * @return string
	 */
	public static function local_date( string $mysql_datetime ): string {
		$timestamp = strtotime( $mysql_datetime . ' UTC' );

		if ( false === $timestamp ) {
			return '';
		}

		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
