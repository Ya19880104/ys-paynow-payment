<?php
/**
 * 本機單元測試用的最小 WordPress 環境
 *
 * 只補外掛的純運算類別會用到的函式；需要真的 WooCommerce 的測試在 tests/integration。
 *
 * @package yangsheep\paynow\payment
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'YS_PAYNOW_PAYMENT_VERSION', 'test' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['ys_test_options'] = array();
$GLOBALS['ys_test_writes']  = 0;
$GLOBALS['ys_test_failed']  = 0;
$GLOBALS['ys_test_passed']  = 0;

function __( $text ) { return $text; }
function esc_html__( $text ) { return $text; }
function get_option( $key, $default = false ) { return $GLOBALS['ys_test_options'][ $key ] ?? $default; }
function update_option( $key, $value ) {
	// 和 WordPress 一樣：值沒有變就不寫入。
	if ( ( $GLOBALS['ys_test_options'][ $key ] ?? null ) === $value ) {
		return false;
	}
	++$GLOBALS['ys_test_writes'];
	$GLOBALS['ys_test_options'][ $key ] = $value;
	return true;
}
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function sanitize_text_field( $text ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) ); }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
function wp_date( $format, $timestamp, $zone ) { return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone )->format( $format ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }

class WP_Error {}

spl_autoload_register(
	function ( $class ) {
		$prefix = 'yangsheep\\paynow\\payment\\';
		if ( 0 === strncmp( $prefix, $class, strlen( $prefix ) ) ) {
			require dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

/**
 * 比對
 *
 * @param string $name     項目。
 * @param mixed  $expected 預期。
 * @param mixed  $actual   實際。
 */
function same( $name, $expected, $actual ) {
	if ( $expected === $actual ) {
		++$GLOBALS['ys_test_passed'];
		return;
	}
	++$GLOBALS['ys_test_failed'];
	echo 'FAIL ' . $name . "\n  expected " . var_export( $expected, true ) . "\n  actual   " . var_export( $actual, true ) . "\n";
}

/** 結束並回報 */
function finish( $title ) {
	echo $title . ': ' . $GLOBALS['ys_test_passed'] . ' passed, ' . $GLOBALS['ys_test_failed'] . " failed\n";
	exit( $GLOBALS['ys_test_failed'] ? 1 : 0 );
}
