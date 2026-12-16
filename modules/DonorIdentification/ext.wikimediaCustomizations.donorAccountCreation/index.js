const donor = require( 'ext.wikimediaCustomizations.donor' );
const EXPERIMENT_NAME = 'de54-donor-status-consent-copy-comparison';
// Default campaign used to attribute account creations from this dialog.
const CAMPAIGN_PREFIX = 'reader-donor-account';
const STORAGE_KEY_SUPPRESS_OVERLAY = 'wc-donor-account-creation-suppress-consent-overlay';
const CURRENT_ACTIVE_CAMPAIGN = 'dsc-2';
const enabledRate = require( './config.json' ).WMCDonorAccountCreation / 100;

async function canCreateAccount() {
	const api = new mw.Api();
	return api.ajax( {
		action: 'query',
		meta: 'userinfo',
		uiprop: 'blockinfo|cancreateaccount',
		format: 'json',
		formatversion: 2
	} ).then( ( { query } ) => {
		const ui = query ? query.userinfo : { cancreateaccount: true };
		return ui.cancreateaccount;
	} );
}

function showSuccessMsg() {
	mw.notify( mw.message( 'wc-donor-account-creation-success-message' ).text() );
}

async function init() {
	// FIXME: Remove in January 2027
	// The fundraising team needs a way to disable the donor consent workflow during
	// the holiday period in case of any urgent issues.
	if ( mw.message( 'wc-donor-account-creation-success-message' ).isDisabled() ) {
		return;
	}
	// Handle user just returning from creating an account with consent.
	if ( mw.util.getParamValue( 'newdonoraccount' ) ) {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'newdonoraccount' );
		window.history.replaceState( null, '', url );

		// Suppress the account creation dialog with no expiry (in case user revokes consent later).
		mw.storage.set( STORAGE_KEY_SUPPRESS_OVERLAY, '1' );

		showSuccessMsg();
		// Note: WikimediaEvents will check if the account was newly created.
		if ( mw.user.isNamed() ) {
			mw.hook( 'wikimediaCustomizations.donorAccountCreation.accountConnected' ).fire();
		}
		return;
	}

	const campaignParam = mw.util.getParamValue( 'campaign' );
	const hasCampaignOverride = ( campaignParam && campaignParam.includes( CAMPAIGN_PREFIX ) );
	const experiment = await mw.testKitchen.getExperiment( EXPERIMENT_NAME );
	const variantGroup = experiment.getAssignedGroup();
	const userIsInExperiment = variantGroup !== null;
	const enabledForUserWithoutExperiment = mw.experiments.getBucket(
		{
			name: EXPERIMENT_NAME,
			enabled: true,
			buckets: {
				enabled: enabledRate,
				disabled: 1 - enabledRate
			}
		}, mw.user.sessionId() ) === 'enabled';
	const shouldExpose = userIsInExperiment || enabledForUserWithoutExperiment;
	// If the user is in experiment or we are using an email campaign always fall
	// back to the control group.
	const group = hasCampaignOverride || !userIsInExperiment ? 'control' : variantGroup;
	const shouldSuppressOverlay = mw.storage.get( STORAGE_KEY_SUPPRESS_OVERLAY );
	// Limit to users that donated in last 24 hrs.
	const isEligible = hasCampaignOverride || (
		donor.recentlyDonated( 1 ) && shouldExpose && !shouldSuppressOverlay
	);

	// temporary accounts and anonymous users are always lacking consent
	const lackingConsent = !mw.user.isNamed() || !donor.hasConsented();

	// If account was already connected re-display the success message.
	if ( !lackingConsent && hasCampaignOverride ) {
		showSuccessMsg();
	}

	if ( isEligible && lackingConsent ) {
		// Don't show dialog to logged out and temp users that don't have permissions.
		// to create an account.
		if ( !mw.user.isNamed() ) {
			const canContinue = await canCreateAccount().catch( ( err ) => {
				mw.log.warn( 'DonorAccountCreation: account creation check failed', err );
				return null;
			} );
			// Record the check result. Users who fail the check send no exposure event (T442941).
			if ( variantGroup ) {
				const checkResult = canContinue === true ? 'can_create_account' :
					( canContinue === false ? 'cannot_create_account' : 'api_error' );
				// eslint-disable-next-line camelcase
				experiment.send( 'eligibility_check', { action_subtype: checkResult } );
			}
			if ( !canContinue ) {
				return;
			}
		}
		const campaign = campaignParam ||
			// Campaign needs to be limited to 40 characters!
			// (See Extension:Campaign CampaignsAuthenticationRequest)
			// Since CAMPAIGN_PREFIX is 20 characters, experiment and group are abbreviated to
			// fit this limit.
			( `${ CAMPAIGN_PREFIX }-${ CURRENT_ACTIVE_CAMPAIGN }-${ variantGroup ? variantGroup.charAt( 0 ) : 'x' }` );
		// Lazy load the confirmation dialog module, then render it.
		mw.loader.using( 'ext.wikimediaCustomizations.donorAccountCreation.dialog' )
			.then( ( req ) => {
				// if the user is seeing the dialog because they're part of the experiment, then log their exposure
				if ( variantGroup ) {
					experiment.sendExposure();
				}

				req( 'ext.wikimediaCustomizations.donorAccountCreation.dialog' ).launch( {
					group,
					showLater: !hasCampaignOverride,
					campaign,
					storageKey: STORAGE_KEY_SUPPRESS_OVERLAY
				} );
			} );
	}
}

/* istanbul ignore if -- browser-only entry point; tests drive init() directly */
if ( typeof jest === 'undefined' ) {
	init();
}

module.exports = {
	init,
	canCreateAccount
};
