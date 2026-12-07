<?php
/**
 * Company people screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Admin;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyRoles;
use OFB\Core\Companies\CompanyUser;

defined( 'ABSPATH' ) || exit;

/**
 * Who belongs to a company, in what role, and with what spending cap.
 *
 * Renders only; every form here posts to
 * {@see CompanyAdmin::handle_member_action()}.
 */
final class CompanyMembersScreen {

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * Render the screen.
	 *
	 * @param int $company_id Company id.
	 * @return void
	 */
	public function render( int $company_id ): void {
		$company = $this->module->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			wp_die( esc_html__( 'That company no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$members = $this->module->memberships()->for_company( $company_id );

		echo '<div class="wrap ofbcore-admin">';

		printf(
			'<h1 class="wp-heading-inline">%s</h1>',
			esc_html(
				sprintf(
					/* translators: %s: company name. */
					__( 'People at %s', 'wpfy-b2b-wholesale' ),
					$company->name
				)
			)
		);

		printf(
			' <a href="%1$s" class="page-title-action">%2$s</a>',
			esc_url( CompanyAdmin::url( 'edit', $company_id ) ),
			esc_html__( 'Edit company', 'wpfy-b2b-wholesale' )
		);

		echo '<hr class="wp-header-end" />';

		$this->render_members_table( $company_id, $members );

		if ( current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			$this->render_add_form( $company_id );
			$this->render_invite_form( $company_id );
		}

		echo '</div>';
	}

	/**
	 * The table of current members.
	 *
	 * @param int           $company_id Company id.
	 * @param CompanyUser[] $members    Memberships.
	 * @return void
	 */
	private function render_members_table( int $company_id, array $members ): void {
		$editable = current_user_can( CompaniesModule::CAP_MANAGE );

		echo '<table class="widefat striped ofbcore-members"><thead><tr>';
		printf( '<th scope="col">%s</th>', esc_html__( 'Person', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Role', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Spending limit', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Status', 'wpfy-b2b-wholesale' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Since', 'wpfy-b2b-wholesale' ) );

		if ( $editable ) {
			printf( '<th scope="col">%s</th>', esc_html__( 'Actions', 'wpfy-b2b-wholesale' ) );
		}

		echo '</tr></thead><tbody>';

		if ( array() === $members ) {
			printf(
				'<tr><td colspan="%1$d">%2$s</td></tr>',
				$editable ? 6 : 5,
				esc_html__( 'Nobody is attached to this company yet.', 'wpfy-b2b-wholesale' )
			);
		}

		foreach ( $members as $member ) {
			$this->render_member_row( $company_id, $member, $editable );
		}

		echo '</tbody></table>';
	}

	/**
	 * One member row, which is also its own edit form.
	 *
	 * @param int         $company_id Company id.
	 * @param CompanyUser $member     Membership.
	 * @param bool        $editable   Whether the current user may change it.
	 * @return void
	 */
	private function render_member_row( int $company_id, CompanyUser $member, bool $editable ): void {
		$row_id = 'ofbcore-member-' . $member->id;

		echo '<tr>';

		echo '<td>';
		printf( '<strong>%s</strong>', esc_html( $member->display_name() ) );

		if ( '' !== $member->email() ) {
			printf( '<br /><span class="ofbcore-muted">%s</span>', esc_html( $member->email() ) );
		}

		if ( ! $editable ) {
			echo '</td>';
			printf( '<td>%s</td>', esc_html( $member->role_label() ) );
			printf( '<td>%s</td>', esc_html( null === $member->spending_limit ? __( 'None', 'wpfy-b2b-wholesale' ) : CompanyAdmin::money( $member->spending_limit ) ) );
			printf( '<td>%s</td>', esc_html( $member->status_label() ) );
			printf( '<td>%s</td>', esc_html( CompanyAdmin::local_date( $member->created_at ) ) );
			echo '</tr>';

			return;
		}

		// The form element carries only its hidden fields and is closed inside
		// this cell. The controls in the cells that follow join it through the
		// HTML5 `form` attribute, because a form cannot straddle table cells.
		printf( '<form method="post" action="%s" id="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $row_id ) );

		wp_nonce_field( CompanyAdmin::member_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_company_member" />';
		echo '<input type="hidden" name="member_action" value="update" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company_id );
		printf( '<input type="hidden" name="membership_id" value="%d" />', (int) $member->id );

		echo '</form></td>';

		printf( '<td><label class="ofbcore-sr-only" for="%1$s-role">%2$s</label>', esc_attr( $row_id ), esc_html__( 'Role', 'wpfy-b2b-wholesale' ) );
		printf( '<select id="%1$s-role" name="role" form="%1$s">', esc_attr( $row_id ) );

		foreach ( CompanyRoles::choices() as $role => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $role ),
				selected( $member->role, $role, false ),
				esc_html( $label )
			);
		}

		echo '</select></td>';

		printf(
			'<td><label class="ofbcore-sr-only" for="%1$s-limit">%2$s</label><input type="number" step="0.01" min="0" id="%1$s-limit" name="spending_limit" value="%3$s" placeholder="%4$s" form="%1$s" class="small-text" /></td>',
			esc_attr( $row_id ),
			esc_html__( 'Spending limit', 'wpfy-b2b-wholesale' ),
			esc_attr( null === $member->spending_limit ? '' : (string) $member->spending_limit ),
			esc_attr__( 'No cap', 'wpfy-b2b-wholesale' )
		);

		printf( '<td><label class="ofbcore-sr-only" for="%1$s-status">%2$s</label><select id="%1$s-status" name="status" form="%1$s">', esc_attr( $row_id ), esc_html__( 'Status', 'wpfy-b2b-wholesale' ) );

		foreach ( CompanyUser::statuses() as $status => $label ) {
			// "Invited" is a state the system puts a row into, not one an
			// administrator sets by hand.
			if ( CompanyUser::STATUS_INVITED === $status && ! $member->is_pending_invite() ) {
				continue;
			}

			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $status ),
				selected( $member->status, $status, false ),
				esc_html( $label )
			);
		}

		echo '</select></td>';

		printf( '<td>%s</td>', esc_html( CompanyAdmin::local_date( $member->created_at ) ) );

		echo '<td class="ofbcore-members__actions">';

		printf(
			'<button type="submit" class="button button-small" form="%1$s">%2$s</button> ',
			esc_attr( $row_id ),
			esc_html__( 'Save', 'wpfy-b2b-wholesale' )
		);

		if ( $member->is_pending_invite() ) {
			$this->render_row_button( $company_id, $member->id, 'resend', __( 'Resend invitation', 'wpfy-b2b-wholesale' ), '' );
		}

		$this->render_row_button( $company_id, $member->id, 'remove', __( 'Remove', 'wpfy-b2b-wholesale' ), 'delete' );

		echo '</td></tr>';
	}

	/**
	 * A one-button form for a row action.
	 *
	 * @param int    $company_id    Company id.
	 * @param int    $membership_id Membership id.
	 * @param string $action        Sub-action name.
	 * @param string $label         Button label.
	 * @param string $extra_class   Extra button class.
	 * @return void
	 */
	private function render_row_button( int $company_id, int $membership_id, string $action, string $label, string $extra_class ): void {
		printf( '<form method="post" action="%s" class="ofbcore-inline-form">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( CompanyAdmin::member_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_company_member" />';
		printf( '<input type="hidden" name="member_action" value="%s" />', esc_attr( $action ) );
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company_id );
		printf( '<input type="hidden" name="membership_id" value="%d" />', (int) $membership_id );

		printf(
			'<button type="submit" class="button-link %1$s"%2$s>%3$s</button>',
			esc_attr( $extra_class ),
			'remove' === $action ? ' data-ofbcore-confirm="member"' : '',
			esc_html( $label )
		);

		echo '</form>';
	}

	/**
	 * Attach an account that already exists.
	 *
	 * @param int $company_id Company id.
	 * @return void
	 */
	private function render_add_form( int $company_id ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Add an existing account', 'wpfy-b2b-wholesale' ) );

		printf( '<form method="post" action="%s" class="ofbcore-card">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( CompanyAdmin::member_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_company_member" />';
		echo '<input type="hidden" name="member_action" value="add" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company_id );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-add-user">%1$s</label></th><td><input type="text" id="ofbcore-add-user" name="user_identifier" class="regular-text" required /><p class="description">%2$s</p></td></tr>',
			esc_html__( 'Email address or username', 'wpfy-b2b-wholesale' ),
			esc_html__( 'The account has to exist already. To bring in someone new, send an invitation instead.', 'wpfy-b2b-wholesale' )
		);

		$this->render_role_and_limit_rows( 'add' );

		echo '</tbody></table>';

		submit_button( __( 'Add to company', 'wpfy-b2b-wholesale' ), 'secondary' );

		echo '</form>';
	}

	/**
	 * Invite somebody by email.
	 *
	 * @param int $company_id Company id.
	 * @return void
	 */
	private function render_invite_form( int $company_id ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Invite someone by email', 'wpfy-b2b-wholesale' ) );

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'They receive a link that attaches their account to this company. The link only works for the address it was sent to.', 'wpfy-b2b-wholesale' )
		);

		printf( '<form method="post" action="%s" class="ofbcore-card">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( CompanyAdmin::member_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_company_member" />';
		echo '<input type="hidden" name="member_action" value="invite" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company_id );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-invite-email">%1$s</label></th><td><input type="email" id="ofbcore-invite-email" name="invite_email" class="regular-text" required /></td></tr>',
			esc_html__( 'Email address', 'wpfy-b2b-wholesale' )
		);

		$this->render_role_and_limit_rows( 'invite' );

		echo '</tbody></table>';

		submit_button( __( 'Send invitation', 'wpfy-b2b-wholesale' ), 'secondary' );

		echo '</form>';
	}

	/**
	 * The role and spending-limit rows shared by both forms.
	 *
	 * @param string $prefix Field id prefix, to keep labels unique on the page.
	 * @return void
	 */
	private function render_role_and_limit_rows( string $prefix ): void {
		printf(
			'<tr><th scope="row"><label for="ofbcore-%1$s-role">%2$s</label></th><td><select id="ofbcore-%1$s-role" name="role">',
			esc_attr( $prefix ),
			esc_html__( 'Role', 'wpfy-b2b-wholesale' )
		);

		foreach ( CompanyRoles::all() as $role => $definition ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $role ),
				selected( CompanyRoles::default_role(), $role, false ),
				esc_html( (string) $definition['label'] )
			);
		}

		echo '</select>';

		echo '<p class="description">';

		foreach ( CompanyRoles::all() as $role => $definition ) {
			printf(
				'<strong>%1$s</strong> — %2$s<br />',
				esc_html( (string) $definition['label'] ),
				esc_html( (string) ( $definition['description'] ?? '' ) )
			);
		}

		echo '</p></td></tr>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-%1$s-limit">%2$s</label></th><td><input type="number" step="0.01" min="0" id="ofbcore-%1$s-limit" name="spending_limit" class="regular-text" placeholder="%3$s" /><p class="description">%4$s</p></td></tr>',
			esc_attr( $prefix ),
			esc_html__( 'Spending limit', 'wpfy-b2b-wholesale' ),
			esc_attr__( 'No cap', 'wpfy-b2b-wholesale' ),
			esc_html__( 'Leave empty for no personal cap. The company’s own credit limit still applies either way.', 'wpfy-b2b-wholesale' )
		);
	}
}
