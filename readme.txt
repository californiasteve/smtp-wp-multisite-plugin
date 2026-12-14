=== 9390 Multisite SMTP ===
Network: true

Sends all WordPress mail for every site in a multisite network through one
authenticated SMTP mailbox, so SPF, DKIM and DMARC all line up.

Install
1. Upload the zip in Network Admin > Plugins > Add New, then Network Activate.
2. Network Admin > Settings > SMTP Email: server, port, encryption, mailbox login.
   cPanel mailbox example: host mail.example.org, port 465, SSL,
   user website@example.org.
3. Send a test email from the same page.
4. Optional: each site can set its own sender name under Settings > Email Sender
   (default is the site title).

For security, put the password in wp-config.php instead:
  define( 'NH_SMTP_PASS', '...' );
Other constants: NH_SMTP_HOST, NH_SMTP_PORT, NH_SMTP_SECURE, NH_SMTP_USER,
NH_SMTP_FROM_EMAIL, NH_SMTP_FROM_NAME.

Notes
- The envelope sender (Return-Path) is set to the From address.
- "Always use this From address" is on by default; turn it off to keep
  From addresses that plugins set themselves.
- Last send error is shown on the network settings page.
- Also works on a single (non-multisite) WordPress install under Settings > SMTP Email.
