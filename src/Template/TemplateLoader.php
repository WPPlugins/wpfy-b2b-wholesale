<?php
/**
 * Template loader.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Template;

use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves every piece of front-end markup through an overridable path.
 *
 * Lookup order, first hit wins:
 *
 *   1. `child-theme/ofb-core/<template>`
 *   2. `parent-theme/ofb-core/<template>`
 *   3. `plugin/templates/<template>`
 *
 * Nothing in the plugin echoes front-end markup directly. That is what makes
 * the demo skin in Phase 9 a real test of the override layer rather than a
 * theme that happens to sit next to the plugin.
 */
final class TemplateLoader {

	/**
	 * Directory name a theme uses to override templates.
	 */
	private const THEME_DIRECTORY = 'ofb-core';

	/**
	 * Resolved paths, keyed by template name.
	 *
	 * @var array<string, string>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private readonly Logger $logger ) {
	}

	/**
	 * Absolute path to a template, or an empty string when none exists.
	 *
	 * @param string $template Template path relative to the templates root,
	 *                         e.g. `company/my-company.php`.
	 * @return string
	 */
	public function locate( string $template ): string {
		$template = $this->normalise( $template );

		if ( '' === $template ) {
			return '';
		}

		if ( isset( $this->cache[ $template ] ) ) {
			return $this->cache[ $template ];
		}

		/**
		 * Filters the directory a theme places template overrides in.
		 *
		 * @since 0.1.0
		 *
		 * @param string $directory Directory name inside the theme.
		 * @param string $template  Template being located.
		 */
		$theme_directory = trailingslashit( (string) apply_filters( 'ofbcore_theme_template_directory', self::THEME_DIRECTORY, $template ) );

		$found = locate_template(
			array(
				$theme_directory . $template,
			)
		);

		if ( '' === $found ) {
			$fallback = $this->plugin_root() . $template;
			$found    = is_readable( $fallback ) ? $fallback : '';
		}

		/**
		 * Filters the resolved absolute path of a template.
		 *
		 * @since 0.1.0
		 *
		 * @param string $found    Absolute path, or an empty string when unresolved.
		 * @param string $template Template that was requested.
		 */
		$found = (string) apply_filters( 'ofbcore_locate_template', $found, $template );

		$this->cache[ $template ] = $found;

		return $found;
	}

	/**
	 * Whether a template resolves to a readable file.
	 *
	 * @param string $template Template path.
	 * @return bool
	 */
	public function exists( string $template ): bool {
		return '' !== $this->locate( $template );
	}

	/**
	 * Render a template.
	 *
	 * Variables are extracted into the template's scope, so a template declares
	 * what it needs in its own docblock and reads it as a plain variable.
	 *
	 * @param string              $template Template path.
	 * @param array<string,mixed> $args     Variables made available to the template.
	 * @return void
	 */
	public function render( string $template, array $args = array() ): void {
		$path = $this->locate( $template );

		if ( '' === $path ) {
			$this->logger->error( 'Template not found.', array( 'template' => $template ) );

			return;
		}

		/**
		 * Filters the variables passed into a template.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string,mixed> $args     Template variables.
		 * @param string              $template Template being rendered.
		 * @param string              $path     Resolved absolute path.
		 */
		$args = (array) apply_filters( 'ofbcore_template_args', $args, $template, $path );

		/**
		 * Fires before a template is rendered.
		 *
		 * @since 0.1.0
		 *
		 * @param string              $template Template being rendered.
		 * @param array<string,mixed> $args     Template variables.
		 */
		do_action( 'ofbcore_before_template', $template, $args );

		$this->include_template( $path, $args );

		/**
		 * Fires after a template is rendered.
		 *
		 * @since 0.1.0
		 *
		 * @param string              $template Template that was rendered.
		 * @param array<string,mixed> $args     Template variables.
		 */
		do_action( 'ofbcore_after_template', $template, $args );
	}

	/**
	 * Render a template and return its output instead of echoing it.
	 *
	 * @param string              $template Template path.
	 * @param array<string,mixed> $args     Template variables.
	 * @return string
	 */
	public function get( string $template, array $args = array() ): string {
		ob_start();

		$this->render( $template, $args );

		return (string) ob_get_clean();
	}

	/**
	 * Include a template in an isolated scope.
	 *
	 * @param string              $path Absolute path.
	 * @param array<string,mixed> $args Template variables.
	 * @return void
	 */
	private function include_template( string $path, array $args ): void {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Deliberate: templates read their inputs as plain variables, as WooCommerce templates do.
		extract( $args, EXTR_SKIP );

		include $path;
	}

	/**
	 * The plugin's own templates directory, with trailing slash.
	 *
	 * @return string
	 */
	private function plugin_root(): string {
		/**
		 * Filters the plugin's template root.
		 *
		 * @since 0.1.0
		 *
		 * @param string $root Absolute path with trailing slash.
		 */
		return trailingslashit( (string) apply_filters( 'ofbcore_template_root', OFBCORE_PATH . 'templates/' ) );
	}

	/**
	 * Reject anything that is not a plain relative `.php` path.
	 *
	 * Template names can arrive from a filter, so traversal outside the
	 * templates root is rejected here rather than trusted.
	 *
	 * @param string $template Candidate template path.
	 * @return string Normalised path, or an empty string when rejected.
	 */
	private function normalise( string $template ): string {
		$template = ltrim( str_replace( '\\', '/', trim( $template ) ), '/' );

		if ( '' === $template || str_contains( $template, '..' ) || str_contains( $template, "\0" ) ) {
			$this->logger->error( 'Template rejected: illegal path.', array( 'template' => $template ) );

			return '';
		}

		if ( ! str_ends_with( $template, '.php' ) ) {
			$template .= '.php';
		}

		return $template;
	}
}
