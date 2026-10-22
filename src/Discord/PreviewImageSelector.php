<?php

namespace MediaWiki\Extension\WikimediaCustomizations\Discord;

use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Page\ExistingPageRecord;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Utils\UrlUtils;
use PageImages\PageImageCandidate;
use PageImages\PageImageCandidateProcessor;

/**
 * Chooses which of a page's images belong in a social preview, and in what order.
 *
 * Ranking is performed using PageImages' logic
 * This class adds some extra constraints specific to Discord
 *
 * Parsing the page is expensive, and nothing here is memoized: callers are expected
 * to cache the result, which they generally want to do alongside whatever else they
 * derive from the same page.
 *
 * @package MediaWiki\Extension\WikimediaCustomizations\Discord
 * @unstable
 */
class PreviewImageSelector {

	/**
	 * Minimum intrinsic width, in pixels, for a file to be worth showing, since these
	 * are rendered at THUMBNAIL_WIDTH and anything smaller is upscaled.
	 */
	private const MIN_SOURCE_WIDTH = 200;

	/** Production rejects non-standard thumbnail widths; 500 is in the standard set (T414805) */
	private const THUMBNAIL_WIDTH = 500;

	public function __construct(
		private readonly RepoGroup $repoGroup,
		private readonly UrlUtils $urlUtils,
		private readonly ParserOutputAccess $parserOutputAccess,
		private readonly ?PageImageCandidateProcessor $candidateProcessor,
	) {
	}

	/**
	 * The thumbnail URLs for a page's preview, best first.
	 *
	 * @param ExistingPageRecord $page The page to take images from
	 * @param int $limit Most URLs to return
	 * @return string[] Fully-qualified thumbnail URLs; empty when nothing qualifies
	 */
	public function getThumbnailUrls( ExistingPageRecord $page, int $limit ): array {
		return $this->resolveThumbnailUrls( $this->rankCandidateNames( $page ), $limit );
	}

	/**
	 * Parses the page and ranks the images it uses, best first.
	 *
	 * @param ExistingPageRecord $page The page to take images from
	 * @return string[] File DB keys, best first; empty when nothing qualifies
	 */
	private function rankCandidateNames( ExistingPageRecord $page ): array {
		if ( !$this->candidateProcessor ) {
			return [];
		}

		$parserOptions = ParserOptions::newFromAnon();
		// PageImages collects its candidates from legacy parser hooks, which Parsoid
		// does not fire, so this asks for legacy output specifically. On a wiki that
		// renders articles with Parsoid that can mean a parse of its own rather than a
		// cache hit, which is why the caller is expected to cache what comes back.
		$parserOptions->setUseParsoid( false );

		$status = $this->parserOutputAccess->getParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_FOR_ARTICLE_VIEW => true ]
		);
		if ( !$status->isOK() ) {
			return [];
		}

		$candidates = $status->getValue()->getExtensionData( 'pageImages' ) ?? [];

		return $this->candidateProcessor->rankImages(
			array_map( [ PageImageCandidate::class, 'newFromArray' ], $candidates )
		);
	}

	/**
	 * Resolves ranked file names to thumbnail URLs, dropping any that must not or
	 * cannot be shown.
	 *
	 * This is where the limit is applied, so only as many files are looked up as the
	 * preview will actually show.
	 *
	 * @param string[] $names File DB keys, best first
	 * @param int $limit Most URLs to return
	 * @return string[] Fully-qualified thumbnail URLs, best first
	 */
	private function resolveThumbnailUrls( array $names, int $limit ): array {
		$urls = [];
		foreach ( $names as $name ) {
			if ( count( $urls ) >= $limit ) {
				break;
			}
			$file = $this->repoGroup->findFile( $name );
			if ( !$file || !$this->isUsableFile( $file ) ) {
				continue;
			}
			$url = $this->toThumbnailUrl( $file );
			if ( $url !== null ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Whether a file may be shown in a preview.
	 *
	 * The size and type limits stand in for the finer exclusions scoring does not
	 * make, since a placeholder or icon that survives it is almost always either a
	 * drawing or too small to upscale.
	 *
	 * Licensing is deliberately not one of the limits.
	 *
	 * @param File $file The file to test
	 * @return bool True if the file may be shown
	 */
	private function isUsableFile( File $file ): bool {
		return $file->getMediaType() === MEDIATYPE_BITMAP
			&& $file->getWidth() >= self::MIN_SOURCE_WIDTH;
	}

	/**
	 * Renders a file to a thumbnail URL.
	 *
	 * @param File $file The file to transform
	 * @return string|null Fully-qualified URL, or null if it could not be rendered
	 */
	private function toThumbnailUrl( File $file ): ?string {
		$thumb = $file->transform( [ 'width' => self::THUMBNAIL_WIDTH ] );
		if ( !$thumb || $thumb->isError() ) {
			return null;
		}
		return $this->urlUtils->expand( $thumb->getUrl(), PROTO_CANONICAL );
	}
}
