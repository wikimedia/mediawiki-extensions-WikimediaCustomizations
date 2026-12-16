<?php

namespace MediaWiki\Extension\WikimediaCustomizations\LoginInterstitial;

use MediaWiki\Auth\Hook\AuthPreserveQueryParamsHook;
use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\Hook\SpecialPageBeforeExecuteHook;
use MediaWiki\Utils\MWTimestamp;
use Psr\Log\LoggerInterface;
use Wikimedia\MWCryptHash;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * Display a confirmation button on requests to login/signup forms if the request looks like a scraper,
 * in order to avoid establishing sessions that will never be used.
 */
class LoginInterstitialHookHandler implements
	AuthPreserveQueryParamsHook,
	SpecialPageBeforeExecuteHook
{

	/** Seconds for which a query parameter proving the client bypassed the check remains valid. */
	private const BYPASS_TTL = 86400;

	public function __construct(
		private readonly Config $config,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function onSpecialPageBeforeExecute( $special, $subPage ) {
		$callback = $this->config->get( 'WMCLoginInterstitialCallback' );
		if ( $callback === null ) {
			// Feature disabled
			return true;
		}

		if ( !( $special->getName() === 'CreateAccount' || $special->getName() === 'Userlogin' ) ) {
			return true;
		}

		$request = $special->getRequest();
		$out = $special->getOutput();

		if ( $request->wasPosted() && $request->getRawVal( 'loginInterstitialPost' ) === 'pass' ) {
			// Form was submitted. Redirect to GET to avoid trouble with the special page forms.
			// Use a signed timestamp as bypass to prevent people from linking to the
			// interstitial-free version of the form, which might be picked up by scrapers.
			$ts = MWTimestamp::now( TimestampFormat::MW );
			$pass = $ts . ':' . $this->getHash( $ts );
			$out->redirect( wfAppendQuery( $request->getFullRequestURL(), [ 'loginInterstitial' => $pass ] ) );
			return false;
		}

		$pass = $request->getRawVal( 'loginInterstitial' ) ?? '';
		// @phan-suppress-next-line PhanSuspiciousBinaryAddLists
		[ $ts, $hmac ] = explode( ':', $pass, 2 ) + [ '', '' ];
		$age = (int)MWTimestamp::now( TimestampFormat::UNIX )
			- (int)MWTimestamp::convert( TimestampFormat::UNIX, $ts );
		if (
			strlen( $ts ) === 14 && ctype_digit( $ts ) &&
			$age < self::BYPASS_TTL &&
			hash_equals( $this->getHash( $ts ), $hmac ?? '' )
		) {
			// Valid request after POST and redirect
			return true;
		}

		// If the user already has a session, there's no reason to try to avoid establishing one
		if ( $special->getUser()->isRegistered() || $request->getSession()->isPersistent() ) {
			return true;
		}

		// Don't interfere with logins already in progress
		if ( $request->wasPosted() || $subPage === 'return' ) {
			return true;
		}

		// Secret callback decides whether to show the interstitial (return true to show it)
		if ( !$callback( $request ) ) {
			$this->logger->info( 'Login interstitial skipped because callback returned false',
				$request->getSecurityLogContext() );
			return true;
		}

		$this->logger->info( 'Showing login interstitial', $request->getSecurityLogContext() );

		// Request looks suspicious. Replace the normal login page with a basic form that doesn't require a session.
		$out->setArticleRelated( false );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->disallowUserJs();
		$out->setPageTitleMsg( $special->getDescription() );
		$out->addHTML(
			Html::rawElement( 'form', [ 'method' => 'POST' ],
				Html::element( 'button',
					[
						'type' => 'submit',
						'class' => 'cdx-button cdx-button--weight-primary cdx-button--action-progressive',
						'name' => 'loginInterstitialPost',
						'value' => 'pass',
					],
					$out->msg( 'wikimediacustomizations-logininterstitial-continue' )->text()
				)
			)
		);
		return false;
	}

	/**
	 * @param string $timestamp Timestamp in TS_MW format.
	 */
	private function getHash( string $timestamp ): string {
		return MWCryptHash::hmac(
			$timestamp,
			'LoginInterstitial:' . $this->config->get( 'SecretKey' ),
			false
		);
	}

	/**
	 * @inheritDoc
	 */
	public function onAuthPreserveQueryParams( array &$params, array $options ) {
		$context = RequestContext::getMain();
		$request = $context->getRequest();

		$params += [
			'loginInterstitial' => $request->getRawVal( 'loginInterstitial' ),
		];
	}

}
