<?php
/**
 * Documents on a product page.
 *
 * Override by copying to `yourtheme/ofb-core/catalog/documents.php`.
 *
 * @package OFB\Core
 *
 * @var array<int, array<string, mixed>> $rows       Each with `document`, `allowed`, `url`, `reason`.
 * @var int                              $product_id The product.
 * @var string                           $heading    Panel heading.
 * @var string                           $login_url  Where to sign in, returning here.
 * @var bool                             $logged_in  Whether the visitor is signed in.
 * @var bool                             $has_locked Whether anything in the list is locked.
 */

defined( 'ABSPATH' ) || exit;

use OFB\Core\Catalog\Frontend\DocumentList;
?>

<section class="ofbcore-documents" aria-labelledby="ofbcore-documents-heading">

	<h2 id="ofbcore-documents-heading"><?php echo esc_html( $heading ); ?></h2>

	<ul class="ofbcore-documents__list">
		<?php foreach ( $rows as $ofbcore_row ) : ?>
			<?php $ofbcore_doc = $ofbcore_row['document']; ?>

			<li class="ofbcore-documents__item<?php echo $ofbcore_row['allowed'] ? '' : ' is-locked'; ?>">
				<span class="ofbcore-documents__kind" aria-hidden="true"><?php echo esc_html( DocumentList::extension( $ofbcore_doc ) ); ?></span>

				<span class="ofbcore-documents__body">
					<?php if ( $ofbcore_row['allowed'] ) : ?>
						<a class="ofbcore-documents__link" href="<?php echo esc_url( (string) $ofbcore_row['url'] ); ?>">
							<?php echo esc_html( $ofbcore_doc->title() ); ?>
						</a>
						<span class="ofbcore-documents__meta"><?php echo esc_html( size_format( $ofbcore_doc->size ) ); ?></span>
					<?php else : ?>
						<span class="ofbcore-documents__title">
							<?php echo esc_html( $ofbcore_doc->title() ); ?>
							<span class="ofbcore-sr-only"><?php esc_html_e( '(locked)', 'wpfy-b2b-wholesale' ); ?></span>
						</span>
						<span class="ofbcore-documents__reason"><?php echo esc_html( (string) $ofbcore_row['reason'] ); ?></span>
					<?php endif; ?>
				</span>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php if ( $has_locked && ! $logged_in ) : ?>
		<p class="ofbcore-documents__prompt">
			<a class="button" href="<?php echo esc_url( $login_url ); ?>"><?php esc_html_e( 'Sign in to your trade account', 'wpfy-b2b-wholesale' ); ?></a>
		</p>
	<?php endif; ?>

</section>
