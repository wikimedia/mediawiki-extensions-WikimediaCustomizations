<?php

namespace MediaWiki\Extension\WikimediaCustomizations\Tests\BadEmailDomain;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WikimediaCustomizations\BadEmailDomain\BadEmailDomainChecker;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;

/**
 * @covers \MediaWiki\Extension\WikimediaCustomizations\BadEmailDomain\BadEmailDomainChecker
 */
class BadEmailDomainCheckerTest extends MediaWikiUnitTestCase {

	/**
	 * @dataProvider provideGetDomain
	 */
	public function testGetDomain( string $email, string|false $expectedDomain ) {
		$checker = new BadEmailDomainChecker(
			new HashConfig( [] ),
			new HashBagOStuff(),
		);
		$this->assertSame( $expectedDomain, $checker->getDomain( $email ) );
	}

	public static function provideGetDomain() {
		return [
			'Standard gmail email' => [ 'john.doe@gmail.com', 'gmail.com' ],
			'Email under a non-standard domain' => [ 'foo@bar.boom', 'bar.boom' ],
			'Empty string' => [ '', false ],
			'Multiple @ signs' => [ 'a@b@c.d', 'c.d' ],
			'Email with slash' => [ 'spam/1@evil.com', 'evil.com' ],
			'Email with question mark' => [ 'spam?@evil.com', 'evil.com' ],
			'Email with hash' => [ 'spam#@evil.com', 'evil.com' ],
			'Email with uppercase domain' => [ 'spam@EVIL.COM', 'EVIL.COM' ],
			'No at sign' => [ 'no-at-sign', false ],
			'Trailing at sign' => [ 'trailing@', false ],
			'Trailing newline' => [ "spam@evil.com\n", 'evil.com' ],
			'Trailing CRLF' => [ "spam@evil.com\r\n", 'evil.com' ],
		];
	}

	/**
	 * @dataProvider provideIsBad
	 */
	public function testIsBad( string $email, bool $expected ) {
		$file = realpath( __DIR__ . '/../../data/BadEmailDomain/bad-domains.txt' );
		$checker = new BadEmailDomainChecker(
			new HashConfig( [
				'WMCBadEmailDomainsFile' => $file,
			] ),
			new HashBagOStuff(),
		);
		$this->assertSame( $expected, $checker->isBad( $email ) );
		// once more to test caching
		$this->assertSame( $expected, $checker->isBad( $email ) );
	}

	public static function provideIsBad() {
		return [
			'Domain not on bad domains list' => [ 'good.com', false ],
			'evil.com domain' => [ 'evil.com', true ],
			'shady.net domain' => [ 'shady.net', true ],
			'Uppercase evil domain' => [ 'EVIL.COM', true ],
			'Uppercase shady domain' => [ 'Shady.Net', true ],
		];
	}

	public function testIsBad_noFile() {
		$checker = new BadEmailDomainChecker(
			new HashConfig( [
				'WMCBadEmailDomainsFile' => false,
			] ),
			new HashBagOStuff(),
		);
		$this->assertFalse( $checker->isBad( 'foo@bar.boom' ) );
	}

}
