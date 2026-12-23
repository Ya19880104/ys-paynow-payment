/**
 * 設定頁：切換分頁（沒有 JavaScript 時分頁是一般連結）、複製網址
 */
( function () {
	'use strict';

	const tabs = Array.from( document.querySelectorAll( '.ys-paynow-tabs .nav-tab' ) );
	const form = document.querySelector( '.ys-settings-form' );

	function show( tab ) {
		tabs.forEach( ( other ) => other.classList.toggle( 'nav-tab-active', other === tab ) );
		document.querySelectorAll( '.ys-tab-content' ).forEach( ( page ) => {
			page.hidden = page.id !== 'ys-tab-' + tab.dataset.tab;
		} );
		form.querySelector( 'input[name="tab"]' ).value = tab.dataset.tab;
		window.history.replaceState( null, '', tab.href );
	}

	tabs.forEach( ( tab ) => {
		tab.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			show( tab );
		} );
	} );

	// 格式不對的欄位在別的分頁時，瀏覽器會擋下儲存卻不說原因；先切到那一頁。
	form.addEventListener(
		'invalid',
		( event ) => {
			const page = event.target.closest( '.ys-tab-content' );
			if ( page && page.hidden ) {
				show( tabs.find( ( tab ) => page.id === 'ys-tab-' + tab.dataset.tab ) );
			}
		},
		true
	);

	document.querySelectorAll( '.ys-paynow-copy' ).forEach( ( box ) => {
		const input = box.querySelector( 'input' );
		const button = box.querySelector( 'button' );
		const label = button.textContent;
		button.addEventListener( 'click', async () => {
			input.select();
			try {
				await navigator.clipboard.writeText( input.value );
			} catch ( e ) {
				document.execCommand( 'copy' );
			}
			button.textContent = button.dataset.done;
			setTimeout( () => {
				button.textContent = label;
			}, 2000 );
		} );
	} );
} )();
