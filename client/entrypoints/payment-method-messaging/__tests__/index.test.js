import { getSharedStripeInstance } from '../../../stripe-utils/shared-stripe-instance';

jest.mock( '../../../stripe-utils/shared-stripe-instance' );
jest.mock( '../../../stripe-utils/get-stripe-dev-widget-options', () => ( {
	getStripeDevWidgetOptions: () => ( {} ),
} ) );

it( 'uses the initial amount and follows variation changes and resets', () => {
	document.body.innerHTML = '<div class="wc-stripe-bnpl-messaging"></div>';
	const container = document.querySelector( '.wc-stripe-bnpl-messaging' );
	const variationHandlers = {};
	const variationsForm = {
		length: 1,
		find: jest.fn( () => ( { val: () => '0' } ) ),
		on: jest.fn( function ( eventName, handler ) {
			variationHandlers[ eventName ] = handler;
			return this;
		} ),
	};
	window.jQuery = jest.fn( () => variationsForm );
	window.wc_stripe_payment_method_messaging = {
		key: 'pk_test_example',
		amount: '29900',
		currency: 'RON',
		currencyDecimals: 2,
		paymentMethodTypes: [ 'klarna' ],
	};
	const messaging = { mount: jest.fn(), update: jest.fn() };
	const create = jest.fn( () => messaging );
	getSharedStripeInstance.mockReturnValue( {
		elements: () => ( { create } ),
	} );

	require( '../index' );

	expect( create ).toHaveBeenCalledWith(
		'paymentMethodMessaging',
		expect.objectContaining( { amount: 29900 } )
	);
	expect( container.hidden ).toBe( true );

	variationHandlers[ 'found_variation.wcStripeMessaging' ](
		{},
		{
			display_price: 49.95,
		}
	);
	expect( container.hidden ).toBe( false );
	expect( messaging.update ).toHaveBeenLastCalledWith( { amount: 4995 } );

	variationHandlers[ 'reset_data.wcStripeMessaging' ]();
	expect( container.hidden ).toBe( true );
	expect( messaging.update ).toHaveBeenLastCalledWith( { amount: 29900 } );

	window.wc_stripe_payment_method_messaging.currencyDecimals = 0;
	variationHandlers[ 'found_variation.wcStripeMessaging' ](
		{},
		{
			display_price: 18.6,
		}
	);
	expect( messaging.update ).toHaveBeenLastCalledWith( { amount: 18 } );
} );

it( 'initializes payment messaging when UPE params are absent', () => {
	jest.resetModules();
	const {
		getSharedStripeInstance: getSharedStripeInstanceMock,
	} = require( '../../../stripe-utils/shared-stripe-instance' );
	document.body.innerHTML = '<div class="wc-stripe-bnpl-messaging"></div>';
	const container = document.querySelector( '.wc-stripe-bnpl-messaging' );
	delete window.wc_stripe_upe_params;
	window.wc_stripe_payment_method_messaging = {
		key: 'pk_test_example',
		amount: '29900',
		currency: 'RON',
		currencyDecimals: 2,
		paymentMethodTypes: [ 'klarna' ],
	};
	const messaging = { mount: jest.fn(), update: jest.fn() };
	const create = jest.fn( () => messaging );
	getSharedStripeInstanceMock.mockReturnValue( {
		elements: () => ( { create } ),
	} );

	expect( () => require( '../index' ) ).not.toThrow();
	expect( getSharedStripeInstanceMock ).toHaveBeenCalledWith(
		'pk_test_example',
		expect.objectContaining( { locale: undefined } )
	);
	expect( create ).toHaveBeenCalledWith(
		'paymentMethodMessaging',
		expect.objectContaining( { paymentMethodTypes: [ 'klarna' ] } )
	);
	expect( messaging.mount ).toHaveBeenCalledWith( container );
} );
