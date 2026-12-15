<?php
/**
 * Destructive integration tests: use an isolated, installed MediaWiki wiki.
 *
 * MW_INSTALL_PATH=/path/to/wiki php tests/pipeline-regressions.php \
 *     --artifacts=/tmp/pandoc-pipeline-artifacts
 *
 * Requires Admin, enabled uploads, GD, Pandoc, Poppler, Tesseract (eng), and
 * LibreOffice. This runs production conversion, upload, postprocessing and
 * page persistence. It creates pages and files in the disposable wiki.
 */
require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Config\HashConfig;
use MediaWiki\Config\MultiConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PandocUltimateConverter\PandocConverterService;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Extension\PandocUltimateConverter\Tests\Fixtures\DocumentFixtureFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

require_once __DIR__ . '/fixtures/DocumentFixtureFactory.php';

class PandocPipelineRegressions extends Maintenance {
	private $services;
	private $user;
	private $config;
	private string $run;
	private string $privateDir;
	private string $workDir;
	private string $artifacts;
	private array $checks = [];
	private array $workerExitCodes = [];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Test the complete Pandoc import pipeline and concurrent file uploads.' );
		$this->addOption( 'artifacts', 'Directory for evidence and worker logs', false, true );
		$this->addOption( 'worker', 'Internal worker JSON; do not invoke manually', false, true );
	}

	public function execute() {
		$this->services = MediaWikiServices::getInstance();
		$this->user = $this->services->getUserFactory()->newFromName( 'Admin' );
		if ( !$this->user || !$this->user->getId() ) {
			throw new RuntimeException( 'Install a disposable wiki with the Admin user first.' );
		}
		RequestContext::getMain()->setUser( $this->user );
		$this->config = $this->services->getConfigFactory()->makeConfig( 'PandocUltimateConverter' );
		if ( $this->hasOption( 'worker' ) ) {
			$this->worker();
			return;
		}
		$this->run = bin2hex( random_bytes( 6 ) );
		$this->artifacts = $this->getOption( 'artifacts', sys_get_temp_dir() . '/pandoc-pipeline-artifacts' );
		$this->privateDir = sys_get_temp_dir() . '/puc-pipeline-' . $this->run;
		$this->workDir = $this->privateDir . '/conversion';
		foreach ( [ $this->artifacts, $this->privateDir, $this->workDir ] as $dir ) {
			if ( !is_dir( $dir ) && !mkdir( $dir, 0700, true ) ) {
				throw new RuntimeException( 'Cannot create test directory: ' . $dir );
			}
		}
		// Tests explicitly select a private workspace; legacy globals must not
		// redirect an otherwise isolated test into the wiki's configured folder.
		unset( $GLOBALS['wgPandocExecutablePath'], $GLOBALS['wgPandocTmpFolderPath'] );
		$this->config = new MultiConfig( [ new HashConfig( [
			'PandocUltimateConverter_TempFolderPath' => $this->workDir,
			'PandocUltimateConverter_UseColorProcessors' => false,
			'PandocUltimateConverter_OcrLanguage' => 'eng',
		] ), $this->config ] );
		$this->writeSummary( 'running' );
		try {
			$this->checkTextPdf();
			$this->checkScannedPdf();
			$this->checkDoc();
			$this->checkFailures();
			$this->checkSaveFailure();
			$this->checkSymlinks();
			$this->checkRace( false );
			$this->checkRace( true );
			$this->checkLockRelease();
			$this->writeSummary( 'success' );
			$this->output( 'PASS: ' . count( $this->checks ) . " real MediaWiki pipeline checks\n" );
		} catch ( Throwable $e ) {
			$this->writeSummary( 'failure', get_class( $e ) . ': ' . $e->getMessage() );
			throw $e;
		} finally {
			$this->wrapper()->deleteDirectory( $this->privateDir );
		}
	}

	private function writeSummary( string $result, ?string $error = null ): void {
		file_put_contents( $this->artifacts . '/pipeline-summary.json', json_encode( [
			'run' => $this->run, 'mediawiki' => MW_VERSION, 'php' => PHP_VERSION,
			'checks' => $this->checks, 'result' => $result, 'error' => $error,
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	private function check( bool $ok, string $message ): void {
		if ( !$ok ) {
			throw new RuntimeException( 'FAIL: ' . $message );
		}
		$this->checks[] = $message;
		$this->output( 'PASS: ' . $message . "\n" );
	}

	private function wrapper( $config = null ): PandocWrapper {
		return new PandocWrapper( $config ?? $this->config, $this->services, $this->user );
	}

	private function flush(): void {
		DeferredUpdates::doUpdates();
		$this->services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$this->services->getDBLoadBalancerFactory()->flushReplicaSnapshots( __METHOD__ );
		clearstatcache();
	}

	private function entries( string $dir ): array {
		return array_values( array_diff( scandir( $dir ), [ '.', '..' ] ) );
	}

	private function files( string $dir ): array {
		$result = [];
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator(
			$dir, FilesystemIterator::SKIP_DOTS
		) ) as $file ) {
			if ( $file->isFile() ) {
				$result[] = $file->getPathname();
			}
		}
		return $result;
	}

	private function images(): array {
		$this->flush();
		$db = $this->services->getDBLoadBalancer()->getConnection( DB_PRIMARY );
		return iterator_to_array( $db->newSelectQueryBuilder()->select( [ 'img_name', 'img_sha1' ] )
			->from( 'image' )->orderBy( 'img_name' )->caller( __METHOD__ )->fetchResultSet() );
	}

	private function archivedImageCount(): int {
		$this->flush();
		return (int)$this->services->getDBLoadBalancer()->getConnection( DB_PRIMARY )
			->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'oldimage' )
			->caller( __METHOD__ )->fetchField();
	}

	private function pageText( string $name ): string {
		$this->flush();
		$content = $this->services->getWikiPageFactory()->newFromTitle( Title::newFromText( $name ) )->getContent();
		$this->check( $content !== null, 'Page was persisted: ' . $name );
		$text = $content->getText();
		file_put_contents( $this->artifacts . '/' . preg_replace( '/[^a-z0-9-]/i', '-', $name ) . '.mediawiki', $text );
		return $text;
	}

	private function stash( string $source ): array {
		$stash = $this->services->getRepoGroup()->getLocalRepo()->getUploadStash( $this->user );
		$copy = $this->privateDir . '/source-' . bin2hex( random_bytes( 4 ) ) . '.' . pathinfo( $source, PATHINFO_EXTENSION );
		copy( $source, $copy );
		try {
			$file = $stash->stashFile( $copy, 'file' );
			$key = $file->getFileKey();
			return [ $stash, $key, $stash->getMetadata( $key )['us_path'] ];
		} finally {
			if ( is_file( $copy ) ) {
				unlink( $copy );
			}
		}
	}

	private function publish( string $source, string $kind ): string {
		[ $stash, $key, $virtualPath ] = $this->stash( $source );
		$title = 'Pipeline ' . $kind . ' ' . $this->run;
		$beforeSources = glob( sys_get_temp_dir() . '/pandoc-source-*' );
		$service = new PandocConverterService( $this->config, $this->services, $this->user );
		$result = $service->convertStashedFileToPage( $key, $title, false, basename( $source ) );
		$this->check( $result['result'] === 'success' && empty( $result['cleanupwarning'] ), $kind . ': complete service saves successfully' );
		$this->check( !$this->services->getRepoGroup()->getLocalRepo()->fileExists( $virtualPath ), $kind . ': private source removed after save' );
		$this->check( $this->entries( $this->workDir ) === [], $kind . ': work and media directories removed after save' );
		$this->check( array_diff( glob( sys_get_temp_dir() . '/pandoc-source-*' ), $beforeSources ) === [], $kind . ': temporary source copy removed' );
		return $this->pageText( $title );
	}

	private function inspect( string $source, string $kind ): array {
		$output = $this->wrapper()->convertInternal( $source, 'Pipeline-' . $kind . '-' . $this->run, null, false );
		$this->check( $this->entries( $this->workDir ) === [ basename( $output['mediaFolder'] ) ], $kind . ': only the media directory survives conversion' );
		return $output;
	}

	private function checkTile( string $path ): void {
		$this->check( array_slice( getimagesize( $path ), 0, 2 ) === [ 3, 2 ], 'Text PDF retains the embedded 3 by 2 image dimensions' );
		$image = imagecreatefrompng( $path );
		$actual = [];
		for ( $y = 0; $y < 2; $y++ ) {
			for ( $x = 0; $x < 3; $x++ ) {
				$color = imagecolorsforindex( $image, imagecolorat( $image, $x, $y ) );
				$actual[] = [ $color['red'], $color['green'], $color['blue'] ];
			}
		}
		imagedestroy( $image );
		$this->check( $actual === [ [ 255, 0, 0 ], [ 0, 255, 0 ], [ 0, 0, 255 ], [ 255, 0, 0 ], [ 0, 255, 0 ], [ 0, 0, 255 ] ], 'Text PDF retains every original RGB pixel' );
	}

	private function checkTextPdf(): void {
		$source = $this->artifacts . '/pipeline-text.pdf';
		DocumentFixtureFactory::createTextPdf( $source );
		$output = $this->inspect( $source, 'text PDF' );
		$files = $this->files( $output['mediaFolder'] );
		$this->check( count( $files ) === 1 && pathinfo( $files[0], PATHINFO_EXTENSION ) === 'png', 'Text PDF exposes only its original image, with no HTML or page rasters' );
		$this->checkTile( $files[0] );
		$sha = FSFile::getSha1Base36FromPath( $files[0] );
		copy( $files[0], $this->artifacts . '/pipeline-pdf-original.png' );
		$this->wrapper()->deleteDirectory( $output['mediaFolder'] );
		$before = $this->images();
		$text = $this->publish( $source, 'text PDF' );
		$this->check( preg_match( '/Test Document Heading.*----.*Second page with illustration/s', $text ) === 1 && !preg_match( '/----\s*$/', $text ), 'Text PDF persists both pages in order with no trailing separator' );
		preg_match_all( '/\[\[File:([^|\]]+)/', $text, $matches );
		$this->check( count( $matches[1] ) === 1, 'Text PDF page contains exactly one final file reference' );
		$file = $this->services->getRepoGroup()->getLocalRepo()->newFile( Title::makeTitleSafe( NS_FILE, $matches[1][0] ) );
		$this->check( $file->exists() && $file->getSha1() === $sha && FSFile::getSha1Base36FromPath( $file->getLocalRefPath() ) === $sha, 'Published image reference, database SHA-1 and stored bytes all agree' );
		$this->checkTile( $file->getLocalRefPath() );
		$oldNames = array_column( $before, 'img_name' );
		$new = array_values( array_filter( $this->images(), static function ( $row ) use ( $oldNames ) {
			return !in_array( $row->img_name, $oldNames, true );
		} ) );
		$this->check( count( $new ) <= 1 && ( !$new || $new[0]->img_sha1 === $sha ), 'Text PDF never uploads conversion intermediates' );
	}

	private function checkOcrText( string $text ): void {
		$this->check( preg_match( '/FIRST PAGE ALPHA\s+----\s+SECOND PAGE OMEGA/s', $text ) === 1, 'Real OCR preserves both page sentinels in their original order' );
		$this->check( substr_count( $text, '----' ) === 1 && !preg_match( '/----\s*$/', $text ) && strpos( $text, '[[File:' ) === false, 'Scanned PDF adds one page separator and no raster attachments' );
	}

	private function checkScannedPdf(): void {
		$source = $this->artifacts . '/pipeline-scanned.pdf';
		DocumentFixtureFactory::createScannedPdf( $source );
		$output = $this->inspect( $source, 'scanned PDF' );
		$this->check( $this->files( $output['mediaFolder'] ) === [], 'Scanned PDF raster pages stay out of the media directory' );
		$this->checkOcrText( $output['text'] );
		$this->wrapper()->deleteDirectory( $output['mediaFolder'] );
		$before = $this->images();
		$this->checkOcrText( $this->publish( $source, 'scanned PDF' ) );
		$this->check( $this->images() == $before, 'Scanned PDF publishes text without uploading OCR raster files' );
	}

	private function checkDoc(): void {
		$sourceDocx = $this->artifacts . '/pipeline-source.docx';
		DocumentFixtureFactory::createDocx( $sourceDocx );
		$profile = $this->privateDir . '/fixture-office-profile';
		$source = $this->artifacts . '/pipeline-source.doc';
		if ( is_file( $source ) ) {
			unlink( $source );
		}
		PandocWrapper::invokeShell( [
			$this->config->get( 'PandocUltimateConverter_LibreOfficeExecutablePath' ) ?? 'libreoffice',
			'-env:UserInstallation=file://' . $profile, '--headless', '--convert-to', 'doc:MS Word 97',
			'--outdir', $this->artifacts, $sourceDocx,
		], true );
		$this->check( is_file( $source ), 'Real LibreOffice produces a legacy DOC fixture' );
		$output = $this->inspect( $source, 'DOC' );
		$this->check( $this->files( $output['mediaFolder'] ) === [], 'DOC intermediary DOCX and LibreOffice profile stay out of media' );
		$this->wrapper()->deleteDirectory( $output['mediaFolder'] );
		$before = $this->images();
		$text = $this->publish( $source, 'DOC' );
		$this->check( strpos( $text, 'Test Heading' ) !== false && strpos( $text, 'test paragraph' ) !== false, 'DOC heading and body survive the complete production pipeline' );
		$this->check( $this->images() == $before, 'DOC conversion never uploads its DOCX or LibreOffice profile' );
	}

	private function checkFailures(): void {
		$tool = $this->privateDir . '/failing-tool';
		file_put_contents( $tool, "#!/bin/sh\nprintf 'pipeline intentional converter failure\\n' >&2\nexit 7\n" );
		chmod( $tool, 0700 );
		foreach ( [
			[ 'pipeline-text.pdf', 'PandocExecutablePath', 'text PDF' ],
			[ 'pipeline-scanned.pdf', 'TesseractExecutablePath', 'scanned PDF' ],
			[ 'pipeline-source.doc', 'LibreOfficeExecutablePath', 'DOC' ],
		] as [ $sourceName, $configKey, $kind ] ) {
			$config = new MultiConfig( [ new HashConfig( [ 'PandocUltimateConverter_' . $configKey => $tool ] ), $this->config ] );
			[ $stash, $key, $virtualPath ] = $this->stash( $this->artifacts . '/' . $sourceName );
			$title = 'Pipeline failure ' . $kind . ' ' . $this->run;
			$before = $this->images();
			$beforeSources = glob( sys_get_temp_dir() . '/pandoc-source-*' );
			$error = '';
			try {
				$service = new PandocConverterService( $config, $this->services, $this->user );
				$service->convertStashedFileToPage( $key, $title, false, $sourceName );
			} catch ( RuntimeException $e ) {
				$error = $e->getMessage();
			}
			$this->check( strpos( $error, 'pipeline intentional converter failure' ) !== false && strpos( $error, '(exit 7)' ) !== false, $kind . ': failed conversion preserves exit status and stderr' );
			$this->check( $this->entries( $this->workDir ) === [] && array_diff( glob( sys_get_temp_dir() . '/pandoc-source-*' ), $beforeSources ) === [], $kind . ': failure removes work, media and source-copy files' );
			$this->check( $this->services->getRepoGroup()->getLocalRepo()->fileExists( $virtualPath ) && $stash->getFile( $key )->exists(), $kind . ': failed conversion retains the private source for retry' );
			$this->check( !Title::newFromText( $title )->exists() && $this->images() == $before, $kind . ': failure creates no page or uploaded intermediates' );
			$stash->removeFile( $key );
			$this->services->getRepoGroup()->getLocalRepo()->freeTemp( $virtualPath );
		}
	}

	private function checkSymlinks(): void {
		$outside = $this->privateDir . '/outside';
		$media = $this->privateDir . '/symlink-media';
		mkdir( $outside );
		mkdir( $media );
		copy( $this->artifacts . '/pipeline-pdf-original.png', $outside . '/outside.png' );
		$sha = sha1_file( $outside . '/outside.png' );
		$this->check( symlink( $outside . '/outside.png', $media . '/file.png' ) && symlink( $outside, $media . '/directory' ), 'Created file and directory symlink fixtures' );
		$this->check( $this->wrapper()->processImages( $media, 'Symlink-' . $this->run ) === [], 'Media traversal excludes symlink files and directories' );
		$this->wrapper()->deleteDirectory( $media );
		$link = $this->privateDir . '/top-level-link';
		symlink( $outside, $link );
		$this->wrapper()->deleteDirectory( $link );
		$this->check( !file_exists( $media ) && !is_link( $link ) && sha1_file( $outside . '/outside.png' ) === $sha, 'Recursive and top-level cleanup preserve symlink targets' );
	}

	private function checkSaveFailure(): void {
		$title = 'Pipeline text PDF ' . $this->run;
		$beforeText = $this->pageText( $title );
		[ $stash, $key, $virtualPath ] = $this->stash( $this->artifacts . '/pipeline-text.pdf' );
		$rejected = false;
		try {
			$service = new PandocConverterService( $this->config, $this->services, $this->user );
			$service->convertStashedFileToPage( $key, $title, false, 'pipeline-text.pdf' );
		} catch ( \ApiUsageException | \MediaWiki\Api\ApiUsageException $e ) {
			$rejected = $e->getStatusValue()->hasMessage( 'apierror-articleexists' );
		}
		$this->check( $rejected, 'The real edit API rejects a create-only import onto an existing page' );
		$this->check( $this->entries( $this->workDir ) === [], 'Page-save failure also removes conversion work and extracted media' );
		$this->check( $this->pageText( $title ) === $beforeText, 'Rejected import preserves the existing page content' );
		$this->check( $this->services->getRepoGroup()->getLocalRepo()->fileExists( $virtualPath ) && $stash->getFile( $key )->exists(), 'Page-save failure preserves the private source for retry' );
		$stash->removeFile( $key );
		$this->services->getRepoGroup()->getLocalRepo()->freeTemp( $virtualPath );
	}

	private function randomImage( string $path ): void {
		$image = imagecreatetruecolor( 12, 12 );
		for ( $y = 0; $y < 12; $y++ ) {
			for ( $x = 0; $x < 12; $x++ ) {
				imagesetpixel( $image, $x, $y, random_int( 0, 0xffffff ) );
			}
		}
		imagepng( $image, $path );
		imagedestroy( $image );
	}

	private function startWorker( string $name, array $settings, bool $readOnly = false ): array {
		$configFile = $this->privateDir . '/' . $name . '.json';
		$settings += [
			'ready' => $this->privateDir . '/' . $name . '.ready',
			'release' => $this->privateDir . '/' . $name . '.release',
			'result' => $this->artifacts . '/' . $name . '.json',
		];
		// Reusing the artifact directory must never read a prior run's result.
		if ( is_file( $settings['result'] ) ) {
			unlink( $settings['result'] );
		}
		file_put_contents( $configFile, json_encode( $settings ) );
		$repoConfig = $this->services->getMainConfig()->get( 'LocalFileRepo' );
		$repoConfig['class'] = 'PandocPipelineBarrierRepo';
		$wikiConfig = $this->getOption( 'conf', getenv( 'MW_INSTALL_PATH' ) . '/LocalSettings.php' );
		$childConfig = $this->privateDir . '/' . $name . '-LocalSettings.php';
		file_put_contents( $childConfig, "<?php\nrequire " . var_export( $wikiConfig, true )
			. ";\nrequire " . var_export( __DIR__ . '/fixtures/pipeline-race-repo.php', true )
			. ";\n\$wgLocalFileRepo = " . var_export( $repoConfig, true ) . ";\n"
			. ( $readOnly ? "\$wgReadOnly = 'Pipeline intentionally read-only worker';\n" : '' ) );
		$command = [ PHP_BINARY ];
		if ( php_ini_loaded_file() ) {
			$command = array_merge( $command, [ '-c', php_ini_loaded_file() ] );
		}
		$command = array_merge( $command, [ __FILE__, '--conf=' . $childConfig, '--worker=' . $configFile ] );
		$env = getenv();
		$env['PUC_PIPELINE_WORKER'] = $configFile;
		$process = proc_open( $command, [
			0 => [ 'file', '/dev/null', 'r' ],
			1 => [ 'file', $this->artifacts . '/' . $name . '.stdout.log', 'w' ],
			2 => [ 'file', $this->artifacts . '/' . $name . '.stderr.log', 'w' ],
		], $pipes, null, $env );
		if ( !is_resource( $process ) ) {
			throw new RuntimeException( 'Cannot start MediaWiki upload worker' );
		}
		return [ 'process' => $process, 'settings' => $settings, 'name' => $name ];
	}

	private function waitForFiles( array $paths, array $workers ): void {
		$deadline = microtime( true ) + 35;
		do {
			clearstatcache();
			if ( count( array_filter( $paths, 'is_file' ) ) === count( $paths ) ) {
				return;
			}
			foreach ( $workers as $worker ) {
				if ( !$this->workerStatus( $worker )['running'] ) {
					clearstatcache();
					if ( count( array_filter( $paths, 'is_file' ) ) === count( $paths ) ) {
						return;
					}
					throw new RuntimeException( 'Worker exited before its barrier: ' . $worker['name'] . '; see artifact logs' );
				}
			}
			usleep( 10000 );
		} while ( microtime( true ) < $deadline );
		throw new RuntimeException( 'Timed out waiting for upload workers; see artifact logs' );
	}

	private function workerStatus( array $worker ): array {
		$status = proc_get_status( $worker['process'] );
		if ( !$status['running'] && $status['exitcode'] >= 0 ) {
			$this->workerExitCodes[$worker['name']] = $status['exitcode'];
		}
		return $status;
	}

	private function finishWorker( array $worker ): array {
		$this->waitForFiles( [ $worker['settings']['result'] ], [ $worker ] );
		$result = json_decode( file_get_contents( $worker['settings']['result'] ), true );
		$deadline = microtime( true ) + 10;
		while ( $this->workerStatus( $worker )['running'] && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		if ( $this->workerStatus( $worker )['running'] ) {
			proc_terminate( $worker['process'] );
			throw new RuntimeException( 'Worker did not exit after writing its result: ' . $worker['name'] );
		}
		proc_close( $worker['process'] );
		$this->check( ( $this->workerExitCodes[$worker['name']] ?? -1 ) === 0, 'Worker exits successfully: ' . $worker['name'] );
		return $result;
	}

	private function checkRace( bool $identical ): void {
		$kind = $identical ? 'identical' : 'different';
		$base = 'Race-' . $kind . '-' . $this->run;
		$dirs = [ $this->privateDir . '/' . $kind . '-one', $this->privateDir . '/' . $kind . '-two' ];
		foreach ( $dirs as $dir ) {
			mkdir( $dir );
		}
		$this->randomImage( $dirs[0] . '/shared.png' );
		if ( $identical ) {
			copy( $dirs[0] . '/shared.png', $dirs[1] . '/shared.png' );
		} else {
			$this->randomImage( $dirs[1] . '/shared.png' );
		}
		$before = count( $this->images() );
		$beforeArchived = $this->archivedImageCount();
		$workers = [];
		try {
			foreach ( $dirs as $index => $dir ) {
				$workers[] = $this->startWorker( 'race-' . $kind . '-' . $index, [
					'mode' => 'race', 'directory' => $dir, 'base' => $base,
					'sha1' => FSFile::getSha1Base36FromPath( $dir . '/shared.png' ),
				] );
			}
			$this->waitForFiles( array_column( array_column( $workers, 'settings' ), 'ready' ), $workers );
			foreach ( $workers as $worker ) {
				$this->check( json_decode( file_get_contents( $worker['settings']['ready'] ), true )['matches'] === 0, $kind . ': worker sees no SHA duplicate before either upload starts' );
			}
			foreach ( $workers as $worker ) {
				touch( $worker['settings']['release'] );
			}
			$names = [];
			foreach ( $workers as $index => $worker ) {
				$result = $this->finishWorker( $worker );
				$this->check( empty( $result['error'] ) && count( $result['names'] ?? [] ) === 1, $kind . ': concurrent worker uploads successfully' );
				$names[] = $result['names'][0];
				$this->flush();
				$file = $this->services->getRepoGroup()->getLocalRepo()->newFile( Title::makeTitleSafe( NS_FILE, $names[$index] ) );
				$sha = $worker['settings']['sha1'];
				$this->check( $file->exists() && $file->getSha1() === $sha && FSFile::getSha1Base36FromPath( $file->getLocalRefPath() ) === $sha, $kind . ': concurrent result points to its own bytes, with matching stored SHA-1' );
			}
			$this->check( count( array_unique( $names ) ) === ( $identical ? 1 : 2 ), $kind . ': same basename resolves without overwrite or duplicate naming' );
			$this->check( count( $this->images() ) - $before === ( $identical ? 1 : 2 ), $kind . ': repository contains exactly the expected new image rows' );
			$this->check( $this->archivedImageCount() === $beforeArchived, $kind . ': race does not overwrite or archive an existing image revision' );
		} finally {
			foreach ( $workers as $worker ) {
				if ( is_resource( $worker['process'] ) ) {
					proc_terminate( $worker['process'] );
					proc_close( $worker['process'] );
				}
			}
		}
	}

	private function checkLockRelease(): void {
		$dir = $this->privateDir . '/lock-release';
		mkdir( $dir );
		$this->randomImage( $dir . '/shared.png' );
		$this->flush();
		$worker = $this->startWorker( 'upload-error', [
			'mode' => 'failure', 'directory' => $dir, 'base' => 'Lock-' . $this->run,
		], true );
		try {
			$this->waitForFiles( [ $worker['settings']['ready'] ], [ $worker ] );
			$error = json_decode( file_get_contents( $worker['settings']['ready'] ), true );
			$this->check( strpos( $error['error'] ?? '', 'Failed to upload ' ) !== false && strpos( $error['error'], 'Pipeline intentionally read-only worker' ) !== false, 'Read-only repository triggers a real upload failure after lock acquisition' );
			$this->check( $this->workerStatus( $worker )['running'], 'Failing uploader remains alive during the lock-release probe' );
			$mapping = $this->wrapper()->processImages( $dir, 'Lock-' . $this->run );
			$this->check( count( $mapping ) === 1, 'Another process can upload to the same filename after the first upload throws' );
			$this->flush();
			$file = $this->services->getRepoGroup()->getLocalRepo()->newFile( Title::makeTitleSafe( NS_FILE, array_values( $mapping )[0] ) );
			$this->check( $file->getSha1() === FSFile::getSha1Base36FromPath( $dir . '/shared.png' ), 'Upload after the error retains the expected bytes' );
			touch( $worker['settings']['release'] );
			$this->finishWorker( $worker );
		} finally {
			if ( is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'] );
				proc_close( $worker['process'] );
			}
		}
	}

	private function worker(): void {
		$config = json_decode( file_get_contents( $this->getOption( 'worker' ) ), true );
		$result = [];
		try {
			$mapping = $this->wrapper()->processImages( $config['directory'], $config['base'] );
			$this->flush();
			$result['names'] = array_values( $mapping );
		} catch ( Throwable $e ) {
			$result['error'] = get_class( $e ) . ': ' . $e->getMessage();
		}
		if ( $config['mode'] === 'failure' ) {
			file_put_contents( $config['ready'] . '.tmp', json_encode( $result ) );
			rename( $config['ready'] . '.tmp', $config['ready'] );
			$deadline = microtime( true ) + 35;
			while ( !is_file( $config['release'] ) && microtime( true ) < $deadline ) {
				usleep( 10000 );
				clearstatcache( true, $config['release'] );
			}
		}
		file_put_contents( $config['result'] . '.tmp', json_encode( $result, JSON_PRETTY_PRINT ) . "\n" );
		rename( $config['result'] . '.tmp', $config['result'] );
	}
}

$maintClass = PandocPipelineRegressions::class;
require_once RUN_MAINTENANCE_IF_MAIN;
