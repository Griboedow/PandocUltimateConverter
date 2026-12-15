// @ts-check
const { defineConfig, devices } = require( '@playwright/test' );

module.exports = defineConfig( {
	workers: 1, // One PHP server and shared database; avoid concurrent imports/exports.
	retries: 0, // A rerun must never hide an unstable server or a failed assertion.
	testDir: './specs',
	timeout: 60000,
	use: {
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
		trace: 'retain-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
		},
	],
	reporter: [
		[ 'list' ],
		[ 'html', { outputFolder: 'playwright-report', open: 'never' } ],
		[ 'json', { outputFile: 'playwright-results.json' } ],
	],
	outputDir: 'test-results',
} );
