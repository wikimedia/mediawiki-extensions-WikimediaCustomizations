<?php

namespace MediaWiki\Extension\WikimediaCustomizations\Tests\LoginInterstitial;

use MediaWiki\Config\HashConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\WikimediaCustomizations\LoginInterstitial\LoginInterstitialHookHandler;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\Session;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\User;
use MediaWiki\Utils\MWTimestamp;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use Wikimedia\MWCryptHash;

/**
 * @covers \MediaWiki\Extension\WikimediaCustomizations\LoginInterstitial\LoginInterstitialHookHandler
 */
class LoginInterstitialHookHandlerTest extends MediaWikiUnitTestCase {

	private const URL = 'http://localhost/wiki/Special:Userlogin';

	private LoginInterstitialHookHandler $handler;
	private WebRequest $request;
	private OutputPage $out;

	protected function setUp(): void {
		parent::setUp();
		$this->handler = $this->newHandler( static fn () => true );
	}

	private function newHandler( ?callable $callback ): LoginInterstitialHookHandler {
		return new LoginInterstitialHookHandler(
			new HashConfig( [
				'WMCLoginInterstitialCallback' => $callback,
				MainConfigNames::SecretKey => 'secret',
			] ),
			new NullLogger(),
		);
	}

	/**
	 * Build a mocked SpecialPage with a mocked request and output page.
	 * @param string $name Name of the special page
	 * @param array $data Values for WebRequest::getRawVal()
	 * @param bool $wasPosted Whether WebRequest::wasPosted() is true
	 * @param array $headers
	 * @param string|null $fullRequestURL Return value of WebRequest::getFullRequestURL()
	 * @param bool $isRegistered Whether the user is logged in
	 * @param bool $isPersistentSession Whether the request has a persisted session
	 */
	private function newSpecialPage(
		string $name,
		array $data = [],
		bool $wasPosted = false,
		array $headers = [],
		?string $fullRequestURL = null,
		bool $isRegistered = false,
		bool $isPersistentSession = false
	): SpecialPage {
		$this->request = $this->createMock( WebRequest::class );
		$this->request->method( 'wasPosted' )
			->willReturn( $wasPosted );
		$this->request->method( 'getRawVal' )
			->willReturnCallback( static fn ( $key ) => $data[$key] ?? null );
		$this->request->method( 'getCheck' )
			->willReturnCallback( static fn ( $key ) => isset( $data[$key] ) );
		$this->request->method( 'getHeader' )
			->willReturnCallback( static fn ( $key ) => $headers[$key] ?? false );
		$this->request->method( 'getFullRequestURL' )
			->willReturn( $fullRequestURL ?? self::URL );

		$this->out = $this->createMock( OutputPage::class );

		$user = $this->createMock( User::class );
		$user->method( 'isRegistered' )->willReturn( $isRegistered );
		$session = $this->createMock( Session::class );
		$session->method( 'isPersistent' )->willReturn( $isPersistentSession );
		$this->request->method( 'getSession' )->willReturn( $session );

		$description = new Message( strtolower( $name ) );
		$special = $this->createMock( SpecialPage::class );
		$special->method( 'getName' )->willReturn( $name );
		$special->method( 'getRequest' )->willReturn( $this->request );
		$special->method( 'getOutput' )->willReturn( $this->out );
		$special->method( 'getDescription' )->willReturn( $description );
		$special->method( 'getUser' )->willReturn( $user );
		return $special;
	}

	/**
	 * The interstitial replaces the form, so no other output must be touched.
	 */
	private function expectNoOutputChanges(): void {
		$this->out->expects( $this->never() )->method( 'addHTML' );
		$this->out->expects( $this->never() )->method( 'redirect' );
		$this->out->expects( $this->never() )->method( 'setArticleRelated' );
		$this->out->expects( $this->never() )->method( 'setRobotPolicy' );
		$this->out->expects( $this->never() )->method( 'setPageTitleMsg' );
	}

	/**
	 * @dataProvider provideLoginPageScores
	 */
	public function testInterstitialOnlyForSuspiciousRequests(
		string $page, $callback, bool $expectInterstitial
	): void {
		$this->handler = $this->newHandler( $callback );

		$special = $this->newSpecialPage( $page );
		if ( $expectInterstitial ) {
			$buttonLabel = $this->createMock( Message::class );
			$this->out->method( 'msg' )->willReturn( $buttonLabel );
			$this->out->expects( $this->once() )->method( 'addHTML' );
		} else {
			$this->expectNoOutputChanges();
		}

		$this->assertSame( !$expectInterstitial, $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	public static function provideLoginPageScores(): iterable {
		yield 'Userlogin, fail' => [ 'Userlogin', static fn () => true, true ];
		yield 'Userlogin, pass' => [ 'Userlogin', static fn () => false, false ];
		yield 'CreateAccount, fail' => [ 'CreateAccount', static fn () => true, true ];
		yield 'CreateAccount, pass' => [ 'CreateAccount', static fn () => false, false ];
	}

	public function testIgnoresOtherSpecialPages(): void {
		foreach ( [ 'PasswordReset', 'Specialpages' ] as $name ) {
			$special = $this->newSpecialPage( $name );

			$this->assertTrue(
				$this->handler->onSpecialPageBeforeExecute( $special, null ),
				"Expected the interstitial to be ignored for Special:$name"
			);
			$this->expectNoOutputChanges();
		}
	}

	public function testDisabledWhenCallbackIsNull(): void {
		$this->handler = $this->newHandler( null );
		$special = $this->newSpecialPage( 'Userlogin' );
		$this->expectNoOutputChanges();

		$this->assertTrue( $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	public function testCallbackAccessesHeaders(): void {
		$this->handler = $this->newHandler( static function ( WebRequest $request ) {
			return $request->getHeader( 'X-Foo' ) === 'Bar';
		} );

		$special = $this->newSpecialPage( 'Userlogin', [], false, [ 'X-Foo' => 'Bar' ] );
		$this->out->method( 'msg' )->willReturn( $this->createMock( Message::class ) );
		$this->assertSame( false, $this->handler->onSpecialPageBeforeExecute( $special, null ) );

		$special = $this->newSpecialPage( 'Userlogin', [], false, [ 'X-Foo' => 'Baz' ] );
		$this->out->method( 'msg' )->willReturn( $this->createMock( Message::class ) );
		$this->assertSame( true, $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	public function testIgnoresReturnSubpage(): void {
		$special = $this->newSpecialPage( 'Userlogin' );
		$this->expectNoOutputChanges();

		$this->assertTrue( $this->handler->onSpecialPageBeforeExecute( $special, 'return' ) );
	}

	public function testIgnoresRegisteredUser(): void {
		$special = $this->newSpecialPage( 'Userlogin', isRegistered: true );
		$this->expectNoOutputChanges();

		$this->assertTrue( $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	public function testIgnoresPersistedSession(): void {
		$special = $this->newSpecialPage( 'Userlogin', isPersistentSession: true );
		$this->expectNoOutputChanges();

		$this->assertTrue( $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	public function testInterstitialRendersConfirmationForm(): void {
		$this->handler = $this->newHandler( static fn () => true );

		$special = $this->newSpecialPage( 'Userlogin' );
		$html = null;
		$this->out->expects( $this->once() )
			->method( 'addHTML' )
			->willReturnCallback( function ( $h ) use ( &$html ) {
				$this->assertIsString( $h );
				$html = $h;
				return $this->out;
			} );
		$this->out->expects( $this->once() )->method( 'setArticleRelated' )->with( false );
		$this->out->expects( $this->once() )->method( 'setRobotPolicy' )->with( 'noindex,nofollow' );
		$this->out->expects( $this->once() )
			->method( 'setPageTitleMsg' )
			->with( $this->callback( static fn ( $m ) => $m instanceof Message && $m->getKey() === 'userlogin' ) );
		$buttonLabel = $this->createMock( Message::class );
		$this->out->expects( $this->once() )
			->method( 'msg' )
			->with( 'wikimediacustomizations-logininterstitial-continue' )
			->willReturn( $buttonLabel );

		$this->assertFalse( $this->handler->onSpecialPageBeforeExecute( $special, null ) );

		$this->assertNotNull( $html );
		$this->assertStringContainsString( '<form method="POST">', $html );
		$this->assertStringContainsString(
			'<button type="submit" class="cdx-button cdx-button--weight-primary ' .
				'cdx-button--action-progressive" name="loginInterstitialPost" value="pass">',
			$html
		);
	}

	public function testInterstitialPostRedirectsToGetWithPass(): void {
		MWTimestamp::setFakeTime( '20261214000000' );

		$this->handler = $this->newHandler( static fn () => false );

		$special = $this->newSpecialPage(
			'Userlogin',
			[ 'loginInterstitialPost' => 'pass' ],
			wasPosted: true,
			fullRequestURL: self::URL . '?returnto=Main%20Page'
		);
		$hmac = MWCryptHash::hmac( '20261214000000', 'LoginInterstitial:secret', false );
		$this->out->expects( $this->once() )
			->method( 'redirect' )
			->with( self::URL . '?returnto=Main%20Page&loginInterstitial=20261214000000%3A' . $hmac );

		$this->assertFalse( $this->handler->onSpecialPageBeforeExecute( $special, null ) );
	}

	/**
	 * @dataProvider provideInProgressLogins
	 */
	public function testDoesNotInterfereWithLoginsInProgress(
		array $data, bool $wasPosted
	): void {
		MWTimestamp::setFakeTime( '20261214000000' );

		$special = $this->newSpecialPage( 'Userlogin', $data, $wasPosted );

		$this->assertTrue( $this->handler->onSpecialPageBeforeExecute( $special, null ) );
		$this->expectNoOutputChanges();
	}

	public static function provideInProgressLogins(): iterable {
		yield 'POST from a login form' => [
			[ 'wpEditToken' => 'token' ], true
		];
		$hmac = MWCryptHash::hmac( '20261214000000', 'LoginInterstitial:secret', false );
		yield 'GET with loginInterstitial (gate already passed)' => [
			[ 'loginInterstitial' => '20261214000000:' . $hmac ], false
		];
	}

	public function testPreserveQueryParamsPreservesLoginInterstitial(): void {
		$special = $this->newSpecialPage( 'Userlogin', [ 'loginInterstitial' => 'pass' ] );
		RequestContext::getMain()->setRequest( $this->request );

		$params = [];
		$this->handler->onAuthPreserveQueryParams( $params, [] );

		$this->assertSame( 'pass', $params['loginInterstitial'] );
	}

	public function testPreserveQueryParamsAddsNullWhenAbsent(): void {
		$special = $this->newSpecialPage( 'Userlogin' );
		RequestContext::getMain()->setRequest( $this->request );

		$params = [];
		$this->handler->onAuthPreserveQueryParams( $params, [] );

		// Core's LoginHelper::getPreservedParams() strips null values after
		// calling the hook, so adding null for an absent param is safe.
		$this->assertArrayHasKey( 'loginInterstitial', $params );
		$this->assertNull( $params['loginInterstitial'] );
	}

	public function testPreserveQueryParamsDoesNotOverrideExistingParam(): void {
		$special = $this->newSpecialPage( 'Userlogin', [ 'loginInterstitial' => 'pass' ] );
		RequestContext::getMain()->setRequest( $this->request );

		$params = [ 'loginInterstitial' => 'existing' ];
		$this->handler->onAuthPreserveQueryParams( $params, [] );

		$this->assertSame( 'existing', $params['loginInterstitial'] );
	}
}
