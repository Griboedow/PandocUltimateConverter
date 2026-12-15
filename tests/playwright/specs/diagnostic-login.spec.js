const { test, expect } = require( '../fixtures' );
const { login } = require( '../helpers/wiki' );

for ( let cycle = 1; cycle <= 3; cycle++ ) {
	test( 'normal login and ResourceLoader cycle ' + cycle, async ( { page } ) => {
		await login( page );
		// Login waits for DOMContentLoaded; ResourceLoader finishes asynchronously.
		await page.waitForFunction( () => typeof window.mw?.loader?.using === 'function', null, {
			timeout: 15000,
		} );
		const state = await page.evaluate( async () => {
			await mw.loader.using( [ 'mediawiki.api', 'jquery' ] );
			return mw.loader.getState( 'mediawiki.api' );
		} );
		expect( state ).toBe( 'ready' );
		await page.waitForLoadState( 'networkidle' );
	} );
}
