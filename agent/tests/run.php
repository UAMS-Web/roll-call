<?php
/**
 * Dependency-free unit tests for normalization and signing.
 * Run: php agent/tests/run.php
 *
 * All data is invented: documentation IP ranges and example.org addresses.
 *
 * @package UAMSWP_Roll_Call
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ROLLCALL_AGENT_VERSION', '0.1.0-test' );

// Minimal WordPress stubs used by the classes under test.
$GLOBALS['rollcall_test_options'] = array();

/**
 * Stub.
 *
 * @param string $name Option.
 * @param mixed  $fallback Default.
 * @return mixed
 */
function get_site_option( $name, $fallback = false ) {
	return array_key_exists( $name, $GLOBALS['rollcall_test_options'] ) ? $GLOBALS['rollcall_test_options'][ $name ] : $fallback;
}
/**
 * Stub.
 *
 * @param string $hook Hook.
 * @param mixed  $value Value.
 * @return mixed
 */
function apply_filters( $hook, $value ) {
	return $value;
}
/**
 * Stub.
 *
 * @param string $url URL.
 * @param int    $component Component.
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
/**
 * Stub.
 *
 * @param string $value Value.
 * @return string
 */
function untrailingslashit( $value ) {
	return rtrim( $value, '/\\' );
}

require __DIR__ . '/../includes/class-settings.php';
require __DIR__ . '/../includes/class-collector.php';
require __DIR__ . '/../includes/class-shipper.php';

$failures = 0;
$passes   = 0;

/**
 * Assertion helper.
 *
 * @param string $label    Label.
 * @param mixed  $expected Expected.
 * @param mixed  $actual   Actual.
 */
function check( $label, $expected, $actual ) {
	global $failures, $passes;
	if ( $expected === $actual ) {
		++$passes;
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$label}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n" );
}

// Email masking.
check( 'mask email login', 'j***@example.org', Rollcall_Collector::mask_login( 'jdoe@example.org' ) );
check( 'plain login unchanged', 'jdoe', Rollcall_Collector::mask_login( 'jdoe' ) );
check( 'null login stays null', null, Rollcall_Collector::mask_login( null ) );
check( 'leading at is not an email', '@handle', Rollcall_Collector::mask_login( '@handle' ) );
check( 'trailing at is not an email', 'name@', Rollcall_Collector::mask_login( 'name@' ) );
check( 'login truncated to 60', 60, strlen( Rollcall_Collector::mask_login( str_repeat( 'a', 90 ) ) ) );
check( 'masked output has no full address', false, strpos( Rollcall_Collector::mask_login( 'alex.river@example.org' ), 'alex.river' ) !== false );

// IP validation.
check( 'ipv4 valid', '192.0.2.10', Rollcall_Collector::clean_ip( '192.0.2.10' ) );
check( 'ipv4 trimmed', '198.51.100.7', Rollcall_Collector::clean_ip( ' 198.51.100.7 ' ) );
check( 'ipv6 valid', '2001:db8::1', Rollcall_Collector::clean_ip( '2001:db8::1' ) );
check( 'garbage rejected', null, Rollcall_Collector::clean_ip( '203.0.113.999' ) );
check( 'header list rejected', null, Rollcall_Collector::clean_ip( '203.0.113.5, 198.51.100.2' ) );
check( 'non-string rejected', null, Rollcall_Collector::clean_ip( array( '192.0.2.1' ) ) );

// Truncation.
check( 'ua truncated to 512', 512, strlen( Rollcall_Collector::truncate( str_repeat( 'x', 900 ), Rollcall_Collector::UA_MAX ) ) );
check( 'multibyte truncation counts characters', 'ééé', Rollcall_Collector::truncate( 'éééé', 3 ) );
check( 'truncate null', null, Rollcall_Collector::truncate( null, 10 ) );

// Meta cleaning and cap.
check( 'forbidden keys stripped', array( 'reason' => 'invalid_username' ), Rollcall_Collector::clean_meta( array( 'reason' => 'invalid_username', 'password' => 'x', 'Token' => 'y' ) ) );
check( 'nested forbidden keys stripped', array( 'outer' => array( 'ok' => 1 ) ), Rollcall_Collector::clean_meta( array( 'outer' => array( 'ok' => 1, 'email' => 'a@example.org' ) ) ) );
check( 'oversize meta replaced', array( 'truncated' => true ), Rollcall_Collector::clean_meta( array( 'big' => str_repeat( 'z', 5000 ) ) ) );
check( 'small meta kept', array( 'from' => array( 'editor' ), 'to' => array( 'administrator' ) ), Rollcall_Collector::clean_meta( array( 'from' => array( 'editor' ), 'to' => array( 'administrator' ) ) ) );

// Hashes.
check( 'email hash normalizes case and space', hash_hmac( 'sha256', 'pat@example.org', 'salt-0123456789abcdef' ), Rollcall_Collector::email_hash( '  Pat@Example.org ', 'salt-0123456789abcdef' ) );
check( 'email hash null without salt', null, Rollcall_Collector::email_hash( 'pat@example.org', '' ) );
$key = '01k6testinstall0000000000.c2VjcmV0LXZhbHVlLWZvci10ZXN0cy1vbmx5';
check( 'session hash matches census verifier hash', Rollcall_Collector::verifier_hash( hash( 'sha256', 'tok123' ), $key ), Rollcall_Collector::session_hash( 'tok123', $key ) );
check( 'session hash null without token', null, Rollcall_Collector::session_hash( '', $key ) );

// Timestamps.
check( 'now_utc format', 1, preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', Rollcall_Collector::now_utc() ) );
check( 'format_utc', '2026-09-28T17:00:00.000000Z', Rollcall_Collector::format_utc( 1790614800 ) );
check( 'mysql_to_utc with micro', '2026-09-28T17:00:00.123456Z', Rollcall_Shipper::mysql_to_utc( '2026-09-28 17:00:00.123456' ) );
check( 'mysql_to_utc without micro', '2026-09-28T17:00:00.000000Z', Rollcall_Shipper::mysql_to_utc( '2026-09-28 17:00:00' ) );

// Install ID parsing.
check( 'install id parsed', '01k6testinstall0000000000', Rollcall_Settings::parse_install_id( $key ) );
check( 'no dot rejected', '', Rollcall_Settings::parse_install_id( 'nodotkey' ) );
check( 'leading dot rejected', '', Rollcall_Settings::parse_install_id( '.secret' ) );
check( 'trailing dot rejected', '', Rollcall_Settings::parse_install_id( '01k6testinstall0000000000.' ) );
check( 'uppercase id rejected', '', Rollcall_Settings::parse_install_id( 'ABCDEFGHIJKL.secret' ) );

// Signing.
$json = '{"schema":1,"sequence":1,"sent_at":"2026-09-28T17:00:00.000000Z","agent_version":"0.1.0","events":[]}';
list( $bytes, $encoding ) = Rollcall_Shipper::encode_body( $json, true );
check( 'gzip used', 'gzip', $encoding );
check( 'gzip round trip', $json, gzdecode( $bytes ) );
check( 'signature over gzip bytes', 'sha256=' . hash_hmac( 'sha256', $bytes, $key ), Rollcall_Shipper::sign( $bytes, $key ) );
check( 'signature differs from json signature', false, Rollcall_Shipper::sign( $bytes, $key ) === Rollcall_Shipper::sign( $json, $key ) );
list( $plain, $plain_encoding ) = Rollcall_Shipper::encode_body( $json, false );
check( 'plain body unchanged', $json, $plain );
check( 'plain body has no encoding', '', $plain_encoding );
check( 'signature format', 1, preg_match( '/^sha256=[0-9a-f]{64}$/', Rollcall_Shipper::sign( $plain, $key ) ) );

// Backoff.
check( 'backoff 1', 60, Rollcall_Shipper::backoff_delay( 1 ) );
check( 'backoff 2', 120, Rollcall_Shipper::backoff_delay( 2 ) );
check( 'backoff 4', 480, Rollcall_Shipper::backoff_delay( 4 ) );
check( 'backoff capped', 3600, Rollcall_Shipper::backoff_delay( 30 ) );

// Re-entry guard. Looking up the current user can validate a bad auth cookie, which fires
// auth_cookie_bad_hash, which records again. Simulate that loop: it must end with one row.
/**
 * Stand-in queue that counts inserts.
 */
class Rollcall_Queue {
	/**
	 * Inserted events.
	 *
	 * @var array
	 */
	public static $rows = array();

	/**
	 * Stub insert.
	 *
	 * @param array  $event Event.
	 * @param string $class Class.
	 * @return bool
	 */
	public static function insert( array $event, $class ) {
		self::$rows[] = $event;
		return true;
	}
}
$GLOBALS['rollcall_test_nested'] = 0;
/**
 * Stub that re-enters record(), as core does when it validates a bad cookie.
 *
 * @return int
 */
function get_current_user_id() {
	++$GLOBALS['rollcall_test_nested'];
	if ( $GLOBALS['rollcall_test_nested'] < 50 ) {
		Rollcall_Collector::record( 'auth.cookie_bad_hash', 'authentication', null );
	}
	return 0;
}
/**
 * Stub.
 *
 * @param int $id ID.
 * @return false
 */
function get_userdata( $id ) {
	return false;
}
/**
 * Stub.
 *
 * @return int
 */
function get_current_blog_id() {
	return 1;
}
/**
 * Stub.
 *
 * @return string
 */
function wp_generate_uuid4() {
	return '00000000-0000-4000-8000-000000000000';
}
/**
 * Stub.
 *
 * @param string $value Value.
 * @return string
 */
function wp_strip_all_tags( $value ) {
	return strip_tags( $value );
}
/**
 * Stub.
 *
 * @param string $value Value.
 * @return string
 */
function wp_check_invalid_utf8( $value ) {
	return (string) $value;
}
/**
 * Stub.
 *
 * @param mixed $value Value.
 * @return mixed
 */
function wp_unslash( $value ) {
	return $value;
}
$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (test)';
Rollcall_Collector::record( 'auth.cookie_bad_hash', 'authentication', null );
check( 'nested record() does not loop', 1, $GLOBALS['rollcall_test_nested'] );
check( 'nested record() queues one row', 1, count( Rollcall_Queue::$rows ) );
Rollcall_Queue::$rows = array();
Rollcall_Collector::record( 'auth.cookie_bad_hash', 'authentication', null, array( 'actor_id' => null ) );
check( 'explicit actor skips the current user lookup', 1, $GLOBALS['rollcall_test_nested'] );
check( 'guard released after each record()', 1, count( Rollcall_Queue::$rows ) );

echo sprintf( "%d passed, %d failed\n", $passes, $failures );
exit( $failures > 0 ? 1 : 0 );
