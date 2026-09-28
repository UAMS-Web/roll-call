<?php
/**
 * Failed-login block list: the one enforcement in v1 (SPEC section 6).
 *
 * The hub sends the list in every health response. It affects login attempts
 * only: an address on the list cannot log in through wp-login.php or XML-RPC.
 * Existing sessions, cookies, and application passwords used over REST are not
 * touched. Every entry expires on its own, even if the hub is unreachable.
 *
 * @package UAMSWP_Roll_Call
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block list.
 */
class Rollcall_Blocklist {

	const OPTION = 'rollcall_blocklist';

	/**
	 * Whether this request's address is blocked, decided once at authenticate priority 1.
	 *
	 * @var bool|null
	 */
	private static $blocked = null;

	/**
	 * Registers the hooks. A WP_Error at authenticate priority 1 alone is not enough:
	 * wp_authenticate_username_password (priority 20) ignores an earlier error and
	 * checks the password anyway. So the agent also refuses at wp_authenticate_user
	 * (before the password is checked) and once more at the end of the chain.
	 */
	public static function init() {
		add_filter( 'authenticate', array( __CLASS__, 'on_authenticate_start' ), 1, 1 );
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'on_authenticate_user' ), 1, 1 );
		add_filter( 'authenticate', array( __CLASS__, 'on_authenticate_end' ), PHP_INT_MAX, 1 );
	}

	/**
	 * Decides once per request, and short-circuits with an error.
	 *
	 * @param mixed $user User, error, or null.
	 * @return mixed
	 */
	public static function on_authenticate_start( $user ) {
		self::$blocked = self::is_blocked( Rollcall_Collector::client_ip(), self::entries(), time() );
		return self::$blocked ? self::error() : $user;
	}

	/**
	 * Stops before the password is checked.
	 *
	 * @param mixed $user User or error.
	 * @return mixed
	 */
	public static function on_authenticate_user( $user ) {
		return self::$blocked ? self::error() : $user;
	}

	/**
	 * The last word, whatever other handlers returned.
	 *
	 * @param mixed $user User, error, or null.
	 * @return mixed
	 */
	public static function on_authenticate_end( $user ) {
		return self::$blocked ? self::error() : $user;
	}

	/**
	 * The error shown on the login screen. login.failed records its code, rollcall_blocked.
	 *
	 * @return WP_Error
	 */
	public static function error() {
		return new WP_Error(
			'rollcall_blocked',
			__( '<strong>Error:</strong> Logins from your network are paused after repeated failed attempts. Contact Web Services if you need access.', 'uamswp-roll-call' )
		);
	}

	/**
	 * Entries from the last health response.
	 *
	 * @return array<int, array{cidr: string, expires_at: int}>
	 */
	public static function entries() {
		$stored = get_site_option( self::OPTION, array() );
		return is_array( $stored ) && isset( $stored['entries'] ) && is_array( $stored['entries'] ) ? $stored['entries'] : array();
	}

	/**
	 * Stored list version, or ''.
	 *
	 * @return string
	 */
	public static function version() {
		$stored = get_site_option( self::OPTION, array() );
		return is_array( $stored ) && isset( $stored['version'] ) ? (string) $stored['version'] : '';
	}

	/**
	 * Saves the list from a health response when its version changed. Malformed
	 * entries are dropped.
	 *
	 * @param mixed $config The response's config.blocklist value.
	 * @return bool Whether the stored list changed.
	 */
	public static function store( $config ) {
		if ( ! is_array( $config ) || ! isset( $config['version'] ) ) {
			return false;
		}
		$version = substr( (string) $config['version'], 0, 64 );
		if ( $version === self::version() ) {
			return false;
		}
		$entries = array();
		foreach ( isset( $config['entries'] ) && is_array( $config['entries'] ) ? $config['entries'] : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['cidr'], $entry['expires_at'] ) || null === self::parse_cidr( (string) $entry['cidr'] ) ) {
				continue;
			}
			$expires = strtotime( (string) $entry['expires_at'] );
			if ( false === $expires ) {
				continue;
			}
			$entries[] = array(
				'cidr'       => (string) $entry['cidr'],
				'expires_at' => (int) $expires,
			);
			if ( count( $entries ) >= 1000 ) {
				break;
			}
		}
		update_site_option(
			self::OPTION,
			array(
				'version' => $version,
				'entries' => $entries,
			)
		);
		return true;
	}

	/**
	 * Whether an address matches an unexpired entry.
	 *
	 * @param string|null $ip      Address.
	 * @param array       $entries Entries with cidr and expires_at (unix time).
	 * @param int         $now     Unix time.
	 * @return bool
	 */
	public static function is_blocked( $ip, array $entries, $now ) {
		if ( null === $ip || '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || (int) $entry['expires_at'] <= $now ) {
				continue;
			}
			if ( self::matches( $ip, (string) $entry['cidr'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an address falls inside a range (or equals a single address).
	 *
	 * @param string $ip   Address.
	 * @param string $cidr Address or range.
	 * @return bool
	 */
	public static function matches( $ip, $cidr ) {
		$range = self::parse_cidr( $cidr );
		$addr  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
		if ( null === $range || false === $addr || strlen( $addr ) !== strlen( $range[0] ) ) {
			return false;
		}
		list( $network, $bits ) = $range;
		$bytes                  = intdiv( $bits, 8 );
		if ( substr( $addr, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
		return ( $addr[ $bytes ] & $mask ) === ( $network[ $bytes ] & $mask );
	}

	/**
	 * Parses "address" or "address/bits" into packed address and prefix length.
	 *
	 * @param string $cidr Address or range.
	 * @return array{0: string, 1: int}|null
	 */
	public static function parse_cidr( $cidr ) {
		$parts   = explode( '/', trim( $cidr ), 2 );
		$network = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
		if ( false === $network ) {
			return null;
		}
		$max = strlen( $network ) * 8;
		if ( ! isset( $parts[1] ) ) {
			return array( $network, $max );
		}
		if ( ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max ) {
			return null;
		}
		return array( $network, (int) $parts[1] );
	}
}
