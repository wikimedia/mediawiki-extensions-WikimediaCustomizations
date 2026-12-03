# Code ownership

WikimediaCustomizations serves as the place to store Wikimedia-specific supplements to other
extensions, and other Wikimedia-specific customizations which are too simple to merit an extension
of their own but too complex to handle via configuration overrides. This means that the extension
won't be owned by a single team; extension-related parts will be owned by the team that owns the
extension, and other parts will be generally owned by whoever added them.

Please structure new code in such a way that it is easy to tell who owns what, and add an entry to
this file documenting the ownership. E.g.

> ## example component
>
> * [Files/Folders]: [list of files/Folders]
> * Contact: [team page URL]
>
> [description of what the component does]

(i18n files can be shared, since it takes extra administration to split those; but make sure you use a unique key prefix for each component.)

The general expectation is the same as with deploying a new extension: you shouldn't do it unless
your team is taking ownership of the code, or you have arranged ownership with some other team.

The exception is moving over legacy unowned code from operations/mediawiki-config etc. You should
still add an OWNERS.md entry, but mark it as unowned.

## BadEmailDomain

* Folders:
  - src/BadEmailDomain
  - tests/phpunit/unit/BadEmailDomain
  - tests/phpunit/data/BadEmailDomain
* Contact: https://www.mediawiki.org/wiki/Product_Safety_and_Integrity

Prevents the use of email providers which appear on a deny-list.
Used to disallow disposable email addresses.

Originally moved here from the private Wikimedia repo, see history there for more context.

## Donor Identification

* Folders: /
  - maintenance/DonorIdentification
  - modules/DonorIdentification
  - src/DonorIdentification
  - tests/jest/DonorIdentification
  - tests/phpunit/maintenance/DonorIdentification
  - tests/phpunit/unit/DonorIdentification
* Contact: [Reader Experience Team](https://www.mediawiki.org/wiki/Readers/Reader_Experience)

Support for donor identification (currently not used in production).

## EmailAuth

* Folders:
  - src/EmailAuth
  - tests/phpunit/integration/EmailAuth
* Dependencies: EmailAuth, IPReputation, LoginNotify, OATHAuth, WikimediaEvents, cldr (all but
  the first optional).
* Contact: https://www.mediawiki.org/wiki/Product_Safety_and_Integrity

Business logic for when the EmailAuth extension should perform email verification.

Most of it should probably be moved to EmailAuth.

## PrivilegedGroups

* Folders:
  - src/PrivilegedGroups
* Dependencies: CentralAuth (optional).
* Contact: UNOWNED (unowned code moved from operations/mediawiki-config)

Password policies and additional logging for members of privileged groups.

## RateLimit

* Folders:
  - src/RateLimit
  - tests/phpunit/unit/RateLimit
* Contact: https://www.mediawiki.org/wiki/MediaWiki_Platform_Team

Adds a rate limit class ('rlc') field to JWTs associated with login sessions.
Used to enforce low-level rate limits (outside of MediaWiki).
Historical context: T399632, T415588.

## SecurityLogs

* Folders:
  - src/SecurityLogs
  - tests/phpunit/unit/SecurityLogs
* Contact: UNOWNED (unowned code moved from operations/mediawiki-config)

Adds more security-related Logstash logging and enriches some existing logs.

## Attribution API

* Folders:
  - src/Attribution
  - i18n/attribution
  - tests/api-testing/Attribution
  - tests/phpunit/unit/Attribution
  - tests/phpunit/integration/Attribution
* Contact: [MediaWiki Interfaces Team](https://www.mediawiki.org/wiki/MediaWiki_Interfaces_Team)

Experimental REST API definition and related code for exposing structured attribution information about Wikimedia page, media or site, as defined by the Attribution Framework work.

To expose the REST endpoint in Special:RestSandbox, add this to `LocalSettings.php`:

```php
$wgRestSandboxSpecs['attribution.v0-beta'] = [
    'url' => $wgScriptPath . '/rest.php/specs/v0/module/attribution/v0-beta',
    'name' => 'Attribution API',
];
```

## OfficeBan

* Folders:
  - src/OfficeBan
  - modules/OfficeBan
* Dependencies: CentralAuth
* Contact: https://www.mediawiki.org/wiki/Product_Safety_and_Integrity

Allows staff members to perform global bans on Wikimedia wikis. This was a gadget that
ported over here and was originally written by ladsgroup. See the ban policy at https://meta.wikimedia.org/wiki/WMF_Global_Ban_Policy

## Discord
* Folders:
  - src/Discord
  - modules/Discord
  - i18n/discord
* Dependencies: QuickSurveys (optional).
* Contact: https://www.mediawiki.org/wiki/Future_Audiences

Support for Discord's HTML header that allows us to customize page previews.

Also registers a QuickSurvey shown to a sample of readers who arrive via
Discord preview links (T431352). The survey code is temporary and should be
removed once the survey concludes.

## SuggestedInvestigations
* Folders:
  - src/SuggestedInvestigations
* Contact: https://www.mediawiki.org/wiki/Product_Safety_and_Integrity

Wikimedia-specific overrides to the SuggestedInvestigations feature.

## PageTrending

* Folders:
  - src/PageTrending
* Dependencies: EventBus.
* Contact: [Data Platform Engineering](https://www.mediawiki.org/wiki/Data_Platform_Engineering)

Stores the set of pages currently trending relative to their own baseline pageviews.

## LoginInterstitial

* Folders:
  - src/LoginInterstitial
  - tests/phpunit/unit/LoginInterstitial
* Contact: https://www.mediawiki.org/wiki/MediaWiki_Platform_Team

Shows a confirmation interstitial on the login/signup forms for requests that are
likely to be scrapers, to avoid starting sessions for them (T446330).

## ...
