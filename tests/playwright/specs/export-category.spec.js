// @ts-check

/**
 * Playwright end-to-end tests for PandocUltimateConverter category export.
 *
 * These tests verify that Special:PandocExport correctly:
 *   1. Exports all pages from a category when a "Category:…" title is requested.
 *   2. Excludes pages that are NOT members of the requested category.
 *
 * Test pages are created via the MediaWiki API before each test so the tests are
 * fully self-contained and do not require pre-seeded wiki data.
 *
 * Environment variables
 * ---------------------
 * MW_BASE_URL     Base URL of the running MediaWiki instance  (default: http://localhost:8080)
 * MW_ADMIN_USER   Admin username                               (default: admin)
 * MW_ADMIN_PASS   Admin password                               (default: adminpassword)
 */

const { test, expect } = require( '../fixtures' );

const { BASE_URL, login, createWikiPage } = require( '../helpers/wiki' );

/** Category used for the export test. */
const TEST_CATEGORY = 'PandocExportTestCategory';

/**
 * Two pages that belong to the test category.
 * Each carries a unique sentinel string so we can assert it appears in the export output.
 */
const CAT_PAGE_1 = {
	title: 'PandocCatExportTest1',
	sentinel: 'PandocCatExportSentinelAlpha',
};
const CAT_PAGE_2 = {
	title: 'PandocCatExportTest2',
	sentinel: 'PandocCatExportSentinelBeta',
};

/**
 * A page that is NOT in the test category.
 * Its sentinel must not appear in a category export.
 */
const NON_CAT_PAGE = {
	title: 'PandocNoCatExportTest',
	sentinel: 'PandocNoCatExportSentinelGamma',
};

test.describe( 'PandocExport — category export', () => {

	// Keep fixture setup in the traced test context, including failed logins.
	test.beforeEach( async ( { page } ) => {
		await login( page );

		// Two pages belonging to the test category.
		await createWikiPage(
			page,
			CAT_PAGE_1.title,
			`= ${ CAT_PAGE_1.title } =\n\n${ CAT_PAGE_1.sentinel }\n\n[[Category:${ TEST_CATEGORY }]]`
		);
		await createWikiPage(
			page,
			CAT_PAGE_2.title,
			`= ${ CAT_PAGE_2.title } =\n\n${ CAT_PAGE_2.sentinel }\n\n[[Category:${ TEST_CATEGORY }]]`
		);

		// One page that is NOT in the category.
		await createWikiPage(
			page,
			NON_CAT_PAGE.title,
			`= ${ NON_CAT_PAGE.title } =\n\n${ NON_CAT_PAGE.sentinel }`
		);

	} );

	test( 'exports both category pages and excludes non-member pages', async ( { page } ) => {
		// Request a plain-text export of the test category.
		// The extension resolves "Category:…" page names to their member pages.
		const exportUrl = new URL( `${ BASE_URL }/index.php` );
		exportUrl.searchParams.set( 'title', 'Special:PandocExport' );
		exportUrl.searchParams.set( 'format', 'txt' );
		// SpecialPandocExport reads $request->getArray('items'), matching what the
		// Vue App.vue frontend also appends as "items[]".
		exportUrl.searchParams.append( 'items[]', `Category:${ TEST_CATEGORY }` );
		const response = await page.request.get( exportUrl.toString() );

		expect( response.status() ).toBe( 200 );

		const body = await response.text();

		// Both category members must appear in the export output.
		expect( body ).toContain( CAT_PAGE_1.sentinel );
		expect( body ).toContain( CAT_PAGE_2.sentinel );

		// The page outside the category must NOT appear in the export output.
		expect( body ).not.toContain( NON_CAT_PAGE.sentinel );
	} );

} );
