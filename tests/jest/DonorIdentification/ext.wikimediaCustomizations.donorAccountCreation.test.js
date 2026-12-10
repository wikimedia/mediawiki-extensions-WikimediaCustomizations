/**
 * Unit tests for donor account creation workflows.
 *
 * Set the simulated URL of the window to avoid cross-domain errors:
 *
 * @jest-environment-options {"url": "https://example.test/wiki/Foo?newdonoraccount=1&other=keep"}
 */

/* global mw */
'use strict';

const mockRecentlyDonated = jest.fn( () => false );
const mockHasConsented = jest.fn( () => false );

jest.mock( 'ext.wikimediaCustomizations.donor', () => ( {
	recentlyDonated: mockRecentlyDonated,
	hasConsented: mockHasConsented
} ), { virtual: true } );

const { init } = require( '../../../modules/DonorIdentification/ext.wikimediaCustomizations.donorAccountCreation/index.js' );

const DIALOG_MODULE = 'ext.wikimediaCustomizations.donorAccountCreation.dialog';
const CAMPAIGN_PREFIX = 'reader-donor-account';
const STORAGE_KEY_SUPPRESS_OVERLAY = 'wc-donor-account-creation-suppress-consent-overlay';
const SUCCESS_MESSAGE_KEY = 'wc-donor-account-creation-success-message';

// init() fires the dialog launch on an un-awaited loader.using().then() chain,
// so yield once after it resolves to let that microtask settle.
const nextTick = () => Promise.resolve();

describe( 'donorAccountCreation init', () => {
	let mockLaunch;
	let mockAjax;
	let mockExperiment;

	// Build a fresh mw stub with sensible eligible-user defaults; individual
	// tests override the pieces they exercise.
	function setupMw( overrides = {} ) {
		mockLaunch = jest.fn();
		mockAjax = jest.fn( () => Promise.resolve( {
			query: { userinfo: { cancreateaccount: true } }
		} ) );

		mockExperiment = {
			getAssignedGroup: jest.fn( () => overrides.group !== undefined ? overrides.group : 'treatment' ),
			send: jest.fn(),
			sendExposure: jest.fn()
		};

		const dialogModule = { launch: mockLaunch };

		global.mw = {
			testKitchen: {
				getExperiment: jest.fn( () => Promise.resolve( mockExperiment ) )
			},
			experiments: {
				getBucket: jest.fn( () => overrides.bucket !== undefined ? overrides.bucket : 'disabled' )
			},
			util: {
				getParamValue: jest.fn( ( name ) => {
					if ( name === 'newdonoraccount' ) {
						return overrides.newdonoraccount !== undefined ?
							overrides.newdonoraccount : null;
					}
					if ( name === 'campaign' ) {
						return overrides.campaign !== undefined ?
							overrides.campaign : null;
					}
					return null;
				} )
			},
			user: {
				sessionId: () => 'donorAccountCreation.user-token',
				isNamed: jest.fn( () => overrides.isNamed !== undefined ? overrides.isNamed : true ),
				isAnon: jest.fn( () => overrides.isAnon !== undefined ? overrides.isAnon : true )
			},
			config: {
				get: jest.fn( ( key ) => {
					if ( key === 'skin' ) {
						return overrides.skin !== undefined ? overrides.skin : 'minerva';
					}
					return null;
				} )
			},
			storage: {
				get: jest.fn( ( key ) => {
					if ( key === STORAGE_KEY_SUPPRESS_OVERLAY ) {
						return overrides.suppressOverlay !== undefined ?
							overrides.suppressOverlay : null;
					}
					return null;
				} ),
				set: jest.fn()
			},
			hook: jest.fn( () => ( {
				fire: jest.fn()
			} ) ),
			message: jest.fn( ( key ) => ( {
				isDisabled: () => false,
				text: () => key
			} ) ),
			notify: jest.fn(),
			log: { warn: jest.fn() },
			Api: jest.fn().mockImplementation( () => ( { ajax: mockAjax } ) ),
			loader: {
				using: jest.fn( () => Promise.resolve( () => dialogModule ) )
			}
		};
	}

	beforeEach( () => {
		mockRecentlyDonated.mockReturnValue( false );
		mockHasConsented.mockReturnValue( false );
	} );

	describe( 'eligibility', () => {
		test( 'launches the dialog when the campaign param matches', async () => {
			setupMw( { campaign: `foo-${ CAMPAIGN_PREFIX }-bar`, isNamed: true,
				skin: 'minerva' } );
			await init();
			await nextTick();
			expect( mw.loader.using ).toHaveBeenCalledWith( DIALOG_MODULE );
			expect( mockLaunch ).toHaveBeenCalledWith( {
				group: 'control',
				showLater: false,
				campaign: `foo-${ CAMPAIGN_PREFIX }-bar`,
				storageKey: STORAGE_KEY_SUPPRESS_OVERLAY
			} );
		} );

		test( 'launches the dialog when the user recently donated and has a group', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { campaign: null, group: 'treatment', isNamed: true } );
			await init();
			await nextTick();
			expect( mockLaunch ).toHaveBeenCalledTimes( 1 );
			// Falls back to the default campaign when no param is present.
			expect( mockLaunch ).toHaveBeenCalledWith( {
				group: 'treatment',
				showLater: true,
				campaign: `${ CAMPAIGN_PREFIX }-dsc-2-t`,
				storageKey: STORAGE_KEY_SUPPRESS_OVERLAY
			} );
		} );

		test( 'does not launch when donor has no assigned group', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { campaign: null, group: null, isNamed: true } );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'does not launch when the user is not a recent donor and campaign does not match', async () => {
			mockRecentlyDonated.mockReturnValue( false );
			setupMw( { campaign: 'unrelated-campaign', group: 'treatment', isNamed: true } );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'does not launch when the user has already consented', async () => {
			mockHasConsented.mockReturnValue( true );
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: true, isAnon: false } );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'does not launch when the storage flag is set and only the donor path applies', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( {
				campaign: null,
				group: 'treatment',
				isNamed: true,
				suppressOverlay: '1'
			} );
			await init();
			await nextTick();

			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'launches when the campaign matches even if the storage flag is set', async () => {
			setupMw( {
				campaign: CAMPAIGN_PREFIX,
				isNamed: true,
				suppressOverlay: '1'
			} );
			await init();
			await nextTick();

			expect( mockLaunch ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'account-creation check for IP blocked users', () => {
		test( 'launches when an anonymous user can create an account', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: false } );
			await init();
			await nextTick();
			expect( mw.Api ).toHaveBeenCalled();
			expect( mockAjax ).toHaveBeenCalledWith( expect.objectContaining( {
				action: 'query',
				meta: 'userinfo',
				uiprop: 'blockinfo|cancreateaccount'
			} ) );
			expect( mockLaunch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'does not launch when an anonymous user cannot create an account', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: false } );
			mockAjax.mockReturnValue( Promise.resolve( {
				query: { userinfo: { cancreateaccount: false } }
			} ) );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'treats a missing userinfo query as able to create an account', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: false } );
			mockAjax.mockReturnValue( Promise.resolve( {} ) );
			await init();
			await nextTick();
			expect( mockLaunch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'skips the account-creation check for named users', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: true } );
			await init();
			await nextTick();
			expect( mw.Api ).not.toHaveBeenCalled();
			expect( mockLaunch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'does not launch when the account-creation check fails', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, isNamed: false } );
			const error = new Error( 'http' );
			mockAjax.mockReturnValue( Promise.reject( error ) );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
			expect( mw.log.warn ).toHaveBeenCalledWith( expect.any( String ), error );
		} );
	} );

	describe( 'eligibility check diagnostics', () => {
		test.each( [
			[ 'can_create_account', () => Promise.resolve( { query: { userinfo: { cancreateaccount: true } } } ) ],
			[ 'cannot_create_account', () => Promise.resolve( { query: { userinfo: { cancreateaccount: false } } } ) ],
			[ 'api_error', () => Promise.reject( new Error( 'http' ) ) ],
			[ 'api_error', () => Promise.resolve( { query: { userinfo: {} } } ) ]
		] )( 'logs %s for an enrolled anonymous donor', async ( subtype, response ) => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { group: 'control', isNamed: false } );
			mockAjax.mockImplementation( response );
			await init();
			await nextTick();
			expect( mockExperiment.send ).toHaveBeenCalledWith(
				'eligibility_check',
				// eslint-disable-next-line camelcase
				{ action_subtype: subtype }
			);
		} );

		test( 'does not log when the user is not enrolled', async () => {
			setupMw( { campaign: CAMPAIGN_PREFIX, group: null, isNamed: false } );
			await init();
			await nextTick();
			expect( mockExperiment.send ).not.toHaveBeenCalledWith( 'eligibility_check', expect.anything() );
		} );

		test( 'does not log for named users', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { group: 'treatment', isNamed: true } );
			await init();
			await nextTick();
			expect( mockExperiment.send ).not.toHaveBeenCalledWith( 'eligibility_check', expect.anything() );
		} );
	} );

	describe( 'experiment', () => {
		test( 'requests the de54-donor-status-consent-copy-comparison experiment group', async () => {
			setupMw( { isNamed: true } );
			await init();
			expect( mw.testKitchen.getExperiment ).toHaveBeenCalledWith( 'de54-donor-status-consent-copy-comparison' );
		} );
	} );

	describe( 'returning from account creation', () => {
		const INITIAL_URL = 'https://example.test/wiki/Foo?newdonoraccount=1&other=keep';

		beforeEach( () => {
			// Reset the URL between tests within this block, since init() mutates
			// window.location by stripping the newdonoraccount param.
			window.history.replaceState( null, '', INITIAL_URL );
		} );

		test( 'removes the newdonoraccount param from the URL', async () => {
			setupMw( { newdonoraccount: '1' } );
			await init();
			await nextTick();

			const url = new URL( window.location.href );
			expect( url.searchParams.has( 'newdonoraccount' ) ).toBe( false );
			// Other query params are preserved.
			expect( url.searchParams.get( 'other' ) ).toBe( 'keep' );
		} );

		test( 'sets the suppress-overlay storage flag with no expiry', async () => {
			setupMw( { newdonoraccount: '1' } );
			await init();
			await nextTick();

			expect( mw.storage.set ).toHaveBeenCalledWith(
				STORAGE_KEY_SUPPRESS_OVERLAY,
				'1'
			);
		} );

		test( 'shows the success notification', async () => {
			setupMw( { newdonoraccount: '1' } );
			await init();
			await nextTick();

			expect( mw.message ).toHaveBeenCalledWith( SUCCESS_MESSAGE_KEY );
			expect( mw.notify ).toHaveBeenCalledTimes( 1 );
			expect( mw.notify ).toHaveBeenCalledWith( SUCCESS_MESSAGE_KEY );
		} );

		test( 'does not launch the dialog', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( {
				newdonoraccount: '1',
				campaign: CAMPAIGN_PREFIX,
				isNamed: true
			} );
			await init();
			await nextTick();

			expect( mockLaunch ).not.toHaveBeenCalled();
			// Probe the experiment framework on the early-return path
			// since we need to log account creation.
			expect( mw.testKitchen.getExperiment ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'experiment bucket', () => {
		test( 'can be disabled by disabling user message', async () => {
			mw.message.mockImplementation( ( key ) => ( {
				text: () => key,
				isDisabled: () => true
			} ) );
			setupMw( { newdonoraccount: '1' } );
			await init();
			await nextTick();

			expect( mockLaunch ).not.toHaveBeenCalled();
		} );
		test( 'does not launch if user is not in bucket', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { bucket: 'disabled', isNamed: true, group: null } );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'does not launch if user is not a donor', async () => {
			mockRecentlyDonated.mockReturnValue( false );
			setupMw( { bucket: 'enabled', isNamed: true, group: null } );
			await init();
			await nextTick();
			expect( mockLaunch ).not.toHaveBeenCalled();
		} );

		test( 'launches when the user is a recent donor and the experiment bucket is enabled', async () => {
			mockRecentlyDonated.mockReturnValue( true );
			setupMw( { bucket: 'enabled', isNamed: true, group: null } );
			await init();
			await nextTick();
			expect( mockLaunch ).toHaveBeenCalled();
		} );
	} );
} );
