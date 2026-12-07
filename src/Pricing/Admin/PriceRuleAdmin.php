<?php
/**
 * Price rules admin.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Pricing\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Pricing\Csv\RuleImporter;
use OFB\Core\Pricing\PriceRule;
use OFB\Core\Pricing\PricingModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Routing, form handling and the CSV import for price rules.
 *
 * Screens render; this decides which one, checks the capability and the nonce
 * before anything is written, and hands the work to the repository.
 */
final class PriceRuleAdmin {

	/**
	 * Submenu slug.
	 */
	public const PAGE_SLUG = 'ofb-core-pricing';

	/**
	 * Nonce action for rule writes.
	 */
	private const NONCE_RULE = 'ofbcore_price_rule';

	/**
	 * Nonce action for the importer.
	 */
	private const NONCE_IMPORT = 'ofbcore_price_import';

	/**
	 * Constructor.
	 *
	 * @param PricingModule $module Pricing module.
	 */
	public function __construct( private readonly PricingModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ofbcore_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_ofbcore_save_price_rule', array( $this, 'handle_save' ) );
		add_action( 'admin_post_ofbcore_delete_price_rule', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_ofbcore_import_price_rules', array( $this, 'handle_import' ) );
		add_action( 'admin_post_ofbcore_price_rule_template', array( $this, 'handle_template' ) );
	}

	/**
	 * Register the Pricing submenu.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @return void
	 */
	public function add_page( string $parent_slug ): void {
		add_submenu_page(
			$parent_slug,
			__( 'Pricing', 'wpfy-b2b-wholesale' ),
			__( 'Pricing', 'wpfy-b2b-wholesale' ),
			PricingModule::CAP_MANAGE,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Load the admin assets on this module's screens only.
	 *
	 * Shares the Companies module's admin bundle: the conditional-row behaviour
	 * and the card styling are generic, and two near-identical files would only
	 * drift apart.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! str_contains( $hook_suffix, self::PAGE_SLUG ) ) {
			return;
		}

		wp_enqueue_style( 'ofbcore-companies-admin', OFBCORE_URL . 'assets/css/companies-admin.css', array(), OFBCORE_VERSION );
		wp_enqueue_script( 'ofbcore-companies-admin', OFBCORE_URL . 'assets/js/companies-admin.js', array(), OFBCORE_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * Render the current screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( PricingModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage pricing.', 'wpfy-b2b-wholesale' ), 403 );
		}

		switch ( self::current_action() ) {
			case 'new':
			case 'edit':
				( new PriceRuleEditScreen( $this->module ) )->render( self::current_rule_id() );
				break;

			case 'import':
				( new PriceRuleImportScreen() )->render();
				break;

			case 'delete':
				$this->render_delete_confirmation( self::current_rule_id() );
				break;

			default:
				$this->render_list();
				break;
		}
	}

	/**
	 * The rules list.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$table = new PriceRuleListTable( $this->module );

		$table->prepare_items();

		echo '<div class="wrap ofbcore-admin">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Pricing', 'wpfy-b2b-wholesale' ) );

		printf(
			' <a href="%1$s" class="page-title-action">%2$s</a> <a href="%3$s" class="page-title-action">%4$s</a>',
			esc_url( self::url( 'new' ) ),
			esc_html__( 'Add rule', 'wpfy-b2b-wholesale' ),
			esc_url( self::url( 'import' ) ),
			esc_html__( 'Import from CSV', 'wpfy-b2b-wholesale' )
		);

		echo '<hr class="wp-header-end" />';

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Most specific wins: a rule for one customer beats one for their company, which beats one for their price tier. Volume breaks apply on top of whichever of those won.', 'wpfy-b2b-wholesale' )
		);

		$table->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE_SLUG ) );

		$table->search_box( __( 'Search rules', 'wpfy-b2b-wholesale' ), 'ofbcore-rule-search' );
		$table->display();

		echo '</form></div>';
	}

	/**
	 * Ask before removing a rule.
	 *
	 * @param int $rule_id Rule id.
	 * @return void
	 */
	private function render_delete_confirmation( int $rule_id ): void {
		check_admin_referer( self::NONCE_RULE . '_delete_' . $rule_id );

		$rule = $this->module->rules()->find( $rule_id );

		if ( ! $rule instanceof PriceRule ) {
			wp_die( esc_html__( 'That rule no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		echo '<div class="wrap ofbcore-admin">';
		printf( '<h1>%s</h1>', esc_html__( 'Delete price rule', 'wpfy-b2b-wholesale' ) );

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: a description of who the rule prices for. */
					__( 'This rule prices for: %s. Removing it means those customers go back to whatever the next rule, or the catalogue price, says.', 'wpfy-b2b-wholesale' ),
					$this->module->describe_scope( $rule )
				)
			)
		);

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::NONCE_RULE );
		echo '<input type="hidden" name="action" value="ofbcore_delete_price_rule" />';
		printf( '<input type="hidden" name="rule_id" value="%d" />', (int) $rule_id );

		submit_button( __( 'Delete rule', 'wpfy-b2b-wholesale' ), 'delete', 'submit', false );

		printf(
			' <a class="button button-secondary" href="%1$s">%2$s</a>',
			esc_url( self::url() ),
			esc_html__( 'Cancel', 'wpfy-b2b-wholesale' )
		);

		echo '</form></div>';
	}

	/**
	 * Store a rule.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! current_user_can( PricingModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage pricing.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_RULE );

		$rule_id = isset( $_POST['rule_id'] ) ? absint( wp_unslash( $_POST['rule_id'] ) ) : 0;
		$rule    = $rule_id > 0 ? $this->module->rules()->find( $rule_id ) : new PriceRule();

		if ( ! $rule instanceof PriceRule ) {
			$this->fail( new WP_Error( 'ofbcore_rule_not_found', __( 'That rule no longer exists.', 'wpfy-b2b-wholesale' ) ), self::url() );
		}

		$target      = isset( $_POST['target_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['target_type'] ) ) : 'all';
		$product_id  = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$category_id = isset( $_POST['category_id'] ) ? absint( wp_unslash( $_POST['category_id'] ) ) : 0;

		$rule->product_id  = ( 'product' === $target && $product_id > 0 ) ? $product_id : null;
		$rule->category_id = ( 'category' === $target && $category_id > 0 ) ? $category_id : null;

		$scope_type = isset( $_POST['scope_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['scope_type'] ) ) : PriceRule::SCOPE_EVERYONE;

		$rule->scope_type = array_key_exists( $scope_type, PriceRule::scopes() ) ? $scope_type : PriceRule::SCOPE_EVERYONE;
		$rule->scope_id   = $this->scope_id_from_request( $rule->scope_type );

		$rule->min_qty    = max( 1, isset( $_POST['min_qty'] ) ? absint( wp_unslash( $_POST['min_qty'] ) ) : 1 );
		$rule->price      = isset( $_POST['price'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_POST['price'] ) ) : 0.0;
		$rule->price_type = ( isset( $_POST['price_type'] ) && PriceRule::TYPE_PERCENTAGE === sanitize_key( wp_unslash( (string) $_POST['price_type'] ) ) )
			? PriceRule::TYPE_PERCENTAGE
			: PriceRule::TYPE_FIXED;
		$rule->priority   = isset( $_POST['priority'] ) ? (int) sanitize_text_field( wp_unslash( (string) $_POST['priority'] ) ) : 10;
		$rule->currency   = isset( $_POST['currency'] ) ? strtoupper( substr( sanitize_text_field( wp_unslash( (string) $_POST['currency'] ) ), 0, 3 ) ) : '';
		$rule->starts_at  = $this->date_from_request( 'starts_at' );
		$rule->ends_at    = $this->date_from_request( 'ends_at' );

		$invalid = $this->validate( $rule );

		if ( $invalid instanceof WP_Error ) {
			$this->fail( $invalid, self::url( $rule_id > 0 ? 'edit' : 'new', $rule_id ) );
		}

		$saved = $rule_id > 0
			? $this->module->rules()->update( $rule )
			: $this->module->rules()->insert( $rule ) > 0;

		if ( ! $saved ) {
			$this->fail( new WP_Error( 'ofbcore_rule_not_saved', __( 'The rule could not be saved.', 'wpfy-b2b-wholesale' ) ), self::url() );
		}

		$this->module->flush_prices();

		CompanyAdmin::add_notice( 'success', __( 'Price rule saved. Cached prices have been cleared.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

		wp_safe_redirect( self::url() );

		exit;
	}

	/**
	 * Remove a rule.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( PricingModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage pricing.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_RULE );

		$rule_id = isset( $_POST['rule_id'] ) ? absint( wp_unslash( $_POST['rule_id'] ) ) : 0;

		if ( $this->module->rules()->delete( $rule_id ) ) {
			$this->module->flush_prices();

			CompanyAdmin::add_notice( 'success', __( 'Price rule deleted.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );
		} else {
			CompanyAdmin::add_notice( 'error', __( 'That rule could not be deleted.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );
		}

		wp_safe_redirect( self::url() );

		exit;
	}

	/**
	 * Run a CSV import.
	 *
	 * @return void
	 */
	public function handle_import(): void {
		if ( ! current_user_can( PricingModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage pricing.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_IMPORT );

		$redirect = self::url( 'import' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$dry_run = ! empty( $_POST['dry_run'] );

		if ( empty( $_FILES['rules_csv']['tmp_name'] ) || ! is_uploaded_file( sanitize_text_field( wp_unslash( $_FILES['rules_csv']['tmp_name'] ) ) ) ) {
			CompanyAdmin::add_notice( 'error', __( 'Choose a CSV file to import.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

			wp_safe_redirect( $redirect );

			exit;
		}

		$name = isset( $_FILES['rules_csv']['name'] ) ? sanitize_file_name( wp_unslash( (string) $_FILES['rules_csv']['name'] ) ) : '';
		$type = wp_check_filetype(
			$name,
			array(
				'csv' => 'text/csv',
				'txt' => 'text/plain',
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned

		if ( null === $type['ext'] ) {
			CompanyAdmin::add_notice( 'error', __( 'That does not look like a CSV file.', 'wpfy-b2b-wholesale' ), self::PAGE_SLUG );

			wp_safe_redirect( $redirect );

			exit;
		}

		$path   = sanitize_text_field( wp_unslash( $_FILES['rules_csv']['tmp_name'] ) );
		$result = ( new RuleImporter( $this->module ) )->import( $path, $dry_run );

		set_transient( 'ofbcore_price_import_' . get_current_user_id(), $result + array( 'dry_run' => $dry_run ), 5 * MINUTE_IN_SECONDS );

		CompanyAdmin::add_notice(
			array() === $result['rejected'] ? 'success' : 'warning',
			$dry_run
				? sprintf(
					/* translators: 1: rows that would import, 2: rows in the file. */
					__( 'Checked only — nothing was saved. %1$d of %2$d rows would import.', 'wpfy-b2b-wholesale' ),
					$result['imported'],
					$result['total']
				)
				: sprintf(
					/* translators: 1: rows imported, 2: rows in the file. */
					__( 'Imported %1$d of %2$d rows.', 'wpfy-b2b-wholesale' ),
					$result['imported'],
					$result['total']
				),
			self::PAGE_SLUG
		);

		wp_safe_redirect( $redirect );

		exit;
	}

	/**
	 * Send the CSV template.
	 *
	 * @return void
	 */
	public function handle_template(): void {
		if ( ! current_user_can( PricingModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage pricing.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE_IMPORT );

		nocache_headers();

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ofb-core-price-rules.csv' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV body, not HTML; escaping it would corrupt the file.
		echo RuleImporter::template();

		exit;
	}

	/**
	 * Reject a rule that would not do what its author intends.
	 *
	 * @param PriceRule $rule The rule.
	 * @return WP_Error|null
	 */
	private function validate( PriceRule $rule ): ?WP_Error {
		if ( PriceRule::TYPE_PERCENTAGE === $rule->price_type && ( $rule->price < 0 || $rule->price > 100 ) ) {
			return new WP_Error( 'ofbcore_percentage_range', __( 'A percentage has to be between 0 and 100.', 'wpfy-b2b-wholesale' ) );
		}

		if ( PriceRule::TYPE_FIXED === $rule->price_type && $rule->price < 0 ) {
			return new WP_Error( 'ofbcore_price_negative', __( 'A price cannot be negative.', 'wpfy-b2b-wholesale' ) );
		}

		$needs_scope = in_array( $rule->scope_type, array( PriceRule::SCOPE_CUSTOMER, PriceRule::SCOPE_COMPANY, PriceRule::SCOPE_ROLE ), true );

		if ( $needs_scope && '' === $rule->scope_id ) {
			return new WP_Error( 'ofbcore_scope_missing', __( 'Choose who this rule prices for.', 'wpfy-b2b-wholesale' ) );
		}

		if ( PriceRule::SCOPE_ROLE === $rule->scope_type && ! $this->module->tiers()->exists( $rule->scope_id ) ) {
			return new WP_Error( 'ofbcore_tier_unknown', __( 'That price tier does not exist. Add it under Settings first.', 'wpfy-b2b-wholesale' ) );
		}

		if ( PriceRule::SCOPE_VOLUME === $rule->scope_type && $rule->min_qty < 2 ) {
			return new WP_Error( 'ofbcore_volume_qty', __( 'A volume break needs a quantity of 2 or more, otherwise it applies to every order and is just a discount.', 'wpfy-b2b-wholesale' ) );
		}

		if ( '' !== $rule->starts_at && '' !== $rule->ends_at && $rule->starts_at > $rule->ends_at ) {
			return new WP_Error( 'ofbcore_window_backwards', __( 'The end date is before the start date.', 'wpfy-b2b-wholesale' ) );
		}

		return null;
	}

	/**
	 * The scope identifier for the chosen scope type.
	 *
	 * @param string $scope_type Scope slug.
	 * @return string
	 */
	private function scope_id_from_request( string $scope_type ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		return match ( $scope_type ) {
			PriceRule::SCOPE_CUSTOMER => isset( $_POST['scope_customer'] ) ? (string) absint( wp_unslash( $_POST['scope_customer'] ) ) : '',
			PriceRule::SCOPE_COMPANY  => isset( $_POST['scope_company'] ) ? (string) absint( wp_unslash( $_POST['scope_company'] ) ) : '',
			PriceRule::SCOPE_ROLE     => isset( $_POST['scope_tier'] ) ? sanitize_key( wp_unslash( (string) $_POST['scope_tier'] ) ) : '',
			default                   => '',
		};
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * A date field from the request, as a stored UTC datetime.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private function date_from_request( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) ) : '';

		if ( '' === $value ) {
			return '';
		}

		$timestamp = strtotime( $value );

		return false === $timestamp ? '' : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Record an error and go back.
	 *
	 * @param WP_Error $error    The failure.
	 * @param string   $redirect Where to go.
	 * @return never
	 */
	private function fail( WP_Error $error, string $redirect ): never {
		CompanyAdmin::add_notice( 'error', $error->get_error_message(), self::PAGE_SLUG );

		wp_safe_redirect( $redirect );

		exit;
	}

	/**
	 * Build a URL into this screen.
	 *
	 * @param string $action  Screen action.
	 * @param int    $rule_id Rule id.
	 * @return string
	 */
	public static function url( string $action = '', int $rule_id = 0 ): string {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( '' !== $action ) {
			$args['action'] = $action;
		}

		if ( $rule_id > 0 ) {
			$args['rule'] = $rule_id;
		}

		$url = add_query_arg( $args, admin_url( 'admin.php' ) );

		if ( 'delete' === $action ) {
			$url = wp_nonce_url( $url, self::NONCE_RULE . '_delete_' . $rule_id );
		}

		return $url;
	}

	/**
	 * The screen action being requested.
	 *
	 * @return string
	 */
	public static function current_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses which screen to render; each does its own checks.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';

		return in_array( $action, array( 'new', 'edit', 'delete', 'import' ), true ) ? $action : '';
	}

	/**
	 * The rule id being requested.
	 *
	 * @return int
	 */
	public static function current_rule_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen state; the record is loaded and checked by the screen.
		return isset( $_GET['rule'] ) ? absint( wp_unslash( $_GET['rule'] ) ) : 0;
	}

	/**
	 * Nonce action for rule writes.
	 *
	 * @return string
	 */
	public static function rule_nonce(): string {
		return self::NONCE_RULE;
	}

	/**
	 * Nonce action for the importer.
	 *
	 * @return string
	 */
	public static function import_nonce(): string {
		return self::NONCE_IMPORT;
	}
}
