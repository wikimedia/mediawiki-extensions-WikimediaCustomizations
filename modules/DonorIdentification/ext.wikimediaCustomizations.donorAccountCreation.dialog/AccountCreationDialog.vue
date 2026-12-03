<template>
	<cdx-dialog
		v-model:open="open"
		class="ext-wc-donor-account-creation-dialog"
		:title="titleText"
		:subtitle="subtitleText"
		:use-close-button="false"
		@update:open="laterClick"
	>
		<div class="ext-wc-donor-account-creation-dialog__body">
			<div
				class="ext-wc-donor-account-creation-dialog__benefits">
				<p>{{ benefitsLabelText }}</p>
				<ul>
					<li>{{ benefitsList1 }}</li>
					<li>{{ benefitsList2 }}</li>
					<li>{{ benefitsList3 }}</li>
				</ul>
			</div>
			<div>
				<p v-if="benefitsLabelSuffixText">{{ benefitsLabelSuffixText }}</p>
				<p :class="group !== 'control' ? 'ext-wc-donor-account-creation-dialog__legal-text' : ''">
					{{ legalText }}
					<a
						target="_blank"
						:href="learnUrl">
						{{ $i18n( 'wc-donor-account-creation-dialog-learn-label' ) }}
					</a>
				</p>
			</div>
		</div>

		<template #footer>
			<div class="ext-wc-donor-account-creation-dialog__actions">
				<cdx-button
					v-if="userIsAuthenticated"
					weight="primary"
					action="progressive"
					@click="yesClick"
				>
					{{ yesBtnText }}
				</cdx-button>
				<a
					v-else
					:class="fakeButtonClasses"
					:href="createAccountLink"
					@click="fakeYesClick"
				>
					{{ yesBtnText }}
				</a>
				<cdx-button @click="noClick">
					{{ noBtnText }}
				</cdx-button>
				<cdx-button
					v-if="showLater"
					weight="quiet"
					@click="laterClick"
				>
					{{ laterBtnText }}
				</cdx-button>
			</div>
		</template>
	</cdx-dialog>
</template>

<script>
const { computed, ref } = require( 'vue' );
const { CdxDialog, CdxButton } = require( '../../codex.js' );

/**
 * Confirmation dialog inviting recent donors to create an account or link an existing account.
 */
// @vue/component
module.exports = exports = {
	name: 'AccountCreationDialog',
	components: {
		CdxDialog,
		CdxButton
	},
	props: {
		showLater: {
			type: Boolean,
			// eslint-disable-next-line vue/no-boolean-default
			default: true
		},
		/**
		 * Experiment group.
		 */
		group: {
			type: String,
			default: ''
		},
		/**
		 * Campaign machine name from query string.
		 */
		campaign: {
			type: String,
			default: ''
		},
		/**
		 * Local storage key for whether to suppress this dialog.
		 */
		storageKey: {
			type: String,
			required: true
		},
		/**
		 * Function to run on dialog close.
		 */
		onClose: {
			type: Function,
			default: () => {}
		}
	},
	setup( props ) {
		const open = ref( true );
		const userIsAuthenticated = computed( () => mw.user.isNamed() );
		const fakeButtonClasses = [
			'cdx-button',
			'cdx-button--fake-button',
			'cdx-button--fake-button--enabled',
			'cdx-button--action-progressive',
			'cdx-button--weight-primary'
		];
		const returnTo = mw.config.get( 'wgPageName' );
		const createAccountLink = computed( () => mw.util.getUrl( 'Special:CreateAccount', {
			returnto: returnTo,
			returntoquery: 'newdonoraccount=1&accountJustCreated=1',
			campaign: props.campaign,
			showlogin: 1
		} ) );
		const isControl = props.group === 'control';

		const titleText = computed( () => mw.msg(
			isControl ? 'wc-donor-account-creation-dialog-title' : 'wc-donor-account-creation-dialog-title-treatment'
		) );
		const subtitleText = computed( () => mw.msg(
			isControl ? 'wc-donor-account-creation-dialog-subtitle' : 'wc-donor-account-creation-dialog-subtitle-treatment'
		) );
		// legal text
		const legalText = computed( () => mw.msg(
			'wc-donor-account-creation-dialog-body'
		) );
		// The URL comes from an interface message that admins can edit: only
		// allow http(s), never javascript: or data:.
		const learnUrl = computed( () => {
			try {
				const url = new URL( mw.msg( 'wc-donor-account-creation-dialog-learn-url' ), location.href );
				return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
			} catch ( e ) {
				return null;
			}
		} );
		const benefitsLabelText = computed( () => mw.msg(
			isControl ? 'wc-donor-account-creation-dialog-benefits-label' :
				'wc-donor-account-creation-dialog-benefits-label-treatment'
		) );
		const benefitsList1 = computed( () => mw.msg(
			isControl ? 'wc-donor-account-creation-dialog-benefits-list-1' :
				'wc-donor-account-creation-dialog-benefits-list-1-treatment'
		) );
		const benefitsList2 = computed( () => mw.msg( 'wc-donor-account-creation-dialog-benefits-list-2' ) );
		const benefitsList3 = computed( () => mw.msg( 'wc-donor-account-creation-dialog-benefits-list-3' ) );

		const benefitsLabelSuffixText = computed( () => isControl ? '' :
			mw.msg( 'wc-donor-account-creation-dialog-benefits-suffix-treatment' )
		);
		const yesBtnText = computed( () => mw.msg( 'wc-donor-account-creation-dialog-yes' ) );
		const noBtnText = computed( () => mw.msg( 'wc-donor-account-creation-dialog-no' ) );
		const laterBtnText = computed( () => mw.msg( 'wc-donor-account-creation-dialog-later' ) );

		/**
		 * Close dialog and unmount the app.
		 */
		function closeDialog() {
			open.value = false;
			props.onClose();
		}

		/**
		 * Handle authenticated user's consent to link their account.
		 */
		function yesClick() {
			// Record consent, notify the user, and close the dialog.
			require( 'ext.wikimediaCustomizations.donor' ).consent( {
				// consistent with DonorIdentificationHookHandler::setDonorStatusFromCampaign
				source: props.campaign
			} );

			// Suppress this dialog with no expiry (in case user revokes consent later).
			mw.storage.set( props.storageKey, '1' );

			mw.notify( mw.message( 'wc-donor-account-creation-success-message' ) );
			mw.hook( 'wikimediaCustomizations.donorAccountCreation.yes' ).fire();
			closeDialog();
		}

		/**
		 * Handle click to the fake button (to make sure we keep track of clicks to yes)
		 */
		function fakeYesClick() {
			mw.hook( 'wikimediaCustomizations.donorAccountCreation.yes' ).fire();
		}

		/**
		 * Handle refusal of consent.
		 */
		function noClick() {
			// Suppress this dialog with no expiration date.
			mw.storage.set( props.storageKey, '1' );
			mw.hook( 'wikimediaCustomizations.donorAccountCreation.no' ).fire();
			closeDialog();
		}

		/**
		 * Handle "remind me later".
		 */
		function laterClick() {
			// Suppress this dialog for 3 hours.
			mw.storage.set( props.storageKey, '1', 60 * 60 * 3 );
			mw.hook( 'wikimediaCustomizations.donorAccountCreation.later' ).fire();
			closeDialog();
		}

		return {
			learnUrl,
			open,
			userIsAuthenticated,
			fakeButtonClasses,
			createAccountLink,
			titleText,
			subtitleText,
			legalText,
			benefitsLabelText,
			benefitsList1,
			benefitsList2,
			benefitsList3,
			benefitsLabelSuffixText,
			yesBtnText,
			noBtnText,
			laterBtnText,
			noClick,
			yesClick,
			fakeYesClick,
			laterClick
		};
	}
};
</script>

<style lang="less">
/*
 * Donor account creation confirmation dialog.
 * Experimental popup inviting recent donors to create an account.
 */
@import 'mediawiki.skin.variables.less';

.ext-wc-donor-account-creation-dialog {
	// Stack the content boxes vertically.
	&__body {
		display: flex;
		flex-direction: column;
		gap: @spacing-100;
	}

	&__actions {
		display: flex;
		flex-flow: column;
		align-items: center;
		gap: @spacing-50;

		.cdx-button {
			width: 100%;
			max-width: none;
		}
	}

	.cdx-dialog__header {
		border-bottom: 0;

		&__subtitle {
			margin-top: @spacing-50;
		}
	}

	li {
		// Remove Minerva default margins.
		margin: 0;
	}
}
.ext-wc-donor-account-creation-dialog__legal-text {
	font-size: @font-size-x-small;
}
</style>
