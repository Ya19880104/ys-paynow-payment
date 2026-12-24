<?php
/**
 * 假的 PayNow（只給測試站用）
 *
 * 攔下送往 PayNow 的請求，照設定回答；其他對外連線一律擋掉，測試不會碰到真的服務。
 * 設定用過濾器提供，不寫進資料庫，所以同時使用這個站的人不受影響。
 *
 * @package yangsheep\paynow\payment
 */

defined( 'ABSPATH' ) || exit;

use yangsheep\paynow\payment\api\YSRedirectCrypto;

final class YSPaynowMock {

	const STORE = 'ys_pnp_mock_state';

	const PUBLIC_KEY  = 'mock_public_key';
	const PRIVATE_KEY = 'mock_private_key';
	const WEB_NO      = '28229955';
	const PASSWORD    = 'mockpass01';

	const GCM_KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
	const GCM_IV  = 'vvvvvvvvvvvvvvvv';

	/** @var array 收到的請求（只留在記憶體） */
	public static $calls = array();

	/** @var array 寄出的信 */
	public static $mails = array();

	/** @var bool 狀態是否存進資料庫（網頁測試要跨請求） */
	public static $persist = false;

	/** @var string 狀態存在哪個設定；同時跑的測試各用各的 */
	public static $store = self::STORE;

	/** @var array|null */
	private static $state = null;

	/** 開始攔截 */
	public static function start( bool $with_settings = true ) {
		add_filter( 'pre_http_request', array( __CLASS__, 'http' ), 1, 3 );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'mail' ), 1, 2 );
		if ( $with_settings ) {
			self::$override = self::$persist ? (array) self::get( 'override', array() ) : array();
			foreach ( self::settings() as $name => $value ) {
				add_filter(
					'pre_option_' . $name,
					function () use ( $name ) {
						return self::settings()[ $name ];
					}
				);
				// 測試儲存設定時只記在測試狀態裡，不改真的設定。
				add_filter(
					'pre_update_option_' . $name,
					function ( $value, $old ) use ( $name ) {
						self::$override[ $name ] = $value;
						if ( self::$persist ) {
							self::set( 'override', self::$override );
						}
						return $old;
					},
					10,
					2
				);
			}
		}
	}

	/** @var array 測試中途要改的設定 */
	public static $override = array();

	/** @var array<string,callable> 某個動作送到之前先做的事，用來模擬別人剛好也在操作 */
	public static $before = array();

	/** 測試用設定 */
	public static function settings(): array {
		$on       = array( 'enabled' => 'yes' );
		$settings = array(
			'ys_paynow_payment_onsite_enabled'      => 'yes',
			'ys_paynow_payment_redirect_enabled'    => 'yes',
			'ys_paynow_payment_onsite_testmode'     => 'yes',
			'ys_paynow_payment_redirect_testmode'   => 'yes',
			'ys_paynow_payment_production_public_key'  => '',
			'ys_paynow_payment_production_private_key' => '',
			'ys_paynow_payment_accent_color'        => '',
			'ys_paynow_payment_sandbox_public_key'  => self::PUBLIC_KEY,
			'ys_paynow_payment_sandbox_private_key' => self::PRIVATE_KEY,
			'ys_paynow_payment_redirect_web_no'     => self::WEB_NO,
			'ys_paynow_payment_redirect_password'   => self::PASSWORD,
			'ys_paynow_payment_cancel_expired'      => 'yes',
			'ys_paynow_payment_debug_log'           => 'no',
			'ys_paynow_payment_migrated_at'         => '1766500000',
			'ys_paynow_payment_migrated_copy'       => '',
		);
		foreach ( array( 'onsite_notice', 'onsite_refused', 'onsite_found', 'redirect_notice', 'redirect_refused', 'redirect_found', 'recheck' ) as $name ) {
			$settings[ 'ys_paynow_payment_last_' . $name ] = 0;
		}
		foreach ( array( 'credit' => array( 'save_card' => 'yes' ), 'credit_subscription' => array(), 'installment' => array( 'periods' => array( '3', '6' ), 'min_total' => '0' ), 'atm' => array( 'expire_days' => '3' ), 'cvs' => array( 'expire_days' => '3' ), 'linepay' => array( 'channel_id' => '1234567890' ), 'applepay' => array( 'merchant_identifier' => 'merchant.test.mock', 'domain_file' => 'APPLE-DOMAIN-FILE-TEST' ) ) as $id => $more ) {
			$settings[ 'woocommerce_ys_paynow_' . $id . '_settings' ] = $on + $more;
		}
		foreach ( array( 'credit', 'virtual-account', 'webatm', 'ibon', 'barcode', 'credit-installment', 'famiport', 'icash', 'unionpay' ) as $id ) {
			$settings[ 'woocommerce_paynow-' . $id . '_settings' ] = $on;
		}
		return array_merge( $settings, self::$override );
	}

	/*
	| 狀態
	*/

	public static function get( string $name, $default = null ) {
		self::load();
		return self::$state[ $name ] ?? $default;
	}

	public static function set( string $name, $value ) {
		self::load();
		self::$state[ $name ] = $value;
		if ( self::$persist ) {
			update_option( self::$store, self::$state, false );
		}
	}

	private static function load() {
		if ( self::$persist ) {
			wp_cache_delete( self::$store, 'options' );
			self::$state = (array) get_option( self::$store, array() );
		} elseif ( null === self::$state ) {
			self::$state = array();
		}
	}

	/** 改一筆付款的內容 */
	public static function intent( string $id, array $change ) {
		$all        = self::get( 'intents', array() );
		$all[ $id ] = array_replace_recursive( $all[ $id ] ?? array(), $change );
		self::set( 'intents', $all );
	}

	/** 這筆付款成功 */
	public static function succeed( string $id, array $payment = array(), array $meta = array() ) {
		$intent = self::get( 'intents', array() )[ $id ];
		self::intent(
			$id,
			array(
				'status'  => 'success',
				'payment' => array_merge(
					array(
						'status'        => 'Success',
						'amount'        => $intent['amount'],
						'currency'      => 'TWD',
						'transactionNo' => '80000011' . str_pad( (string) wp_rand( 1, 99999999999 ), 11, '0', STR_PAD_LEFT ),
						'meta'          => $meta + array(
							'lastFourDigitsOfCard' => '4242',
							'cardType'             => 'VISA',
							'approvalCode'         => '123456',
						),
					),
					$payment
				),
			)
		);
	}

	/** 最近一次某個動作的請求內容 */
	public static function last( string $op ) {
		foreach ( array_reverse( self::$calls ) as $call ) {
			if ( $call['op'] === $op ) {
				return $call['body'];
			}
		}
		return null;
	}

	public static function count( string $op ): int {
		return count( wp_list_filter( self::$calls, array( 'op' => $op ) ) );
	}

	/*
	| 攔截
	*/

	public static function mail( $pre, $args ) {
		self::$mails[] = array( 'to' => $args['to'], 'subject' => $args['subject'], 'message' => $args['message'] );
		return true;
	}

	public static function http( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'sandboxapi.paynow.com.tw' === $host || 'api.paynow.com.tw' === $host ) {
			return self::rest( $args, (string) wp_parse_url( $url, PHP_URL_PATH ), 'api.paynow.com.tw' === $host );
		}
		if ( 'test.paynow.com.tw' === $host || 'www.paynow.com.tw' === $host ) {
			return self::legacy( $args );
		}
		if ( wp_parse_url( home_url(), PHP_URL_HOST ) === $host ) {
			return $pre;
		}
		return new WP_Error( 'mock_blocked', '測試時不對外連線' );
	}

	private static function reply( int $http, array $body ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => $http, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private static function ok( array $result ) {
		// 官方範例的 message 是「成功」，說的是這次查詢，不是付款或退款的結果。
		return self::reply( 200, array( 'status' => 200, 'type' => 'success', 'message' => '成功', 'result' => $result, 'requestId' => 'mock' ) );
	}

	private static function rest( array $args, string $path, bool $is_production ) {
		$body   = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : null;
		$method = $args['method'];
		$op     = 'GET' === $method ? 'get' : 'post';
		if ( preg_match( '#^/api/v1/payment-intents$#', $path ) ) {
			$op = 'create';
		} elseif ( preg_match( '#^/api/v1/payment-intents/(pp_\w+)$#', $path, $m ) ) {
			$op = 'query';
		} elseif ( preg_match( '#^/api/v1/payment-intents/(pp_\w+)/checkout$#', $path, $m ) ) {
			$op = 'charge';
		} elseif ( preg_match( '#^/api/v1/payment-intents/(pp_\w+)/refunds$#', $path, $m ) ) {
			$op = 'refund';
		} elseif ( preg_match( '#^/api/v1/refunds/(rf_\w+)$#', $path, $m ) ) {
			$op = 'refund_query';
		} elseif ( '/api/v1/refunds' === $path ) {
			$op = 'refund_list';
		} elseif ( '/api/v1/customers' === $path ) {
			$op = 'customer';
		} elseif ( preg_match( '#^/api/v1/customers/([\w-]+)/card-tokens$#', $path, $m ) ) {
			$op = 'cards';
		} elseif ( '/api/v2/apple-pay-session' === $path ) {
			$op = 'apple_session';
		}
		self::$calls[] = array( 'op' => $op, 'path' => $path, 'body' => $body );
		if ( isset( self::$before[ $op ] ) ) {
			( self::$before[ $op ] )();
		}

		// 測試可以指定某個動作怎麼回答：down＝連不到、html＝錯誤頁、陣列＝直接回這個內容。
		$rule = self::get( 'rules', array() )[ $op ] ?? null;
		if ( 'down' === $rule ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		if ( 'html' === $rule ) {
			return array( 'headers' => array(), 'body' => '<html>502 Bad Gateway</html>', 'response' => array( 'code' => 502, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}
		$keys = array_merge( array( self::PRIVATE_KEY ), self::get( 'more_keys', array() ), $is_production ? self::get( 'production_keys', array() ) : array() );
		$key  = str_replace( 'Bearer ', '', $args['headers']['Authorization'] ?? '' );
		$http = self::get( 'key_answers', array() )[ $key ] ?? 0;
		if ( $http ) {
			return self::reply( $http, array( 'status' => $http, 'message' => '', 'result' => new stdClass() ) );
		}
		if ( ! in_array( $key, $keys, true ) ) {
			return self::reply( 401, array( 'status' => 401, 'type' => 'unauthorized', 'message' => 'Unauthorized.', 'result' => new stdClass(), 'requestId' => 'mock' ) );
		}
		if ( is_array( $rule ) && isset( $rule['http'] ) ) {
			return self::reply( $rule['http'], $rule['body'] );
		}

		switch ( $op ) {
			case 'create':
				$id     = 'pp_' . bin2hex( random_bytes( 8 ) );
				$intent = array(
					'id'        => $id,
					'secret'    => $id . '_secret',
					'status'    => 'draft',
					'amount'    => $body['amount'],
					'currency'  => $body['currency'],
					'paymentNo' => $body['paymentNo'],
					'customer'  => isset( $body['customer'] ) ? array( 'uuid' => $body['customer'] ) : null,
					'meta'      => array( 'allowUseCardToken' => self::get( 'card_token_open', true ) && isset( $body['customer'] ) ),
					'payment'   => null,
				);
				self::intent( $id, $intent );
				return self::ok( $intent );

			case 'query':
				$intent = self::get( 'intents', array() )[ $m[1] ] ?? null;
				return $intent ? self::ok( $intent ) : self::reply( 404, array( 'status' => 404, 'message' => 'not found', 'result' => new stdClass() ) );

			case 'charge':
				$plan = self::get( 'charge', array( 'success' ) );
				$next = array_shift( $plan );
				self::set( 'charge', $plan ? $plan : array( $next ) );
				if ( 'success' === $next ) {
					self::succeed( $m[1] );
					return self::ok( self::get( 'intents' )[ $m[1] ] );
				}
				if ( 'declined' === $next ) {
					self::intent( $m[1], array( 'status' => 'draft', 'payment' => array( 'status' => 'Failed', 'amount' => self::get( 'intents' )[ $m[1] ]['amount'], 'meta' => array( 'respCode' => '51' ) ) ) );
					return self::reply( 400, array( 'status' => 400, 'message' => '餘額不足', 'result' => new stdClass() ) );
				}
				if ( 'forbidden' === $next ) {
					return self::reply( 403, array( 'status' => 403, 'message' => 'Forbidden', 'result' => new stdClass() ) );
				}
				if ( 'paid_but_timeout' === $next ) {
					self::succeed( $m[1] );
					return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
				}
				// 逾時，而且 PayNow 還沒有結果。
				self::intent( $m[1], array( 'status' => 'processing', 'payment' => array( 'status' => 'Processing' ) ) );
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

			case 'refund':
				$uuid = 'rf_' . bin2hex( random_bytes( 6 ) );
				$row  = array( 'uuid' => $uuid, 'paymentIntentId' => $m[1], 'amount' => $body['amount'], 'status' => self::get( 'refund_status', 'success' ), 'rejectReason' => self::get( 'refund_reason', '' ) );
				$all  = self::get( 'refunds', array() );
				$all[ $uuid ] = $row;
				self::set( 'refunds', $all );
				return 'lost' === self::get( 'refund_reply' ) ? new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : self::ok( $row );

			case 'refund_query':
				$row = self::get( 'refunds', array() )[ $m[1] ] ?? null;
				return $row ? self::ok( $row ) : self::reply( 404, array( 'status' => 404, 'message' => 'not found', 'result' => new stdClass() ) );

			case 'refund_list':
				return self::ok( array( 'items' => array_values( self::get( 'refunds', array() ) ) ) );

			case 'customer':
				return self::ok( array( 'uuid' => 'cus-' . bin2hex( random_bytes( 6 ) ) ) );

			case 'cards':
				return self::ok( self::get( 'cards', array() ) );

			case 'apple_session':
				return self::ok( array( 'merchantSessionIdentifier' => 'mock-session', 'domainName' => $body['initiative_context'] ) );
		}
		return self::reply( 404, array( 'status' => 404, 'message' => 'mock: unknown path ' . $path, 'result' => new stdClass() ) );
	}

	private static function legacy( array $args ) {
		$post = $args['body'];
		$op   = $post['OP'] ?? '';
		if ( 'GP' === $op || 'GK' === $op ) {
			if ( 'down' === ( self::get( 'rules', array() )[ $op ] ?? null ) ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			}
			$plain = 'GP' === $op ? array( 'CheckNum' => '12345678' ) : array( 'EncryptionKey' => self::GCM_KEY, 'EncryptionIV' => self::GCM_IV );
			return self::text( YSRedirectCrypto::encrypt( wp_json_encode( $plain ), YSRedirectCrypto::OPEN_KEY, YSRedirectCrypto::OPEN_IV ) );
		}

		$data          = json_decode( YSRedirectCrypto::decrypt( $post['JStr1'] . $post['JStr2'], self::GCM_KEY, self::GCM_IV ), true );
		self::$calls[] = array( 'op' => $op, 'path' => '', 'body' => $data );
		$rule          = self::get( 'rules', array() )[ $op ] ?? null;
		if ( 'down' === $rule ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		if ( 'PQS_gp' === $op ) {
			return self::text( self::get( 'legacy', array() )[ $data['OrderNO'] ] ?? '4' );
		}
		return self::text( self::get( 'legacy_refund', 'S_OK,ABCDEF' ) );
	}

	private static function text( string $text ) {
		return array( 'headers' => array(), 'body' => $text, 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
}
