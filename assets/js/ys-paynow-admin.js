/**
 * 設定頁：切換分頁（沒有 JavaScript 時分頁是一般連結）、複製網址
 */
( function () {
	'use strict';

	const tabs = document.querySelectorAll( '.ys-paynow-tabs .nav-tab' );
	const field = document.querySelector( '.ys-settings-form input[name="tab"]' );

	tabs.forEach( ( tab ) => {
		tab.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			tabs.forEach( ( other ) => other.classList.toggle( 'nav-tab-active', other === tab ) );
			document.querySelectorAll( '.ys-tab-content' ).forEach( ( page ) => {
				page.hidden = page.id !== 'ys-tab-' + tab.dataset.tab;
			} );
			field.value = tab.dataset.tab;
			window.history.replaceState( null, '', tab.href );
		} );
	} );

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
