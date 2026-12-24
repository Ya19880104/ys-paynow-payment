<?php
/**
 * 整合測試：真的 WooCommerce ＋ 假的 PayNow
 *
 * 只能在測試站跑：YS_PNP_TEST=cli wp eval-file run.php
 * 建立的訂單、訂閱、會員在結束時刪除。
 *
 * @package yangsheep\paynow\payment
 */

use yangsheep\paynow\payment\admin\YSOrderMetaBox;
use yangsheep\paynow\payment\cron\YSRecheck;
use yangsheep\paynow\payment\handlers\YSOnsiteEndpoints;
use yangsheep\paynow\payment\handlers\YSRedirectEndpoints;
use yangsheep\paynow\payment\handlers\YSRefunds;
use yangsheep\paynow\payment\subscription\YSSubscriptions;
use yangsheep\paynow\payment\utils\YSAttempts;
use yangsheep\paynow\payment\utils\YSOrderLock;

require_once __DIR__ . '/erase.php';
if ( ! class_exists( 'YSPaynowMock', false ) || ! defined( 'WP_CLI' ) ) {
	echo "沒有載入假的 PayNow，停止。\n";
	return;
}

$GLOBALS['pnp'] = array( 'pass' => 0, 'fail' => 0, 'orders' => array(), 'users' => array(), 'complete' => array(), 'title' => '' );
add_action(
	'woocommerce_payment_complete',
	function ( $id ) {
		$GLOBALS['pnp']['complete'][ $id ] = ( $GLOBALS['pnp']['complete'][ $id ] ?? 0 ) + 1;
	}
);

// 測試訂單只有費用項目，WooCommerce 會直接標成「完成」；改成和一般商品相同。
add_filter(
	'woocommerce_payment_complete_order_status',
	function () {
		return 'processing';
	},
	5
);

function title( $text ) {
	$GLOBALS['pnp']['title'] = $text;
}
function same( $name, $expected, $actual ) {
	if ( $expected === $actual ) {
		++$GLOBALS['pnp']['pass'];
		return;
	}
	++$GLOBALS['pnp']['fail'];
	echo '✗ ', $GLOBALS['pnp']['title'], '：', $name, "\n    預期 ", wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ), "\n    實際 ", wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ), "\n";
}
function ok( $name, $actual ) {
	same( $name, true, (bool) $actual );
}
function fresh( $order ) {
	return YSOrderLock::fresh( is_object( $order ) ? $order->get_id() : (int) $order );
}
function make_order( $method, $total = 1250, $user = 0 ) {
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$fee   = new WC_Order_Item_Fee();
	$fee->set_name( 'YS PayNow 測試項目' );
	$fee->set_total( (string) $total );
	$fee->set_tax_status( 'none' );
	$order->add_item( $fee );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_last_name( '王' );
	$order->set_billing_email( 'pnp-test@example.com' );
	$order->set_billing_phone( '0912345678' );
	$order->set_billing_country( 'TW' );
	$order->set_billing_address_1( '測試路 1 號' );
	$order->calculate_totals( false );
	$gateways = WC()->payment_gateways()->payment_gateways();
	$order->set_payment_method( $gateways[ $method ] );
	$order->save();
	$GLOBALS['pnp']['orders'][] = $order->get_id();
	// 好幾組同時建立訂單時，資料庫偶爾會因為互相等待而拒絕寫入，金額就會是 0；和外掛無關，重建一張。
	return (float) $total === (float) fresh( $order )->get_total() ? $order : make_order( $method, $total, $user );
}
function step( $step, $order, array $post = array() ) {
	$_POST = wp_slash( array_merge( array( 'order_id' => (string) $order->get_id(), 'order_key' => $order->get_order_key() ), $post ) );
	$class = new ReflectionClass( YSOnsiteEndpoints::class );
	$find  = $class->getMethod( 'requested_order' );
	$run   = $class->getMethod( $step );
	if ( PHP_VERSION_ID < 80100 ) {
		$find->setAccessible( true );
		$run->setAccessible( true );
	}
	$found = $find->invoke( null );
	$answer = is_array( $found ) ? $found : $run->invoke( null, $found );
	$_POST = array();
	return $answer;
}
function attempt( $order, $key = null ) {
	$order = fresh( $order );
	return null === $key ? YSAttempts::latest( $order ) : YSAttempts::get( $order, $key );
}
/** 讓一次付款看起來是好一陣子以前送出的 */
function age( $order, $key, $seconds, $due = null ) {
	YSOrderLock::run(
		$order->get_id(),
		function ( $order ) use ( $key, $seconds, $due ) {
			$attempt             = YSAttempts::get( $order, $key );
			$attempt['sent']    -= $seconds;
			$attempt['created'] -= $seconds;
			if ( null !== $due ) {
				$attempt['due'] = $due;
			}
			YSAttempts::put( $order, $attempt );
			$order->save();
		}
	);
}
function notes( $order, $text ) {
	$count = 0;
	foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
		$count += false !== strpos( $note->content, $text ) ? 1 : 0;
	}
	return $count;
}
function completed( $order ) {
	return $GLOBALS['pnp']['complete'][ $order->get_id() ] ?? 0;
}
function mails_about( $order ) {
	$count = 0;
	foreach ( YSPaynowMock::$mails as $mail ) {
		$count += false !== strpos( $mail['subject'] . $mail['message'], (string) $order->get_order_number() ) ? 1 : 0;
	}
	return $count;
}
/** 顧客把付款走到「已送出」 */
function send_onsite( $order, array $post = array() ) {
	$ready = step( 'prepare', $order, $post );
	same( '準備付款', true, $ready['ok'] ?? $ready );
	if ( empty( $ready['ok'] ) ) {
		$now = fresh( $order );
		echo '    訂單 ', $order->get_id(), '：', wp_json_encode( array( $now->get_status(), $now->get_total(), $now->get_payment_method() ) ), "\n";
	}
	$check = step( 'check', $order, array( 'attempt' => $ready['attempt'] ?? '' ) + $post );
	same( '付款前檢查', array( 'ok' => true ), $check );
	return attempt( $order, $ready['attempt'] );
}
function make_user() {
	$id = wp_insert_user(
		array(
			'user_login' => 'pnptest' . wp_rand( 100000, 999999 ),
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 'pnptest' . wp_rand( 100000, 999999 ) . '@example.com',
			'role'       => 'customer',
		)
	);
	$GLOBALS['pnp']['users'][] = $id;
	return $id;
}
function legacy_post( $order, array $fields, $with_state = true ) {
	$attempt = attempt( $order );
	$post    = $fields + array(
		'OrderNo'    => $attempt ? $attempt['key'] : (string) $order->get_order_number(),
		'TotalPrice' => (string) ( $attempt ? $attempt['amount'] : (int) $order->get_total() ),
		'Note1'      => (string) $order->get_id(),
		'BuysafeNo'  => '8000001112240000001',
		'PayType'    => '01',
	);
	$post['PassCode'] = strtoupper( sha1( YSPaynowMock::WEB_NO . $post['OrderNo'] . $post['TotalPrice'] . YSPaynowMock::PASSWORD . ( $with_state ? $post['TranStatus'] : '' ) ) );
	return $post;
}
/** PayNow 送來跳轉付款的結果；不能處理時回傳原因 */
function legacy_receive( array $post ) {
	list( $code, $outcome ) = YSRedirectEndpoints::handle( $post );
	$refused                = array( 400 => 'refused', 404 => 'not_found' );
	return $refused[ $code ] ?? $outcome;
}
/** 另一個連線先拿走訂單鎖，模擬別人正在處理這張訂單 */
function hold_lock( $order ) {
	$name = new ReflectionMethod( YSOrderLock::class, 'name' );
	if ( PHP_VERSION_ID < 80100 ) {
		$name->setAccessible( true );
	}
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	same( '別人先拿到鎖', '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 1)', $name->invoke( null, $order->get_id() ) ) ) );
	return $other;
}
/**
 * 店家在訂單頁填退款帳戶後按「更新」
 *
 * @return array 這段文字出現在：WooCommerce 的提示、重新載入後的 PayNow 區塊（新版、舊版訂單頁各一次）
 */
function save_bank( $order, array $bank, $text ) {
	require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
	$_POST['ys_paynow_bank'] = $bank;
	YSOrderMetaBox::save_bank( $order->get_id() );
	unset( $_POST['ys_paynow_bank'] );
	$seen                                 = array( false !== strpos( implode( '', WC_Admin_Meta_Boxes::$meta_box_errors ), $text ) );
	WC_Admin_Meta_Boxes::$meta_box_errors = array(); // 不清掉的話，程式結束時會存起來，顯示給下一個打開後台的人
	foreach ( array( 'woocommerce_redirect_order_location', 'redirect_post_location' ) as $hook ) {
		$url = apply_filters( $hook, 'https://example.com/?post=1', $order->get_id(), $order );
		remove_all_filters( $hook );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		ob_start();
		YSOrderMetaBox::render( fresh( $order ) );
		$seen[] = false !== strpos( ob_get_clean(), $text );
	}
	$_GET = array();
	return $seen;
}
/** 執行期間，內容符合的寫入都會被資料庫拒絕 */
function broken_db( $pattern, callable $run ) {
	global $wpdb;
	$break = function ( $query ) use ( $pattern ) {
		return preg_match( '/^\s*(INSERT|UPDATE)\b/i', $query ) && preg_match( $pattern, $query ) ? $query . ' ys_pnp_broken )' : $query;
	};
	$quiet = $wpdb->suppress_errors( true );
	add_filter( 'query', $break );
	try {
		return $run();
	} finally {
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $quiet );
	}
}
/** 執行期間，一到這個掛鉤，別的外掛就發生程式錯誤（例如 PHP 8 的 TypeError，WooCommerce 接不住） */
function other_plugin_breaks( callable $run, $hook = 'woocommerce_order_status_processing' ) {
	$break = function () {
		throw new TypeError( '別的外掛壞了' );
	};
	add_action( $hook, $break );
	try {
		return $run();
	} finally {
		remove_action( $hook, $break );
	}
}
function mails_with( $text ) {
	return count(
		array_filter(
			YSPaynowMock::$mails,
			function ( $mail ) use ( $text ) {
				return false !== strpos( $mail['message'], $text );
			}
		)
	);
}
function on_plan( $hook, array $args ) {
	return count(
		as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => YSRecheck::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 5,
			),
			'ids'
		)
	);
}
/** 時間到了：由真正的排程程式執行排好的下一次。回傳第幾次、原本排的時間、執行結果；沒有排就回 null */
function tick( $hook, $order, $key ) {
	foreach ( range( 0, 12 ) as $n ) {
		$args = array( $order->get_id(), $key, $n );
		$ids  = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => YSRecheck::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( $ids ) {
			$id   = reset( $ids );
			$time = as_next_scheduled_action( $hook, $args, YSRecheck::GROUP );
			ActionScheduler::runner()->process_action( $id, 'ys-pnp-test' );
			return array( $n, $time, ActionScheduler::store()->get_status( $id ) );
		}
	}
	return null;
}
/** 清掉排好的查詢，像是早就查完了 */
function no_plan( $hook, $order, $key ) {
	foreach ( range( 0, 12 ) as $n ) {
		as_unschedule_all_actions( $hook, array( $order->get_id(), $key, $n ), YSRecheck::GROUP );
	}
}

try {
	$only = getenv( 'YS_PNP_ONLY' );
	foreach ( glob( __DIR__ . '/case-*.php' ) as $file ) {
		if ( $only && false === strpos( $file, $only ) ) {
			continue;
		}
		YSPaynowMock::set( 'rules', array() );
		YSPaynowMock::$override = array();
		YSPaynowMock::$before   = array();
		wp_set_current_user( 0 );
		$before = $GLOBALS['pnp']['fail'];
		$start  = microtime( true );
		try {
			require $file;
		} catch ( \Throwable $e ) {
			++$GLOBALS['pnp']['fail'];
			echo '✗ ', $GLOBALS['pnp']['title'], '：程式中斷 ', $e->getMessage(), ' @ ', basename( $e->getFile() ), ':', $e->getLine(), "\n";
		}
		echo $before === $GLOBALS['pnp']['fail'] ? '✓ ' : '✗ ', basename( $file, '.php' ), sprintf( "（%.1f 秒）\n", microtime( true ) - $start );
	}
} finally {
	wp_set_current_user( 0 );
	foreach ( array_unique( $GLOBALS['pnp']['orders'] ) as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order ) {
			continue;
		}
		foreach ( YSAttempts::all( $order ) as $key => $attempt ) {
			foreach ( range( 0, 12 ) as $n ) {
				as_unschedule_all_actions( YSRecheck::HOOK, array( $id, (string) $key, $n ), YSRecheck::GROUP );
				as_unschedule_all_actions( YSRecheck::CLAIM, array( $id, (string) $key, $n ), YSRecheck::GROUP );
			}
		}
		foreach ( array_keys( YSRefunds::all( $order ) ) as $key ) {
			foreach ( range( 0, 5 ) as $n ) {
				as_unschedule_all_actions( YSRefunds::HOOK, array( $id, (string) $key, $n ), YSRecheck::GROUP );
			}
		}
		as_unschedule_all_actions( YSSubscriptions::RETRY, array( $id ), YSRecheck::GROUP );
		ys_pnp_erase( $order );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $GLOBALS['pnp']['users'] as $id ) {
		foreach ( WC_Payment_Tokens::get_customer_tokens( $id ) as $token ) {
			$token->delete();
		}
		wp_delete_user( $id );
	}
}
// 好幾組同時跑時，資料庫偶爾會因為互相等待而拒絕寫入；印出來才分得出是測試環境還是外掛的問題。
$errors = array_filter(
	$GLOBALS['EZSQL_ERROR'] ?? array(),
	function ( $error ) {
		return false === strpos( $error['query'], 'ys_pnp_broken' );
	}
);
foreach ( array_slice( $errors, 0, 5 ) as $error ) {
	echo '資料庫錯誤：', $error['error_str'], ' ← ', substr( preg_replace( '/\s+/', ' ', $error['query'] ), 0, 160 ), "\n";
}
echo \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? '新版訂單儲存' : '舊版訂單儲存', '，整合測試：', $GLOBALS['pnp']['pass'], ' 通過，', $GLOBALS['pnp']['fail'], " 失敗\n";
