const { expect } = require( '@playwright/test' );

const BASE_URL = process.env.MW_BASE_URL || 'http://127.0.0.1:8080';
const ADMIN_USER = process.env.MW_ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.MW_ADMIN_PASS || 'adminpassword';

/** Fail at authentication, rather than at an unrelated API call later. */
async function login( page ) {
	const response = await page.goto( `${ BASE_URL }/index.php?title=Special:UserLogin` );
	expect( response?.ok(), 'MediaWiki login page must respond successfully' ).toBe( true );
	await page.locator( '#wpName1' ).fill( ADMIN_USER );
	await page.locator( '#wpPassword1' ).fill( ADMIN_PASS );
	await Promise.all( [
		page.waitForNavigation( { waitUntil: 'domcontentloaded' } ),
		page.locator( '#wpLoginAttempt' ).click(),
	] );
	const identity = await page.request.get(
		`${ BASE_URL }/api.php?action=query&meta=userinfo&format=json`
	);
	expect( identity.ok(), 'MediaWiki userinfo must respond successfully' ).toBe( true );
	const body = await identity.json();
	expect( body.error, 'Login must not return an API error' ).toBeUndefined();
	expect( body.query.userinfo.id, 'Login must establish a registered session' ).toBeGreaterThan( 0 );
	expect( body.query.userinfo.name.toLowerCase() ).toBe( ADMIN_USER.toLowerCase() );
}

async function createWikiPage( page, title, content ) {
	const tokenResponse = await page.request.get(
		`${ BASE_URL }/api.php?action=query&meta=tokens&type=csrf&format=json`
	);
	expect( tokenResponse.ok(), 'CSRF request must respond successfully' ).toBe( true );
	const tokens = await tokenResponse.json();
	const response = await page.request.post( `${ BASE_URL }/api.php`, {
		form: { action: 'edit', title, text: content, token: tokens.query.tokens.csrftoken, format: 'json' },
	} );
	expect( response.ok(), 'Page creation must respond successfully' ).toBe( true );
	const body = await response.json();
	expect( body.error, `Cannot create fixture page ${ title }` ).toBeUndefined();
	expect( body.edit?.result ).toBe( 'Success' );
}

module.exports = { BASE_URL, login, createWikiPage };
