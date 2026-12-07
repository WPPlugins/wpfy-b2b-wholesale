<?php
/**
 * Closing chrome shared by every OFB Core email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/footer.php`.
 *
 * @package OFB\Core
 *
 * @var string $site_name Store name.
 * @var string $site_url  Store address.
 */

defined( 'ABSPATH' ) || exit;
?>
			</td>
		</tr>
	</table>

	<p style="max-width:560px;margin:16px auto 0;color:#646970;font-size:12px;text-align:center;">
		<a href="<?php echo esc_url( (string) ( $site_url ?? home_url( '/' ) ) ); ?>" style="color:#646970;">
			<?php echo esc_html( (string) ( $site_name ?? '' ) ); ?>
		</a>
	</p>

</body>
</html>
