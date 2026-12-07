<?php
/**
 * Opening chrome shared by every OFB Core email.
 *
 * Override by copying to `yourtheme/ofb-core/emails/header.php`. Restyling
 * this and its matching footer restyles every message the plugin sends.
 *
 * Deliberately inline, table-based HTML: email clients strip stylesheets, and
 * this has to survive Outlook as well as it survives a phone.
 *
 * @package OFB\Core
 *
 * @var string $email_title Heading at the top of the message.
 * @var string $site_name   Store name.
 */

defined( 'ABSPATH' ) || exit;

$ofbcore_title = isset( $email_title ) ? (string) $email_title : (string) ( $site_name ?? '' );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<title><?php echo esc_html( $ofbcore_title ); ?></title>
</head>
<body style="margin:0;padding:24px;background:#f6f7f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1d2327;line-height:1.5;">

	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #dcdcde;border-radius:4px;">
		<tr>
			<td style="padding:24px;">

				<h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;">
					<?php echo esc_html( $ofbcore_title ); ?>
				</h1>
