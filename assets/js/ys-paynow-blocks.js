/**
 * 區塊結帳的 PayNow 付款方式
 */
( function () {
	'use strict';

	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { createElement: el, useEffect, useState } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	/** 這個裝置能不能用 Apple Pay */
	function hasApplePay() {
		try {
			return !! ( window.ApplePaySession && window.ApplePaySession.canMakePayments() );
		} catch ( e ) {
			return false;
		}
	}

	/** 說明與「記住卡片」 */
	function Content( { method, eventRegistration, emitResponse } ) {
		const [ save, setSave ] = useState( !! ( method.saveCard && method.saveCard.checked ) );
		const onSetup = eventRegistration && ( eventRegistration.onPaymentSetup || eventRegistration.onPaymentProcessing );

		useEffect( () => {
			if ( ! onSetup ) {
				return undefined;
			}
			return onSetup( () => ( {
				type: emitResponse.responseTypes.SUCCESS,
				meta: { paymentMethodData: { ys_paynow_save_card: save ? '1' : '' } },
			} ) );
		}, [ onSetup, emitResponse, save ] );

		return el(
			'div',
			null,
			method.description && el( 'p', null, decodeEntities( method.description ) ),
			method.saveCard &&
				el(
					'label',
					{ className: 'ys-paynow-consent' },
					el( 'input', { type: 'checkbox', checked: save, onChange: ( event ) => setSave( event.target.checked ) } ),
					' ',
					method.saveCard.label
				)
		);
	}

	Object.values( window.ysPaynowBlocks || {} ).forEach( ( method ) => {
		const title = decodeEntities( method.title );
		registerPaymentMethod( {
			name: method.id,
			label: el(
				'span',
				{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
				title,
				method.icon && el( 'img', { src: method.icon, alt: '', style: { maxHeight: '24px' } } )
			),
			ariaLabel: title,
			content: el( Content, { method } ),
			edit: el( Content, { method } ),
			canMakePayment: () => ! method.applePay || hasApplePay(),
			supports: { features: method.supports },
		} );
	} );
} )();
