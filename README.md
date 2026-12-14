# 9390 Multisite SMTP

A WordPress plugin that sends all mail for every site in a multisite network through one authenticated SMTP mailbox, so SPF, DKIM and DMARC line up. It also works on a single-site install.

## Install
1. Download this repository as a zip, upload it in **Network Admin > Plugins > Add New**, then **Network Activate**.
2. Go to **Network Admin > Settings > SMTP Email** and enter the server, port, encryption and mailbox login (for a cPanel mailbox: `mail.example.org`, port 465, SSL).
3. Send a test email from the same page.
4. Optional: each site can set its own sender name under **Settings > Email Sender** (default is the site title).

## Settings in wp-config.php
Constants override the stored settings, and defining `NH_SMTP_HOST` turns SMTP on:

```php
define( 'NH_SMTP_HOST', 'mail.example.org' );
define( 'NH_SMTP_PORT', 465 );
define( 'NH_SMTP_SECURE', 'ssl' ); // ssl, tls or none
define( 'NH_SMTP_USER', 'website@example.org' );
define( 'NH_SMTP_PASS', '...' );
define( 'NH_SMTP_FROM_EMAIL', 'website@example.org' );
define( 'NH_SMTP_FROM_NAME', 'Example' );
```

## Notes
- The envelope sender (Return-Path) is set to the From address, so SPF aligns.
- "Always use this From address" is on by default; turn it off to keep From addresses that other plugins set.
- A password saved in the settings page is stored encrypted with keys from wp-config.php.
- The last send error is shown on the network settings page.
