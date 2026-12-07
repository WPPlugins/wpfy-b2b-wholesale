<?php
/**
 * Pending registrations screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts\Admin;

use OFB\Core\Accounts\AccountsModule;
use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyRoles;
use OFB\Core\Companies\CompanyUser;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The queue a shop manager works: companies that have registered and are
 * waiting to be let in.
 *
 * Approving is one click. Rejecting asks for a reason first, because the
 * reason is emailed to a real person who is about to be told no, and because
 * whoever picks the account up in six months needs to know why.
 */
final class RegistrationsScreen {

	/**
	 * Submenu slug.
	 */
	public const PAGE_SLUG = 'ofb-core-registrations';

	/**
	 * Nonce action for decisions.
	 */
	private const NONCE = 'ofbcore_registration_decision';

	/**
	 * Constructor.
	 *
	 * @param AccountsModule $module Accounts module.
	 */
	public function __construct( private readonly AccountsModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ofbcore_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_ofbcore_registration_decision', array( $this, 'handle_decision' ) );
	}

	/**
	 * Register the submenu, with a count bubble when work is waiting.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @return void
	 */
	public function add_page( string $parent_slug ): void {
		$pending = $this->pending_count();

		$label = __( 'Registrations', 'wpfy-b2b-wholesale' );

		if ( $pending > 0 ) {
			$label .= sprintf(
				' <span class="awaiting-mod"><span class="pending-count">%d</span></span>',
				$pending
			);
		}

		add_submenu_page(
			$parent_slug,
			__( 'Company registrations', 'wpfy-b2b-wholesale' ),
			$label,
			AccountsModule::CAP_APPROVE,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * How many companies are waiting.
	 *
	 * @return int
	 */
	private function pending_count(): int {
		$companies = $this->module->companies();

		return null === $companies ? 0 : $companies->companies()->count( array( 'status' => Company::STATUS_PENDING ) );
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( AccountsModule::CAP_APPROVE ) ) {
			wp_die( esc_html__( 'You do not have permission to review registrations.', 'wpfy-b2b-wholesale' ), 403 );
		}

		$companies = $this->module->companies();

		if ( null === $companies ) {
			return;
		}

		$status = $this->current_status();

		$pending = $companies->companies()->query(
			array(
				'status'   => array( $status ),
				'orderby'  => 'created_at',
				'order'    => 'ASC',
				'per_page' => 50,
			)
		);

		echo '<div class="wrap ofbcore-admin">';
		printf( '<h1>%s</h1>', esc_html__( 'Company registrations', 'wpfy-b2b-wholesale' ) );

		$this->render_views( $status );

		if ( array() === $pending ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div></div>',
				esc_html(
					Company::STATUS_PENDING === $status
						? __( 'Nothing is waiting for review.', 'wpfy-b2b-wholesale' )
						: __( 'Nothing here.', 'wpfy-b2b-wholesale' )
				)
			);

			return;
		}

		foreach ( $pending as $company ) {
			$this->render_card( $company );
		}

		echo '</div>';
	}

	/**
	 * The status filter links.
	 *
	 * @param string $current Status being viewed.
	 * @return void
	 */
	private function render_views( string $current ): void {
		$companies = $this->module->companies();

		if ( null === $companies ) {
			return;
		}

		$views = array( Company::STATUS_PENDING, Company::STATUS_REJECTED, Company::STATUS_ACTIVE );

		echo '<ul class="subsubsub">';

		foreach ( $views as $index => $status ) {
			$count = (int) $companies->companies()->count( array( 'status' => $status ) );

			printf(
				'<li><a href="%1$s" class="%2$s">%3$s <span class="count">(%4$s)</span></a>%5$s</li>',
				esc_url(
					add_query_arg(
						array(
							'page'   => self::PAGE_SLUG,
							'status' => $status,
						),
						admin_url( 'admin.php' )
					)
				),
				$status === $current ? 'current' : '',
				esc_html( Company::statuses()[ $status ] ?? $status ),
				esc_html( (string) $count ),
				$index < count( $views ) - 1 ? ' |' : ''
			);
		}

		echo '</ul><div class="clear"></div>';
	}

	/**
	 * One company awaiting a decision.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_card( Company $company ): void {
		$companies = $this->module->companies();

		if ( null === $companies ) {
			return;
		}

		$members   = $companies->memberships()->for_company( $company->id, array( 'status' => CompanyUser::STATUS_ACTIVE ) );
		$owner     = null;
		$reject_id = 'ofbcore-reject-' . $company->id;

		foreach ( $members as $member ) {
			if ( CompanyRoles::OWNER === $member->role ) {
				$owner = $member;
				break;
			}
		}

		echo '<div class="ofbcore-card ofbcore-registration">';

		printf(
			'<h2>%1$s <span class="ofbcore-status ofbcore-status--%2$s">%3$s</span></h2>',
			esc_html( $company->name ),
			esc_attr( $company->status ),
			esc_html( $company->status_label() )
		);

		echo '<table class="widefat striped"><tbody>';

		$this->row( __( 'Applied', 'wpfy-b2b-wholesale' ), CompanyAdmin::local_date( $company->created_at ) );
		$this->row( __( 'Tax / VAT number', 'wpfy-b2b-wholesale' ), '' !== $company->tax_id ? $company->tax_id : __( 'Not given', 'wpfy-b2b-wholesale' ) );

		if ( $owner instanceof CompanyUser ) {
			$this->row( __( 'Applicant', 'wpfy-b2b-wholesale' ), $owner->display_name() . ' — ' . $owner->email() );
		}

		if ( '' !== trim( $company->admin_notes ) ) {
			$this->row( __( 'Notes', 'wpfy-b2b-wholesale' ), $company->admin_notes );
		}

		echo '</tbody></table>';

		if ( Company::STATUS_PENDING === $company->status ) {
			$this->render_decision_forms( $company, $reject_id );
		}

		printf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( CompanyAdmin::url( 'edit', $company->id ) ),
			esc_html__( 'Open the full company record', 'wpfy-b2b-wholesale' )
		);

		echo '</div>';
	}

	/**
	 * The approve and reject forms.
	 *
	 * @param Company $company   The company.
	 * @param string  $reject_id Element id for the reject form.
	 * @return void
	 */
	private function render_decision_forms( Company $company, string $reject_id ): void {
		printf( '<form method="post" action="%s" class="ofbcore-inline-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="ofbcore_registration_decision" />';
		echo '<input type="hidden" name="decision" value="approve" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company->id );
		submit_button( __( 'Approve', 'wpfy-b2b-wholesale' ), 'primary', 'submit', false );
		echo '</form>';

		printf( '<form method="post" action="%s" id="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $reject_id ) );
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="ofbcore_registration_decision" />';
		echo '<input type="hidden" name="decision" value="reject" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company->id );

		printf(
			'<p><label for="%1$s-reason"><strong>%2$s</strong></label><br /><textarea id="%1$s-reason" name="reason" rows="3" class="large-text" placeholder="%3$s"></textarea><br /><span class="description">%4$s</span></p>',
			esc_attr( $reject_id ),
			esc_html__( 'Reason for rejecting', 'wpfy-b2b-wholesale' ),
			esc_attr__( 'We could not verify the VAT number you gave us.', 'wpfy-b2b-wholesale' ),
			esc_html__( 'Sent to the applicant, and kept on the account.', 'wpfy-b2b-wholesale' )
		);

		submit_button( __( 'Reject', 'wpfy-b2b-wholesale' ), 'delete', 'submit', false );

		echo '</form>';
	}

	/**
	 * One label/value row.
	 *
	 * @param string $label Row label.
	 * @param string $value Row value.
	 * @return void
	 */
	private function row( string $label, string $value ): void {
		printf(
			'<tr><th scope="row" style="width:14rem;">%1$s</th><td>%2$s</td></tr>',
			esc_html( $label ),
			nl2br( esc_html( $value ) )
		);
	}

	/**
	 * Approve or reject.
	 *
	 * @return void
	 */
	public function handle_decision(): void {
		if ( ! current_user_can( AccountsModule::CAP_APPROVE ) ) {
			wp_die( esc_html__( 'You do not have permission to review registrations.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$approvals = $this->module->approvals();
		$redirect  = add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'admin.php' ) );

		if ( null === $approvals ) {
			wp_safe_redirect( $redirect );

			exit;
		}

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$decision   = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : '';
		$reason     = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : '';

		$result = match ( $decision ) {
			'approve' => $approvals->approve( $company_id ),
			'reject'  => $approvals->reject( $company_id, $reason ),
			default   => new WP_Error( 'ofbcore_unknown_decision', __( 'That action is not recognised.', 'wpfy-b2b-wholesale' ) ),
		};

		if ( $result instanceof WP_Error ) {
			CompanyAdmin::add_notice( 'error', $result->get_error_message(), self::PAGE_SLUG );
		} else {
			CompanyAdmin::add_notice(
				'success',
				'approve' === $decision
					? __( 'Approved. The company can order now, and has been told.', 'wpfy-b2b-wholesale' )
					: __( 'Rejected. The applicant has been told, with your reason.', 'wpfy-b2b-wholesale' ),
				self::PAGE_SLUG
			);
		}

		wp_safe_redirect( $redirect );

		exit;
	}

	/**
	 * The status being viewed.
	 *
	 * @return string
	 */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, validated against the status list.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';

		return array_key_exists( $status, Company::statuses() ) ? $status : Company::STATUS_PENDING;
	}
}
