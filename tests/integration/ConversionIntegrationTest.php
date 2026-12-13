<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\Tests\Integration;

use MediaWiki\Extension\PandocUltimateConverter\ConfluenceClient;
use MediaWiki\Extension\PandocUltimateConverter\ConfluencePageLinks;
use MediaWiki\Extension\PandocUltimateConverter\Jobs\ConfluenceMigrationJob;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Extension\PandocUltimateConverter\Processors\PandocTextPostprocessor;
use MediaWiki\Title\Title;
use MediaWiki\Extension\PandocUltimateConverter\Tests\Fixtures\DocumentFixtureFactory;
use MediaWiki\Extension\PandocUltimateConverter\SpecialPages\SpecialPandocExport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests that invoke the real Pandoc binary to verify end-to-end
 * document conversion.
 *
 * All tests in this suite are automatically skipped when Pandoc is not found
 * in PATH or via the PANDOC_PATH environment variable, so the suite can run
 * in environments where Pandoc is not installed (e.g. basic PHP CI without
 * additional packages).
 *
 * To enable these tests install Pandoc and ensure it is in your PATH, or
 * set the PANDOC_PATH environment variable to the pandoc binary path.
 */
#[Group( 'integration' )]
class ConversionIntegrationTest extends TestCase {

	private string $pandocBin;
	private string $tmpDir = '';

	protected function setUp(): void {
		$this->pandocBin = $this->findPandoc();
		if ( $this->pandocBin === '' ) {
			$this->markTestSkipped(
				'Pandoc is not installed or not in PATH. ' .
				'Set PANDOC_PATH env var or install pandoc to run integration tests.'
			);
		}

		$this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pandoc_integration_' . uniqid();
		mkdir( $this->tmpDir, 0755, true );
	}

	protected function tearDown(): void {
		if ( $this->tmpDir !== '' && is_dir( $this->tmpDir ) ) {
			$this->rmdirRecursive( $this->tmpDir );
		}
	}

	// ------------------------------------------------------------------
	// HTML → MediaWiki
	// ------------------------------------------------------------------

	public function testConvertHtmlToMediawiki(): void {
		$htmlFile  = $this->tmpDir . DIRECTORY_SEPARATOR . 'test.html';
		$mediaDir  = $this->tmpDir . DIRECTORY_SEPARATOR . 'media_html';
		mkdir( $mediaDir, 0755, true );

		DocumentFixtureFactory::createHtml( $htmlFile );

		$output = $this->runPandoc( [
			$this->pandocBin,
			'--from=html',
			'--to=mediawiki',
			'--extract-media=' . $mediaDir,
			$htmlFile,
		] );

		$this->assertStringContainsString( 'Test Heading', $output,
			'Heading should be present in wikitext output' );
		$this->assertStringContainsString( 'bold', $output,
			'Bold text should be preserved' );
		// Mediawiki table syntax
		$this->assertMatchesRegularExpression( '/\{\|.*wikitable|\{\|/si', $output,
			'Table syntax should be present' );
	}

	public function testConfluenceAttachmentNameSurvivesPandoc(): void {
		$job = new ConfluenceMigrationJob( Title::newMainPage(), [] );
		$sanitize = new \ReflectionMethod( $job, 'sanitizeConfluenceHtml' );
		$source = '<ac:image><ri:attachment ri:filename="Plan A &amp; B+100%.png" /></ac:image>';
		$file = $this->tmpDir . '/article.html';
		file_put_contents( $file, $sanitize->invoke( $job, $source ) );
		$output = $this->runPandoc( [
			$this->pandocBin, '--from=html', '--to=mediawiki', '--extract-media=' . $this->tmpDir, $file,
		] );

		// The HTML contains an entity, while the attachment API returns the actual name.
		$name = 'Plan A & B+100%.png';
		$client = $this->createMock( ConfluenceClient::class );
		$client->method( 'iterateAttachments' )->willReturnCallback( static function () use ( $name ) {
			yield [ 'title' => $name, 'downloadUrl' => 'https://example.test/1' ];
		} );
		$client->method( 'downloadFile' )->willReturn( 'fixture' );
		$wrapper = $this->createMock( PandocWrapper::class );
		$wrapper->method( 'processImages' )->willReturnCallback( function ( $dir ) use ( $name ) {
			$this->assertFileExists( $dir . '/' . $name );
			return [ $dir . '/' . $name => 'Existing.png' ];
		} );
		$errors = [];
		$migrate = new \ReflectionMethod( $job, 'migrateAttachments' );
		$files = $migrate->invokeArgs( $job, [
			[ 'id' => '1', 'title' => 'Guide' ], $client, $wrapper, 'Guide', &$errors,
		] );
		$this->assertSame( [], $errors );
		$text = PandocTextPostprocessor::postprocess( $output, $files );
		$this->assertStringContainsString( '[[File:Existing.png]]', $text );
		$this->assertStringNotContainsString( '[[File:Plan', $text );
	}

	public function testConfluencePageAndSectionLinksSurvivePandoc(): void {
		$links = new ConfluencePageLinks(
			'DOCS', [ 'Обзор сети' => 'Docs:Handbook/Обзор сети' ], 'https://example.test/wiki'
		);
		$source = '<p><ac:link><ri:page ri:content-title="Обзор сети"/></ac:link></p>'
			. '<p><ac:link ac:anchor="Шаг 1"><ri:page ri:content-title="Обзор сети"/>'
			. '<ac:link-body>См. <strong>примеры</strong></ac:link-body></ac:link></p>'
			. '<ac:structured-macro ac:name="anchor"><ac:parameter ac:name="">Local</ac:parameter></ac:structured-macro>'
			. '<p><ac:link ac:anchor="Local"><ac:plain-text-link-body><![CDATA[A & B]]></ac:plain-text-link-body></ac:link></p>'
			. '<p><ac:link><ri:page ri:space-key="OTHER" ri:content-title="Cloud setup"/></ac:link></p>';
		$file = $this->tmpDir . DIRECTORY_SEPARATOR . 'confluence.html';
		file_put_contents( $file, $links->rewrite( $source ) );
		$output = $this->runPandoc( [ $this->pandocBin, '--from=html', '--to=mediawiki', $file ] );

		$this->assertStringContainsString( '[[:Docs:Handbook/Обзор_сети|Обзор сети]]', $output );
		$this->assertStringContainsString( "[[:Docs:Handbook/Обзор_сети#Шаг_1|См. '''примеры''']]", $output );
		$this->assertStringContainsString( '<span id="Local"></span>', $output );
		$this->assertStringContainsString( '[[#Local|A &amp; B]]', $output );
		$this->assertStringContainsString( '[https://example.test/wiki/display/OTHER/Cloud+setup Cloud setup]', $output );
	}

	// ------------------------------------------------------------------
	// DOCX → MediaWiki
	// ------------------------------------------------------------------

	public function testConvertDocxToMediawiki(): void {
		$docxFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test.docx';
		$mediaDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'media_docx';
		mkdir( $mediaDir, 0755, true );

		DocumentFixtureFactory::createDocx( $docxFile );

		$output = $this->runPandoc( [
			$this->pandocBin,
			'--from=docx',
			'--to=mediawiki',
			'--extract-media=' . $mediaDir,
			$docxFile,
		] );

		$this->assertStringContainsString( 'Test Heading', $output,
			'Heading from DOCX should be in wikitext' );
		$this->assertStringContainsString( 'test paragraph', $output,
			'Paragraph text from DOCX should be in wikitext' );
	}

	// ------------------------------------------------------------------
	// ODT → MediaWiki
	// ------------------------------------------------------------------

	public function testConvertOdtToMediawiki(): void {
		$odtFile  = $this->tmpDir . DIRECTORY_SEPARATOR . 'test.odt';
		$mediaDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'media_odt';
		mkdir( $mediaDir, 0755, true );

		DocumentFixtureFactory::createOdt( $odtFile );

		$output = $this->runPandoc( [
			$this->pandocBin,
			'--from=odt',
			'--to=mediawiki',
			'--extract-media=' . $mediaDir,
			$odtFile,
		] );

		$this->assertStringContainsString( 'Test Heading', $output,
			'Heading from ODT should be in wikitext' );
		$this->assertStringContainsString( 'test paragraph', $output,
			'Paragraph text from ODT should be in wikitext' );
	}

	// ------------------------------------------------------------------
	// DOCX → MediaWiki: output contains expected wikitext constructs
	// ------------------------------------------------------------------

	public function testDocxTableIsConvertedToWikitable(): void {
		$docxFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'table.docx';
		$mediaDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'media_table';
		mkdir( $mediaDir, 0755, true );

		DocumentFixtureFactory::createDocx( $docxFile );

		$output = $this->runPandoc( [
			$this->pandocBin,
			'--from=docx',
			'--to=mediawiki',
			$docxFile,
		] );

		// WikiMedia table open/close syntax
		$this->assertMatchesRegularExpression( '/\{\|/', $output, 'Table opening brace expected' );
		$this->assertMatchesRegularExpression( '/\|\}/', $output, 'Table closing brace expected' );
		$this->assertStringContainsString( 'Column A', $output );
		$this->assertStringContainsString( 'Value 1',  $output );
	}

	// ------------------------------------------------------------------
	// PandocWrapper::invokeShell integration
	// ------------------------------------------------------------------

	public function testPandocExitsNonZeroOnInvalidInput(): void {
		$this->expectException( \RuntimeException::class );

		// Pass a non-existent file — Pandoc will exit non-zero.
		// We use the exec-based runPandoc helper (not PandocWrapper::invokeShell,
		// which relies on MediaWiki\Shell\Shell that is stubbed in the test bootstrap).
		$this->runPandoc( [
			$this->pandocBin,
			'--from=docx',
			'--to=mediawiki',
			'/nonexistent/path/file.docx',
		] );
	}

	public function testCombinedExportPreservesWikilinksAndLocalImages(): void {
		$pages = [ 'Install', 'Docs:Recovery guide' ];
		$source = SpecialPandocExport::buildCombinedWikitext( $pages, [
			"== Steps ==\n[[:Docs:Recovery guide|restore]] [[Docs:Recovery guide#Steps|runbook]]\n\n"
				. "[[File:Scheme.png|thumb|Topology]]\n\n[https://example.org/ external]",
			"= Existing H1 =\n== Steps ==\n[[Install|back]] [[#Steps|here]]",
		], true );
		$input = $this->tmpDir . '/book.mediawiki';
		$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
		file_put_contents( $input, $source );
		file_put_contents( $this->tmpDir . '/Scheme.png', base64_decode( $png ) );
		$args = [
			$this->pandocBin, '--from=mediawiki', '--standalone', '--metadata=title:Export',
			'--resource-path=' . $this->tmpDir, ...SpecialPandocExport::exportFilters( $pages ), $input,
		];
		$html = $this->runPandoc( [ ...$args, '--to=html5' ] );
		$html = SpecialPandocExport::embedHtmlImages( $html, $this->tmpDir );
		$this->assertStringContainsString( 'data:image/png;base64,' . $png, $html );
		$this->assertStringNotContainsString( 'puc-page', $html );
		$this->assertStringContainsString( 'href="https://example.org/"', $html );
		preg_match_all( '/<h[12] id="([^"]+)"/', $html, $headings );
		$this->assertCount( 5, $headings[1] );
		$targets = array_map( static fn ( $i ) => $headings[1][$i], [ 2, 4, 0, 4 ] );
		preg_match_all( '/href="#([^"]+)"/', $html, $links );
		$this->assertSame( $targets, $links[1] );

		$docx = $this->tmpDir . '/book.docx';
		$this->runPandoc( [ ...$args, '--to=docx', '--output=' . $docx ] );
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $docx ) );
		$xml = new \DOMDocument();
		$this->assertTrue( $xml->loadXML( $zip->getFromName( 'word/document.xml' ) ) );
		$zip->close();
		$xpath = new \DOMXPath( $xml );
		$anchors = [];
		foreach ( $xpath->query( '//w:hyperlink/@w:anchor' ) as $anchor ) {
			$anchors[] = $anchor->value;
			$this->assertSame( 1, $xpath->query( "//w:bookmarkStart[@w:name='{$anchor->value}']" )->length );
		}
		$this->assertSame( $targets, $anchors );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Find the Pandoc binary path: first checks PANDOC_PATH env var, then PATH.
	 */
	private function findPandoc(): string {
		$envPath = getenv( 'PANDOC_PATH' );
		if ( $envPath !== false && $envPath !== '' && is_executable( $envPath ) ) {
			return $envPath;
		}

		// Try `which` / `where` on the current OS
		foreach ( [ 'pandoc', 'pandoc.exe' ] as $bin ) {
			$found = trim( (string) shell_exec( 'which ' . escapeshellarg( $bin ) . ' 2>/dev/null' ) );
			if ( $found !== '' && is_executable( $found ) ) {
				return $found;
			}
		}

		return '';
	}

	/**
	 * Execute a command and return stdout. Throws on non-zero exit.
	 *
	 * @param string[] $cmd
	 */
	private function runPandoc( array $cmd ): string {
		$escaped  = implode( ' ', array_map( 'escapeshellarg', $cmd ) );
		$output   = [];
		$exitCode = 0;
		exec( $escaped . ' 2>&1', $output, $exitCode );

		if ( $exitCode !== 0 ) {
			throw new \RuntimeException(
				'Pandoc conversion failed: ' . implode( "\n", $output )
			);
		}

		return implode( "\n", $output );
	}

	private function rmdirRecursive( string $dir ): void {
		if ( !is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $item ) {
			if ( $item === '.' || $item === '..' ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			is_dir( $path ) ? $this->rmdirRecursive( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}
}
