<?php
/** Export real stored pages; verify document contents and native link destinations. */
declare( strict_types=1 );
require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Extension\PandocUltimateConverter\SpecialPages\SpecialPandocExport;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Title\Title;

class PandocExportRegressions extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption( 'artifacts', 'Generated documents and verification evidence', false, true );
		$this->addOption( 'expected-capital-links', 'Assert the requested matrix setting: true or false', false, true );
	}

	private function edit( $user, string $title, string $text ): void {
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user );
		$context->setRequest( new DerivativeRequest( $context->getRequest(), [
			'action' => 'edit', 'title' => $title, 'text' => $text, 'createonly' => true,
			'token' => $user->getEditToken(),
		], true ) );
		$api = new ApiMain( $context, true );
		$api->execute();
		DeferredUpdates::doUpdates();
		$result = $api->getResult()->getResultData();
		if ( ( $result['edit']['result'] ?? '' ) !== 'Success' ) {
			throw new RuntimeException( 'Cannot create export fixture: ' . json_encode( $result ) );
		}
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$capitalLinks = (bool)$services->getMainConfig()->get( 'CapitalLinks' );
		$expectedCapitalLinks = null;
		if ( $this->hasOption( 'expected-capital-links' ) ) {
			$option = $this->getOption( 'expected-capital-links' );
			if ( !in_array( $option, [ 'true', 'false' ], true ) ) {
				throw new RuntimeException( '--expected-capital-links must be true or false.' );
			}
			$expectedCapitalLinks = $option === 'true';
			if ( $capitalLinks !== $expectedCapitalLinks ) {
				throw new RuntimeException( 'Effective CapitalLinks differs from the requested CI matrix setting.' );
			}
		}
		$this->output( 'CONFIG: CapitalLinks=' . ( $capitalLinks ? 'true' : 'false' ) . "\n" );
		$user = $services->getUserFactory()->newFromName( 'Admin' );
		if ( !$user || !$user->isRegistered() ) {
			throw new RuntimeException( 'Run only on a disposable wiki with an Admin account.' );
		}
		RequestContext::getMain()->setUser( $user );
		$run = bin2hex( random_bytes( 6 ) );
		$dir = $this->getOption( 'artifacts', sys_get_temp_dir() . '/puc-export' ) . '/' . $run;
		if ( !mkdir( $dir . '/source', 0700, true ) ) {
			throw new RuntimeException( 'Cannot create export artifacts directory.' );
		}
		// A non-uniform RGB image detects missing/replaced images after PDF recompression.
		$image = imagecreatetruecolor( 3, 2 );
		$pixels = [ 0x112233, 0x335577, 0x99aabb, 0xaaff22, 0x11cc77, 0xffaa11 ];
		foreach ( $pixels as $i => $rgb ) {
			imagesetpixel( $image, $i % 3, intdiv( $i, 3 ), $rgb );
		}
		$source = $dir . '/source/diagram.png';
		imagepng( $image, $source );
		imagedestroy( $image );
		$wrapper = new PandocWrapper( $services->getConfigFactory()->makeConfig( 'PandocUltimateConverter' ),
			$services, $user );
		$mapping = $wrapper->processImages( $dir . '/source', 'Export' . $run );
		$imageName = $mapping[realpath( $source )] ?? null;
		if ( !$imageName ) {
			throw new RuntimeException( 'The fixture image was not uploaded to the real FileRepo.' );
		}
		$first = 'Audit' . $run . '/Steps';
		$second = 'Audit' . $run . ':Steps';
		$alias = lcfirst( $second );
		$aliasIsSame = Title::newFromText( $alias )->equals( Title::newFromText( $second ) );
		if ( $expectedCapitalLinks !== null && $aliasIsSame !== $expectedCapitalLinks ) {
			throw new RuntimeException( 'Actual title normalization differs from the requested CI matrix setting.' );
		}
		$this->edit( $user, $first, "Alpha source chapter.\n\n[[$second|'''continue''']] [[$alias|''next'']] "
			. "[[$second#Steps|section]] [[$alias#Steps]]\n\n<nowiki>[[$alias#Steps]]</nowiki>\n\n"
			. "{| class=\"wikitable\"\n! Key !! Value\n|-\n| Amber || Cedar\n|}\n\n"
			. "[[file:$imageName|thumb|Diagram]]" );
		$this->edit( $user, $second, "== Steps ==\nBeta destination chapter.\n\n[[$first|back]]" );
		$manifest = [
			'mediawiki' => MW_VERSION, 'php' => PHP_VERSION,
			'first' => $first, 'second' => $second, 'alias' => $alias,
			'capital_links' => $capitalLinks, 'alias_is_same' => $aliasIsSame,
			'image_sha256' => hash_file( 'sha256', $source ),
			'image_rgb' => implode( '', array_map( static fn ( $rgb ) => sprintf( '%06x', $rgb ), $pixels ) ),
			'formats' => [ 'html', 'docx', 'odt', 'epub', 'rtf', 'pdf' ],
		];
		file_put_contents( $dir . '/manifest.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n" );
		$export = new SpecialPandocExport();
		$method = new ReflectionMethod( $export, 'doExport' );
		foreach ( $manifest['formats'] as $format ) {
			$file = $method->invoke( $export, [ $first, $second ], $format );
			try {
				if ( !copy( $file, $dir . '/output.' . $format ) ) {
					throw new RuntimeException( 'Cannot retain generated ' . $format . ' artifact.' );
				}
				$this->output( "EXPORTED: $format\n" );
			} finally {
				PandocWrapper::deleteDirectory( dirname( $file ) );
			}
		}
		$process = proc_open( [ getenv( 'PUC_PDF_PYTHON' ) ?: 'python3',
			__DIR__ . '/fixtures/check-export.py', $dir,
		], [ 0 => [ 'pipe', 'r' ], 1 => STDOUT, 2 => STDERR ], $pipes );
		if ( !is_resource( $process ) ) {
			throw new RuntimeException( 'Cannot start native document verification.' );
		}
		fclose( $pipes[0] );
		if ( proc_close( $process ) !== 0 ) {
			throw new RuntimeException( 'Export content or destination verification failed; see ' . $dir );
		}
		$this->output( 'ALL EXPORT REGRESSIONS PASSED on ' . MW_VERSION . "\n" );
	}
}
$maintClass = PandocExportRegressions::class;
require_once RUN_MAINTENANCE_IF_MAIN;
