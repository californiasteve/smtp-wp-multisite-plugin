<?php
/**
 * Plugin Name:       9390 Multisite SMTP
 * Description:       Sends all WordPress mail for every site in the network through one authenticated SMTP account. Network admins set it once; each site keeps its own sender name.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Network:           true
 * Author:            9390 Hosting
 * License:           GPL-2.0-or-later
 * Text Domain:       nh-msmtp
 *
 * Settings: Network Admin > Settings > SMTP Email.
 *
 * Any setting can instead be fixed in wp-config.php (recommended for the password):
 *   define( 'NH_SMTP_HOST', 'mail.example.org' );
 *   define( 'NH_SMTP_PORT', 465 );
 *   define( 'NH_SMTP_SECURE', 'ssl' );        // 'ssl', 'tls' or ''
 *   define( 'NH_SMTP_USER', 'website@example.org' );
 *   define( 'NH_SMTP_PASS', 'the-mailbox-password' );
 *   define( 'NH_SMTP_FROM_EMAIL', 'website@example.org' );
 *   define( 'NH_SMTP_FROM_NAME', '' );        // empty = each site's own title
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class NH_Multisite_SMTP {

	const OPTION    = 'nh_msmtp_settings';
	const SITE_OPT  = 'nh_msmtp_site_from_name';
	const LOG_OPT   = 'nh_msmtp_last_error';
	const CAP       = 'manage_network_options';
	const PAGE      = 'nh-msmtp';

	private static $defaults = array(
		'enabled'        => 0,
		'host'           => '',
		'port'           => 465,
		'secure'         => 'ssl',
		'auth'           => 1,
		'user'           => '',
		'pass'           => '',
		'from_email'     => '',
		'from_name'      => '',
		'force_from'     => 1,
		'reply_to_admin' => 0,
	);

	public static function init() {
		add_action( 'phpmailer_init', array( __CLASS__, 'configure_phpmailer' ), 99 );
		add_filter( 'wp_mail_from', array( __CLASS__, 'filter_from_email' ), 99 );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'filter_from_name' ), 99 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'log_failure' ) );

		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
			add_action( 'network_admin_edit_' . self::PAGE, array( __CLASS__, 'save_network_settings' ) );
		} else {
			add_action( 'admin_menu', array( __CLASS__, 'single_menu' ) );
			add_action( 'admin_post_' . self::PAGE, array( __CLASS__, 'save_network_settings' ) );
		}
		add_action( 'admin_menu', array( __CLASS__, 'site_menu' ) );
		add_action( 'admin_post_nh_msmtp_site', array( __CLASS__, 'save_site_settings' ) );
		add_action( 'admin_post_nh_msmtp_test', array( __CLASS__, 'send_test' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Settings storage
	 * ------------------------------------------------------------------ */

	private static function stored() {
		$raw = is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $raw ) ? $raw : array(), self::$defaults );
	}

	private static function store( array $settings ) {
		return is_multisite() ? update_site_option( self::OPTION, $settings ) : update_option( self::OPTION, $settings, false );
	}

	/** Constant that overrides a stored setting, or null. */
	private static function constant_for( $key ) {
		$map = array(
			'host'       => 'NH_SMTP_HOST',
			'port'       => 'NH_SMTP_PORT',
			'secure'     => 'NH_SMTP_SECURE',
			'user'       => 'NH_SMTP_USER',
			'pass'       => 'NH_SMTP_PASS',
			'from_email' => 'NH_SMTP_FROM_EMAIL',
			'from_name'  => 'NH_SMTP_FROM_NAME',
		);
		if ( isset( $map[ $key ] ) && defined( $map[ $key ] ) ) {
			return constant( $map[ $key ] );
		}
		return null;
	}

	/** Effective settings: constants win, password decrypted. */
	public static function settings() {
		$s = self::stored();
		$s['pass'] = self::decrypt( $s['pass'] );
		foreach ( array_keys( self::$defaults ) as $key ) {
			$c = self::constant_for( $key );
			if ( null !== $c ) {
				$s[ $key ] = $c;
			}
		}
		// Constants alone are enough to turn it on.
		if ( defined( 'NH_SMTP_HOST' ) ) {
			$s['enabled'] = 1;
		}
		return $s;
	}

	private static function crypto_key() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
		return hash( 'sha256', $material . 'nh-msmtp', true );
	}

	private static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, $iv );
		return 'enc:' . base64_encode( $iv . $cipher );
	}

	private static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, 'enc:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return (string) $stored;
		}
		$raw = base64_decode( substr( $stored, 4 ), true );
		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/* ------------------------------------------------------------------ *
	 * Mail
	 * ------------------------------------------------------------------ */

	private static function active() {
		$s = self::settings();
		return ! empty( $s['enabled'] ) && '' !== $s['host'];
	}

	public static function configure_phpmailer( $phpmailer ) {
		if ( ! self::active() ) {
			return;
		}
		$s = self::settings();

		$phpmailer->isSMTP();
		$phpmailer->Host       = $s['host'];
		$phpmailer->Port       = (int) $s['port'];
		$phpmailer->SMTPSecure = in_array( $s['secure'], array( 'ssl', 'tls' ), true ) ? $s['secure'] : '';
		$phpmailer->SMTPAutoTLS = ( 'tls' === $s['secure'] );
		$phpmailer->SMTPAuth   = ! empty( $s['auth'] );
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = $s['user'];
			$phpmailer->Password = $s['pass'];
		}
		$phpmailer->Timeout = 15;

		// Envelope sender (Return-Path) = From address, so SPF and DMARC line up.
		$from = self::from_email();
		if ( $from ) {
			$phpmailer->Sender = $from;
		}

		if ( ! empty( $s['reply_to_admin'] ) && ! $phpmailer->getReplyToAddresses() ) {
			$admin = get_option( 'admin_email' );
			if ( is_email( $admin ) && strcasecmp( $admin, $from ) !== 0 ) {
				$phpmailer->addReplyTo( $admin, self::site_from_name() );
			}
		}
	}

	private static function from_email() {
		$s = self::settings();
		$email = $s['from_email'] ? $s['from_email'] : $s['user'];
		return is_email( $email ) ? $email : '';
	}

	/** Sender name for the current site: per-site override, network value, or site title. */
	private static function site_from_name() {
		$site = trim( (string) get_option( self::SITE_OPT, '' ) );
		if ( '' !== $site ) {
			return $site;
		}
		$s = self::settings();
		if ( '' !== trim( (string) $s['from_name'] ) ) {
			return $s['from_name'];
		}
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	public static function filter_from_email( $email ) {
		if ( ! self::active() ) {
			return $email;
		}
		$s    = self::settings();
		$from = self::from_email();
		if ( ! $from ) {
			return $email;
		}
		// Force it, or replace only WordPress's default wordpress@domain address.
		if ( ! empty( $s['force_from'] ) || 0 === strpos( $email, 'wordpress@' ) ) {
			return $from;
		}
		return $email;
	}

	public static function filter_from_name( $name ) {
		if ( ! self::active() ) {
			return $name;
		}
		$s = self::settings();
		if ( ! empty( $s['force_from'] ) || 'WordPress' === $name ) {
			return self::site_from_name();
		}
		return $name;
	}

	public static function log_failure( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}
		$entry = array(
			'time'    => time(),
			'site'    => get_current_blog_id(),
			'message' => $error->get_error_message(),
		);
		if ( is_multisite() ) {
			update_site_option( self::LOG_OPT, $entry );
		} else {
			update_option( self::LOG_OPT, $entry, false );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Admin: network settings
	 * ------------------------------------------------------------------ */

	public static function network_menu() {
		add_submenu_page( 'settings.php', 'SMTP Email', 'SMTP Email', self::CAP, self::PAGE, array( __CLASS__, 'render_network_page' ) );
	}

	public static function single_menu() {
		add_options_page( 'SMTP Email', 'SMTP Email', 'manage_options', self::PAGE, array( __CLASS__, 'render_network_page' ) );
	}

	private static function locked( $key ) {
		return null !== self::constant_for( $key );
	}

	public static function render_network_page() {
		if ( ! current_user_can( is_multisite() ? self::CAP : 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
		}
		$s      = self::settings();
		$stored = self::stored();
		$action = is_multisite() ? network_admin_url( 'edit.php?action=' . self::PAGE ) : admin_url( 'admin-post.php' );
		$err    = is_multisite() ? get_site_option( self::LOG_OPT ) : get_option( self::LOG_OPT );

		echo '<div class="wrap"><h1>SMTP Email</h1>';
		self::notices();
		echo '<p>All mail from every site in this network goes through the SMTP account below. The sender address is the same for all sites; the sender name is each site\'s title unless you set one.</p>';

		echo '<form method="post" action="' . esc_url( $action ) . '">';
		wp_nonce_field( 'nh_msmtp_save' );
		if ( ! is_multisite() ) {
			echo '<input type="hidden" name="action" value="' . esc_attr( self::PAGE ) . '">';
		}
		echo '<table class="form-table" role="presentation">';

		self::row_checkbox( 'enabled', 'Send mail through SMTP', $s['enabled'], defined( 'NH_SMTP_HOST' ) );
		self::row_text( 'host', 'SMTP server', $s['host'], 'e.g. mail.example.org' );
		self::row_text( 'port', 'Port', $s['port'], '465 for SSL, 587 for TLS', 'small-text' );

		echo '<tr><th scope="row"><label for="nh_secure">Encryption</label></th><td>';
		if ( self::locked( 'secure' ) ) {
			echo '<code>' . esc_html( $s['secure'] ? $s['secure'] : 'none' ) . '</code> <em>(set in wp-config.php)</em>';
		} else {
			echo '<select id="nh_secure" name="nh[secure]">';
			foreach ( array( 'ssl' => 'SSL (port 465)', 'tls' => 'STARTTLS (port 587)', '' => 'None' ) as $val => $label ) {
				echo '<option value="' . esc_attr( $val ) . '"' . selected( $s['secure'], $val, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		}
		echo '</td></tr>';

		self::row_checkbox( 'auth', 'Use SMTP authentication', $s['auth'] );
		self::row_text( 'user', 'Username', $s['user'], 'Usually the full email address' );

		echo '<tr><th scope="row"><label for="nh_pass">Password</label></th><td>';
		if ( self::locked( 'pass' ) ) {
			echo '<em>Set in wp-config.php</em>';
		} else {
			$has = '' !== (string) $stored['pass'];
			echo '<input type="password" id="nh_pass" name="nh[pass]" value="" class="regular-text" autocomplete="new-password" placeholder="' . ( $has ? esc_attr( '(saved, leave blank to keep)' ) : '' ) . '">';
			echo '<p class="description">Stored encrypted with this site\'s security keys. Defining NH_SMTP_PASS in wp-config.php keeps it out of the database entirely.</p>';
		}
		echo '</td></tr>';

		self::row_text( 'from_email', 'From address', $s['from_email'], 'Leave blank to use the username. Must be a mailbox on the SMTP account\'s domain.' );
		self::row_text( 'from_name', 'From name', $s['from_name'], 'Leave blank to use each site\'s own title (recommended).' );
		self::row_checkbox( 'force_from', 'Always use this From address and name (recommended; otherwise only WordPress\'s default wordpress@ sender is replaced)', $s['force_from'] );
		self::row_checkbox( 'reply_to_admin', 'Set Reply-To to each site\'s admin email when a message has none', $s['reply_to_admin'] );

		echo '</table>';
		submit_button( 'Save settings' );
		echo '</form>';

		echo '<hr><h2>Send a test email</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'nh_msmtp_test' );
		echo '<input type="hidden" name="action" value="nh_msmtp_test">';
		echo '<input type="hidden" name="return" value="' . esc_attr( is_multisite() ? network_admin_url( 'settings.php?page=' . self::PAGE ) : admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">';
		echo '<p><input type="email" name="to" class="regular-text" required value="' . esc_attr( wp_get_current_user()->user_email ) . '"> ';
		submit_button( 'Send test', 'secondary', 'submit', false );
		echo '</p></form>';

		if ( is_array( $err ) && ! empty( $err['message'] ) ) {
			echo '<h2>Last send error</h2><p><code>' . esc_html( $err['message'] ) . '</code><br><small>' . esc_html( wp_date( 'Y-m-d H:i', $err['time'] ) ) . ' &middot; site ID ' . (int) $err['site'] . '</small></p>';
		}
		echo '</div>';
	}

	private static function row_text( $key, $label, $value, $help = '', $class = 'regular-text' ) {
		echo '<tr><th scope="row"><label for="nh_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( self::locked( $key ) ) {
			echo '<code>' . esc_html( $value ) . '</code> <em>(set in wp-config.php)</em>';
		} else {
			echo '<input type="text" id="nh_' . esc_attr( $key ) . '" name="nh[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" class="' . esc_attr( $class ) . '">';
			if ( $help ) {
				echo '<p class="description">' . esc_html( $help ) . '</p>';
			}
		}
		echo '</td></tr>';
	}

	private static function row_checkbox( $key, $label, $value, $locked = false ) {
		echo '<tr><th scope="row"></th><td><label>';
		echo '<input type="checkbox" name="nh[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $value ), true, false ) . disabled( $locked, true, false ) . '> ';
		echo esc_html( $label ) . '</label>';
		if ( $locked ) {
			echo ' <em>(on: set in wp-config.php)</em>';
		}
		echo '</td></tr>';
	}

	public static function save_network_settings() {
		if ( ! current_user_can( is_multisite() ? self::CAP : 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
		}
		check_admin_referer( 'nh_msmtp_save' );

		$in  = isset( $_POST['nh'] ) && is_array( $_POST['nh'] ) ? wp_unslash( $_POST['nh'] ) : array();
		$old = self::stored();
		$new = $old;

		$new['enabled']        = empty( $in['enabled'] ) ? 0 : 1;
		$new['auth']           = empty( $in['auth'] ) ? 0 : 1;
		$new['force_from']     = empty( $in['force_from'] ) ? 0 : 1;
		$new['reply_to_admin'] = empty( $in['reply_to_admin'] ) ? 0 : 1;

		if ( isset( $in['host'] ) ) {
			$new['host'] = sanitize_text_field( $in['host'] );
		}
		if ( isset( $in['port'] ) ) {
			$new['port'] = max( 1, min( 65535, (int) $in['port'] ) );
		}
		if ( isset( $in['secure'] ) ) {
			$new['secure'] = in_array( $in['secure'], array( 'ssl', 'tls', '' ), true ) ? $in['secure'] : 'ssl';
		}
		if ( isset( $in['user'] ) ) {
			$new['user'] = sanitize_text_field( $in['user'] );
		}
		if ( isset( $in['from_email'] ) ) {
			$new['from_email'] = sanitize_email( $in['from_email'] );
		}
		if ( isset( $in['from_name'] ) ) {
			$new['from_name'] = sanitize_text_field( $in['from_name'] );
		}
		if ( isset( $in['pass'] ) && '' !== $in['pass'] ) {
			$new['pass'] = self::encrypt( $in['pass'] );
		}

		self::store( $new );

		$back = is_multisite() ? network_admin_url( 'settings.php?page=' . self::PAGE ) : admin_url( 'options-general.php?page=' . self::PAGE );
		wp_safe_redirect( add_query_arg( 'nh_msmtp', 'saved', $back ) );
		exit;
	}

	public static function send_test() {
		if ( ! current_user_can( is_multisite() ? self::CAP : 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
		}
		check_admin_referer( 'nh_msmtp_test' );

		$to   = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		$back = isset( $_POST['return'] ) ? esc_url_raw( wp_unslash( $_POST['return'] ) ) : admin_url();

		if ( ! is_email( $to ) ) {
			wp_safe_redirect( add_query_arg( 'nh_msmtp', 'badto', $back ) );
			exit;
		}

		$error = '';
		$catch = function ( $e ) use ( &$error ) {
			$error = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $catch );

		$ok = wp_mail(
			$to,
			'SMTP test from ' . get_bloginfo( 'name' ),
			"This is a test message from the 9390 Multisite SMTP plugin.\n\nSite: " . home_url() . "\nTime: " . wp_date( 'Y-m-d H:i:s' ) . "\n\nIf you received it, WordPress mail is going through SMTP."
		);

		remove_action( 'wp_mail_failed', $catch );

		$args = array( 'nh_msmtp' => $ok ? 'sent' : 'failed' );
		if ( ! $ok && $error ) {
			set_site_transient( 'nh_msmtp_test_error_' . get_current_user_id(), $error, 300 );
		}
		wp_safe_redirect( add_query_arg( $args, $back ) );
		exit;
	}

	private static function notices() {
		if ( empty( $_GET['nh_msmtp'] ) ) {
			return;
		}
		$code = sanitize_key( $_GET['nh_msmtp'] );
		$map  = array(
			'saved'  => array( 'success', 'Settings saved.' ),
			'sent'   => array( 'success', 'Test email sent. Check the inbox (and spam folder).' ),
			'badto'  => array( 'error', 'Enter a valid email address for the test.' ),
			'failed' => array( 'error', 'The test email could not be sent.' ),
		);
		if ( ! isset( $map[ $code ] ) ) {
			return;
		}
		$msg = $map[ $code ][1];
		if ( 'failed' === $code ) {
			$key = 'nh_msmtp_test_error_' . get_current_user_id();
			$err = get_site_transient( $key );
			if ( $err ) {
				$msg .= ' ' . $err;
				delete_site_transient( $key );
			}
		}
		echo '<div class="notice notice-' . esc_attr( $map[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/* ------------------------------------------------------------------ *
	 * Admin: per-site sender name
	 * ------------------------------------------------------------------ */

	public static function site_menu() {
		if ( ! is_multisite() ) {
			return;
		}
		add_options_page( 'Email Sender', 'Email Sender', 'manage_options', 'nh-msmtp-site', array( __CLASS__, 'render_site_page' ) );
	}

	public static function render_site_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
		}
		$name = get_option( self::SITE_OPT, '' );
		echo '<div class="wrap"><h1>Email Sender</h1>';
		self::notices();
		$from = self::from_email();
		echo '<p>This network sends email from <strong>' . esc_html( $from ? $from : '(not configured)' ) . '</strong>. You can change the name recipients see for this site.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'nh_msmtp_site' );
		echo '<input type="hidden" name="action" value="nh_msmtp_site">';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="nh_site_name">Sender name</label></th><td>';
		echo '<input type="text" id="nh_site_name" name="nh_site_name" value="' . esc_attr( $name ) . '" class="regular-text" placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '">';
		echo '<p class="description">Leave blank to use the site title.</p></td></tr></table>';
		submit_button( 'Save' );
		echo '</form>';

		echo '<h2>Send a test email</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'nh_msmtp_test' );
		echo '<input type="hidden" name="action" value="nh_msmtp_test">';
		echo '<input type="hidden" name="return" value="' . esc_attr( admin_url( 'options-general.php?page=nh-msmtp-site' ) ) . '">';
		if ( current_user_can( self::CAP ) ) {
			echo '<p><input type="email" name="to" class="regular-text" required value="' . esc_attr( wp_get_current_user()->user_email ) . '"> ';
			submit_button( 'Send test', 'secondary', 'submit', false );
			echo '</p>';
		} else {
			echo '<p><em>Only network administrators can send test emails.</em></p>';
		}
		echo '</form></div>';
	}

	public static function save_site_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
		}
		check_admin_referer( 'nh_msmtp_site' );
		$name = isset( $_POST['nh_site_name'] ) ? sanitize_text_field( wp_unslash( $_POST['nh_site_name'] ) ) : '';
		update_option( self::SITE_OPT, $name, false );
		wp_safe_redirect( add_query_arg( 'nh_msmtp', 'saved', admin_url( 'options-general.php?page=nh-msmtp-site' ) ) );
		exit;
	}
}

NH_Multisite_SMTP::init();
