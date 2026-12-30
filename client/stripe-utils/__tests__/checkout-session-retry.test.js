import { scheduleCheckoutSessionRetry } from '../checkout-session-retry';
import { reloadPage } from 'wcstripe/utils/navigation';

jest.mock( 'wcstripe/utils/navigation' );

describe( 'Checkout Session retry', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
	} );
	afterEach( () => jest.useRealTimers() );

	it( 'waits for the server deadline and retries only once', () => {
		const retry = jest.fn();
		scheduleCheckoutSessionRetry(
			{ status: 'error', retry_after: Date.now() / 1000 + 2 },
			retry
		);
		jest.advanceTimersByTime( 1999 );
		expect( retry ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 60000 );
		expect( retry ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'cancels an obsolete retry', () => {
		const retry = jest.fn();
		const cancel = scheduleCheckoutSessionRetry(
			{ status: 'error', retry_after: Date.now() / 1000 + 2 },
			retry
		);
		cancel();
		jest.runAllTimers();
		expect( retry ).not.toHaveBeenCalled();
	} );

	it( 'reloads into the standard fallback after the server stops retries', () => {
		const retry = jest.fn();
		scheduleCheckoutSessionRetry(
			{ status: 'error', fallback: true },
			retry
		);
		jest.runAllTimers();
		expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		expect( retry ).not.toHaveBeenCalled();
	} );

	it.each( [ {}, { status: 'success' }, { status: 'error' } ] )(
		'does not invent a retry deadline for %j',
		( sessionData ) => {
			const retry = jest.fn();
			scheduleCheckoutSessionRetry( sessionData, retry );
			jest.runAllTimers();
			expect( retry ).not.toHaveBeenCalled();
		}
	);
} );
