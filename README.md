The WikimediaCustomizations extension is a catch-all for Wikimedia-specific classes, hooks, messages, maintenance scripts etc; anything that's too small to be worth a dedicated extension.

For more information see its [extension page][WikimediaCustomizations].

If you want to add new functionality to it, please follow these rules:
* Track ownership (see `OWNERS.md`)
* Your code must not have any non-optional dependencies: generic wiki functionality should not give errors and tests should not fail if any extensions you rely on are not installed. (Use optional service dependencies, check `ExtensionRegistry::isLoaded()`, register modules conditionally from the ResourceLoaderRegisterModules hook, skip PHPUnit test when a dependency is missing etc.) This is important both for a good local development experience, and because WikimediaCustomizations is used on many different production wikis, some of which have an unusual selection of extensions.

[WikimediaCustomizations]: https://www.mediawiki.org/wiki/Extension:WikimediaCustomizations
