'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const globals = require( 'globals' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	modules: [ 'modules/**' ],
	jest: [ 'tests/jest/**' ],
	apiTesting: [ 'tests/api-testing/**' ]
};

module.exports = defineConfig( [
	globalIgnores( [
		// Build
		'coverage/',
		'vendor/',

		// Upstream code
		'modules/lib/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	// jest.config.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.modules,
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ]
	},
	{
		files: [ 'modules/DonorIdentification/**' ],
		rules: {
			'mediawiki/no-nodelist-unsupported-methods': 'off'
		}
	},
	{
		files: [ 'modules/OfficeBan/**' ],
		rules: {
			'no-jquery/no-global-selector': 'warn',
			'no-undef': 'warn',
			'no-jquery/no-done-fail': 'warn'
		}
	},
	{
		files: [ 'modules/ShareCard/**' ],
		rules: {
			'jsdoc/valid-types': 'off'
		}
	},

	// Jest tests, which run in Node.js with jsdom
	{
		files: rootDirs.jest,
		extends: [ wikimedia( 'server', 'jest' ) ],
		languageOptions: {
			globals: {
				// From `env: { browser: true }`
				...globals.browser
			}
		}
	},
	{
		files: [ 'tests/jest/DonorIdentification/**' ],
		rules: {
			'n/no-missing-require': 'off'
		}
	},

	// API tests
	{
		files: rootDirs.apiTesting,
		extends: [ wikimedia( 'server', 'mocha' ) ],
		rules: {
			camelcase: 'off',
			'mocha/no-setup-in-describe': 'off'
		}
	}
] );
