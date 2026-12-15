import WCStripeAPI from '..';
import { REGISTRY_KEY } from 'wcstripe/stripe-utils/shared-stripe-instance';

jest.mock( 'wcstripe/stripe-utils/get-stripe-server-data', () => ( {
	getStripeServerData: jest.fn(),
} ) );
jest.mock( 'wcstripe/stripe-utils/get-stripe-dev-widget-options', () => ( {
	getStripeDevWidgetOptions: jest.fn( () => ( {} ) ),
} ) );

describe( 'WCStripeAPI', () => {
	describe( 'getStripe', () => {
		let warnSpy;

		const addStripeScriptTag = ( src ) => {
			const script = document.createElement( 'script' );
			script.id = 'stripe-js';
			script.setAttribute( 'src', src );
			document.body.appendChild( script );
		};

		beforeEach( () => {
			delete window[ REGISTRY_KEY ];
			global.Stripe = jest.fn( () => ( {} ) );
			warnSpy = jest
				.spyOn( console, 'warn' )
				.mockImplementation( () => {} );
		} );

		afterEach( () => {
			warnSpy.mockRestore();
			delete global.Stripe;
			document.getElementById( 'stripe-js' )?.remove();
		} );

		it( 'instantiates Stripe when Stripe.js was loaded from the official origin', () => {
			addStripeScriptTag( 'https://js.stripe.com/dahlia/stripe.js' );
			const api = new WCStripeAPI( { key: 'pk_test_123', locale: 'en' } );

			expect( api.getStripe() ).toBeTruthy();
			expect( global.Stripe ).toHaveBeenCalledWith( 'pk_test_123', {
				locale: 'en',
			} );
			expect( warnSpy ).not.toHaveBeenCalled();
		} );

		it( 'shares one Stripe instance across repeated calls and separately constructed API objects', () => {
			addStripeScriptTag( 'https://js.stripe.com/dahlia/stripe.js' );
			const options = { key: 'pk_test_123', locale: 'en' };

			const paymentElementApi = new WCStripeAPI( options );
			const expressCheckoutApi = new WCStripeAPI( options );

			const first = paymentElementApi.getStripe();

			expect( paymentElementApi.getStripe() ).toBe( first );
			expect( expressCheckoutApi.getStripe() ).toBe( first );
			expect( global.Stripe ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'warns and blocks when Stripe.js was loaded from an unexpected origin', () => {
			addStripeScriptTag(
				'https://js.stripe.com.evil.example/dahlia/stripe.js'
			);
			const api = new WCStripeAPI( { key: 'pk_test_123', locale: 'en' } );

			expect( () => api.getStripe() ).toThrow(
				/provenance check failed/
			);
			expect( global.Stripe ).not.toHaveBeenCalled();
			expect( warnSpy ).toHaveBeenCalled();
		} );

		it( 'warns and blocks when no Stripe.js tag is present', () => {
			const api = new WCStripeAPI( { key: 'pk_test_123', locale: 'en' } );

			expect( () => api.getStripe() ).toThrow(
				/provenance check failed/
			);
			expect( global.Stripe ).not.toHaveBeenCalled();
			expect( warnSpy ).toHaveBeenCalled();
		} );
	} );

	describe( 'express checkout on-demand nonces', () => {
		beforeEach( () => {
			global.wc_stripe_express_checkout_params = {
				ajax_url: '/?wc-ajax=%%endpoint%%',
			};
		} );

		afterEach( () => {
			delete global.wc_stripe_express_checkout_params;
		} );

		it( 'fetches the nonce bundle once and reuses it for later lookups', async () => {
			const request = jest.fn().mockResolvedValue( {
				success: true,
				data: { shipping: 'fresh_shipping', clear_cart: 'fresh_clear' },
			} );
			const api = new WCStripeAPI( {}, request );

			await expect(
				api.expressCheckoutGetNonce( 'shipping' )
			).resolves.toBe( 'fresh_shipping' );
			await expect(
				api.expressCheckoutGetNonce( 'clear_cart' )
			).resolves.toBe( 'fresh_clear' );

			expect( request ).toHaveBeenCalledTimes( 1 );
			expect( request ).toHaveBeenCalledWith(
				'/?wc-ajax=wc_stripe_get_express_checkout_nonces',
				{}
			);
		} );

		// Warm-up fires on mere hover/touch, so a transient failure there must
		// not poison the memo: the next lookup (the real interaction) retries.
		it( 'retries the fetch on the next lookup after a failure', async () => {
			const request = jest
				.fn()
				.mockRejectedValueOnce( new Error( 'network' ) )
				.mockResolvedValueOnce( {
					success: true,
					data: { add_to_cart: 'fresh_add' },
				} );
			const api = new WCStripeAPI( {}, request );

			await expect(
				api.expressCheckoutGetNonce( 'add_to_cart' )
			).rejects.toThrow( 'network' );
			await expect(
				api.expressCheckoutGetNonce( 'add_to_cart' )
			).resolves.toBe( 'fresh_add' );

			expect( request ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'sends the freshly fetched nonce with the wc-ajax request', async () => {
			const request = jest.fn( ( url ) =>
				url.includes( 'get_express_checkout_nonces' )
					? Promise.resolve( {
							success: true,
							data: { add_to_cart: 'fresh_add' },
					  } )
					: Promise.resolve( { success: true } )
			);
			const api = new WCStripeAPI( {}, request );

			await api.expressCheckoutAddToCartLegacy( { product_id: 1 } );

			expect( request ).toHaveBeenCalledWith(
				'/?wc-ajax=wc_stripe_add_to_cart',
				{
					security: 'fresh_add',
					product_id: 1,
				}
			);
		} );
	} );

	describe( 'express checkout Store API requests', () => {
		let apiFetch;
		let api;
		let request;
		let storeApi;

		const mockResponse = ( body = {}, headers = {}, status = 200 ) => {
			const response = {
				status,
				headers: { get: ( name ) => headers[ name ] ?? null },
				json: () => Promise.resolve( body ),
			};
			response.clone = () => response;
			return response;
		};

		const sentHeaders = ( callIndex ) =>
			apiFetch.mock.calls[ callIndex ][ 0 ].headers;

		beforeEach( () => {
			// Refreshed nonces live at module scope, so load fresh copies per test.
			jest.resetModules();
			jest.doMock( '@wordpress/api-fetch' );
			apiFetch = require( '@wordpress/api-fetch' ).default;
			storeApi = require( 'wcstripe/express-checkout/store-api' );
			const IsolatedWCStripeAPI = require( '..' ).default;

			global.wc_stripe_express_checkout_params = {
				ajax_url: '/?wc-ajax=%%endpoint%%',
				nonce: {
					wc_store_api: 'printed_store_api_nonce',
					wc_store_api_express_checkout: 'printed_ece_nonce',
				},
			};

			request = jest.fn().mockResolvedValue( {
				success: true,
				data: {
					clear_cart: 'fresh_clear',
					wc_store_api: 'bundle_store_api_nonce',
					wc_store_api_timestamp: 1700000000,
					wc_store_api_express_checkout: 'bundle_ece_nonce',
				},
			} );
			api = new IsolatedWCStripeAPI( {}, request );
		} );

		afterEach( () => {
			jest.dontMock( '@wordpress/api-fetch' );
			delete global.wc_stripe_express_checkout_params;
		} );

		it( 'resolves with the parsed response body', async () => {
			apiFetch.mockResolvedValue( mockResponse( { items_count: 1 } ) );

			await expect(
				api.postToStoreApi( '/wc/store/v1/cart/add-item', { id: 1 } )
			).resolves.toEqual( { items_count: 1 } );

			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					method: 'POST',
					path: '/wc/store/v1/cart/add-item',
					data: { id: 1 },
				} )
			);
			expect( sentHeaders( 0 ) ).toEqual( {
				Nonce: 'printed_store_api_nonce',
			} );
			// Check that we didn't fetch a new nonce, as the extra call uses up
			// the 1 second time we have to render the express checkout modal.
			expect( request ).not.toHaveBeenCalled();
		} );

		it( 'resolves with null for an empty response', async () => {
			apiFetch.mockResolvedValue( mockResponse( undefined, {}, 204 ) );

			await expect(
				api.postToStoreApi( '/wc/store/v1/cart/remove-item', {} )
			).resolves.toBeNull();
		} );

		// Callers surface `error.message` to the shopper, so a failure has to
		// reject with the error body and not with the raw response.
		it( 'rejects with the parsed error body', async () => {
			apiFetch.mockRejectedValue(
				mockResponse(
					{
						code: 'woocommerce_rest_cart_error',
						message: 'Sold out',
					},
					{},
					400
				)
			);

			await expect(
				api.postToStoreApi( '/wc/store/v1/cart/add-item', {} )
			).rejects.toEqual( {
				code: 'woocommerce_rest_cart_error',
				message: 'Sold out',
			} );
		} );

		// E.g. a proxy's HTML error page, or a PHP notice printed ahead of the
		// JSON of an otherwise successful response.
		it.each( [
			[ 'an error', 502, 'mockRejectedValue' ],
			[ 'a successful', 200, 'mockResolvedValue' ],
		] )(
			'rejects with a readable error when the body of %s response is not JSON',
			async ( _label, status, settle ) => {
				apiFetch[ settle ]( {
					status,
					headers: { get: () => null },
					json: () => Promise.reject( new SyntaxError( 'bad json' ) ),
				} );

				await expect(
					api.postToStoreApi( '/wc/store/v1/checkout', {} )
				).rejects.toEqual( {
					code: 'invalid_json',
					message: 'The response is not a valid JSON response.',
				} );
			}
		);

		it( 'rejects with the original error when the request never got a response', async () => {
			const offline = { code: 'fetch_error', message: 'Offline' };
			apiFetch.mockRejectedValue( offline );

			await expect(
				api.postToStoreApi( '/wc/store/v1/checkout', {} )
			).rejects.toBe( offline );
		} );

		// A tab left open past the nonce lifetime: the bundle memoized at the
		// first interaction is as expired as the printed nonces.
		it( 'recovers from a rejected nonce by refetching the bundle and retrying', async () => {
			storeApi.setStoreApiNonceRefresher( () =>
				api.expressCheckoutRefreshNonces()
			);
			request.mockResolvedValueOnce( {
				success: true,
				data: {
					wc_store_api: 'expired_store_api_nonce',
					wc_store_api_express_checkout: 'expired_ece_nonce',
				},
			} );
			await api.expressCheckoutFetchNonces();
			apiFetch
				.mockRejectedValueOnce(
					mockResponse(
						{ code: 'woocommerce_rest_invalid_nonce' },
						{ Nonce: 'rejection_nonce' },
						403
					)
				)
				.mockResolvedValueOnce( mockResponse( { order_id: 7 } ) );

			await expect(
				api.expressCheckoutECECreateOrder( { payment_method: 'x' } )
			).resolves.toEqual( { order_id: 7 } );

			expect( request ).toHaveBeenCalledTimes( 2 );
			expect( sentHeaders( 1 ) ).toEqual( {
				Nonce: 'bundle_store_api_nonce',
				'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
				'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE': 'bundle_ece_nonce',
			} );
		} );

		// The superseded bundle carries an express checkout nonce too, so the
		// stale-nonce tracking can't catch it overwriting the newer one.
		it( 'ignores the nonces of a bundle fetch that settles after a newer refresh', async () => {
			let resolveFirstFetch;
			request
				.mockReturnValueOnce(
					new Promise( ( resolve ) => {
						resolveFirstFetch = resolve;
					} )
				)
				.mockResolvedValueOnce( {
					success: true,
					data: {
						wc_store_api: 'newer_store_api_nonce',
						wc_store_api_express_checkout: 'newer_ece_nonce',
					},
				} );

			const firstFetch = api.expressCheckoutFetchNonces();
			const secondFetch = await api.expressCheckoutRefreshNonces();
			resolveFirstFetch( {
				success: true,
				data: {
					wc_store_api: 'older_store_api_nonce',
					wc_store_api_express_checkout: 'older_ece_nonce',
				},
			} );

			// Still resolves for the callers that were waiting on it.
			await expect( firstFetch ).resolves.toEqual( {
				wc_store_api: 'older_store_api_nonce',
				wc_store_api_express_checkout: 'older_ece_nonce',
			} );

			expect( secondFetch ).toEqual( {
				wc_store_api: 'newer_store_api_nonce',
				wc_store_api_express_checkout: 'newer_ece_nonce',
			} );

			apiFetch.mockResolvedValueOnce( mockResponse( { order_id: 7 } ) );
			await api.expressCheckoutECECreateOrder( { payment_method: 'x' } );

			expect( sentHeaders( 0 ) ).toEqual( {
				Nonce: 'newer_store_api_nonce',
				'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
				'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE': 'newer_ece_nonce',
			} );
		} );

		it( 'keeps the memo of a newer refresh when a superseded fetch fails', async () => {
			let rejectFirstFetch;
			request.mockReturnValueOnce(
				new Promise( ( resolve, reject ) => {
					rejectFirstFetch = reject;
				} )
			);

			const firstFetch = api.expressCheckoutFetchNonces();
			await api.expressCheckoutRefreshNonces();
			rejectFirstFetch( new Error( 'network' ) );
			await expect( firstFetch ).rejects.toThrow( 'network' );

			await api.expressCheckoutFetchNonces();
			expect( request ).toHaveBeenCalledTimes( 2 );
		} );
	} );

	describe( 'checkoutSessionsUpdateSession', () => {
		const options = {
			ajax_url: '/?wc-ajax=%%endpoint%%',
			updateCheckoutSessionNonce: 'nonce_123',
		};

		it( 'resolves when the server reports success', async () => {
			const request = jest.fn().mockResolvedValue( {
				success: true,
				data: { result: 'success' },
			} );
			const api = new WCStripeAPI( options, request );

			await expect(
				api.checkoutSessionsUpdateSession( 'cs_test' )
			).resolves.toEqual( {
				success: true,
				data: { result: 'success' },
			} );
			expect( request ).toHaveBeenCalledWith(
				'/?wc-ajax=wc_stripe_update_checkout_session',
				{
					security: 'nonce_123',
					checkout_session_id: 'cs_test',
				}
			);
		} );

		// wp_send_json_error replies with HTTP 200 { success: false }, so the
		// request resolves; this must surface as a rejection so a stale session
		// is not silently accepted.
		it( 'rejects with the server message when success is false', async () => {
			const request = jest.fn().mockResolvedValue( {
				success: false,
				data: { message: 'Checkout session ID is required.' },
			} );
			const api = new WCStripeAPI( options, request );

			await expect(
				api.checkoutSessionsUpdateSession( 'cs_test' )
			).rejects.toThrow( 'Checkout session ID is required.' );
		} );
	} );

	describe( 'expressCheckoutECEPayForOrder', () => {
		const emptyShippingAddress = {
			first_name: '',
			last_name: '',
			address_1: '',
			city: '',
			country: '',
			postcode: '',
			phone: '',
		};
		const savedBillingAddress = {
			first_name: 'Jane',
			last_name: 'Doe',
			address_1: '123 Main Street',
			city: 'San Francisco',
			state: 'CA',
			country: 'US',
			postcode: '94110',
			phone: '+14155550123',
		};

		const orderDetails = ( overrides = {} ) => ( {
			orderKey: 'wc_order_test_key',
			billingEmail: 'jane.doe@example.com',
			billingPhone: '+14155550123',
			needsShipping: true,
			shippingAddress: {
				first_name: 'Jane',
				address_1: '123 Main Street',
				country: 'US',
				phone: '',
			},
			...overrides,
		} );

		const payForOrder = ( details, paymentData ) => {
			const api = new WCStripeAPI( { key: 'pk_test_123', locale: 'en' } );
			const postSpy = jest
				.spyOn( api, 'postToStoreApi' )
				.mockResolvedValue( {} );
			api.expressCheckoutECEPayForOrder( 660, details, paymentData );
			return postSpy.mock.calls[ 0 ];
		};

		// The Store API order-pay route replaces the order's saved billing address
		// with this payload before validating it, so an empty phone from a wallet
		// sheet that never asked for one would wipe the order's saved phone.
		it( "falls back to the order's saved billing phone when the wallet returned none", () => {
			const [ , payload ] = payForOrder( orderDetails(), {
				billing_address: { first_name: 'Jane', phone: '' },
			} );

			expect( payload.billing_address.phone ).toBe( '+14155550123' );
		} );

		it( 'keeps the wallet-provided phone over the saved one', () => {
			const [ , payload ] = payForOrder( orderDetails(), {
				billing_address: { first_name: 'Jane', phone: '+19998887777' },
			} );

			expect( payload.billing_address.phone ).toBe( '+19998887777' );
		} );

		it( 'leaves the phone empty when the order has none saved either', () => {
			const [ , payload ] = payForOrder(
				orderDetails( { billingPhone: '' } ),
				{ billing_address: { first_name: 'Jane', phone: '' } }
			);

			expect( payload.billing_address.phone ).toBe( '' );
		} );

		// The pay-for-order sheet never collects shipping, so the wallet's
		// synthesized shipping address is empty and must not overwrite the
		// order's saved one. Its phone is then backfilled from billing, since
		// the route validates it with the same requiredness — mirroring
		// cart/checkout, which send one wallet phone for both.
		it( "replaces the shipping address with the order's saved one, backfilling its phone", () => {
			const [ , payload ] = payForOrder(
				orderDetails( {
					billingAddress: { ...savedBillingAddress, country: 'CA' },
				} ),
				{
					billing_address: { first_name: 'Jane', phone: '' },
					shipping_address: { first_name: 'Wallet' },
				}
			);

			expect( payload.shipping_address ).toEqual( {
				first_name: 'Jane',
				address_1: '123 Main Street',
				country: 'US',
				phone: '+14155550123',
			} );
		} );

		it( 'keeps the saved shipping phone when the order has one', () => {
			const [ , payload ] = payForOrder(
				orderDetails( {
					shippingAddress: {
						first_name: 'Jane',
						country: 'US',
						phone: '+12223334444',
					},
				} ),
				{
					billing_address: { first_name: 'Jane', phone: '' },
				}
			);

			expect( payload.shipping_address.phone ).toBe( '+12223334444' );
		} );

		it( 'backfills the shipping phone from a wallet-provided billing phone', () => {
			const [ , payload ] = payForOrder(
				orderDetails( { billingPhone: '' } ),
				{
					billing_address: {
						first_name: 'Jane',
						phone: '+19998887777',
					},
				}
			);

			expect( payload.shipping_address.phone ).toBe( '+19998887777' );
		} );

		// A virtual/downloadable order carries an all-empty shipping address
		// and the order-pay route skips shipping validation for it, so
		// backfilling a phone would send a lone-phone "address" for no reason.
		it( 'passes the shipping address through untouched when the order needs no shipping', () => {
			const [ , payload ] = payForOrder(
				orderDetails( {
					needsShipping: false,
					shippingAddress: emptyShippingAddress,
				} ),
				{
					billing_address: { first_name: 'Jane', phone: '' },
					shipping_address: { first_name: 'Wallet' },
				}
			);

			expect( payload.shipping_address ).toEqual( emptyShippingAddress );
		} );

		it.each( [
			emptyShippingAddress,
			{ ...emptyShippingAddress, first_name: 'Jane' },
		] )(
			'uses the saved billing address when shipping has no country (%p)',
			( shippingAddress ) => {
				const walletBillingAddress = {
					first_name: 'Jane',
					city: 'New York',
					state: 'NY',
					country: 'US',
					postcode: '10012',
					phone: '+19998887777',
				};
				const [ , payload ] = payForOrder(
					orderDetails( {
						billingAddress: savedBillingAddress,
						shippingAddress,
					} ),
					{
						billing_address: walletBillingAddress,
						shipping_address: { first_name: 'Wallet' },
					}
				);

				expect( payload.shipping_address ).toEqual(
					savedBillingAddress
				);
				expect( payload.billing_address ).toEqual(
					walletBillingAddress
				);
			}
		);

		it.each( [
			[ undefined, undefined ],
			[ null, null ],
			[ emptyShippingAddress, { first_name: 'Jane', country: '' } ],
		] )(
			'omits shipping when neither saved address has a country (%p, %p)',
			( shippingAddress, billingAddress ) => {
				const walletBillingAddress = {
					country: 'US',
					phone: '+19998887777',
				};
				const [ , payload ] = payForOrder(
					orderDetails( { billingAddress, shippingAddress } ),
					{
						billing_address: walletBillingAddress,
						shipping_address: { first_name: 'Wallet' },
					}
				);

				expect( payload.billing_address ).toEqual(
					walletBillingAddress
				);
				expect( payload ).not.toHaveProperty( 'shipping_address' );
			}
		);

		it( "does not mutate the caller's payment data", () => {
			const paymentData = {
				billing_address: { first_name: 'Jane', phone: '' },
				shipping_address: { first_name: 'Wallet' },
			};

			payForOrder( orderDetails(), paymentData );

			expect( paymentData ).toEqual( {
				billing_address: { first_name: 'Jane', phone: '' },
				shipping_address: { first_name: 'Wallet' },
			} );
		} );
	} );

	describe( 'createIntent', () => {
		it( 'includes the order key in the PaymentIntent AJAX request', async () => {
			const request = jest.fn().mockResolvedValue( {
				success: true,
				data: {
					id: 'pi_test',
					client_secret: 'pi_test_secret',
				},
			} );
			const api = new WCStripeAPI(
				{
					ajax_url: '/?wc-ajax=%%endpoint%%',
					createPaymentIntentNonce: 'nonce_123',
				},
				request
			);

			await expect(
				api.createIntent( 123, 'blik', 'wc_order_test_key' )
			).resolves.toEqual( {
				id: 'pi_test',
				client_secret: 'pi_test_secret',
			} );

			expect( request ).toHaveBeenCalledWith(
				'/?wc-ajax=wc_stripe_create_payment_intent',
				{
					stripe_order_id: 123,
					payment_method_type: 'blik',
					order_key: 'wc_order_test_key',
					_ajax_nonce: 'nonce_123',
				}
			);
		} );
	} );

	describe( 'confirmIntent', () => {
		const returnUrl = `${ window.location.origin }/checkout/order-received/123/?key=wc_order_abc&order_id=123&wc_payment_method=stripe&_wpnonce=n1`;

		const setUp = () => {
			const stripe = {
				confirmPayment: jest.fn().mockResolvedValue( {
					paymentIntent: { id: 'pi_test' },
				} ),
				confirmSetup: jest.fn().mockResolvedValue( {
					setupIntent: { id: 'seti_test' },
				} ),
			};
			const request = jest.fn().mockResolvedValue( {
				success: true,
				data: { return_url: 'https://example.com/thank-you' },
			} );
			const api = new WCStripeAPI(
				{ ajax_url: '/?wc-ajax=%%endpoint%%' },
				request
			);
			jest.spyOn( api, 'getStripe' ).mockReturnValue( stripe );

			return { api, stripe };
		};

		it.each( [
			[
				'payment intent with a return URL',
				'#wc-stripe-confirm-pi:123:pi_test_secret_abc:nonce1',
				returnUrl,
				'confirmPayment',
				{ return_url: returnUrl },
			],
			[
				'setup intent with a return URL',
				'#wc-stripe-confirm-si:123:seti_test_secret_abc:nonce1',
				returnUrl,
				'confirmSetup',
				{ return_url: returnUrl },
			],
			[
				'full page URL with a return URL',
				'https://example.com/checkout/#wc-stripe-confirm-pi:123:pi_test_secret_abc:nonce1',
				returnUrl,
				'confirmPayment',
				{ return_url: returnUrl },
			],
			[
				'payment intent without a return URL',
				'#wc-stripe-confirm-pi:123:pi_test_secret_abc:nonce1',
				undefined,
				'confirmPayment',
				undefined,
			],
			[
				'payment intent with a return URL on another origin',
				'#wc-stripe-confirm-pi:123:pi_test_secret_abc:nonce1',
				'https://attacker.example/phish',
				'confirmPayment',
				undefined,
			],
		] )(
			'confirms a %s',
			async (
				_,
				redirectUrl,
				givenReturnUrl,
				confirmMethod,
				confirmParams
			) => {
				const { api, stripe } = setUp();

				const { request } = api.confirmIntent(
					redirectUrl,
					null,
					givenReturnUrl
				);

				await expect( request ).resolves.toBe(
					'https://example.com/thank-you'
				);
				expect( stripe[ confirmMethod ] ).toHaveBeenCalledTimes( 1 );
				const [ args ] = stripe[ confirmMethod ].mock.calls[ 0 ];
				expect( args.clientSecret ).toBe(
					redirectUrl.split( ':' ).slice( -2 )[ 0 ]
				);
				expect( args.redirect ).toBe( 'if_required' );
				expect( args.confirmParams ).toEqual( confirmParams );
			}
		);

		it( 'returns true when there is no intent to confirm', () => {
			const { api, stripe } = setUp();

			expect(
				api.confirmIntent(
					'https://example.com/thank-you',
					null,
					returnUrl
				)
			).toBe( true );
			expect( stripe.confirmPayment ).not.toHaveBeenCalled();
		} );
	} );
} );
