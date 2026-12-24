<?php
/**
 * 清掉測試留在測試站的資料；不加 go 只列出，不刪
 *
 * 1. YS_PNP_SINCE='2026-12-23 19:00:00' YS_PNP_TEST=cli YS_PNP_HPOS=no wp eval-file clean.php old [go]  用舊儲存方式建的測試訂單
 * 2. YS_PNP_SINCE='2026-12-23 19:00:00' wp eval-file clean.php [go]                                      其餘全部
 * 3. 最後才移除 mu-plugins 裡的載入程式與這個資料夾
 *
 * YS_PNP_SINCE 是開始測試的時間（UTC）。只認三種記號：測試信箱 pnp…@example.com、訂單欄位 _ys_pnp_test、帳號 pnptest…。
 */
global $wpdb;
require_once __DIR__ . '/erase.php';
$go    = in_array( 'go', $args, true );
$since = (string) getenv( 'YS_PNP_SINCE' );
if ( ! preg_match( '/^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d$/D', $since ) ) {
	echo "請先指定 YS_PNP_SINCE（開始測試的時間，UTC）\n";
	return;
}
$p     = $wpdb->prefix;
$say   = function ( $what, $value ) {
	echo $what, '：', is_scalar( $value ) ? $value : wp_json_encode( $value, JSON_UNESCAPED_UNICODE ), "\n";
};
$mail = "LIKE 'pnp%@example.com'";

if ( in_array( 'old', $args, true ) ) {
	$list = $wpdb->get_results( "SELECT DISTINCT p.ID, p.post_type FROM {$p}posts p JOIN {$p}postmeta m ON m.post_id=p.ID AND m.meta_key='_billing_email' AND m.meta_value $mail WHERE p.post_type IN ('shop_order','shop_subscription') AND p.post_modified_gmt >= '$since' ORDER BY p.post_type DESC, p.ID DESC" );
	$n    = 0;
	foreach ( $list as $row ) {
		$order = wc_get_order( $row->ID );
		if ( $go && $order && preg_match( '/^pnp[a-z0-9-]*@example\.com$/D', (string) $order->get_billing_email() ) ) {
			ys_pnp_erase( $order );
			++$n;
		}
	}
	$say( '舊儲存方式：找到', count( $list ) );
	$say( '舊儲存方式：已刪除', $n );
	return;
}

// 訂單與訂閱
$rows = $wpdb->get_results( "SELECT DISTINCT o.id, o.type, o.status, o.billing_email, o.date_created_gmt, o.customer_id FROM {$p}wc_orders o LEFT JOIN {$p}wc_orders_meta m ON m.order_id=o.id AND m.meta_key='_ys_pnp_test' WHERE o.type IN ('shop_order','shop_subscription') AND ( o.billing_email $mail OR m.id IS NOT NULL )" );
$old  = array_filter( $rows, function ( $r ) use ( $since ) { return $r->date_created_gmt && $r->date_created_gmt < $since; } );
$odd  = array_filter( $rows, function ( $r ) { return '' !== (string) $r->billing_email && ! preg_match( '/^pnp[a-z0-9-]*@example\.com$/D', $r->billing_email ); } );
$say( '訂單與訂閱', array_count_values( wp_list_pluck( $rows, 'type' ) ) );
$say( '其中建立時間比測試早的（應該是 0，除了刻意設早的續訂單）', count( $old ) );
$say( '其中信箱不是測試信箱的（應該是 0）', array_map( function ( $r ) { return $r->id; }, array_values( $odd ) ) );
$posts = $wpdb->get_col( "SELECT DISTINCT p.ID FROM {$p}posts p JOIN {$p}postmeta m ON m.post_id=p.ID AND m.meta_key='_billing_email' AND m.meta_value $mail WHERE p.post_type IN ('shop_order','shop_subscription')" );
$say( '舊儲存方式的測試訂單（要先用 old 刪掉）', count( $posts ) );

// 會員
$users = $wpdb->get_results( "SELECT ID, user_login, user_email, user_registered FROM {$p}users WHERE ( user_login LIKE 'pnptest%' OR user_email $mail ) AND user_registered >= '$since'" );
$say( '會員', count( $users ) );
$roles = array();
foreach ( $users as $u ) {
	$roles = array_merge( $roles, get_userdata( $u->ID )->roles );
}
$say( '會員的角色', array_count_values( $roles ) );
$say( '會員寫過的文章', $users ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}posts WHERE post_author IN (" . implode( ',', array_map( 'intval', wp_list_pluck( $users, 'ID' ) ) ) . ") AND post_type NOT IN ('shop_order_placehold','shop_order','shop_subscription')" ) : 0 );
$other = $wpdb->get_col( "SELECT user_login FROM {$p}users WHERE user_registered >= '$since' AND user_login NOT LIKE 'pnptest%' AND user_email NOT $mail" );
$say( '同時期別人建的會員（不動）', count( $other ) );

// 選項、排程、頁面
$options = $wpdb->get_col( "SELECT option_name FROM {$p}options WHERE option_name LIKE 'ys\_pnp\_mock%' OR option_name='ys_paynow_payment_paused_actions' OR option_name LIKE 'ys\_paynow\_payment\_last\_%'" );
$say( '選項', count( $options ) );
$group   = (int) $wpdb->get_var( "SELECT group_id FROM {$p}actionscheduler_groups WHERE slug='ys-paynow-payment'" );
$actions = $group ? $wpdb->get_col( "SELECT action_id FROM {$p}actionscheduler_actions WHERE group_id=$group" ) : array();
$say( '本外掛的排程（全部是測試產生的）', count( $actions ) );
$pages = $wpdb->get_results( "SELECT ID, post_title, post_status FROM {$p}posts WHERE post_type='page' AND post_name='pnp-test-block-checkout'" );
$say( '測試頁面', $pages );
$product = function () {
	return array( 723 => (int) get_post_meta( 723, 'total_sales', true ), 1074 => (int) get_post_meta( 1074, 'total_sales', true ) );
};
$say( '商品銷量', $product() );

// 沒有主人的殘留：WooCommerce 刪訂單時會留下備註、訂閱的品項、報表列與跑完的排程。
// 只看編號在第一張測試訂單之後、而且訂單已經不存在的。
$is_gone = "LEFT JOIN {$p}posts p ON p.ID=t.%1\$s LEFT JOIN {$p}wc_orders o ON o.id=t.%1\$s WHERE p.ID IS NULL AND o.id IS NULL";
$first   = function () use ( $wpdb, $p, $since, $is_gone, $rows ) {
	$found   = array_map( 'intval', wp_list_pluck( $rows, 'id' ) ); // 這次找到的測試訂單
	$found[] = (int) $wpdb->get_var( "SELECT MIN(t.comment_post_ID) FROM {$p}comments t " . sprintf( $is_gone, 'comment_post_ID' ) . " AND t.comment_type='order_note' AND t.comment_date_gmt >= '$since'" );
	$found[] = (int) $wpdb->get_var( "SELECT MIN(t.order_id) FROM {$p}wc_order_stats t " . sprintf( $is_gone, 'order_id' ) . " AND t.date_created_gmt >= '$since'" );
	$found[] = (int) $wpdb->get_var( "SELECT MIN(t.id) FROM ( SELECT CAST(SUBSTRING(args,2) AS UNSIGNED) AS id FROM {$p}actionscheduler_actions WHERE hook='wc-admin_import_orders' AND scheduled_date_gmt >= '$since' ) t " . sprintf( $is_gone, 'id' ) );
	$found   = array_filter( $found );
	return $found ? min( $found ) : 0;
};
$places  = array(
	'comments'                  => 'comment_post_ID',
	'woocommerce_order_items'   => 'order_id',
	'wc_order_addresses'        => 'order_id',
	'wc_order_operational_data' => 'order_id',
	'wc_orders_meta'            => 'order_id',
	'wc_order_stats'            => 'order_id',
	'wc_order_product_lookup'   => 'order_id',
	'wc_order_coupon_lookup'    => 'order_id',
	'wc_order_tax_lookup'       => 'order_id',
	'postmeta'                  => 'post_id',
);
$jobs    = function ( int $from ) {
	return "status IN ('complete','canceled','failed') AND ( ( hook IN ('wc-admin_import_orders','wmp_get_ecpay_cvs_code') AND CAST(SUBSTRING(args,2) AS UNSIGNED) >= $from ) OR ( args LIKE '{\"subscription_id\":%' AND CAST(SUBSTRING(args,20) AS UNSIGNED) >= $from ) )";
};
$orphans = function () use ( $wpdb, $p, $first, $places, $is_gone, $jobs, $say ) {
	$from = $first();
	$list = array();
	foreach ( $from ? $places : array() as $table => $column ) {
		$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}$table t " . sprintf( $is_gone, $column ) . " AND t.$column >= $from" );
		if ( $n ) {
			$list[ $table ] = $n;
		}
	}
	if ( $from ) {
		$list['跑完的排程'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}actionscheduler_actions WHERE " . $jobs( $from ) );
	}
	$say( '沒有主人的殘留（從編號 ' . $from . ' 起）', $list );
	return $from;
};
$orphans();
$visits = "session_value LIKE '%pnp%@example.com%'";
$say( '測試的購物車連線', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}woocommerce_sessions WHERE $visits" ) );
if ( ! $go ) {
	return;
}

set_time_limit( 0 );
$ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
usort( $rows, function ( $a, $b ) { return strcmp( $b->type, $a->type ) ?: $b->id - $a->id; } ); // 先訂閱再訂單
$done = array( 'shop_subscription' => 0, 'shop_order' => 0 );
foreach ( $rows as $r ) {
	$order = wc_get_order( $r->id );
	if ( $order && ( preg_match( '/^pnp[a-z0-9-]*@example\.com$/D', (string) $order->get_billing_email() ) || $order->get_meta( '_ys_pnp_test' ) ) ) {
		ys_pnp_erase( $order );
		++$done[ $r->type ];
	}
}
$say( '已刪除', $done );

require_once ABSPATH . 'wp-admin/includes/user.php';
$count = 0;
foreach ( $users as $u ) {
	foreach ( WC_Payment_Tokens::get_customer_tokens( $u->ID ) as $token ) {
		$token->delete();
	}
	$count += wp_delete_user( $u->ID ) ? 1 : 0;
}
$say( '已刪除會員', $count );
foreach ( $options as $name ) {
	delete_option( $name );
}
foreach ( $pages as $page ) {
	wp_delete_post( $page->ID, true );
}
foreach ( $actions as $id ) {
	ActionScheduler::store()->delete_action( $id );
}

$wpdb->query( "DELETE FROM {$p}wc_customer_lookup WHERE email $mail" );

$from = $orphans();
if ( $from ) {
	$wpdb->query( "DELETE m FROM {$p}commentmeta m JOIN {$p}comments t ON t.comment_ID=m.comment_id " . sprintf( $is_gone, 'comment_post_ID' ) . " AND t.comment_post_ID >= $from" );
	$wpdb->query( "DELETE m FROM {$p}woocommerce_order_itemmeta m JOIN {$p}woocommerce_order_items t ON t.order_item_id=m.order_item_id " . sprintf( $is_gone, 'order_id' ) . " AND t.order_id >= $from" );
	$wpdb->query( "DELETE l FROM {$p}actionscheduler_logs l JOIN {$p}actionscheduler_actions a ON a.action_id=l.action_id WHERE " . $jobs( $from ) );
	$wpdb->query( "DELETE FROM {$p}actionscheduler_actions WHERE " . $jobs( $from ) );
	// 備註最後刪：要靠它找出第一張測試訂單的編號。
	foreach ( array_reverse( $places ) as $table => $column ) {
		$wpdb->query( "DELETE t FROM {$p}$table t " . sprintf( $is_gone, $column ) . " AND t.$column >= $from" );
	}
}
$wpdb->query( "DELETE FROM {$p}woocommerce_sessions WHERE $visits" );
$orphans();
$list = $ids ? implode( ',', $ids ) : '-1'; // 用 0 會找到所有沒有上層的訂單

// 核對
$say( '剩下的訂單', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wc_orders WHERE id IN ($list) OR parent_order_id IN ($list) OR billing_email $mail" ) );
$say( '剩下的訂單欄位', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wc_orders_meta WHERE order_id IN ($list)" ) );
$say( '剩下的訂單品項', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}woocommerce_order_items WHERE order_id IN ($list)" ) );
$say( '剩下的訂單備註', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}comments WHERE comment_post_ID IN ($list)" ) );
$say( '剩下的佔位文章', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}posts WHERE ID IN ($list)" ) );
$say( '剩下的舊式欄位', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}postmeta WHERE post_id IN ($list)" ) );
$say( '剩下的報表列', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wc_order_stats WHERE order_id IN ($list)" ) );
$say( '剩下的顧客報表列', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wc_customer_lookup WHERE email $mail" ) );
$tables = $wpdb->get_results( $wpdb->prepare( "SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema=%s AND ( column_name LIKE '%%mail%%' OR column_name='meta_value' ) AND data_type IN ('varchar','char','text','longtext','mediumtext','tinytext')", DB_NAME ) );
$left   = array();
foreach ( $tables as $t ) {
	$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t->t}` WHERE `{$t->c}` $mail" );
	if ( $n ) {
		$left[ $t->t . '.' . $t->c ] = $n;
	}
}
$say( '還有測試信箱的資料表', $left );
$subs = array_map( 'intval', wp_list_pluck( array_filter( $rows, function ( $r ) { return 'shop_subscription' === $r->type; } ), 'id' ) );
$wait = 0;
foreach ( $subs as $id ) {
	$wait += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}actionscheduler_actions WHERE status='pending' AND args='{\"subscription_id\":$id}'" );
}
$say( '測試訂閱還在等的排程', $wait );
if ( $wpdb->get_var( "SHOW TABLES LIKE '{$p}wcs_payment_retries'" ) ) {
	$say( '測試訂單的扣款重試紀錄', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wcs_payment_retries WHERE order_id IN ($list)" ) );
}
$say( '剩下的會員', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}users WHERE user_login LIKE 'pnptest%' OR user_email $mail" ) );
$say( '剩下的選項', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}options WHERE option_name LIKE 'ys\_pnp\_%' OR option_name LIKE 'ys\_paynow\_payment\_last\_%'" ) );
$say( '剩下的排程', $group ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}actionscheduler_actions WHERE group_id=$group" ) : 0 );
$say( '商品銷量', $product() );
