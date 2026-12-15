const { test: base, expect } = require( '@playwright/test' );

const test = base.extend( {
	browserDiagnostics: [ async ( { context }, use, testInfo ) => {
		const events = [];
		const record = ( entry ) => {
			// No request bodies, authorization headers or cookies in this extra log.
			if ( events.length < 500 ) {
				events.push( { time: new Date().toISOString(), ...entry } );
			}
		};
		const observe = ( page ) => {
			page.on( 'requestfailed', ( request ) => record( {
				type: 'requestfailed', url: request.url(), error: request.failure()?.errorText,
			} ) );
			page.on( 'pageerror', ( error ) => record( { type: 'pageerror', error: error.message } ) );
			page.on( 'console', ( message ) => {
				if ( [ 'error', 'warning' ].includes( message.type() ) ) {
					record( { type: message.type(), message: message.text() } );
				}
			} );
			page.on( 'response', ( response ) => {
				if ( response.status() >= 500 ) {
					record( { type: 'http-error', url: response.url(), status: response.status() } );
				}
			} );
		};
		context.pages().forEach( observe );
		context.on( 'page', observe );
		await use();
		if ( testInfo.status !== testInfo.expectedStatus ) {
			await testInfo.attach( 'browser-diagnostics', {
				body: Buffer.from( JSON.stringify( events, null, 2 ) ),
				contentType: 'application/json',
			} );
		}
	}, { auto: true } ],
} );

module.exports = { test, expect };
