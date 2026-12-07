<?php
/**
 * My Company account page.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Frontend;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyPermissions;
use OFB\Core\Companies\CompanyRoles;
use OFB\Core\Companies\CompanyUser;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The customer-facing view of a company.
 *
 * Shows who is in the company and in what role. Members with the
 * "manage company users" permission — Owners, as the grid ships — can also
 * change roles, set spending limits, deactivate people and send invitations.
 *
 * A customer who belongs to no company never sees any of this: the menu item is
 * not added, and the endpoint itself refuses. That is deliberate. A B2C shopper
 * on the same store should have no idea the feature exists.
 */
final class MyCompanyPage {

	/**
	 * Nonce action for the forms on this page.
	 */
	private const NONCE = 'ofbcore_my_company';

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * The account endpoint slug.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		/**
		 * Filters the My Company account endpoint slug.
		 *
		 * @since 0.2.0
		 *
		 * @param string $endpoint Endpoint slug.
		 */
		return (string) apply_filters( 'ofbcore_my_company_endpoint', 'my-company' );
	}

	/**
	 * Wire the front-end hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Registered whatever the setting says, so that turning the page off
		// and on again never leaves stale rewrite rules behind.
		add_action( 'init', array( $this, 'add_endpoint' ) );

		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_action( 'woocommerce_account_' . self::endpoint() . '_endpoint', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle_post' ) );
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
	 * Add the account menu item, for company members only.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function add_menu_item( array $items ): array {
		if ( ! $this->is_available() ) {
			return $items;
		}

		$new = array();

		// Sits just above "Log out", which is conventionally last.
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new[ self::endpoint() ] = __( 'My Company', 'wpfy-b2b-wholesale' );
			}

			$new[ $key ] = $label;
		}

		if ( ! isset( $new[ self::endpoint() ] ) ) {
			$new[ self::endpoint() ] = __( 'My Company', 'wpfy-b2b-wholesale' );
		}

		return $new;
	}

	/**
	 * Whether the current user should see the page at all.
	 *
	 * @return bool
	 */
	private function is_available(): bool {
		if ( ! is_user_logged_in() || ! $this->module->account_page_enabled() ) {
			return false;
		}

		return $this->module->context()->acting_company_for( get_current_user_id() ) instanceof Company;
	}

	/**
	 * Render the endpoint.
	 *
	 * @return void
	 */
	public function render(): void {
		$user_id = get_current_user_id();
		$company = $this->module->context()->acting_company_for( $user_id );

		if ( ! $company instanceof Company || ! $this->module->account_page_enabled() ) {
			$this->module->templates()->render( 'company/no-company.php' );

			return;
		}

		$context    = $this->module->context();
		$can_manage = $context->user_can( $user_id, CompanyPermissions::MANAGE_USERS, $company->id );
		$members    = $this->module->memberships()->for_company(
			$company->id,
			array( 'status' => array( CompanyUser::STATUS_ACTIVE, CompanyUser::STATUS_INVITED, CompanyUser::STATUS_INACTIVE ) )
		);

		$this->module->templates()->render(
			'company/my-company.php',
			array(
				'company'        => $company,
				'members'        => $members,
				'current_user'   => $user_id,
				'membership'     => $context->membership( $user_id, $company->id ),
				'role_label'     => CompanyRoles::label( $context->role_for_user( $user_id, $company->id ) ),
				'spending_limit' => $context->spending_limit( $user_id, $company->id ),
				'can_manage'     => $can_manage,
				'can_invite'     => $can_manage && $this->module->owner_invites_enabled(),
				'roles'          => CompanyRoles::choices(),
				'permissions'    => $this->module->matrix()->permissions_for( $context->role_for_user( $user_id, $company->id ) ),
				'nonce_action'   => self::NONCE,
				'form_action'    => wc_get_account_endpoint_url( self::endpoint() ),
				'is_switched'    => $context->is_switched( $user_id ),
			)
		);
	}

	/**
	 * Handle a submission from the page.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) )
			: '';

		if ( 'POST' !== $method || ! isset( $_POST['ofbcore_company_action'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$user_id    = get_current_user_id();
		$context    = $this->module->context();
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;

		// The company is taken from the request, so membership is re-checked
		// here rather than assumed from the page having rendered.
		if ( ! $context->user_can( $user_id, CompanyPermissions::MANAGE_USERS, $company_id ) ) {
			$this->notice( __( 'You do not have permission to manage this company’s people.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		$company = $this->module->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			$this->notice( __( 'That company could not be found.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		$action  = sanitize_key( wp_unslash( (string) $_POST['ofbcore_company_action'] ) );
		$manager = $this->module->manager();
		$role    = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( (string) $_POST['role'] ) ) : '';
		$limit   = \OFB\Core\Companies\Admin\CompanyAdmin::parse_spending_limit(
			isset( $_POST['spending_limit'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['spending_limit'] ) ) : ''
		);

		switch ( $action ) {
			case 'invite':
				if ( ! $this->module->owner_invites_enabled() ) {
					$this->notice( __( 'Invitations are turned off for this store. Ask the shop to add your colleague for you.', 'wpfy-b2b-wholesale' ), 'error' );

					$this->bounce();
				}

				$email  = isset( $_POST['invite_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['invite_email'] ) ) : '';
				$result = $manager->invite( $company_id, $email, $role, $limit );

				if ( is_array( $result ) ) {
					$this->module->mailer()->send( $result['link'], $company, $result['token'] );

					$this->notice(
						sprintf(
							/* translators: %s: email address the invitation was sent to. */
							__( 'Invitation sent to %s.', 'wpfy-b2b-wholesale' ),
							$email
						)
					);
				}
				break;

			case 'update_member':
			case 'remove_member':
				$membership_id = isset( $_POST['membership_id'] ) ? absint( wp_unslash( $_POST['membership_id'] ) ) : 0;
				$link          = $this->module->memberships()->find( $membership_id );

				// A membership id from the request must belong to the company
				// the requester actually manages, or one owner could edit
				// another company's people by changing a number.
				if ( ! $link instanceof CompanyUser || $link->company_id !== $company_id ) {
					$this->notice( __( 'That person is not part of your company.', 'wpfy-b2b-wholesale' ), 'error' );

					$this->bounce();
				}

				if ( 'remove_member' === $action ) {
					$result = $manager->remove_member( $membership_id );

					if ( true === $result ) {
						$this->notice( __( 'That person was removed from your company.', 'wpfy-b2b-wholesale' ) );
					}

					break;
				}

				$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : $link->status;

				$link->role           = $role;
				$link->spending_limit = $limit;
				$link->status         = in_array( $status, array( CompanyUser::STATUS_ACTIVE, CompanyUser::STATUS_INACTIVE ), true ) ? $status : $link->status;

				$result = $manager->update_member( $link );

				if ( true === $result ) {
					$this->notice( __( 'Saved.', 'wpfy-b2b-wholesale' ) );
				}
				break;

			default:
				$result = new WP_Error( 'ofbcore_unknown_action', __( 'That action is not recognised.', 'wpfy-b2b-wholesale' ) );
				break;
		}

		if ( $result instanceof WP_Error ) {
			$this->notice( $result->get_error_message(), 'error' );
		}

		$this->bounce();
	}

	/**
	 * Show a message on the next page load.
	 *
	 * @param string $message Message text.
	 * @param string $type    `success` or `error`.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Send the browser back to the page, so a refresh does not resubmit.
	 *
	 * @return never
	 */
	private function bounce(): never {
		wp_safe_redirect( wc_get_account_endpoint_url( self::endpoint() ) );

		exit;
	}
}
