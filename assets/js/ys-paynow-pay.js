/**
 * PayNow 站內付的付款表單
 *
 * 付款頁直接顯示；一般結帳頁在訂單成立後用視窗打開，不換頁。
 * 這裡只負責畫面，付款結果一律以主機向 PayNow 查到的為準。
 */
( function ( $, cfg ) {
	'use strict';

	if ( ! cfg ) {
		return;
	}

	const text = cfg.text;
	const EVERY = 5000; // 等結果時，幾毫秒問一次
	const TIMES = 12; // 最多問幾次
	const LOADING = 30000; // 付款表單最多載入多久
	const SENDING = 60000; // 送出後最多等元件多久，之後改問主機

	let sdk = null; // 元件只載入一次
	let onMounted = null; // 表單畫好時要做的事
	let current = null; // 目前的付款表單（元件一頁只能有一個）

	function sleep( ms ) {
		return new Promise( ( done ) => setTimeout( done, ms ) );
	}

	/** 太久沒有完成就當作失敗 */
	function within( ms, work ) {
		return Promise.race( [
			work,
			sleep( ms ).then( () => {
				throw new Error( 'timeout' );
			} ),
		] );
	}

	/** 這個裝置能不能用 Apple Pay */
	function hasApplePay() {
		try {
			return !! ( window.ApplePaySession && window.ApplePaySession.canMakePayments() );
		} catch ( e ) {
			return false;
		}
	}

	/** 載入 PayNow 元件；失敗時下次可以重來 */
	function loadSdk() {
		if ( ! sdk ) {
			sdk = new Promise( ( done, fail ) => {
				const script = document.createElement( 'script' );
				script.src = cfg.sdk;
				script.onerror = fail;
				script.onload = () => {
					if ( ! window.PayNow ) {
						fail();
						return;
					}
					window.PayNow.on( 'mounted', () => onMounted && onMounted() );
					done();
				};
				document.head.appendChild( script );
			} );
			sdk.catch( () => {
				sdk = null;
			} );
		}
		return sdk;
	}

	/**
	 * 元件會把目前網址和上一頁網址送出去，先拿掉訂單鑰匙，畫好再放回來
	 *
	 * @return {Function} 放回來。
	 */
	function hideKey() {
		const url = new URL( window.location.href );
		if ( ! url.searchParams.has( 'key' ) ) {
			return () => {};
		}
		const original = url.href;
		url.searchParams.delete( 'key' );
		window.history.replaceState( window.history.state, '', url.href );
		Object.defineProperty( document, 'referrer', { configurable: true, get: () => '' } );
		return () => window.history.replaceState( window.history.state, '', original );
	}

	class PayBox {
		/**
		 * @param {HTMLElement} root     容器，data-order 與 data-key 是訂單。
		 * @param {Function}    [onLock] 付款進行中時會收到 true。
		 */
		constructor( root, onLock ) {
			this.order = { order_id: root.dataset.order, order_key: root.dataset.key };
			this.onLock = onLock || ( () => {} );
			this.attempt = '';
			this.round = 0; // 每次重新開始加一；回來晚了的舊動作看到不同就停

			root.textContent = '';
			this.total = this.add( root, 'p', 'ys-paynow-total' );
			this.status = this.add( root, 'p', 'ys-paynow-status' );
			this.status.setAttribute( 'role', 'status' );
			this.host = this.add( root, 'div', 'ys-paynow-form' );
			this.button = this.add( root, 'button', 'button alt ys-paynow-submit' );
			this.button.type = 'button';
			this.button.addEventListener( 'click', () => this.action() );
			this.offer( '' );
			current = this;
		}

		add( parent, tag, name ) {
			const node = document.createElement( tag );
			node.className = name;
			parent.appendChild( node );
			return node;
		}

		/** 顯示一句話；type：busy＝轉圈，error＝錯誤 */
		say( message, type ) {
			this.status.textContent = message || '';
			this.status.hidden = ! message;
			this.status.className = 'ys-paynow-status' + ( type ? ' is-' + type : '' );
		}

		/** 顯示按鈕；沒有文字就藏起來 */
		offer( label, action ) {
			this.button.textContent = label;
			this.button.hidden = ! label;
			this.button.disabled = false;
			this.action = action || ( () => {} );
		}

		/** 不能付款了：收起表單，只留說明和一個按鈕 */
		stop( message, label, action ) {
			this.onLock( false );
			this.host.textContent = '';
			this.say( message, 'error' );
			this.offer( label || '', action );
		}

		/** 問主機一次 */
		async ask( step, extra ) {
			try {
				const reply = await fetch( cfg.ajax.replace( '%%endpoint%%', 'ys_paynow_' + step ), {
					method: 'POST',
					credentials: 'same-origin',
					body: new URLSearchParams( Object.assign( { attempt: this.attempt }, this.order, extra ) ),
				} );
				return await reply.json();
			} catch ( e ) {
				return { offline: true };
			}
		}

		/**
		 * 準備付款資料，畫出表單
		 *
		 * @param {string}  [message] 表單上方要說的話。
		 * @param {boolean} [again]   顧客說前一次沒有完成，要重新付款。
		 */
		async start( message, again ) {
			const round = ++this.round;
			this.onLock( false );
			this.host.textContent = '';
			this.offer( '' );
			this.say( text.loading, 'busy' );

			let data;
			for ( let i = 0; ; i++ ) {
				data = await this.ask( 'prepare', again && ! i ? { again: '1' } : {} );
				if ( round !== this.round ) {
					return;
				}
				if ( ! data.wait ) {
					break;
				}
				if ( i >= TIMES ) {
					this.stop( text.slow, text.look, () => this.start() );
					return;
				}
				this.say( data.message, 'busy' );
				// 前一次的銀行驗證可能沒做完，讓顧客自己決定要不要重新付款。
				this.offer( data.again && i >= 1 ? text.again : '', () => this.start( '', true ) );
				await sleep( EVERY );
				if ( round !== this.round ) {
					return;
				}
			}

			if ( data.redirect ) {
				this.leave( data.redirect );
			} else if ( ! data.ok ) {
				this.stop( data.error || text.offline, text.retry, () => this.start() );
			} else {
				this.attempt = data.attempt;
				this.total.textContent = data.total;
				if ( data.apple ) {
					this.applePay( data.apple, message );
				} else {
					await this.form( data, message, round );
				}
			}
		}

		/** 畫出 PayNow 的付款表單 */
		async form( data, message, round ) {
			let restore = () => {};
			try {
				await within( LOADING, loadSdk() );
				if ( round !== this.round ) {
					return;
				}
				window.PayNow.unmount();
				this.host.innerHTML = '<div id="ys-paynow-fields"></div>';
				restore = hideKey();
				const mounted = new Promise( ( done ) => {
					onMounted = done;
				} );
				window.PayNow.createPayment( { publicKey: data.publicKey, secret: data.secret, env: data.env } );
				const drawn = window.PayNow.mount( '#ys-paynow-fields', {
					locale: cfg.locale,
					appearance: cfg.appearance,
					paymentMethods: data.methods,
				} );
				await within( LOADING, Promise.all( [ drawn, mounted ] ) );
			} catch ( e ) {
				if ( round === this.round ) {
					this.stop( text.broken, text.retry, () => this.start() );
				}
				return;
			} finally {
				restore();
			}
			if ( round === this.round ) {
				this.say( message, message ? 'error' : '' );
				this.offer( data.button, () => this.pay() );
			}
		}

		/** 按下付款 */
		async pay() {
			const round = this.round;
			this.lock();
			const ready = await this.ask( 'check' );
			if ( round !== this.round ) {
				return;
			}
			if ( ! ready.ok ) {
				this.settle( ready );
				return;
			}

			// 元件怎麼結束：sure＝欄位沒填好或 PayNow 明確拒絕；maybe＝其他錯誤（例如斷線），可能已經送出，要等主機確認。
			let ended = '';
			let reason = '';
			try {
				// 需要銀行驗證或到 LINE Pay 時，元件會直接換頁，不會往下走；一直沒有回應就改問主機。
				const reply = await Promise.race( [ window.PayNow.checkout(), sleep( SENDING ) ] );
				const error = reply && reply.error;
				if ( error ) {
					ended = error.fields || /^4(?!0[89])\d\d$/.test( error.status ) ? 'sure' : 'maybe';
					// 斷線時元件給的錯誤是空的，就用一般的說明。
					reason = error.message ? text.refused.replace( '%s', () => error.message ) : '';
					reason = error.fields ? text.fields : reason;
				}
			} catch ( e ) {
				ended = 'maybe';
				reason = text.broken;
			}
			if ( round === this.round ) {
				this.settle( await this.result( ended ), reason );
			}
		}

		/** 向主機問結果，還沒有就繼續等；已經重新開始時沒有結果 */
		async result( ended ) {
			const round = this.round;
			for ( let i = 0; ; i++ ) {
				const answer = await this.ask( 'confirm', { ended } );
				if ( round !== this.round ) {
					return null;
				}
				const open = answer.wait || answer.offline || ( answer.unpaid && ! ended );
				if ( ! open || i >= TIMES ) {
					return open ? { wait: true } : answer;
				}
				if ( answer.message ) {
					this.say( answer.message, 'busy' );
				}
				await sleep( EVERY );
				if ( round !== this.round ) {
					return null;
				}
			}
		}

		/** 依主機的回答決定下一步 */
		settle( answer, reason ) {
			if ( ! answer ) {
				return;
			}
			if ( answer.redirect ) {
				this.leave( answer.redirect );
			} else if ( answer.reload ) {
				this.onLock( false );
				this.start( answer.message );
			} else if ( answer.wait ) {
				this.stop( text.slow, text.look, () => this.start() );
			} else {
				this.onLock( false );
				this.button.disabled = false;
				this.say( answer.error || ( answer.offline ? text.offline : reason || text.unpaid ), 'error' );
			}
		}

		/** 付款進行中：不能再按，也不能關視窗 */
		lock() {
			this.onLock( true );
			this.button.disabled = true;
			this.say( text.sending, 'busy' );
		}

		leave( url ) {
			this.offer( '' );
			this.say( text.done, 'busy' );
			window.location.assign( url );
		}

		/** Apple Pay：由系統開啟付款畫面，主機向 PayNow 扣款 */
		applePay( request, message ) {
			this.say( message, message ? 'error' : '' );
			if ( ! hasApplePay() ) {
				this.stop( text.noApple );
				return;
			}
			const button = this.add( this.host, 'button', 'ys-paynow-apple' );
			button.type = 'button';
			button.setAttribute( 'aria-label', 'Apple Pay' );

			// Apple 規定要在按下的當下開啟，中間不能等任何東西。
			button.addEventListener( 'click', () => {
				const Session = window.ApplePaySession;
				let over = false; // 我們自己關掉了，或顧客已經確認付款：之後畫面關閉都不是「顧客取消」

				const finish = ( answer ) => {
					button.disabled = false;
					this.settle( answer );
				};

				button.disabled = true;
				this.lock();
				try {
					const session = new Session( 3, request );
					session.onvalidatemerchant = async () => {
						const answer = await this.ask( 'apple_session' );
						if ( over ) {
							return;
						}
						if ( answer.ok ) {
							session.completeMerchantValidation( answer.session );
							return;
						}
						over = true;
						session.abort();
						finish( answer );
					};
					session.oncancel = () => {
						if ( ! over ) {
							over = true;
							button.disabled = false;
							this.onLock( false );
							this.say( text.cancelled );
						}
					};
					session.onpaymentauthorized = async ( event ) => {
						over = true;
						const bytes = new TextEncoder().encode( JSON.stringify( event.payment.token ) );
						const token = window.btoa( Array.from( bytes, ( byte ) => String.fromCharCode( byte ) ).join( '' ) );
						const answer = await this.ask( 'apple_pay', { token } );
						const open = answer.wait || answer.offline;
						try {
							session.completePayment( answer.redirect || open ? Session.STATUS_SUCCESS : Session.STATUS_FAILURE );
						} catch ( e ) {
							// 超過 30 秒時系統已經自己關掉畫面，結果仍然以主機為準。
						}
						finish( open ? await this.result( '' ) : answer );
					};
					session.begin();
				} catch ( e ) {
					over = true;
					finish( { error: text.noApple } );
				}
			} );
		}
	}

	/**
	 * 在結帳頁用視窗付款
	 *
	 * @param {Object} result WooCommerce 結帳的回答。
	 * @param {jQuery} $form  結帳表單。
	 */
	function openDialog( result, $form ) {
		const dialog = document.createElement( 'dialog' );
		let locked = false;

		dialog.className = 'ys-paynow-dialog';
		dialog.setAttribute( 'aria-label', text.title );
		dialog.innerHTML = '<button type="button" class="ys-paynow-close"><span aria-hidden="true">&times;</span></button><h2></h2><div class="ys-paynow-pay"></div>';
		dialog.querySelector( 'h2' ).textContent = text.title;

		const close = dialog.querySelector( '.ys-paynow-close' );
		close.setAttribute( 'aria-label', text.close );
		close.addEventListener( 'click', () => dialog.close() );
		dialog.addEventListener( 'cancel', ( event ) => locked && event.preventDefault() );
		dialog.addEventListener( 'close', () => {
			if ( current ) {
				current.round++;
				current = null;
			}
			if ( window.PayNow ) {
				window.PayNow.unmount();
			}
			dialog.remove();
			// 結帳時剛建立帳號的顧客，結帳頁的安全碼和購物車都已經失效，改到這張訂單的付款頁。
			if ( ! cfg.member && result.ys_paynow_member ) {
				window.location.assign( result.ys_paynow_choose );
			}
		} );

		const root = dialog.querySelector( '.ys-paynow-pay' );
		root.dataset.order = result.ys_paynow_order;
		root.dataset.key = result.ys_paynow_key;
		document.body.appendChild( dialog );
		dialog.showModal();
		new PayBox( root, ( on ) => {
			locked = on;
			close.disabled = on;
		} ).start();

		// WooCommerce 接著會前往 result.redirect（只有 #），所以下一刻再解除結帳表單的鎖定。
		setTimeout( () => {
			window.history.replaceState( window.history.state, '', window.location.pathname + window.location.search );
			$form.removeClass( 'processing' ).unblock();
		}, 50 );
	}

	/** 不能用 Apple Pay 的裝置不顯示這個付款方式 */
	function hideApplePay() {
		const $option = $( '.payment_method_' + cfg.applePay );
		if ( ! hasApplePay() && $option.length ) {
			$option.hide();
			if ( $( '#payment_method_' + cfg.applePay ).is( ':checked' ) ) {
				$( 'input[name="payment_method"]' ).not( '#payment_method_' + cfg.applePay ).first().prop( 'checked', true ).trigger( 'click' );
			}
		}
	}

	$( function () {
		$( '.ys-paynow-pay' ).each( function () {
			new PayBox( this ).start();
		} );

		$( 'form.checkout' ).on( 'checkout_place_order_success', function ( event, result ) {
			if ( result && result.ys_paynow_order && window.HTMLDialogElement ) {
				openDialog( result, $( this ) );
				result.redirect = '#ys-paynow';
			}
			return true;
		} );

		hideApplePay();
		$( document.body ).on( 'updated_checkout', hideApplePay );
	} );

	// 從銀行驗證頁按上一頁回來，瀏覽器可能直接還原舊畫面，重新確認一次。
	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted && current ) {
			current.start();
		}
	} );
} )( window.jQuery, window.ysPaynowPay );
