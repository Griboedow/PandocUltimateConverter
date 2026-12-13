<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\SpecialPages;

use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Special page for exporting wiki pages to external document formats (DOCX, ODT, EPUB, …)
 * via Pandoc.
 *
 * Access via: Special:PandocExport
 *
 * When called with GET parameters `format` and `pages[]` it streams the converted file
 * directly to the browser as a download attachment.  Without those parameters it renders
 * the interactive Codex UI.
 */
class SpecialPandocExport extends PandocSpecialPage {

	/**
	 * Supported export formats.
	 *
	 * Keys are the format identifiers used in the URL / UI.
	 * `pandoc_format` is the argument passed to `--to=` in pandoc.
	 * `ext`          is the file extension for the download.
	 * `mime`         is the Content-Type sent with the download.
	 *
	 * @var array<string, array{label: string, pandoc_format: string, ext: string, mime: string}>
	 */
	public const SUPPORTED_FORMATS = [
		'docx' => [
			'label'         => 'Microsoft Word (.docx)',
			'pandoc_format' => 'docx',
			'ext'           => 'docx',
			'mime'          => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		],
		'odt' => [
			'label'         => 'OpenDocument Text (.odt)',
			'pandoc_format' => 'odt',
			'ext'           => 'odt',
			'mime'          => 'application/vnd.oasis.opendocument.text',
		],
		'epub' => [
			'label'         => 'EPUB (.epub)',
			'pandoc_format' => 'epub',
			'ext'           => 'epub',
			'mime'          => 'application/epub+zip',
		],
		'pdf' => [
			'label'         => 'PDF (.pdf)',
			'pandoc_format' => 'pdf',
			'ext'           => 'pdf',
			'mime'          => 'application/pdf',
		],
		'html' => [
			'label'         => 'HTML (.html)',
			'pandoc_format' => 'html5',
			'ext'           => 'html',
			'mime'          => 'text/html',
		],
		'rtf' => [
			'label'         => 'Rich Text Format (.rtf)',
			'pandoc_format' => 'rtf',
			'ext'           => 'rtf',
			'mime'          => 'application/rtf',
		],
		'txt' => [
			'label'         => 'Plain Text (.txt)',
			'pandoc_format' => 'plain',
			'ext'           => 'txt',
			'mime'          => 'text/plain',
		],
	];

	private Config $config;
	private MediaWikiServices $mwServices;
	/** @var \User */
	private $user;
	/** @var \RepoGroup */
	private $repoGroup;

	public function __construct() {
		$mwConfig  = MediaWikiServices::getInstance()
			->getConfigFactory()
			->makeConfig( 'PandocUltimateConverter' );
		$userRight = $mwConfig->get( 'PandocUltimateConverter_PandocCustomUserRight' ) ?? '';

		parent::__construct( 'PandocExport', $userRight );

		$this->config     = $mwConfig;
		$this->mwServices = MediaWikiServices::getInstance();
		$this->user       = RequestContext::getMain()->getUser();
		$this->repoGroup  = $this->mwServices->getRepoGroup();
	}

	protected function getGroupName(): string {
		return 'pagetools';
	}

	public function execute( $par ): void {
		$this->setHeaders();
		$this->checkPermissions();

		$request = $this->getRequest();
		$output  = $this->getOutput();

		// If `format` is present in the query string, treat this as a download request.
		if ( $request->getVal( 'format' ) !== null ) {
			$this->handleExportRequest( $request, $output );
			return;
		}

		// Otherwise render the interactive Codex UI.
		$output->addModules( 'ext.PandocUltimateConverter.export' );

		// Pre-fill the page list from the subpage path (Special:PandocExport/Page_Name)
		$initialPages = [];
		if ( $par !== null && $par !== '' ) {
			$initialPages[] = str_replace( '_', ' ', $par );
		}

		$output->addJsConfigVars( [
			'pandocExportFormats'      => self::SUPPORTED_FORMATS,
			'pandocExportEndpoint'     => $this->getPageTitle()->getLocalURL(),
			'pandocExportInitialPages' => $initialPages,
		] );
		$output->addHTML( Html::element( 'div', [ 'class' => 'mw-pandoc-export-root' ] ) );
	}

	// -----------------------------------------------------------------------
	// Export request handling
	// -----------------------------------------------------------------------

	private function handleExportRequest( \WebRequest $request, \OutputPage $output ): void {
		$format = $request->getVal( 'format', 'docx' );
		if ( !array_key_exists( $format, self::SUPPORTED_FORMATS ) ) {
			$this->sendJsonError(
				$output,
				wfMessage( 'pandocultimateconverter-export-error-invalid-format' )->text()
			);
			return;
		}

		$rawItems = $request->getArray( 'items' ) ?? [];
		$items    = array_values( array_filter(
			array_map( 'trim', $rawItems ),
			static function ( string $p ): bool {
				return $p !== '';
			}
		) );

		// Auto-detect categories vs pages and resolve category members.
		$pages = [];
		foreach ( $items as $itemName ) {
			$title = Title::newFromText( $itemName );
			if ( $title !== null && $title->getNamespace() === NS_CATEGORY ) {
				wfDebugLog( 'PandocUltimateConverter',
					'handleExportRequest: resolving category "' . $itemName . '"' );
				$visited = [];
				$categoryPages = $this->getCategoryPages( $title->getText(), $visited );
				wfDebugLog( 'PandocUltimateConverter',
					'handleExportRequest: category "' . $itemName
					. '" resolved to ' . count( $categoryPages ) . ' pages');
				$pages = array_merge( $pages, $categoryPages );
			} else {
				wfDebugLog( 'PandocUltimateConverter',
					'handleExportRequest: direct page "' . $itemName . '"' );
				$pages[] = $itemName;
			}
		}

		// Deduplicate while preserving order.
		$pages = array_values( array_unique( $pages ) );

		if ( $pages === [] ) {
			$this->sendJsonError(
				$output,
				wfMessage( 'pandocultimateconverter-export-error-no-pages' )->text()
			);
			return;
		}

		$separate = $request->getBool( 'separate' );
		$formatInfo = self::SUPPORTED_FORMATS[$format];

		// Use page name as filename when exporting a single page.
		// When "separate" is requested with multiple pages, export each individually.
		if ( $separate && count( $pages ) > 1 ) {
			try {
				$zipFile = $this->doExportSeparate( $pages, $format );
			} catch ( \RuntimeException $e ) {
				$this->sendJsonError( $output, $e->getMessage() );
				return;
			}
			$downloadName = 'export.zip';
			$this->streamDownload( $zipFile, $downloadName, 'application/zip' );
		} else {
			// Single file export — use the page name as the filename.
			$rawBaseName  = count( $pages ) === 1 ? $pages[0] : 'export';
			$baseName     = self::sanitizeFilename( $rawBaseName );
			$downloadName = $baseName . '.' . $formatInfo['ext'];

			try {
				$outputFile = $this->doExport( $pages, $format );
			} catch ( \RuntimeException $e ) {
				$this->sendJsonError( $output, $e->getMessage() );
				return;
			}

			$this->streamDownload( $outputFile, $downloadName, $formatInfo['mime'] );
		}
	}

	/**
	 * Send a JSON error response so the fetch()-based JS client can parse it cleanly,
	 * instead of returning a full MediaWiki HTML page.
	 */
	private function sendJsonError( \OutputPage $output, string $message ): void {
		$output->disable();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		http_response_code( 500 );
		header( 'Content-Type: application/json; charset=UTF-8' );
		echo json_encode( [ 'error' => $message ], JSON_UNESCAPED_UNICODE );
		exit;
	}

	// -----------------------------------------------------------------------
	// Public static helpers (pure logic; no MediaWiki dependencies)
	// -----------------------------------------------------------------------

	/**
	 * Sanitize a raw string into a safe download filename component.
	 *
	 * Replaces filesystem-unsafe characters with underscores and strips leading /
	 * trailing dots and spaces.  Falls back to "export" when the result would be
	 * empty.
	 *
	 * Extracted as a public static method so it can be unit-tested in isolation.
	 */
	public static function sanitizeFilename( string $raw ): string {
		$name = preg_replace( '/[\/\\\\:\*\?"<>\|]/', '_', $raw );
		$name = trim( $name ?? '', '. ' );
		return $name !== '' ? $name : 'export';
	}

	/**
	 * Build the combined wikitext for a multi-page export.
	 *
	 * When only one page is exported the wikitext is returned as-is.  For
	 * multiple pages each section is preceded by a level-1 heading and sections
	 * are separated by a horizontal rule.
	 *
	 * Extracted as a public static method so it can be unit-tested in isolation.
	 *
	 * @param string[] $pages     Ordered list of page names.
	 * @param string[] $wikitexts Wikitext for each page, same order as $pages.
	 * @param bool $markChapters Mark generated headings for the export link filter.
	 * @return string
	 */
	public static function buildCombinedWikitext( array $pages, array $wikitexts, bool $markChapters = false ): string {
		$parts = [];
		$multi = count( $pages ) > 1;
		// The Lua filter must distinguish chapter titles from H1s within the page.
		$marker = $markChapters ? '<span class="puc-page"></span>' : '';
		foreach ( $pages as $i => $pageName ) {
			$wikitext = $wikitexts[$i] ?? '';
			if ( $multi ) {
				$parts[] = '= ' . $marker . wfEscapeWikiText( $pageName ) . " =\n\n" . $wikitext;
			} else {
				$parts[] = $wikitext;
			}
		}
		return implode( "\n\n----\n\n", $parts );
	}

	/** Use the same filter for combined exports and the DOCX stage of PDF generation. */
	public static function exportFilters( array $pages ): array {
		return count( $pages ) > 1
			? [ '--lua-filter=' . dirname( __DIR__, 2 ) . '/filters/export_wikilinks.lua' ]
			: [];
	}

	/**
	 * Inline only the images gathered from the wiki for this export. A general
	 * --embed-resources would also fetch third-party resources from the server.
	 */
	public static function embedHtmlImages( string $html, string $mediaDir ): string {
		$files = array_fill_keys( scandir( $mediaDir ) ?: [], true );
		return preg_replace_callback(
			'~(<img\b[^>]*?\ssrc=")([^"]+)(")~i',
			static function ( array $m ) use ( $files, $mediaDir ): string {
				$name = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( !isset( $files[$name] ) ) {
					$name = rawurldecode( $name );
				}
				if ( !isset( $files[$name] ) || $name === '.' || $name === '..' ) {
					return $m[0];
				}
				$path = $mediaDir . DIRECTORY_SEPARATOR . $name;
				$mime = mime_content_type( $path );
				if ( !$mime || !str_starts_with( $mime, 'image/' ) ) {
					return $m[0];
				}
				$bytes = file_get_contents( $path );
				if ( $bytes === false ) {
					throw new \RuntimeException( 'Cannot read an exported image.' );
				}
				return $m[1] . 'data:' . $mime . ';base64,' . base64_encode( $bytes ) . $m[3];
			},
			$html
		) ?? throw new \RuntimeException( 'Could not embed exported images.' );
	}

	/**
	 * Extract candidate file-link targets from wikitext using a broad regex.
	 *
	 * Returns every unique link target that contains a ":" character (i.e. has
	 * a namespace prefix).  The caller is responsible for filtering to actual
	 * file-namespace titles via Title::newFromText().
	 *
	 * Extracted as a public static method so the regex logic can be
	 * unit-tested independently of the MediaWiki Title API.
	 *
	 * @return string[] Unique trimmed link targets, e.g. ["File:foo.png", "Media:bar.jpg"]
	 */
	public static function extractWikilinkTargets( string $wikitext ): array {
		if ( !preg_match_all( '/\[\[([^\|\[\]#\n]+)/u', $wikitext, $matches ) ) {
			return [];
		}
		$results = [];
		foreach ( array_unique( $matches[1] ) as $rawLink ) {
			$rawLink = trim( $rawLink );
			if ( $rawLink !== '' && strpos( $rawLink, ':' ) !== false ) {
				$results[] = $rawLink;
			}
		}
		return $results;
	}

	// -----------------------------------------------------------------------
	// Category resolution
	// -----------------------------------------------------------------------

	/**
	 * Recursively fetch all content pages belonging to a category.
	 *
	 * Walks subcategories depth-first and uses a visited set to prevent
	 * infinite loops when the category graph contains cycles.
	 *
	 * @param string   $categoryName  Category name (with or without "Category:" prefix).
	 * @param string[] &$visited      Set of already-visited category DB keys (cycle guard).
	 * @return string[] Page titles (main namespace) found in the category tree.
	 */
	private function getCategoryPages( string $categoryName, array &$visited ): array {
		$title = Title::newFromText( $categoryName, NS_CATEGORY );
		if ( $title === null ) {
			return [];
		}

		$dbKey = $title->getDBkey();
		if ( in_array( $dbKey, $visited, true ) ) {
			wfDebugLog( 'PandocUltimateConverter',
				'getCategoryPages: cycle detected for "' . $categoryName . '" (dbKey=' . $dbKey . '), skipping' );
			return [];
		}
		$visited[] = $dbKey;

		wfDebugLog( 'PandocUltimateConverter',
			'getCategoryPages: querying members of category "' . $categoryName . '" (dbKey=' . $dbKey . ')' );

		$dbr = $this->mwServices->getConnectionProvider()->getReplicaDatabase();
		$pages = [];

		// MW 1.45 removed cl_to from categorylinks and requires a JOIN with the
		// linktarget table via cl_target_id.  MW 1.42–1.44 still populate cl_to
		// on every write, so we can filter directly and avoid the JOIN.
		$mwVersion = defined( 'MW_VERSION' ) ? MW_VERSION : '0';
		$qb = $dbr->newSelectQueryBuilder()
			->select( [ 'cl_from' ] )
			->from( 'categorylinks' );

		if ( version_compare( $mwVersion, '1.45', '>=' ) ) {
			$qb->join( 'linktarget', null, 'cl_target_id = lt_id' )
				->where( [ 'lt_title' => $dbKey ] );
		} else {
			$qb->where( [ 'cl_to' => $dbKey ] );
		}

		$res = $qb->caller( __METHOD__ )
			->fetchResultSet();

		foreach ( $res as $row ) {
			$memberTitle = Title::newFromID( (int)$row->cl_from );
			if ( $memberTitle === null ) {
				wfDebugLog( 'PandocUltimateConverter',
					'getCategoryPages: cl_from=' . $row->cl_from
					. ' resolved to NULL title (deleted page?) in category "' . $categoryName . '"' );
				continue;
			}

			if ( $memberTitle->getNamespace() === NS_CATEGORY ) {
				// Recurse into subcategory.
				$subPages = $this->getCategoryPages(
					$memberTitle->getPrefixedText(),
					$visited
				);
				$pages = array_merge( $pages, $subPages );
			} else {
				$pages[] = $memberTitle->getPrefixedText();
			}
		}

		return $pages;
	}

	// -----------------------------------------------------------------------
	// Core export logic
	// -----------------------------------------------------------------------

	/**
	 * Export each page as a separate file and bundle them in a ZIP archive.
	 *
	 * @param string[] $pages  List of wiki page titles to export.
	 * @param string   $format Format key from SUPPORTED_FORMATS.
	 * @return string Absolute path to the temporary ZIP file.
	 * @throws \RuntimeException On any conversion failure.
	 */
	private function doExportSeparate( array $pages, string $format ): string {
		$tempBase = $this->config->get( 'PandocUltimateConverter_TempFolderPath' )
			?? sys_get_temp_dir();
		$workDir  = $tempBase . DIRECTORY_SEPARATOR . 'pandoc-export-' . uniqid( '', true );
		mkdir( $workDir, 0755, true );

		$formatInfo = self::SUPPORTED_FORMATS[$format];
		$zipPath = $workDir . DIRECTORY_SEPARATOR . 'export.zip';

		// Track individual export workDirs so we can clean them up after zipping.
		$exportDirs = [];

		try {
			$zip = new \ZipArchive();
			if ( $zip->open( $zipPath, \ZipArchive::CREATE ) !== true ) {
				throw new \RuntimeException( 'Failed to create ZIP archive.' );
			}

			foreach ( $pages as $pageName ) {
				$singleFile = $this->doExport( [ $pageName ], $format );
				$exportDirs[] = dirname( $singleFile );
				// Different titles such as A/B and A:B can sanitize to the same name.
				$baseName = self::sanitizeFilename( $pageName );
				$entryName = $baseName . '.' . $formatInfo['ext'];
				for ( $n = 2; $zip->locateName( $entryName, \ZipArchive::FL_NOCASE ) !== false; $n++ ) {
					$entryName = $baseName . '-' . $n . '.' . $formatInfo['ext'];
				}
				if ( !$zip->addFile( $singleFile, $entryName ) ) {
					throw new \RuntimeException( 'Cannot add exported page to ZIP archive.' );
				}
			}

			// ZipArchive reads addFile() paths on close(), so files must exist until now.
			if ( !$zip->close() ) {
				throw new \RuntimeException( 'Failed to write ZIP archive.' );
			}

			// Clean up individual export temp dirs now that the ZIP is written.
			foreach ( $exportDirs as $dir ) {
				PandocWrapper::deleteDirectory( $dir );
			}

			return $zipPath;
		} catch ( \Exception $e ) {
			foreach ( $exportDirs as $dir ) {
				PandocWrapper::deleteDirectory( $dir );
			}
			PandocWrapper::deleteDirectory( $workDir );
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}
	}

	/**
	 * Run the full export pipeline and return the path to the generated file.
	 *
	 * @param string[] $pages  List of wiki page titles to export.
	 * @param string   $format Format key from SUPPORTED_FORMATS.
	 * @return string Absolute path to the temporary output file.
	 * @throws \RuntimeException On any conversion failure.
	 */
	private function doExport( array $pages, string $format ): string {
		$tempBase = $this->config->get( 'PandocUltimateConverter_TempFolderPath' )
			?? sys_get_temp_dir();
		$workDir  = $tempBase . DIRECTORY_SEPARATOR . 'pandoc-export-' . uniqid( '', true );
		mkdir( $workDir, 0755, true );

		try {
			return $this->runExport( $pages, $format, $workDir );
		} catch ( \Exception $e ) {
			PandocWrapper::deleteDirectory( $workDir );
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}
	}

	/**
	 * Set up the temp directory, gather images, and invoke Pandoc.
	 *
	 * @param string[] $pages
	 * @param string   $format
	 * @param string   $workDir
	 * @return string Absolute path to the output file.
	 */
	private function runExport( array $pages, string $format, string $workDir ): string {
		$mediaDir = $workDir . DIRECTORY_SEPARATOR . 'media';
		mkdir( $mediaDir, 0755, true );

		$chapters = [];
		$wikitexts = [];
		$parser        = $this->mwServices->getParser();
		$parserOptions = \ParserOptions::newFromAnon();
		foreach ( $pages as $pageName ) {
			$wikitext = $this->getPageWikitext( $pageName );

			// Expand templates / parser functions while keeping the result as wikitext
			// so that {{TemplateName}} and {{#if:…}} are resolved before Pandoc sees them.
			$title    = Title::newFromText( $pageName );
			$chapters[$title->getPrefixedDBkey()] = $pageName;
			$wikitext = $parser->preprocess( $wikitext, $title, $parserOptions );
			$wikitexts[] = $this->gatherImages( $wikitext, $mediaDir );
		}

		// The full set of titles is needed to resolve forward links as well.
		if ( count( $pages ) > 1 ) {
			foreach ( $wikitexts as $i => $wikitext ) {
				$wikitexts[$i] = self::resolveChapterAliases( $wikitext, $chapters );
			}
		}

		$combinedWikitext = self::buildCombinedWikitext( $pages, $wikitexts, true );
		wfDebugLog( 'PandocUltimateConverter',
			'runExport: combinedWikitext=' . strlen( $combinedWikitext ) . ' bytes for '
			. count( $pages ) . ' page(s)' );

		// Write wikitext to a temp file for pandoc to read.
		$inputFile = $workDir . DIRECTORY_SEPARATOR . 'input.mediawiki';
		file_put_contents( $inputFile, $combinedWikitext );

		$pandocPath = $this->config->get( 'PandocUltimateConverter_PandocExecutablePath' ) ?? 'pandoc';

		// PDF export: choose between LibreOffice pipeline or Pandoc's --pdf-engine.
		$pdfEngine = $this->config->get( 'PandocUltimateConverter_PdfExportEngine' ) ?? 'libreoffice';
		if ( $format === 'pdf' && $pdfEngine === 'libreoffice' ) {
			return $this->exportPdfViaLibreOffice( $pages, $inputFile, $mediaDir, $workDir, $pandocPath );
		}

		$formatInfo = self::SUPPORTED_FORMATS[$format];
		$outputFile = $workDir . DIRECTORY_SEPARATOR . 'output.' . $formatInfo['ext'];

		$cmd = [
			$pandocPath,
			'--from=mediawiki',
			'--to=' . $formatInfo['pandoc_format'],
			'--resource-path=' . $mediaDir,
			'--output=' . $outputFile,
			'--standalone',
			...self::exportFilters( $pages ),
		];

		// For PDF output, pass the configured engine to Pandoc.
		if ( $format === 'pdf' ) {
			$cmd[] = '--pdf-engine=' . $pdfEngine;

			// Pandoc's default LaTeX template uses \IfDocumentMetadataTF which
			// requires a LaTeX kernel from 2022-06 or later.  Older TeX
			// distributions (e.g. MiKTeX that hasn't been updated) don't have
			// this command, causing "Undefined control sequence" at build time.
			// Inject a compatibility shim that defines the command as a no-op
			// (always takes the "false" branch) when it doesn't already exist.
			static $latexEngines = [ 'pdflatex', 'xelatex', 'lualatex', 'tectonic' ];
			$engineBase = strtolower( basename( $pdfEngine, '.exe' ) );
			if ( in_array( $engineBase, $latexEngines, true ) ) {
				$shimFile = $workDir . DIRECTORY_SEPARATOR . 'compat-shim.tex';
				file_put_contents( $shimFile,
					"\\providecommand{\\IfDocumentMetadataTF}[2]{#2}\n"
				);
				$cmd[] = '--include-in-header=' . $shimFile;
			}
		}

		// Add title metadata into the document; passed as separate arguments so that
		// Shell::command() (which uses proc_open, not a shell) handles quoting correctly.
		if ( count( $pages ) === 1 ) {
			$cmd[] = '--metadata';
			$cmd[] = 'title:' . $pages[0];
		} else {
			$cmd[] = '--metadata';
			$cmd[] = 'title:Export';
		}

		$cmd[] = $inputFile;

		wfDebugLog( 'PandocUltimateConverter',
			'runExport: pandoc command: ' . implode( ' ', $cmd ) );

		PandocWrapper::invokeShell( $cmd, true, [
			'TEMP'   => $workDir,
			'TMP'    => $workDir,
			'TMPDIR' => $workDir,
		], $mediaDir );

		if ( $format === 'html' ) {
			$html = file_get_contents( $outputFile );
			if ( $html === false || file_put_contents( $outputFile, self::embedHtmlImages( $html, $mediaDir ) ) === false ) {
				throw new \RuntimeException( 'Failed to prepare the HTML export.' );
			}
		}

		return $outputFile;
	}

	/**
	 * Export to PDF using a two-step pipeline: mediawiki → docx (Pandoc) → pdf (LibreOffice).
	 *
	 * This avoids requiring a LaTeX engine, which is rarely available on Windows.
	 *
	 * @param string[] $pages
	 * @param string   $inputFile  Path to the mediawiki input file.
	 * @param string   $mediaDir   Path to the media directory.
	 * @param string   $workDir    Working temporary directory.
	 * @param string   $pandocPath Path to the Pandoc executable.
	 * @return string Absolute path to the generated PDF file.
	 * @throws \RuntimeException On conversion failure.
	 */
	private function exportPdfViaLibreOffice(
		array $pages, string $inputFile, string $mediaDir,
		string $workDir, string $pandocPath
	): string {
		// Step 1: mediawiki → docx via Pandoc
		$docxFile = $workDir . DIRECTORY_SEPARATOR . 'output.docx';
		$cmd = [
			$pandocPath,
			'--from=mediawiki',
			'--to=docx',
			'--resource-path=' . $mediaDir,
			'--output=' . $docxFile,
			'--standalone',
			...self::exportFilters( $pages ),
		];

		if ( count( $pages ) === 1 ) {
			$cmd[] = '--metadata';
			$cmd[] = 'title:' . $pages[0];
		} else {
			$cmd[] = '--metadata';
			$cmd[] = 'title:Export';
		}

		$cmd[] = $inputFile;
		PandocWrapper::invokeShell( $cmd );

		if ( !file_exists( $docxFile ) ) {
			throw new \RuntimeException(
				'Pandoc did not produce the intermediate DOCX file: ' . $docxFile
			);
		}

		// Step 2: docx → pdf via LibreOffice
		$libreofficePath = $this->config->get( 'PandocUltimateConverter_LibreOfficeExecutablePath' )
			?? 'libreoffice';

		$loProfileUri = 'file:///' . ltrim( str_replace( '\\', '/', $workDir . DIRECTORY_SEPARATOR . '.lo_profile' ), '/' );
		$loCmd = [
			$libreofficePath,
			'-env:UserInstallation=' . $loProfileUri,
			'--headless',
			'--convert-to', 'pdf',
			'--outdir', $workDir,
			$docxFile,
		];

		$loProfileDir = $workDir . DIRECTORY_SEPARATOR . '.lo_profile';
		if ( !is_dir( $loProfileDir ) ) {
			mkdir( $loProfileDir, 0755, true );
		}

		wfDebugLog( 'PandocUltimateConverter', 'exportPdfViaLibreOffice: running ' . implode( ' ', $loCmd ) );

		// LibreOffice may exit non-zero yet still produce a valid file,
		// so use invokeShellRaw which does not throw on error.
		$result = PandocWrapper::invokeShellRaw( $loCmd, true, [
			'TEMP'   => $workDir,
			'TMP'    => $workDir,
			'TMPDIR' => $workDir,
		] );

		wfDebugLog( 'PandocUltimateConverter',
			'exportPdfViaLibreOffice: exit=' . $result['exitCode']
			. ' stdout=' . $result['output']
		);

		// LibreOffice places the output file in --outdir with the same base name
		// but a .pdf extension. It may exit non-zero (e.g. crash during cleanup)
		// yet still produce the file, so check for the file first.
		$pdfFile = $workDir . DIRECTORY_SEPARATOR . 'output.pdf';

		if ( !file_exists( $pdfFile ) ) {
			// Scan for any .pdf in workDir — LibreOffice might use a slightly different name
			$foundPdf = null;
			foreach ( scandir( $workDir ) as $entry ) {
				if ( strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ) === 'pdf' ) {
					$foundPdf = $workDir . DIRECTORY_SEPARATOR . $entry;
					break;
				}
			}
			if ( $foundPdf !== null ) {
				$pdfFile = $foundPdf;
			}
		}

		if ( !file_exists( $pdfFile ) ) {
			// List what LibreOffice actually produced for debugging
			$files = implode( ', ', array_diff( scandir( $workDir ), [ '.', '..' ] ) );
			$output = trim( $result['output'] . "\n" . $result['stderr'] );
			$detail = $output !== '' ? $output : 'No output from LibreOffice';
			throw new \RuntimeException(
				'LibreOffice docx→pdf conversion failed (exit '
				. $result['exitCode'] . '): ' . $detail
				. ' | Files in workDir: ' . $files
			);
		}

		return $pdfFile;
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Return the raw wikitext of a page.
	 *
	 * @param string $pageName
	 * @return string
	 * @throws \RuntimeException If the page does not exist or contains no wikitext.
	 */
	private function getPageWikitext( string $pageName ): string {
		$title = Title::newFromText( $pageName );
		if ( $title === null || !$title->exists() ) {
			wfDebugLog( 'PandocUltimateConverter',
				'getPageWikitext: page NOT FOUND "' . $pageName . '"'
				. ' (title=' . ( $title ? $title->getPrefixedText() : 'null' )
				. ', exists=' . ( $title && $title->exists() ? 'yes' : 'no' ) . ')' );
			throw new \RuntimeException( "Page not found: $pageName" );
		}

		$page    = $this->mwServices->getWikiPageFactory()->newFromTitle( $title );
		$content = $page->getContent();

		if ( !( $content instanceof \WikitextContent ) ) {
			$contentModel = $content ? $content->getModel() : 'null';
			wfDebugLog( 'PandocUltimateConverter',
				'getPageWikitext: page "' . $pageName . '" has non-wikitext content'
				. ' (model=' . $contentModel . ')' );
			throw new \RuntimeException( "Page '$pageName' does not contain wikitext." );
		}

		return $content->getText();
	}

	/**
	 * Use this wiki's namespace and capitalization rules to match the chapter
	 * headings passed to Pandoc. Keep the original label on unpiped links.
	 *
	 * @param array<string,string> $chapters Prefixed DB key to heading text.
	 */
	private static function resolveChapterAliases( string $wikitext, array $chapters ): string {
		return preg_replace_callback(
			'~<(nowiki|pre|syntaxhighlight|source|code)\b[^>]*>.*?</\1>(*SKIP)(*F)'
				. '|\[\[([^|\[\]#\n]+)(#[^|\[\]\n]*)?(\||\]\])~si',
			static function ( array $m ) use ( $chapters ): string {
				$target = trim( $m[2] );
				$title = Title::newFromText( $target );
				if ( !$title || $title->isExternal() ) {
					return $m[0];
				}
				$page = $chapters[$title->getPrefixedDBkey()] ?? null;
				$colon = str_starts_with( $target, ':' );
				if ( $page === null
					|| ( !$colon && in_array( $title->getNamespace(), [ NS_CATEGORY, NS_FILE ], true ) )
					|| str_replace( '_', ' ', ltrim( $target, ':' ) ) === str_replace( '_', ' ', $page )
				) {
					return $m[0];
				}
				$label = $m[4] === '|' ? '' : '|' . $m[2] . $m[3];
				return '[[' . ( $colon ? ':' : '' ) . $page . $m[3] . $label . $m[4];
			},
			$wikitext
		) ?? $wikitext;
	}

	/**
	 * Scan wikitext for file links and copy the referenced files into $mediaDir
	 * so Pandoc can embed them in the output document.
	 *
	 * Handles all link forms that resolve to files:
	 *  - Standard English:  [[File:…]], [[Image:…]]
	 *  - Media pseudo-ns:   [[Media:…]]
	 *  - Localized aliases: [[Datei:…]], [[Файл:…]], etc.
	 *
	 * Rather than maintaining a hard-coded list of prefixes, the full link target
	 * (including namespace prefix) is passed to Title::newFromText() which uses
	 * MediaWiki's own namespace registry (including all localized names and aliases).
	 * Any title that resolves to NS_FILE or NS_MEDIA is treated as a file reference.
	 *
	 * @param string $wikitext
	 * @param string $mediaDir Absolute path to the temp media directory.
	 */
	private function gatherImages( string $wikitext, string $mediaDir ): string {
		$embeds = [];
		// Use the static helper to extract candidate file-link targets (those with a ":").
		// Title::newFromText() then does the authoritative namespace validation.
		$candidates = self::extractWikilinkTargets( $wikitext );
		wfDebugLog( 'PandocUltimateConverter',
			'gatherImages: found ' . count( $candidates ) . ' link candidates: '
			. json_encode( array_slice( $candidates, 0, 20 ) ) );

		foreach ( $candidates as $rawLink ) {
			$title = Title::newFromText( $rawLink );
			if ( $title === null ) {
				wfDebugLog( 'PandocUltimateConverter',
					'gatherImages: invalid title for link "' . $rawLink . '"' );
				continue;
			}

			$ns = $title->getNamespace();
			if ( $ns !== NS_FILE && $ns !== NS_MEDIA ) {
				continue;
			}

			// Media: links point at the same underlying files as File: links.
			// Convert to NS_FILE so RepoGroup::findFile() can locate the file.
			$fileTitle = $ns === NS_MEDIA
				? Title::makeTitleSafe( NS_FILE, $title->getDBkey() )
				: $title;

			if ( $fileTitle === null ) {
				continue;
			}

			$localFile = $this->repoGroup->findFile( $fileTitle );
			if ( !$localFile || !$localFile->exists() ) {
				continue;
			}

			$srcPath = $localFile->getLocalRefPath();
			if ( !$srcPath || !file_exists( $srcPath ) ) {
				continue;
			}

			// Pandoc resolves images by the name that follows the namespace prefix in
			// the wikitext.  Copy the file under both the space-form and the
			// underscore-form so Pandoc can find it regardless of normalisation.
			$rawName         = $title->getText();
			$nameSpaces      = $rawName;
			$nameUnderscores = str_replace( ' ', '_', $rawName );
			// Pandoc treats localized and lowercase file aliases as ordinary
			// links. Normalize verified embeds, leaving [[:File:...]] links alone.
			if ( $ns === NS_FILE && !str_starts_with( $rawLink, ':' ) ) {
				$embeds[$rawLink] = 'File:' . $nameUnderscores;
			}

			foreach ( array_unique( [ $nameSpaces, $nameUnderscores ] ) as $destName ) {
				$destPath = $mediaDir . DIRECTORY_SEPARATOR . $destName;
				if ( !file_exists( $destPath ) ) {
					$copied = copy( $srcPath, $destPath );
					if ( !$copied ) {
						wfDebugLog( 'PandocUltimateConverter', "gatherImages: failed to copy $srcPath → $destPath" );
					}
				}
			}
		}
		if ( !$embeds ) {
			return $wikitext;
		}
		return preg_replace_callback(
			'~<(nowiki|pre|syntaxhighlight|source|code)\b[^>]*>.*?</\1>(*SKIP)(*F)|\[\[([^|\[\]#\n]+)(?=\||\]\])~si',
			static fn ( array $m ): string => isset( $embeds[trim( $m[2] )] )
				? '[[' . $embeds[trim( $m[2] )] : $m[0],
			$wikitext
		) ?? $wikitext;
	}

	/**
	 * Send $filePath to the browser as a file download, then clean up and exit.
	 *
	 * @param string $filePath      Absolute path to the file to send.
	 * @param string $downloadName  Filename suggested to the browser.
	 * @param string $mime          Content-Type value.
	 */
	private function streamDownload( string $filePath, string $downloadName, string $mime ): void {
		// Prevent MediaWiki from writing any HTML after us.
		$this->getOutput()->disable();

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: ' . $mime );
		// Provide both the plain ASCII fallback (filename=) and the RFC 5987-encoded form
		// (filename*=) so that all browsers can display/save the file under the correct name.
		$asciiName  = preg_replace( '/[^\x20-\x7E]/', '_', $downloadName );
		$encodedName = "UTF-8''" . rawurlencode( $downloadName );
		header( 'Content-Disposition: attachment; filename="' . str_replace( [ '"', '\\' ], [ '\\"', '\\\\' ], $asciiName ) . '"; filename*=' . $encodedName );
		header( 'Content-Length: ' . filesize( $filePath ) );
		header( 'Cache-Control: no-cache, must-revalidate' );
		header( 'Pragma: no-cache' );

		readfile( $filePath );

		// Clean up the entire working directory (parent of $filePath).
		PandocWrapper::deleteDirectory( dirname( $filePath ) );

		exit;
	}
}
