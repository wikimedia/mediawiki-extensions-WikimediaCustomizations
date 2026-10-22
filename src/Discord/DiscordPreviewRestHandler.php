<?php

namespace MediaWiki\Extension\WikimediaCustomizations\Discord;

use LogicException;
use MediaWiki\Config\Config;
use MediaWiki\Content\WikiTextStructure;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ParserMigration\Oracle;
use MediaWiki\Extension\WikimediaCustomizations\Attribution\AttributionDataBuilder;
use MediaWiki\Language\Language;
use MediaWiki\MainConfigNames;
use MediaWiki\Media\FormatMetadata;
use MediaWiki\Message\Message;
use MediaWiki\Page\ExistingPageRecord;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\Handler\Helper\PageContentHelper;
use MediaWiki\Rest\Handler\Helper\PageRestHelperFactory;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\Utils\UrlUtils;
use NumberFormatter;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * A handler that returns preview information for Discord about a page
 *
 * @package MediaWiki\Extension\WikimediaCustomizations\Discord
 * @unstable
 */
class DiscordPreviewRestHandler extends SimpleHandler {
	/** Bump to invalidate cached previews */
	private const CACHE_VERSION = 6;

	/**
	 * Elements to strip before taking the extract, on top of what WikiTextStructure
	 * removes by itself.
	 *
	 * @see https://gerrit.wikimedia.org/g/mediawiki/extensions/TextExtracts/+/HEAD/extension.json
	 */
	private const EXCLUDED_ELEMENT_SELECTORS = [
		// Template-generated boxes: the main offender, since coordinate templates,
		// hatnotes and message boxes are all divs
		'div',
		// Parsoid wraps images in <figure>; WikiTextStructure drops only the caption
		'figure',
		// Parsoid marks template boundaries with inline <meta> elements
		'meta',
		'input',
		'ul.gallery',
		'ol.references',
		'.error',
		'.nomobile',
		'.noprint',
		'.sortkey',
		// Attribute used by the deprecated extracts extension
		'.noexcerpt',
	];

	/**
	 * Glyphs for the signals bar
	 */
	private const ICON_CONTRIBUTORS = "\u{1F465}";
	private const ICON_LAST_EDIT = "\u{1F550}";
	private const ICON_VIEWS = "\u{1F4C8}";

	/**
	 * Stand-in for the wordmark beside the site name in the header bar
	 */
	private const ICON_SITE_MARK = "\u{1D416}";

	/**
	 * Maximum number of media gallery items. Discord lays three out as one large image
	 * beside two stacked ones, which is the arrangement the preview is designed around.
	 */
	private const MAX_GALLERY_IMAGES = 3;

	/**
	 * The gallery sizes that lay out well: one image full width, or three as a large
	 * image beside two stacked. Two render as an even pair that matches neither, so a
	 * page offering exactly two shows only its best one.
	 */
	private const GALLERY_SIZES = [ 1, 3 ];

	/**
	 * Mark shown in the corner of the preview, bundled rather than taken from the
	 * wiki's own $wgLogos.
	 *
	 */
	private const FOOTER_ICON_PATH = '/WikimediaCustomizations/resources/Wikipedia-logo-v2-square-padded.png';

	private readonly PageContentHelper $contentHelper;

	public function __construct(
		PageRestHelperFactory $helperFactory,
		private readonly TitleFactory $titleFactory,
		private readonly ParserOutputAccess $parserOutputAccess,
		private readonly WANObjectCache $cache,
		private readonly Config $config,
		private readonly AttributionDataBuilder $attributionDataBuilder,
		private readonly Language $contentLanguage,
		private readonly Config $mainConfig,
		private readonly PreviewImageSelector $imageSelector,
		private readonly UrlUtils $urlUtils,
		private readonly ?Oracle $parserMigrationOracle,
	) {
		$this->contentHelper = $helperFactory->newPageContentHelper();
	}

	/**
	 * A message in the wiki's content language rather than the requester's.
	 *
	 * @param string $key The message key
	 * @return Message The message, with no parameters set yet
	 */
	private function contentMsg( string $key ): Message {
		return new Message( $key, [], $this->contentLanguage );
	}

	/**
	 * Escapes special characters in the given text to prevent unintended formatting in Discord's Markdown.
	 * @param string $text The plaintext to escape
	 * @return string The escaped text
	 */
	private function escapeMarkdown( $text ) {
		$charactersToEscape = [ '\\', '*', '_', '~', '`', '|', '#', '>', '[', ']' ];
		$escapedText = str_replace( $charactersToEscape, array_map( static function ( $char ) {
			return '\\' . $char;
		}, $charactersToEscape ), $text );
		return $escapedText;
	}

	/**
	 * Fetches everything the preview derives from parsing the page — the plain-text
	 * extract and the gallery's thumbnail URLs — memoized in WANObjectCache so that
	 * repeat requests for the same rendering skip the parsing entirely.
	 *
	 * The two come from different renderings: the extract from Parsoid, which is what
	 * article views use, and the images from legacy output, which is the only place
	 * PageImages collects candidates. A request that misses this can therefore pay for
	 * two parses, which is why the result is held for a day.
	 *
	 *
	 * @param ExistingPageRecord $page The page to render
	 * @return array{extract: ?string, galleryUrls: string[]}
	 */
	private function fetchPreviewContent( ExistingPageRecord $page ): array {
		return $this->cache->buildGetWithSetCallback()
			// page_touched changes whenever the page must be re-rendered
			// (edits, template changes, purges), so each rendering gets its
			// own key and superseded entries just age out via the TTL
			->key(
				'WikimediaCustomizations',
				'discord-preview-content',
				self::CACHE_VERSION,
				$page->getId(),
				$page->getTouched()
			)
			->keepForADay()
			// An array also means "nothing usable" caches cleanly: unlike a bare
			// string it can never collide with the false WANObjectCache uses for a miss
			->callback( fn (): array => [
				'extract' => $this->buildExtract( $page ),
				'galleryUrls' => $this->trimGalleryToLayout(
					$this->imageSelector->getThumbnailUrls( $page, self::MAX_GALLERY_IMAGES )
				),
			] )
			->fetch();
	}

	/**
	 * Builds the plain-text extract from the page's rendered HTML.
	 *
	 * @param ExistingPageRecord $page The page to render
	 * @return string|null The extract, or null if none could be produced
	 */
	private function buildExtract( ExistingPageRecord $page ): ?string {
		$parserOptions = ParserOptions::newFromAnon();
		// Follow the parser that ParserMigration selects for anonymous
		// article views, so that on Parsoid-default wikis this reuses the
		// ParserCache entry those views populate instead of triggering a
		// redundant legacy parse
		if ( $this->parserMigrationOracle ) {
			$title = $this->titleFactory->newFromPageIdentity( $page );
			if ( $title->hasContentModel( CONTENT_MODEL_WIKITEXT ) ) {
				$parserOptions->setUseParsoid(
					$this->parserMigrationOracle->isParsoidDefaultFor( $title )
				);
			}
		}
		$status = $this->parserOutputAccess->getParserOutput(
			$page,
			$parserOptions,
			null,
			[
				ParserOutputAccess::OPT_FOR_ARTICLE_VIEW => true,
			]
		);
		if ( !$status->isOK() ) {
			return null;
		}
		$parserOutput = $status->getValue();

		try {
			$structure = new WikiTextStructure( $parserOutput, self::EXCLUDED_ELEMENT_SELECTORS );
			// Pages without any section heading have no opening text
			$extract = $structure->getOpeningText() ?? $structure->getMainText();
		} catch ( LogicException ) {
			// Thrown when the ParserOutput has no body HTML
			$extract = null;
		}
		if ( $extract === '' ) {
			$extract = null;
		}
		if ( $extract !== null && mb_strlen( $extract ) > 350 ) {
			$extract = mb_substr( $extract, 0, 349 ) . '…';
		}

		return $extract;
	}

	/**
	 * Looks up the attribution signals for a page: how many distinct editors have
	 * contributed to it, when it was last edited, and how many times it was viewed
	 * over the preceding 30 days.
	 *
	 * This is the same data the Attribution API serves from
	 * /attribution/v0-beta/pages/{title}/signals?expand=trust_and_relevance
	 *
	 * Every field is independently nullable and several are environment-dependent.
	 *
	 * Must be called after the content helper has been initialised for $page, since
	 * it reuses that helper's metadata rather than looking the revision up again.
	 *
	 * @param Title $title The page to look up
	 * @param ExistingPageRecord $page The same page, as resolved by the content helper
	 * @return array The full attribution payload
	 */
	private function fetchAttributionData( Title $title, ExistingPageRecord $page ): array {
		// getAttributionData() formats file metadata through a FormatMetadata bound to
		// the content language, so that credit and licence strings do not vary with the
		// requesting user's language. None of the signals we want come from it, but it
		// is a required argument.
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setLanguage( $this->contentLanguage );
		$format = new FormatMetadata();
		$format->setContext( $context );

		return $this->attributionDataBuilder->getAttributionData(
			$title,
			$page,
			$this->contentHelper->constructMetadata(),
			[ 'trust_and_relevance', 'calls_to_action' ],
			$this->getAuthority(),
			$format
		);
	}

	/**
	 * Renders the attribution signals as a single subtext line with icons
	 *
	 * A signal that could not be resolved is dropped rather than shown as zero, so a
	 * wiki without the contributor-counts gateway or PageViewInfo gets a shorter bar
	 * instead of a misleading one, and this returns null when nothing resolved at all.
	 *
	 * @param array $data The full attribution payload
	 * @return string|null The subtext line, or null if there is nothing to show
	 */
	private function buildSignalsBar( array $data ): ?string {
		$signals = $data['trust_and_relevance'] ?? [];
		$contributors = $signals['contributor_counts']['total_unique'] ?? null;
		$lastUpdated = $signals['last_updated'] ?? null;
		$pageViews = $signals['page_views'] ?? null;

		$chips = [];

		if ( $contributors !== null ) {
			$chips[] = self::ICON_CONTRIBUTORS . ' '
				. $this->contentMsg( 'wikimediacustomizations-discordpreview-signals-contributors' )
				->numParams( $contributors )
				->text();
		}

		if ( $lastUpdated !== null ) {
			$unix = wfTimestamp( TS_UNIX, $lastUpdated );
			if ( $unix !== false ) {
				// Discord's relative timestamp markup, rendered and localised by the
				// client at display time. A pre-rendered "5h ago" would be baked into
				// a response cached for an hour, and wrong for most of the readers
				// who see it.
				$chips[] = self::ICON_LAST_EDIT . ' '
					. $this->contentMsg( 'wikimediacustomizations-discordpreview-signals-last-edited' )
					->params( '<t:' . $unix . ':R>' )
					->text();
			}
		}

		if ( $pageViews !== null ) {
			// 30 days is the only window the pageview service exposes here
			$chips[] = self::ICON_VIEWS . ' '
				. $this->contentMsg( 'wikimediacustomizations-discordpreview-signals-views' )
				->params( $this->formatCompactNumber( $pageViews ) )
				->numParams( $pageViews )
				->text();
		}

		if ( !$chips ) {
			return null;
		}

		// '-#' is Discord's subtext marker: small and muted, and scoped to this line
		return '-# ' . implode( ' · ', $chips );
	}

	/**
	 * Drops images the gallery cannot lay out evenly.
	 *
	 * Only the sizes in GALLERY_SIZES render the way the design expects, so anything
	 * in between falls back to the largest size that does. With a cap of three that
	 * means a page offering two images shows only its best one.
	 *
	 * @param string[] $urls Thumbnail URLs, best first
	 * @return string[] The same URLs, cut to a size the gallery lays out well
	 */
	private function trimGalleryToLayout( array $urls ): array {
		$count = count( $urls );
		if ( in_array( $count, self::GALLERY_SIZES, true ) ) {
			return $urls;
		}

		$usable = array_filter( self::GALLERY_SIZES, static fn ( int $n ): bool => $n < $count );
		return $usable ? array_slice( $urls, 0, max( $usable ) ) : [];
	}

	/**
	 * Builds the footer: a divider, then the wiki's name and an invitation to
	 * contribute, with the site's brand mark beside it.
	 *
	 * Component embeds have no footer component, so this is an ordinary Section whose
	 * accessory slot holds the mark. That slot renders to the right of the text, which
	 * is where the design puts it — a mark to the *left* of the text would not be
	 * expressible, as there is no inline-image primitive.
	 *
	 * @param array $data The full attribution payload
	 * @return array[] Components to append; empty when there is nothing to show
	 */
	private function buildFooterComponents( array $data ): array {
		$siteName = $this->resolveSiteName();
		if ( $siteName === '' ) {
			return [];
		}

		$lines = [ '### ' . $this->escapeMarkdown( $siteName ) ];
		// Escaped after the name is substituted in, so a translation cannot smuggle
		// Discord markup in either
		$lines[] = '-# ' . $this->escapeMarkdown(
			$this->contentMsg( 'wikimediacustomizations-discordpreview-footer-tagline' )
				->params( $siteName )
				->text()
		);

		$learnMoreUrl = $data['calls_to_action']['participation_ctas']['learn_more']['url'] ?? null;
		if ( is_string( $learnMoreUrl ) && $learnMoreUrl !== '' ) {
			// An unencoded ')' would end the markdown link early
			$href = str_replace( [ '(', ')' ], [ '%28', '%29' ], $learnMoreUrl );
			// A ']' in the label would end the link early in the same way, so the
			// label is escaped even though it sits inside markup we wrote
			$label = $this->escapeMarkdown(
				$this->contentMsg( 'wikimediacustomizations-discordpreview-footer-learn-more' )->text()
			);
			$lines[] = '-# [' . $label . '](' . $href . ')';
		}

		return [
			[
				'type' => 9,
				'components' => [ [ 'type' => 10, 'content' => implode( "\n", $lines ) ] ],
				'accessory' => [
					'type' => 11,
					'media' => [ 'url' => $this->getFooterIconUrl() ],
				],
			],
		];
	}

	/**
	 * The absolute URL of the bundled mark shown in the preview's corner.
	 *
	 * @return string The absolute URL of the footer icon
	 */
	private function getFooterIconUrl(): string {
		// Discord fetches this itself, so it has to be absolute; $wgExtensionAssetsPath
		// is usually relative, and $wgServer is protocol-relative in production
		return (string)$this->urlUtils->expand(
			$this->mainConfig->get( MainConfigNames::ExtensionAssetsPath ) . self::FOOTER_ICON_PATH,
			PROTO_CANONICAL
		);
	}

	/**
	 * The wiki's name, as both bars label it: "Wikipedia", "Wikimedia Commons".
	 *
	 * @return string The site name
	 */
	private function resolveSiteName(): string {
		return (string)$this->mainConfig->get( MainConfigNames::Sitename );
	}

	/**
	 * The header bar's label: the wiki's name alongside its own description of itself,
	 * e.g. "Wikipedia - The Free Encyclopedia" or "Wikipédia - l'encyclopédie libre".
	 *
	 * @return string The label, or an empty string if the wiki has no name configured
	 */
	private function buildSiteLabel(): string {
		$siteName = $this->resolveSiteName();
		$subtitle = $this->contentMsg( 'sitesubtitle' );
		if ( $siteName === '' || $subtitle->isDisabled() ) {
			return $siteName;
		}
		return $siteName . ' - ' . $subtitle->text();
	}

	/**
	 * The compact notation NumberFormatter uses for the view count, e.g. "4.7K".
	 *
	 * In PHP 8.4+ this can be replaced by NumberFormatter::DECIMAL_COMPACT_SHORT;
	 * until then we need to provide the enum ourselves.
	 * See https://www.php.net/manual/en/class.numberformatter.php for more info.
	 */
	private const DECIMAL_COMPACT_SHORT = 14;

	/**
	 * Abbreviates a count for the signals bar, e.g. 4012345 becomes "4M" and 4661
	 * becomes "4.7K", so the bar stays compact.
	 *
	 * @param int $number The count to abbreviate
	 * @return string The abbreviated count
	 */
	private function formatCompactNumber( int $number ): string {
		$formatter = new NumberFormatter(
			$this->contentLanguage->toBcp47Code(),
			self::DECIMAL_COMPACT_SHORT
		);
		// format() reports failure by returning false
		$formatted = $formatter->format( $number );
		return $formatted === false ? $this->contentLanguage->formatNum( $number ) : $formatted;
	}

	public function run(): Response {
		if ( !$this->config->get( 'WMCDiscordPreviewEnabled' ) ) {
			return $this->getResponseFactory()
				->createHttpError( 404, [ 'message' => 'This feature is currently disabled' ] );
		}

		$params = $this->getValidatedParams();

		$titleString = $params['title'];

		$authority = $this->getAuthority();
		$this->contentHelper->init( $authority, [ "title" => $titleString ] );
		$this->contentHelper->checkAccess();
		$page = $this->contentHelper->getPage();
		if ( !$page ) {
			return $this->getResponseFactory()->createHttpError( 404 );
		}
		$title = $this->titleFactory->newFromPageIdentity( $page );
		$formattedTitle = $title->getPrefixedText();

		$attributionData = $this->fetchAttributionData( $title, $page );
		$signalsBar = $this->buildSignalsBar( $attributionData );
		// Discord needs an absolute URL; production $wgServer is protocol-relative
		$url = $title->getFullUrl( '', false, PROTO_CANONICAL );
		// Tag outgoing article links with the configured wprov analytics value
		$wprov = $this->config->get( 'WMCDiscord' )['wprov'] ?? null;
		if ( $wprov !== null && $wprov !== '' ) {
			$url = wfAppendQuery( $url, [ 'wprov' => $wprov ] );
		}

		$content = $this->fetchPreviewContent( $page );
		$extract = $this->escapeMarkdown( $content['extract'] ?? '' );
		$galleryUrls = $content['galleryUrls'];

		$components = [];
		// An unencoded ')' in the URL would end the markdown link early
		$markdownUrl = str_replace( [ '(', ')' ], [ '%28', '%29' ], $url );
		$markdownTitle = $this->escapeMarkdown( $formattedTitle );

		$siteLabel = $this->buildSiteLabel();
		if ( $siteLabel !== '' ) {
			$components[] = [
				"type" => 10,
				"content" => '-# ' . self::ICON_SITE_MARK . ' ' . $this->escapeMarkdown( $siteLabel ),
			];
		}
		$components[] = [ "type" => 10, "content" => "## [$markdownTitle]($markdownUrl)" ];

		$body = $signalsBar !== null ? $signalsBar . "\n" : '';
		$body .= $extract;
		if ( trim( $body ) !== '' ) {
			$components[] = [ "type" => 10, "content" => $body ];
		}
		if ( $galleryUrls ) {
			$components[] = [
				"type" => 12,
				"items" => array_map(
					static fn ( string $galleryUrl ): array => [ "media" => [ "url" => $galleryUrl ] ],
					$galleryUrls
				),
			];
		}
		$components = array_merge( $components, $this->buildFooterComponents( $attributionData ) );

		$container = [
			"component" =>
			[
				"type" => 17,
				"components" => $components,
				"accent_color" => 411053,
			]
		];

		$response = $this->getResponseFactory()->createJson( $container );

		$response->setHeader( 'Cache-Control', 'public, s-maxage=3600, max-age=300' );
		return $response;
	}

	public function getParamSettings(): array {
		return [
			'title' => [
				Handler::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}
}
