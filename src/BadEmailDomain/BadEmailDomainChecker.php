<?php

namespace MediaWiki\Extension\WikimediaCustomizations\BadEmailDomain;

use MediaWiki\Config\Config;
use MediaWiki\Logger\LoggerFactory;
use Wikimedia\LightweightObjectStore\ExpirationAwareness;
use Wikimedia\ObjectCache\BagOStuff;

class BadEmailDomainChecker {

	public function __construct(
		private readonly Config $config,
		private readonly BagOStuff $cache
	) {
	}

	/**
	 * Checks email domains against a configured deny-list.
	 * @param string $domain The domain part of an email address (e.g. `gmail.com`).
	 */
	public function isBad( string $domain ): bool {
		return array_key_exists( strtolower( $domain ), $this->getBlockedHosts() );
	}

	/**
	 * Convenience function to get the domain part of an email address.
	 * @return string|false Domain, or false if the address couldn't be parsed.
	 */
	public function getDomain( string $email ): string|false {
		$atPos = strrpos( $email, '@' );
		if ( $atPos === false ) {
			return false;
		}
		$domain = trim( substr( $email, $atPos + 1 ) );
		return $domain !== '' ? $domain : false;
	}

	/**
	 * @return array [ domain => true ]
	 */
	private function getBlockedHosts(): array {
		$key = $this->cache->makeGlobalKey( 'WikimediaCustomizations', 'BadEmailDomains' );
		return $this->cache->getWithSetCallback( $key, ExpirationAwareness::TTL_HOUR, function () {
			$file = $this->config->get( 'WMCBadEmailDomainsFile' );
			if ( $file === false ) {
				return [];
			}
			$text = file_get_contents( $file );
			if ( $text === false ) {
				LoggerFactory::getInstance( 'security' )->error( 'Bad email domain file {file} not found', [
					'file' => $file,
				] );
				return [];
			}
			$domains = array_filter(
				array_map( 'trim', explode( "\n", $text ) ),
				static fn ( $l ) => strlen( $l ) > 0
			);
			return array_fill_keys( array_map( 'strtolower', $domains ), true );
		} );
	}

}
