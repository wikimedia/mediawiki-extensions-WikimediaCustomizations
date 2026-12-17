# WikimediaCustomizations

This extension is a catch-all for code specific to Wikimedia Foundation wikis, including classes, hooks, messages, maintenance scripts, and anything that is too small or too short-lived to be worth a dedicated extension.

For more information see its [extension page][WikimediaCustomizations].

When you add new functionality, follow these rules:

* Track code ownership in `OWNERS.md`

* Your code must not have any non-optional dependencies. This is important both for a good local development experience, and because WikimediaCustomizations is used on many different production wikis, some of which have an unusual subset of extensions installed.
  * MediaWiki core functionality must not give errors and unit tests must pass even if the extension you integrate with is not installed.
  * Use optional service dependencies (`optional_services`), check `ExtensionRegistry::isLoaded()`, register modules conditionally from the ResourceLoaderRegisterModules hook, skip PHPUnit test when an optional dependency is missing, etc.

[WikimediaCustomizations]: https://www.mediawiki.org/wiki/Extension:WikimediaCustomizations
