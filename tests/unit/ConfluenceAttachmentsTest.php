<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\Tests\Unit;

use MediaWiki\Extension\PandocUltimateConverter\ConfluenceClient;
use MediaWiki\Extension\PandocUltimateConverter\Jobs\ConfluenceMigrationJob;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Title\Title;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfluenceClient::class )]
#[CoversClass( ConfluenceMigrationJob::class )]
class ConfluenceAttachmentsTest extends TestCase {
	private function client( array $responses ): ConfluenceClient {
		$client = $this->getMockBuilder( ConfluenceClient::class )
			->setConstructorArgs( [ 'https://docs.atlassian.net', 'user', 'token' ] )
			->onlyMethods( [ 'readResponse' ] )
			->getMock();
		$client->expects( $this->exactly( count( $responses ) ) )->method( 'readResponse' )
			->willReturnCallback( function ( string $url ) use ( &$responses ) {
				[ $path, $status, $body ] = array_shift( $responses );
				$this->assertSame( 'https://docs.atlassian.net/wiki' . $path, $url );
				return [ $status, is_array( $body ) ? json_encode( $body ) : $body ];
			} );
		return $client;
	}

	private function attachment( int $id ): array {
		return [ 'id' => (string)$id, 'title' => "$id.png", '_links' => [ 'download' => "/files/$id.png" ] ];
	}

	public function testPaginatesPastFiftyAttachments(): void {
		$first = array_map( fn ( $id ) => $this->attachment( $id ), range( 1, 50 ) );
		$client = $this->client( [
			[ '/rest/api/content/7/child/attachment?start=0&limit=50', 200, [ 'results' => $first ] ],
			[ '/rest/api/content/7/child/attachment?start=50&limit=50', 200, [ 'results' => [ $this->attachment( 51 ) ] ] ],
		] );
		$list = $client->fetchAttachments( '7' );
		$this->assertCount( 51, $list );
		$this->assertSame( 'https://docs.atlassian.net/wiki/files/51.png', $list[50]['downloadUrl'] );
	}

	public function testRepeatedBatchCannotLoopForever(): void {
		$batch = [ 'results' => [ $this->attachment( 1 ) ], '_links' => [ 'next' => '?start=1' ] ];
		$client = $this->client( [
			[ '/rest/api/content/7/child/attachment?start=0&limit=50', 200, $batch ],
			[ '/rest/api/content/7/child/attachment?start=1&limit=50', 200, $batch ],
		] );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'pagination did not advance' );
		$client->fetchAttachments( '7' );
	}

	public function testPartialFailuresAreReportedAndGoodFilesAreKept(): void {
		$batch = [
			'results' => [ $this->attachment( 1 ), $this->attachment( 2 ), $this->attachment( 3 ) ],
			'_links' => [ 'next' => '?start=3' ],
		];
		$client = $this->client( [
			[ '/rest/api/content/7/child/attachment?start=0&limit=50', 200, $batch ],
			[ '/files/1.png', 403, 'private response body' ],
			[ '/files/2.png', 200, 'upload fails' ],
			[ '/files/3.png', 200, 'good file' ],
			[ '/rest/api/content/7/child/attachment?start=3&limit=50', 503, 'private response body' ],
		] );
		$dirs = [];
		$wrapper = $this->createMock( PandocWrapper::class );
		$wrapper->expects( $this->exactly( 2 ) )->method( 'processImages' )
			->willReturnCallback( function ( string $dir, string $baseName ) use ( &$dirs ) {
				$dirs[] = $dir;
				if ( is_file( $dir . '/2.png' ) ) {
					throw new \Exception( 'Failed to upload to local repo.' );
				}
				$this->assertSame( 'good file', file_get_contents( $dir . '/3.png' ) );
				return [ '3.png' => $baseName . '-3.png' ];
			} );

		$job = new ConfluenceMigrationJob( Title::newMainPage(), [] );
		$method = new \ReflectionMethod( $job, 'migrateAttachments' );
		$errors = [];
		$files = $method->invokeArgs( $job, [
			[ 'id' => '7', 'title' => 'Guide' ], $client, $wrapper, 'Guide', &$errors,
		] );
		$this->assertSame( [ '3.png' => 'Guide-3.png' ], $files );
		$this->assertCount( 3, $errors );
		$this->assertStringContainsString( '1.png', $errors[0] );
		$this->assertStringContainsString( '2.png', $errors[1] );
		$this->assertStringContainsString( 'attachment list', $errors[2] );
		foreach ( $errors as $error ) {
			$this->assertStringContainsString( 'Guide', $error );
			$this->assertStringNotContainsString( 'private response body', $error );
		}
		foreach ( $dirs as $dir ) {
			$this->assertDirectoryDoesNotExist( $dir );
		}
	}
}
