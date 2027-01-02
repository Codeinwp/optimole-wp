/**
 * callSync() polls the progress of an Image Storage transfer. apiFetch rejects on any non-2xx
 * response or network error; every loading flag callSync() set must then be cleared, or the
 * Image Storage controls (and other screens) stay disabled.
 */
const mockActions = {};

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ({

	// Like the default registry, an unregistered store name resolves to null.
	dispatch: store => [ 'optimole', 'core/notices' ].includes( store ) ? new Proxy({}, {
		get: ( target, name ) => {
			if ( ! mockActions[ name ]) {
				mockActions[ name ] = jest.fn();
			}
			return mockActions[ name ];
		}
	}) : null,
	select: () => ({
		getOptimizedImages: () => [],
		getQueryArgs: () => ({}),
		getTotalNumberOfImages: () => 0,
		getSiteSettings: () => ({})
	})
}) );
jest.mock( '@wordpress/url', () => ({ addQueryArgs: url => url }) );

// Provided by WordPress at runtime, not installed; before 5.7 it has no `store` export.
jest.mock( '@wordpress/notices', () => ({}), { virtual: true });
jest.mock( '../helpers', () => ({ toggleDashboardSidebarSubmenu: jest.fn() }) );

global.optimoleDashboardApp = {
	nonce: 'nonce',
	routes: {
		connect: '/optml/v1/connect',
		'number_of_images_and_pages': '/optml/v1/number_of_images_and_pages',
		'register_service': '/optml/v1/register_service',
		'upload_onboard_images': '/optml/v1/upload_onboard_images'
	}
};
global.jQuery = { ajax: jest.fn() };

const apiFetch = require( '@wordpress/api-fetch' );
const { callSync, connectAccount, registerAccount } = require( '../api' );

describe( 'api module', () => {
	test( 'loads when @wordpress/notices has no store export', () => {
		expect( () => jest.isolateModules( () => require( '../api' ) ) ).not.toThrow();
	});
});

const flushPromises = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'connecting an account', () => {
	test.each([
		[ 'registerAccount', registerAccount, '/optml/v1/register_service' ],
		[ 'connectAccount', connectAccount, '/optml/v1/connect' ]
	])( '%s sends one request', async( name, connect, path ) => {
		apiFetch.mockClear();
		apiFetch.mockResolvedValue({ json: () => Promise.resolve({ code: 'success', data: { 'api_key': 'api-key' }}) });

		connect({});
		await flushPromises();
		const paths = apiFetch.mock.calls.map( ([ request ]) => request.path );
		apiFetch.mockReset();

		expect( paths ).toEqual([ path ]);
	});
});

describe( 'callSync', () => {
	beforeEach( () => {
		Object.values( mockActions ).forEach( action => action.mockClear() );
	});

	test.each([ 'offload_images', 'rollback_images' ])( 'clears the loading state when the %s status request fails', async action => {
		apiFetch.mockReturnValueOnce( Promise.reject( new Error( 'Internal Server Error' ) ) );

		callSync({ action });
		await flushPromises();

		expect( mockActions.setErrorMedia ).toHaveBeenCalledWith( action );
		expect( mockActions.setIsLoading.mock.calls ).toEqual([[ true ], [ false ]]);
		expect( mockActions.setLoadingSync ).toHaveBeenLastCalledWith( false );
		expect( mockActions.setLoadingRollback ).toHaveBeenLastCalledWith( false );
	});
});
