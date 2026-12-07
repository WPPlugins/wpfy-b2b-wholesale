<?php
/**
 * Company members table.
 *
 * Override by copying to `yourtheme/ofb-core/company/members.php`.
 *
 * @package OFB\Core
 *
 * @var \OFB\Core\Companies\Company       $company      The company.
 * @var \OFB\Core\Companies\CompanyUser[] $members      Everyone attached to it.
 * @var int                               $current_user Viewing user's id.
 * @var bool                              $can_manage   Whether the viewer may change these rows.
 * @var array<string,string>              $roles        Role slug => label.
 * @var string                            $nonce_action Nonce action for the forms.
 * @var string                            $form_action  Where the forms post to.
 */

defined( 'ABSPATH' ) || exit;
?>

<section class="ofbcore-company-members ofbcore-stack">

	<h2><?php esc_html_e( 'People', 'wpfy-b2b-wholesale' ); ?></h2>

	<div class="ofbcore-table-wrap">
		<table class="ofbcore-table ofbcore-company-members__table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Name', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Role', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Spending limit', 'wpfy-b2b-wholesale' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wpfy-b2b-wholesale' ); ?></th>
					<?php if ( $can_manage ) : ?>
						<th scope="col"><span class="ofbcore-sr-only"><?php esc_html_e( 'Actions', 'wpfy-b2b-wholesale' ); ?></span></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>

			<?php foreach ( $members as $ofbcore_member ) : ?>
				<?php $ofbcore_row = 'ofbcore-member-' . (int) $ofbcore_member->id; ?>
				<tr>
					<td>
						<strong><?php echo esc_html( $ofbcore_member->display_name() ); ?></strong>
						<?php if ( $ofbcore_member->user_id === (int) $current_user ) : ?>
							<span class="ofbcore-muted"><?php esc_html_e( '(you)', 'wpfy-b2b-wholesale' ); ?></span>
						<?php endif; ?>
						<?php if ( '' !== $ofbcore_member->email() ) : ?>
							<br /><span class="ofbcore-muted"><?php echo esc_html( $ofbcore_member->email() ); ?></span>
						<?php endif; ?>

						<?php if ( $can_manage ) : ?>
							<form method="post" action="<?php echo esc_url( $form_action ); ?>" id="<?php echo esc_attr( $ofbcore_row ); ?>">
								<?php wp_nonce_field( $nonce_action ); ?>
								<input type="hidden" name="ofbcore_company_action" value="update_member" />
								<input type="hidden" name="company_id" value="<?php echo esc_attr( (string) $company->id ); ?>" />
								<input type="hidden" name="membership_id" value="<?php echo esc_attr( (string) $ofbcore_member->id ); ?>" />
							</form>
						<?php endif; ?>
					</td>

					<td>
						<?php if ( $can_manage ) : ?>
							<label class="ofbcore-sr-only" for="<?php echo esc_attr( $ofbcore_row ); ?>-role"><?php esc_html_e( 'Role', 'wpfy-b2b-wholesale' ); ?></label>
							<select id="<?php echo esc_attr( $ofbcore_row ); ?>-role" name="role" form="<?php echo esc_attr( $ofbcore_row ); ?>">
								<?php foreach ( $roles as $ofbcore_role => $ofbcore_label ) : ?>
									<option value="<?php echo esc_attr( $ofbcore_role ); ?>" <?php selected( $ofbcore_member->role, $ofbcore_role ); ?>>
										<?php echo esc_html( $ofbcore_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<?php echo esc_html( $ofbcore_member->role_label() ); ?>
						<?php endif; ?>
					</td>

					<td>
						<?php if ( $can_manage ) : ?>
							<label class="ofbcore-sr-only" for="<?php echo esc_attr( $ofbcore_row ); ?>-limit"><?php esc_html_e( 'Spending limit', 'wpfy-b2b-wholesale' ); ?></label>
							<input
								type="number" step="0.01" min="0"
								id="<?php echo esc_attr( $ofbcore_row ); ?>-limit"
								name="spending_limit"
								form="<?php echo esc_attr( $ofbcore_row ); ?>"
								value="<?php echo esc_attr( null === $ofbcore_member->spending_limit ? '' : (string) $ofbcore_member->spending_limit ); ?>"
								placeholder="<?php esc_attr_e( 'No cap', 'wpfy-b2b-wholesale' ); ?>"
							/>
						<?php elseif ( null === $ofbcore_member->spending_limit ) : ?>
							<span class="ofbcore-muted"><?php esc_html_e( 'None', 'wpfy-b2b-wholesale' ); ?></span>
						<?php else : ?>
							<?php echo wp_kses_post( function_exists( 'wc_price' ) ? wc_price( $ofbcore_member->spending_limit ) : number_format_i18n( $ofbcore_member->spending_limit, 2 ) ); ?>
						<?php endif; ?>
					</td>

					<td>
						<?php if ( $can_manage && ! $ofbcore_member->is_pending_invite() ) : ?>
							<label class="ofbcore-sr-only" for="<?php echo esc_attr( $ofbcore_row ); ?>-status"><?php esc_html_e( 'Status', 'wpfy-b2b-wholesale' ); ?></label>
							<select id="<?php echo esc_attr( $ofbcore_row ); ?>-status" name="status" form="<?php echo esc_attr( $ofbcore_row ); ?>">
								<option value="active" <?php selected( $ofbcore_member->status, 'active' ); ?>><?php esc_html_e( 'Active', 'wpfy-b2b-wholesale' ); ?></option>
								<option value="inactive" <?php selected( $ofbcore_member->status, 'inactive' ); ?>><?php esc_html_e( 'Deactivated', 'wpfy-b2b-wholesale' ); ?></option>
							</select>
						<?php else : ?>
							<?php echo esc_html( $ofbcore_member->status_label() ); ?>
						<?php endif; ?>
					</td>

					<?php if ( $can_manage ) : ?>
						<td class="ofbcore-company-members__actions">
							<button type="submit" form="<?php echo esc_attr( $ofbcore_row ); ?>" class="button">
								<?php esc_html_e( 'Save', 'wpfy-b2b-wholesale' ); ?>
							</button>

							<form method="post" action="<?php echo esc_url( $form_action ); ?>">
								<?php wp_nonce_field( $nonce_action ); ?>
								<input type="hidden" name="ofbcore_company_action" value="remove_member" />
								<input type="hidden" name="company_id" value="<?php echo esc_attr( (string) $company->id ); ?>" />
								<input type="hidden" name="membership_id" value="<?php echo esc_attr( (string) $ofbcore_member->id ); ?>" />
								<button type="submit" class="button ofbcore-button--danger">
									<?php echo $ofbcore_member->is_pending_invite() ? esc_html__( 'Cancel invitation', 'wpfy-b2b-wholesale' ) : esc_html__( 'Remove', 'wpfy-b2b-wholesale' ); ?>
								</button>
							</form>
						</td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>

			</tbody>
		</table>
	</div>

</section>
