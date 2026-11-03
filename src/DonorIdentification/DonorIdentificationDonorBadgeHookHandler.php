<?php

namespace MediaWiki\Extension\WikimediaCustomizations\DonorIdentification;

use MediaWiki\Extension\TestKitchen\Sdk\ExperimentManager;
use MediaWiki\Output\Hook\BeforePageDisplayHook;

class DonorIdentificationDonorBadgeHookHandler implements BeforePageDisplayHook {

	public function __construct(
		private readonly ?ExperimentManager $experimentManager,
	) {
	}

	/** @inheritDoc */
	public function onBeforePageDisplay( $out, $skin ): void {
		if ( $this->experimentManager !== null ) {
			// Non-caching experiment
			// No need to check TestKitchen extension or make changes to page output
			if (
				$out->getTitle() &&
				$out->getTitle()->getNamespace() === NS_MAIN
			) {
				$out->addModules( 'ext.wikimediaCustomizations.donorAccountCreation' );
			}

			// Caching experiments
			$experiment = $this->experimentManager->getExperiment( 'donor-delight-badge' );
			if (
				// Limit to experiment treatment groups and ensure showing only to anonymous users.
				$experiment->getAssignedGroup() !== null &&
				$out->getSkin()->getSkinName() === 'minerva' &&
				$out->getUser()->isAnon()
			) {
				// Badge and delightful animation styles.
				$out->addHtmlClasses( [
					// Allows us to distinguish between Minerva pre and post T428220
					'ext-wc-donor-badge-new',
					'ext-wc-donor-badge-' . $experiment->getAssignedGroup()
				] );
				$out->addModuleStyles( 'ext.wikimediaCustomizations.donorDelightBadge.styles' );
				// Badge and delightful animation script.
				$out->addModules( 'ext.wikimediaCustomizations.donorDelightBadge' );

				$out->addJsConfigVars(
					'wgDonorDelightBadgeBucket',
					$experiment->getAssignedGroup()
				);
			}
		}
	}
}
