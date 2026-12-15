const path = require( 'node:path' );
const base = require( './playwright.config' );
const artifacts = process.env.PUC_DIAGNOSTIC_ARTIFACTS;
if ( !artifacts ) {
	throw new Error( 'PUC_DIAGNOSTIC_ARTIFACTS is required' );
}
module.exports = {
	...base,
	testMatch: 'diagnostic-login.spec.js',
	workers: 1,
	retries: 0,
	reporter: [
		[ 'list' ],
		[ 'json', { outputFile: path.join( artifacts, 'playwright-results.json' ) } ],
	],
	outputDir: path.join( artifacts, 'test-results' ),
};
