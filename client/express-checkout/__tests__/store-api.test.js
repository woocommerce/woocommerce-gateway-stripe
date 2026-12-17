const mockResponse = ( body = {}, headers = {}, status = 200 ) => {
	const response = {
		status,
		headers: {
			get: ( name ) => headers[ name ] ?? null,
		},
		json: () => Promise.resolve( body ),
	};
	response.clone = () => response;
	return response;
};

const invalidNonceResponse = ( headers = {} ) =>
	mockResponse(
		{
			code: 'woocommerce_rest_invalid_nonce',
			message: 'Nonce is invalid.',
		},
		headers,
		403
	);

describe( 'express checkout Store API client', () => {
	let apiFetch;
	let storeApi;
	let fallbackNonceRefresher;

	const sentHeaders = ( callIndex ) =>
		apiFetch.mock.calls[ callIndex ][ 0 ].headers;

	beforeEach( () => {
		// The module keeps the refreshed nonces at module scope, so every test
		// needs its own copy.
		jest.resetModules();
		jest.doMock( '@wordpress/api-fetch' );
		jest.doMock( 'wcstripe/express-checkout/utils', () => ( {
			getExpressCheckoutData: jest.fn( ( key ) =>
				key === 'nonce'
					? {
							wc_store_api: 'printed_store_api_nonce',
							wc_store_api_express_checkout: 'printed_ece_nonce',
					  }
					: null
			),
		} ) );

		apiFetch = require( '@wordpress/api-fetch' ).default;
		storeApi = require( '../store-api' );

		fallbackNonceRefresher = jest.fn();
		storeApi.setStoreApiNonceRefresher( fallbackNonceRefresher );
	} );

	const sendExpressCheckoutRequest = ( path = '/wc/store/v1/cart' ) =>
		storeApi.storeApiFetch(
			{ method: 'POST', path },
			{ expressCheckoutContext: true }
		);

	const setExpressCheckoutNonce = ( expressCheckoutNonce ) => async () =>
		storeApi.rememberStoreApiNonces( {
			wc_store_api_express_checkout: expressCheckoutNonce,
		} );

	it( 'reuses the nonce a response carried on the next request', async () => {
		storeApi.setStoreApiNonceRefresher(
			setExpressCheckoutNonce( 'bundle_ece_nonce' )
		);
		apiFetch
			.mockResolvedValueOnce(
				mockResponse( {}, { Nonce: 'response_nonce' } )
			)
			.mockResolvedValueOnce( mockResponse() )
			.mockResolvedValueOnce( mockResponse() );

		await sendExpressCheckoutRequest();
		await sendExpressCheckoutRequest();
		// The second response carried no nonce, which must not blank the header.
		await sendExpressCheckoutRequest();

		const expectedHeaders = {
			Nonce: 'response_nonce',
			'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
			'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE': 'bundle_ece_nonce',
		};
		expect( sentHeaders( 1 ) ).toEqual( expectedHeaders );
		expect( sentHeaders( 2 ) ).toEqual( expectedHeaders );
	} );

	it( 'keeps the printed express checkout nonce while the Store API nonce is unchanged', async () => {
		const refresher = jest.fn();
		storeApi.setStoreApiNonceRefresher( refresher );
		apiFetch.mockResolvedValue(
			mockResponse( {}, { Nonce: 'printed_store_api_nonce' } )
		);

		await sendExpressCheckoutRequest();
		await sendExpressCheckoutRequest();

		expect( refresher ).not.toHaveBeenCalled();
		expect( sentHeaders( 1 )[ 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE' ] ).toBe(
			'printed_ece_nonce'
		);
	} );

	it( 'blocks express checkout requests and logs one warning when no refresher is registered', async () => {
		// Manually unset the refresher to test the fallback.
		storeApi.setStoreApiNonceRefresher( undefined );

		apiFetch.mockResolvedValue(
			mockResponse( {}, { Nonce: 'renewed_store_api_nonce' } )
		);

		await sendExpressCheckoutRequest();
		await expect( sendExpressCheckoutRequest() ).rejects.toMatchObject( {
			code: 'wc_stripe_express_checkout_stale_nonce',
		} );
		await expect( sendExpressCheckoutRequest() ).rejects.toMatchObject( {
			code: 'wc_stripe_express_checkout_stale_nonce',
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( console ).toHaveErroredWith(
			'WooCommerce Stripe: no nonce refresher is registered via setStoreApiNonceRefresher(), so express checkout requests will be blocked.'
		);
	} );

	// Both nonces belong to the same session, so a renewed Store API nonce (e.g.
	// after a checkout created an account and logged the shopper in) means the
	// express checkout nonce is stale too. The server would not reject it, but
	// handle the request as a regular checkout.
	describe( 'when a response renews the Store API nonce', () => {
		it( 'holds back the next express checkout request until the refresh lands', async () => {
			let finishRefresh;
			const refresher = jest.fn(
				() =>
					new Promise( ( resolve ) => {
						finishRefresh = () => {
							setExpressCheckoutNonce( 'logged_in_ece_nonce' )();
							resolve();
						};
					} )
			);
			storeApi.setStoreApiNonceRefresher( refresher );
			apiFetch
				.mockResolvedValueOnce(
					mockResponse( {}, { Nonce: 'logged_in_store_api_nonce' } )
				)
				.mockResolvedValue( mockResponse() );

			await sendExpressCheckoutRequest( '/wc/store/v1/checkout' );
			const nextRequest = sendExpressCheckoutRequest(
				'/wc/store/v1/cart/update-customer'
			);
			// Let the held-back request run up to the point where it waits.
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );

			finishRefresh();
			await nextRequest;

			expect( refresher ).toHaveBeenCalledTimes( 1 );
			expect( sentHeaders( 1 ) ).toEqual( {
				Nonce: 'logged_in_store_api_nonce',
				'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
				'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE': 'logged_in_ece_nonce',
			} );
		} );

		it( 'fails express checkout requests closed while the refresh keeps failing', async () => {
			const refresher = jest
				.fn()
				.mockRejectedValue( new Error( 'network' ) );
			storeApi.setStoreApiNonceRefresher( refresher );
			apiFetch
				.mockResolvedValueOnce(
					mockResponse( {}, { Nonce: 'logged_in_store_api_nonce' } )
				)
				.mockResolvedValue( mockResponse() );

			await sendExpressCheckoutRequest( '/wc/store/v1/checkout' );

			const heldBack = { code: 'wc_stripe_express_checkout_stale_nonce' };
			// Waits for the refresh the renewed nonce started.
			await expect( sendExpressCheckoutRequest() ).rejects.toMatchObject(
				heldBack
			);
			expect( refresher ).toHaveBeenCalledTimes( 1 );

			// Tries the failed refresh again.
			await expect( sendExpressCheckoutRequest() ).rejects.toMatchObject(
				heldBack
			);
			expect( refresher ).toHaveBeenCalledTimes( 2 );

			// Regular requests don't use the express checkout nonce.
			await storeApi.storeApiFetch( { path: '/wc/store/v1/cart' } );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		// A refresh sent before the shopper was logged in returns the guest's
		// nonces, so it must not stand in for the one the new session needs.
		it( 'queues a new refresh behind one already in flight', async () => {
			const pending = [];
			const refresher = jest.fn(
				() =>
					new Promise( ( resolve ) => {
						pending.push( resolve );
					} )
			);
			storeApi.setStoreApiNonceRefresher( refresher );
			apiFetch
				.mockResolvedValueOnce(
					mockResponse( {}, { Nonce: 'guest_store_api_nonce' } )
				)
				.mockResolvedValueOnce(
					mockResponse( {}, { Nonce: 'logged_in_store_api_nonce' } )
				)
				.mockResolvedValue( mockResponse() );
			const flush = () =>
				new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			await storeApi.storeApiFetch( { path: '/wc/store/v1/cart' } );
			await flush();
			await storeApi.storeApiFetch( { path: '/wc/store/v1/checkout' } );
			const nextRequest = sendExpressCheckoutRequest();

			// The first refresh settles with the guest's nonces.
			setExpressCheckoutNonce( 'guest_ece_nonce' )();
			pending[ 0 ]();
			await flush();

			expect( refresher ).toHaveBeenCalledTimes( 2 );

			setExpressCheckoutNonce( 'logged_in_ece_nonce' )();
			pending[ 1 ]();
			await nextRequest;

			expect(
				sentHeaders( 2 )[ 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE' ]
			).toBe( 'logged_in_ece_nonce' );
		} );

		describe( 'when the session changes while a refresh is in flight', () => {
			let pending;
			let rejectPending;
			const flush = () =>
				new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			// Leaves the guest's refresh in flight, an express checkout request
			// waiting on it, and the logged-in refresh queued behind it.
			const changeSessionDuringRefresh = async () => {
				pending = [];
				rejectPending = [];
				storeApi.setStoreApiNonceRefresher(
					jest.fn(
						() =>
							new Promise( ( resolve, reject ) => {
								pending.push( resolve );
								rejectPending.push( reject );
							} )
					)
				);
				apiFetch
					.mockResolvedValueOnce(
						mockResponse( {}, { Nonce: 'guest_store_api_nonce' } )
					)
					.mockResolvedValueOnce(
						mockResponse(
							{},
							{ Nonce: 'logged_in_store_api_nonce' }
						)
					)
					.mockResolvedValue( mockResponse() );

				await storeApi.storeApiFetch( { path: '/wc/store/v1/cart' } );
				const waitingRequest = sendExpressCheckoutRequest();
				await flush();
				await storeApi.storeApiFetch( {
					path: '/wc/store/v1/checkout',
				} );

				// The guest's refresh settles first, with the guest's nonces.
				setExpressCheckoutNonce( 'guest_ece_nonce' )();
				pending[ 0 ]();
				await flush();

				// Wrap the return to avoid waiting for the promise to settle.
				return { waitingRequest };
			};

			it( 'sends express checkout requests only with the newest refresh’s nonce', async () => {
				const { waitingRequest } = await changeSessionDuringRefresh();
				const laterRequest = sendExpressCheckoutRequest();
				await flush();

				expect( apiFetch ).toHaveBeenCalledTimes( 2 );

				setExpressCheckoutNonce( 'logged_in_ece_nonce' )();
				pending[ 1 ]();
				await Promise.all( [ waitingRequest, laterRequest ] );

				expect( apiFetch ).toHaveBeenCalledTimes( 4 );
				[ 2, 3 ].forEach( ( callIndex ) =>
					expect(
						sentHeaders( callIndex )[
							'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE'
						]
					).toBe( 'logged_in_ece_nonce' )
				);
			} );

			it( 'fails express checkout requests closed when the newest refresh fails', async () => {
				const { waitingRequest } = await changeSessionDuringRefresh();

				rejectPending[ 1 ]( new Error( 'network' ) );

				await expect( waitingRequest ).rejects.toMatchObject( {
					code: 'wc_stripe_express_checkout_stale_nonce',
				} );
				expect( apiFetch ).toHaveBeenCalledTimes( 2 );
			} );
		} );
	} );

	describe( 'when the Store API rejects the nonce', () => {
		it( 'retries once with the nonce the rejection carried', async () => {
			const success = mockResponse( { items_count: 1 } );
			apiFetch
				.mockRejectedValueOnce(
					invalidNonceResponse( { Nonce: 'fresh_nonce' } )
				)
				.mockResolvedValueOnce( success );

			await expect(
				storeApi.storeApiFetch( {
					method: 'POST',
					path: '/wc/store/v1/cart/add-item',
					data: { id: 1 },
				} )
			).resolves.toBe( success );

			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
			expect( sentHeaders( 0 ).Nonce ).toBe( 'printed_store_api_nonce' );
			expect( sentHeaders( 1 ).Nonce ).toBe( 'fresh_nonce' );
			expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( { id: 1 } );
		} );

		// The rejection's fresh `Nonce` header and the rejection itself both
		// call for a refresh: they must only trigger one nonce bundle fetch.
		it( 'refreshes the nonce bundle once and retries with its express checkout nonce', async () => {
			const refresher = jest.fn(
				setExpressCheckoutNonce( 'bundle_ece_nonce' )
			);
			storeApi.setStoreApiNonceRefresher( refresher );
			apiFetch
				.mockRejectedValueOnce(
					invalidNonceResponse( { Nonce: 'fresh_nonce' } )
				)
				.mockResolvedValueOnce( mockResponse() );

			await sendExpressCheckoutRequest( '/wc/store/v1/cart/add-item' );

			expect( refresher ).toHaveBeenCalledTimes( 1 );
			expect( sentHeaders( 1 ) ).toEqual( {
				Nonce: 'fresh_nonce',
				'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
				'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE': 'bundle_ece_nonce',
			} );
		} );

		it( 'still retries when the refresh fails', async () => {
			storeApi.setStoreApiNonceRefresher(
				jest.fn().mockRejectedValue( new Error( 'network' ) )
			);
			apiFetch
				.mockRejectedValueOnce(
					invalidNonceResponse( { Nonce: 'fresh_nonce' } )
				)
				.mockResolvedValueOnce( mockResponse() );

			await storeApi.storeApiFetch( {
				method: 'POST',
				path: '/wc/store/v1/cart/add-item',
			} );

			expect( sentHeaders( 1 ).Nonce ).toBe( 'fresh_nonce' );
		} );

		// Retrying with a stale express checkout nonce would get past the Store
		// API and be handled as a regular request: no wallet address handling
		// and no check of the required custom checkout fields.
		it( 'gives up on an express checkout request when the refresh fails', async () => {
			storeApi.setStoreApiNonceRefresher(
				jest.fn().mockRejectedValue( new Error( 'network' ) )
			);
			const rejection = invalidNonceResponse( { Nonce: 'fresh_nonce' } );
			apiFetch.mockRejectedValueOnce( rejection );

			await expect(
				storeApi.storeApiFetch(
					{ method: 'POST', path: '/wc/store/v1/checkout' },
					{ expressCheckoutContext: true }
				)
			).rejects.toBe( rejection );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );

		// The retry of a regular request renews the Store API nonce, so the
		// stale express checkout nonce would no longer be rejected.
		it( 'holds back express checkout requests until a refresh succeeds', async () => {
			const refresher = jest
				.fn()
				.mockRejectedValue( new Error( 'network' ) );
			storeApi.setStoreApiNonceRefresher( refresher );
			const rejection = invalidNonceResponse( { Nonce: 'fresh_nonce' } );
			apiFetch
				.mockRejectedValueOnce( rejection )
				.mockResolvedValue( mockResponse() );

			await storeApi.storeApiFetch( {
				method: 'POST',
				path: '/wc/store/v1/cart/add-item',
			} );
			await expect(
				sendExpressCheckoutRequest( '/wc/store/v1/checkout' )
			).rejects.toBe( rejection );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );

			refresher.mockImplementation(
				setExpressCheckoutNonce( 'bundle_ece_nonce' )
			);
			await sendExpressCheckoutRequest( '/wc/store/v1/checkout' );

			expect(
				sentHeaders( 2 )[ 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE' ]
			).toBe( 'bundle_ece_nonce' );
		} );

		it( 'gives up after one retry', async () => {
			const secondRejection = invalidNonceResponse();
			apiFetch
				.mockRejectedValueOnce( invalidNonceResponse() )
				.mockRejectedValueOnce( secondRejection );

			await expect(
				storeApi.storeApiFetch( {
					method: 'POST',
					path: '/wc/store/v1/cart/add-item',
				} )
			).rejects.toBe( secondRejection );

			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );
	} );

	it( 'does not retry when a request is rejected for another reason', async () => {
		const error = mockResponse(
			{ code: 'woocommerce_rest_cart_error' },
			{},
			403
		);
		const refresher = jest.fn();
		storeApi.setStoreApiNonceRefresher( refresher );
		apiFetch.mockRejectedValueOnce( error );

		await expect(
			storeApi.storeApiFetch( {
				method: 'POST',
				path: '/wc/store/v1/cart/add-item',
			} )
		).rejects.toBe( error );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( refresher ).not.toHaveBeenCalled();
	} );

	describe( 'with the WooCommerce Blocks nonce middleware loaded', () => {
		beforeEach( () => {
			apiFetch.setNonce = jest.fn();
		} );

		it( 'hands the middleware a remembered nonce before sending', async () => {
			apiFetch.mockImplementation( () => {
				expect( apiFetch.setNonce ).toHaveBeenCalledWith( {
					Nonce: 'bundle_store_api_nonce',
					'Nonce-Timestamp': 1700000000,
				} );
				return Promise.resolve( mockResponse() );
			} );
			storeApi.rememberStoreApiNonces( {
				wc_store_api: 'bundle_store_api_nonce',
				wc_store_api_timestamp: 1700000000,
			} );

			await storeApi.storeApiFetch( {
				method: 'POST',
				path: '/wc/store/v1/cart/add-item',
			} );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );

		// The middleware ignores a nonce whose timestamp is `null`, taking it
		// for older than its own, but stamps one that has none with the time.
		it.each( [
			[
				'the timestamp',
				{ 'Nonce-Timestamp': '1700000100' },
				'1700000100',
			],
			[ 'no timestamp', {}, undefined ],
		] )(
			'hands the middleware the nonce a response carried with %s',
			async ( _label, timestampHeader, expectedTimestamp ) => {
				apiFetch.mockResolvedValue(
					mockResponse(
						{},
						{ Nonce: 'response_nonce', ...timestampHeader }
					)
				);

				await storeApi.storeApiFetch( { path: '/wc/store/v1/cart' } );
				await storeApi.storeApiFetch( { path: '/wc/store/v1/cart' } );

				expect( apiFetch.setNonce ).toHaveBeenLastCalledWith( {
					Nonce: 'response_nonce',
					'Nonce-Timestamp': expectedTimestamp,
				} );
			}
		);
	} );
} );
