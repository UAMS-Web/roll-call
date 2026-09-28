<?php
/**
 * Configuration and the status-only settings screen.
 *
 * Hub credentials come only from wp-config.php constants, never from the
 * options table, because site administrators on a multisite can read options.
 *
 * @package UAMSWP_Roll_Call
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings.
 */
class Rollcall_Settings {

	/**
	 * Registers the admin screen and the login notice.
	 */
	public static function init() {
		add_filter( 'login_message', array( __CLASS__, 'login_message' ) );
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
		} else {
			add_action( 'admin_menu', array( __CLASS__, 'site_menu' ) );
		}
	}

	/**
	 * Hub URL from the constant, without a trailing slash, or an empty string.
	 *
	 * @return string
	 */
	public static function hub_url() {
		if ( ! defined( 'ROLLCALL_HUB_URL' ) || ! is_string( ROLLCALL_HUB_URL ) ) {
			return '';
		}
		return untrailingslashit( trim( ROLLCALL_HUB_URL ) );
	}

	/**
	 * Install key from the constant, or an empty string.
	 *
	 * @return string
	 */
	public static function install_key() {
		if ( ! defined( 'ROLLCALL_INSTALL_KEY' ) || ! is_string( ROLLCALL_INSTALL_KEY ) ) {
			return '';
		}
		return trim( ROLLCALL_INSTALL_KEY );
	}

	/**
	 * Install ID: the part of a key before the first dot.
	 *
	 * @param string $key Install key.
	 * @return string Empty when the key is malformed.
	 */
	public static function parse_install_id( $key ) {
		$pos = strpos( (string) $key, '.' );
		if ( false === $pos || 0 === $pos || strlen( $key ) - 1 === $pos ) {
			return '';
		}
		$id = substr( $key, 0, $pos );
		return preg_match( '/^[0-9a-z]{10,40}$/', $id ) ? $id : '';
	}

	/**
	 * Install ID for the configured key.
	 *
	 * @return string
	 */
	public static function install_id() {
		return self::parse_install_id( self::install_key() );
	}

	/**
	 * Host of the hub URL.
	 *
	 * @return string
	 */
	public static function hub_host() {
		$host = wp_parse_url( self::hub_url(), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Whether the hub host is a local development host (.test).
	 *
	 * @return bool
	 */
	public static function is_dev_host() {
		return '.test' === substr( self::hub_host(), -5 );
	}

	/**
	 * Why the configuration cannot be used, or an empty string when it can.
	 *
	 * @return string
	 */
	public static function config_problem() {
		$url = self::hub_url();
		if ( '' === $url ) {
			return 'ROLLCALL_HUB_URL is not defined in wp-config.php.';
		}
		if ( '' === self::install_key() ) {
			return 'ROLLCALL_INSTALL_KEY is not defined in wp-config.php.';
		}
		if ( '' === self::install_id() ) {
			return 'ROLLCALL_INSTALL_KEY is not in the form <install-id>.<secret>.';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( '' === self::hub_host() ) {
			return 'ROLLCALL_HUB_URL has no host.';
		}
		if ( 'https' !== $scheme && ! self::is_dev_host() ) {
			return 'ROLLCALL_HUB_URL must use https.';
		}
		return '';
	}

	/**
	 * Whether the agent is configured and usable.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' === self::config_problem();
	}

	/**
	 * Hub-issued email salt, or an empty string before the first health ping.
	 *
	 * @return string
	 */
	public static function email_salt() {
		$salt = get_site_option( 'rollcall_email_salt', '' );
		return is_string( $salt ) ? $salt : '';
	}

	/**
	 * Adds the logging notice to the login screen.
	 *
	 * @param string $message Existing message.
	 * @return string
	 */
	public static function login_message( $message ) {
		$notice = '<p class="message rollcall-notice">' . esc_html__( 'Access to this system is logged.', 'uamswp-roll-call' ) . '</p>';
		return $message . $notice;
	}

	/**
	 * Network Admin > Settings > Roll Call.
	 */
	public static function network_menu() {
		add_submenu_page( 'settings.php', 'Roll Call', 'Roll Call', 'manage_network_options', 'rollcall', array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings > Roll Call on a single site.
	 */
	public static function site_menu() {
		add_options_page( 'Roll Call', 'Roll Call', 'manage_options', 'rollcall', array( __CLASS__, 'render' ) );
	}

	/**
	 * Status rows shared by the screen and `wp roll-call status`.
	 *
	 * @return array<string, string>
	 */
	public static function status_rows() {
		$problem  = self::config_problem();
		$oldest   = Rollcall_Queue::oldest();
		$backoff  = (int) get_site_option( 'rollcall_backoff_until', 0 );
		$last_err = (string) get_site_option( 'rollcall_last_error', '' );

		return array(
			'Configured'       => '' === $problem ? 'yes' : 'no (' . $problem . ')',
			'Hub host'         => '' !== self::hub_host() ? self::hub_host() : '-',
			'Install ID'       => '' !== self::install_id() ? self::install_id() : '-',
			'Agent version'    => ROLLCALL_AGENT_VERSION,
			'Queue depth'      => (string) Rollcall_Queue::depth(),
			'Oldest queued'    => $oldest ? $oldest . ' UTC' : '-',
			'Dropped by cap'   => (string) (int) get_site_option( 'rollcall_dropped', 0 ),
			'Sequence events'  => (string) (int) get_site_option( 'rollcall_seq_events', 0 ),
			'Sequence sessions' => (string) (int) get_site_option( 'rollcall_seq_sessions', 0 ),
			'Sequence health'  => (string) (int) get_site_option( 'rollcall_seq_health', 0 ),
			'Sequence accounts' => (string) (int) get_site_option( 'rollcall_seq_accounts', 0 ),
			'Backoff until'    => $backoff > time() ? gmdate( 'Y-m-d H:i:s', $backoff ) . ' UTC' : 'none',
			'Last ship'        => self::format_time( (int) get_site_option( 'rollcall_last_ship', 0 ) ),
			'Last census'      => self::format_time( (int) get_site_option( 'rollcall_last_census', 0 ) ),
			'Last health ping' => self::format_time( (int) get_site_option( 'rollcall_last_health', 0 ) ),
			'Last roster'      => self::format_time( (int) get_site_option( 'rollcall_last_roster', 0 ) ) . ( get_site_option( 'rollcall_last_roster', 0 ) ? ' (' . (int) get_site_option( 'rollcall_last_roster_count', 0 ) . ' accounts)' : '' ),
			'Block list'       => ( class_exists( 'Rollcall_Blocklist' ) ? count( Rollcall_Blocklist::entries() ) . ' entries' . ( '' !== Rollcall_Blocklist::version() ? ' (version ' . substr( Rollcall_Blocklist::version(), 0, 8 ) . ')' : ' (not received yet)' ) : 'not loaded' ),
			'Last error'       => '' !== $last_err ? $last_err : 'none',
			'Email salt known' => '' !== self::email_salt() ? 'yes' : 'no',
		);
	}

	/**
	 * Formats a Unix time for status output.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function format_time( $time ) {
		return $time > 0 ? gmdate( 'Y-m-d H:i:s', $time ) . ' UTC' : 'never';
	}

	/**
	 * Renders the status-only screen. It never prints the install key.
	 */
	public static function render() {
		$cap = is_multisite() ? 'manage_network_options' : 'manage_options';
		if ( ! current_user_can( $cap ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Roll Call', 'uamswp-roll-call' ) . '</h1>';
		echo '<p>' . esc_html__( 'Status only. The hub URL and install key are set as constants in wp-config.php.', 'uamswp-roll-call' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:720px"><tbody>';
		foreach ( self::status_rows() as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
