<?php
/**
 * My Company account page.
 *
 * Override by copying to `yourtheme/ofb-core/company/my-company.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company            $company        The company.
 * @var \OFB\Core\Companies\CompanyUser[]      $members        Everyone attached to it.
 * @var int                                    $current_user   Viewing user's id.
 * @var \OFB\Core\Companies\CompanyUser|null   $membership     Viewer's own membership.
 * @var string                                 $role_label     Viewer's role, translated.
 * @var float|null                             $spending_limit Viewer's personal cap, if any.
 * @var bool                                   $can_manage     Whether the viewer may manage people.
 * @var bool                                   $can_invite     Whether the viewer may send invitations.
 * @var array<string,string>                   $roles          Role slug => label.
 * @var string[]                               $permissions    Permissions the viewer holds.
 * @var string                                 $nonce_action   Nonce action for the forms.
 * @var string                                 $form_action    Where the forms post to.
 * @var bool                                   $is_switched    Whether a rep is acting as this company.
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="ofbcore-my-company ofbcore-stack">

	<?php if ( ! empty( $is_switched ) ) : ?>
		<p class="ofbcore-notice ofbcore-notice--warning">
			<?php
			printf(
				/* translators: %s: company name. */
				esc_html__( 'You are viewing this account as %s.', 'wpfy-b2b-wholesale' ),
				esc_html( $company->name )
			);
			?>
		</p>
	<?php endif; ?>

	<?php
	ofbcore_template(
		'company/details.php',
		array(
			'company'        => $company,
			'role_label'     => $role_label,
			'spending_limit' => $spending_limit,
			'permissions'    => $permissions,
		)
	);

	ofbcore_template(
		'company/members.php',
		array(
			'company'      => $company,
			'members'      => $members,
			'current_user' => $current_user,
			'can_manage'   => $can_manage,
			'roles'        => $roles,
			'nonce_action' => $nonce_action,
			'form_action'  => $form_action,
		)
	);

	if ( ! empty( $can_invite ) ) {
		ofbcore_template(
			'company/invite-form.php',
			array(
				'company'      => $company,
				'roles'        => $roles,
				'nonce_action' => $nonce_action,
				'form_action'  => $form_action,
			)
		);
	}
	?>

</div>
