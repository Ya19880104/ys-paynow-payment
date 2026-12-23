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

	/** 說明、「記住卡片」、定期扣款要用的卡片 */
	function Content( { method, billing, eventRegistration, emitResponse } ) {
		const [ save, setSave ] = useState( !! ( method.saveCard && method.saveCard.checked ) );
		const [ card, setCard ] = useState( method.cards && method.cards.length ? method.cards[ 0 ].id : '' );
		// 首期 0 元不會刷卡，只能從存過的卡片選。
		const isFree = !! ( method.cards && billing && billing.cartTotal && 0 === billing.cartTotal.value );
		const onSetup = eventRegistration && ( eventRegistration.onPaymentSetup || eventRegistration.onPaymentProcessing );

		useEffect( () => {
			if ( ! onSetup ) {
				return undefined;
			}
			return onSetup( () => ( {
				type: emitResponse.responseTypes.SUCCESS,
				meta: { paymentMethodData: { ys_paynow_save_card: save ? '1' : '', ys_paynow_card: isFree ? card : '' } },
			} ) );
		}, [ onSetup, emitResponse, save, card, isFree ] );

		return el(
			'div',
			null,
			method.description && el( 'p', null, decodeEntities( method.description ) ),
			method.consent && ! isFree && el( 'p', { className: 'ys-paynow-consent' }, method.consent ),
			isFree &&
				el(
					'fieldset',
					{ className: 'ys-paynow-cards' },
					el( 'legend', null, method.choose ),
					method.cards.map( ( item ) =>
						el(
							'label',
							{ key: item.id, style: { display: 'block' } },
							el( 'input', { type: 'radio', name: 'ys_paynow_card', checked: card === item.id, onChange: () => setCard( item.id ) } ),
							' ',
							item.label
						)
					)
				),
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
