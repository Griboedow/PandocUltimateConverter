<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\Jobs;

use Job;
use MediaWiki\Extension\PandocUltimateConverter\ConfluenceClient;
use MediaWiki\Extension\PandocUltimateConverter\ConfluencePageLinks;
use MediaWiki\Extension\PandocUltimateConverter\LlmPolishService;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Extension\PandocUltimateConverter\Processors\PandocTextPostprocessor;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

/**
 * Background job that migrates all pages from a Confluence space into this wiki.
 *
 * The job is queued by Special:ConfluenceMigration and runs asynchronously
 * via the MediaWiki job queue (runJobs.php / maintenance/runJobs.php).
 *
 * For each Confluence page the job:
 *  1. Fetches the page body in Confluence storage format (XHTML).
 *  2. Writes the HTML to a temporary file.
 *  3. Calls Pandoc (--from=html --to=mediawiki) via PandocWrapper.
 *  4. Uploads any extracted media files to the wiki.
 *  5. Saves the resulting wikitext as a new or updated wiki page.
 *
 * Additionally, file attachments are downloaded from Confluence and uploaded
 * to the MediaWiki file repository so that [[File:…]] links remain valid.
 *
 * When the job finishes (successfully or with an error) an Echo notification
 * is sent to the user who initiated the migration, if the Echo extension is
 * installed.
 *
 * Job parameters (all required unless noted):
 *  - confluenceUrl  (string)  Confluence base URL.
 *  - spaceKey       (string)  Confluence space key.
 *  - apiUser        (string)  Email (Cloud) or username (Server).
 *  - apiToken       (string)  API token (Cloud) or password/PAT (Server).
 *  - targetPrefix   (string)  Optional wiki page prefix (e.g. "Confluence/DOCS").
 *  - overwrite      (bool)    Whether to overwrite existing wiki pages.
 *  - pageList       (string)  Optional newline-separated page titles to import.
 *                             When empty all pages in the space are imported.
 *  - userId         (int)     MediaWiki user ID of the initiating user.
 */
class ConfluenceMigrationJob extends Job {

	public function __construct( Title $title, array $params ) {
		parent::__construct( 'confluenceMigration', $title, $params );
		// Prevent duplicate jobs for the same space from piling up.
		$this->removeDuplicates = true;
	}

	/**
	 * Do not retry failed migration jobs — failures (invalid URL, auth errors,
	 * unreachable server) are typically permanent and retrying just keeps the
	 * job stuck in the queue.
	 */
	public function allowRetries(): bool {
		return false;
	}

	// -----------------------------------------------------------------------
	// Job execution
	// -----------------------------------------------------------------------

	/** @inheritDoc */
	public function run(): bool {
		$confluenceUrl = (string)( $this->params['confluenceUrl'] ?? '' );
		$spaceKey      = (string)( $this->params['spaceKey']      ?? '' );
		$apiUser       = (string)( $this->params['apiUser']        ?? '' );
		$apiToken      = (string)( $this->params['apiToken']       ?? '' );
		$targetPrefix  = (string)( $this->params['targetPrefix']   ?? '' );
		$overwrite     = (bool)(   $this->params['overwrite']      ?? false );
		$categorize    = (bool)(   $this->params['categorize']     ?? true );
		$llmPolish     = (bool)(   $this->params['llmPolish']      ?? false );
		$pageListRaw   = (string)( $this->params['pageList']       ?? '' );
		$userId        = (int)(    $this->params['userId']         ?? 0 );

		if ( $confluenceUrl === '' || $spaceKey === '' ) {
			$this->setLastError( 'ConfluenceMigrationJob: missing confluenceUrl or spaceKey' );
			return false;
		}

		$services = MediaWikiServices::getInstance();
		$config   = $services->getConfigFactory()->makeConfig( 'PandocUltimateConverter' );
		$user     = $services->getUserFactory()->newFromId( $userId );

		wfDebugLog( 'PandocUltimateConverter',
			"ConfluenceMigrationJob: starting migration of space '$spaceKey' from $confluenceUrl"
		);

		$client  = new ConfluenceClient( $confluenceUrl, $apiUser, $apiToken );
		$wrapper = new PandocWrapper( $config, $services, $user );

		$llmService = null;
		if ( $llmPolish ) {
			$llmService = LlmPolishService::newFromConfig( $config );
		}

		try {
			if ( $pageListRaw !== '' ) {
				$patterns = array_values( array_filter(
					array_map( 'trim', explode( "\n", $pageListRaw ) ),
					static fn ( string $t ) => $t !== ''
				) );
				// If any pattern is a subtree pattern ("pageName/*") or a glob we need
				// the full page list to resolve the hierarchy / match all titles;
				// otherwise use the cheaper per-title lookup.
				// Note: "pageName/*" contains '*', so this check covers both cases.
				$hasWildcard = (bool)array_filter(
					$patterns,
					static fn ( string $p ) => strpos( $p, '*' ) !== false || strpos( $p, '?' ) !== false
				);
				if ( $hasWildcard ) {
					$allPages = $client->fetchAllPages( $spaceKey );
					$pages    = self::filterPagesByPatterns( $allPages, $patterns );
				} else {
					$pages = $client->fetchPagesByTitles( $spaceKey, $patterns );
				}
			} else {
				$pages = $client->fetchAllPages( $spaceKey );
			}
		} catch ( \RuntimeException $e ) {
			$msg = 'Could not fetch page list from Confluence: ' . $e->getMessage();
			wfDebugLog( 'PandocUltimateConverter', "ConfluenceMigrationJob: $msg" );
			$this->notifyError( $user, $spaceKey, $msg );
			$this->writeReportPage( $spaceKey, $confluenceUrl, $targetPrefix, 0, [], [], [], $msg, $services, $user, 0 );
			$this->setLastError( $msg );
			return false;
		}

		$migratedCount = 0;
		$migratedPages = [];
		$skippedEmpty  = [];
		$errors        = [];

		// Index all selected pages before conversion, including forward references.
		$targets = [];
		foreach ( $pages as $page ) {
			$targets[$page['title']] = $this->buildPageTitle( $page['title'], $targetPrefix );
		}
		$links = new ConfluencePageLinks(
			$spaceKey, $targets, rtrim( $confluenceUrl, '/' ) . ( $client->isCloud() ? '/wiki' : '' )
		);
		foreach ( $pages as $page ) {
			$pageTitle = $targets[$page['title']];

			// Skip if page exists and overwrite is disabled.
			$titleObj = Title::newFromText( $pageTitle );
			if ( $titleObj !== null && $titleObj->exists() && !$overwrite ) {
				wfDebugLog( 'PandocUltimateConverter', "ConfluenceMigrationJob: skipping existing page '$pageTitle'" );
				continue;
			}

			try {
				$saved = $this->migratePage(
					$page, $pageTitle, $client, $links, $wrapper, $services, $user, $errors, $llmService
				);
				if ( $saved ) {
					$migratedCount++;
					$migratedPages[$page['id']] = $pageTitle;
				} else {
					$skippedEmpty[] = $page['title'];
				}
			} catch ( \Exception $e ) {
				$errMsg = "Page '{$page['title']}': " . $e->getMessage();
				wfDebugLog( 'PandocUltimateConverter', "ConfluenceMigrationJob: $errMsg" );
				$errors[] = $errMsg;
				// Continue with remaining pages even if one fails.
			}
		}

		// Auto-categorization: create MediaWiki categories mirroring the
		// Confluence page hierarchy.
		$categoriesCreated = 0;
		if ( $categorize && $migratedCount > 0 ) {
			try {
				$categoriesCreated = $this->applyCategories(
					$pages, $targetPrefix, $services, $user, $migratedPages, $overwrite
				);
			} catch ( \RuntimeException $e ) {
				wfDebugLog( 'PandocUltimateConverter',
					'ConfluenceMigrationJob: categorization error: ' . $e->getMessage()
				);
				$errors[] = 'Categorization: ' . $e->getMessage();
			}
		}

		$this->writeReportPage( $spaceKey, $confluenceUrl, $targetPrefix, $migratedCount, $migratedPages, $skippedEmpty, $errors, null, $services, $user, $categoriesCreated );
		$this->notifyDone( $user, $spaceKey, $migratedCount, $errors );

		return true;
	}

	// -----------------------------------------------------------------------
	// Page migration helpers
	// -----------------------------------------------------------------------

	/**
	 * Migrate a single Confluence page to a MediaWiki page.
	 *
	 * @param array{id: string, title: string} $page
	 * @param string[] &$errors Nonfatal errors to include in the report and notification.
	 * @param ?LlmPolishService &$llmService Passed by reference; set to null after the first
	 *   LLM failure to prevent cascading timeouts across all remaining pages.
	 * @return bool True if the page was saved, false if skipped (empty body).
	 * @throws \RuntimeException On conversion or save failure.
	 */
	private function migratePage(
		array $page,
		string $pageTitle,
		ConfluenceClient $client,
		ConfluencePageLinks $links,
		PandocWrapper $wrapper,
		MediaWikiServices $services,
		mixed $user,
		array &$errors,
		?LlmPolishService &$llmService = null
	): bool {
		// 1. Fetch Confluence storage-format HTML.
		$html = $client->fetchPageBody( $page['id'] );
		if ( $html === '' ) {
			wfDebugLog( 'PandocUltimateConverter', "ConfluenceMigrationJob: page '{$page['title']}' has empty body, skipping" );
			return false;
		}

		// 2. Pre-process Confluence-specific XML elements to plain HTML so that
		//    Pandoc can understand the content.
		$html = $this->sanitizeConfluenceHtml( $links->rewrite( $html ) );

		// 3. Write the HTML to a temporary file and run Pandoc on it.
		$tempFile = tempnam( sys_get_temp_dir(), 'confluence_' );
		if ( $tempFile === false ) {
			throw new \RuntimeException( 'Cannot create temporary file for Confluence conversion.' );
		}
		try {
			if ( file_put_contents( $tempFile, $html ) !== strlen( $html ) ) {
				throw new \RuntimeException( 'Cannot write temporary file for Confluence conversion.' );
			}

			// baseName is used as the prefix for extracted media files.
			$baseName     = preg_replace( '/[^A-Za-z0-9_\-]/', '_', $page['title'] ) ?: ( 'confluence_page_' . $page['id'] );
			$pandocOutput = $wrapper->convertInternal( $tempFile, $baseName, 'html' );
		} finally {
			if ( file_exists( $tempFile ) ) {
				unlink( $tempFile );
			}
		}

		// 4. Upload extracted media; also download and upload Confluence attachments.
		try {
			$imagesVocabulary = $wrapper->processImages(
				$pandocOutput['mediaFolder'],
				$pandocOutput['baseName']
			);
			$imagesVocabulary = array_merge(
				$imagesVocabulary,
				$this->migrateAttachments( $page, $client, $wrapper, $pandocOutput['baseName'], $errors )
			);
		} finally {
			PandocWrapper::deleteDirectory( $pandocOutput['mediaFolder'] );
		}

		// 5. Post-process wikitext and save the page (first revision — raw conversion).
		$wikitext = PandocTextPostprocessor::postprocess( $pandocOutput['text'], $imagesVocabulary );
		$this->savePage( $pageTitle, $wikitext, $services, $user, null, empty( $this->params['overwrite'] ) );

		// 6. Optional LLM polish — saved as a second revision so the raw
		//    conversion is always preserved in page history.
		if ( $llmService !== null ) {
			try {
				$polished = $llmService->polish( $wikitext );
				$this->savePage( $pageTitle, $polished, $services, $user,
					wfMessage( 'confluencemigration-llm-history-comment' )->text()
				);
			} catch ( \RuntimeException $e ) {
				wfDebugLog( 'PandocUltimateConverter',
					"ConfluenceMigrationJob: LLM polish failed for '{$page['title']}': " . $e->getMessage()
					. ' — disabling LLM polish for remaining pages to avoid repeated timeouts'
				);
				// Disable LLM polish for all remaining pages so a single API
				// connectivity failure doesn't cascade into N × timeout seconds.
				$errors[] = "AI cleanup failed on '{$page['title']}'. Remaining pages will use the original conversion.";
				$llmService = null;
				// The raw conversion is already saved — nothing else to do.
			}
		}

		return true;
	}

	/**
	 * Download Confluence attachments and upload them to the MediaWiki file repository.
	 *
	 * @param array{id: string, title: string} $page
	 * @param string[] &$errors Nonfatal attachment errors, without signed URLs or response bodies.
	 * @return array<string, string> Vocabulary for PandocTextPostprocessor.
	 */
	private function migrateAttachments(
		array $page,
		ConfluenceClient $client,
		PandocWrapper $wrapper,
		string $baseName,
		array &$errors
	): array {
		$vocabulary = [];
		try {
			foreach ( $client->iterateAttachments( $page['id'] ) as $attachment ) {
				$name = $attachment['title'];
				try {
					if ( $attachment['downloadUrl'] === '' || in_array( $name, [ '', '.', '..' ], true )
						|| strpbrk( $name, "/\\\0" ) !== false
					) {
						throw new \RuntimeException( 'Missing download URL or invalid attachment name.' );
					}

					// Isolate each upload from concurrent jobs and other attachments.
					$bytes = $client->downloadFile( $attachment['downloadUrl'] );
					$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'confluence_att_' . bin2hex( random_bytes( 12 ) );
					if ( !mkdir( $tempDir, 0700 ) ) {
						throw new \RuntimeException( 'Cannot create attachment directory.' );
					}
					try {
						if ( file_put_contents( $tempDir . DIRECTORY_SEPARATOR . $name, $bytes ) !== strlen( $bytes ) ) {
							throw new \RuntimeException( 'Cannot write attachment.' );
						}
						unset( $bytes );
						// This directory holds exactly one download. Match the URL
						// in Pandoc's image placeholder, not a local filesystem path.
						foreach ( $wrapper->processImages( $tempDir, $baseName ) as $wikiName ) {
							$vocabulary[rawurlencode( $name )] = $wikiName;
						}
					} finally {
						PandocWrapper::deleteDirectory( $tempDir );
					}
				} catch ( \Exception $e ) {
					$message = "Page '{$page['title']}': failed to import attachment '$name'.";
					$errors[] = $message;
					wfDebugLog( 'PandocUltimateConverter', $message . ' ' . $e->getMessage() );
				}
			}
		} catch ( \RuntimeException $e ) {
			$message = "Page '{$page['title']}': failed to retrieve the complete attachment list.";
			$errors[] = $message;
			wfDebugLog( 'PandocUltimateConverter', $message . ' ' . $e->getMessage() );
		}
		return $vocabulary;
	}

	/**
	 * Remove or replace Confluence-specific XML/HTML elements that Pandoc cannot process.
	 *
	 * Confluence "storage format" contains custom tags like <ac:structured-macro>,
	 * <ri:attachment>, and <ac:image>.  This method converts the most common ones
	 * to their nearest HTML equivalent so Pandoc produces reasonable output.
	 */
	private function sanitizeConfluenceHtml( string $html ): string {
		// Wrap content in a minimal HTML document so Pandoc handles it correctly.
		if ( stripos( $html, '<html' ) === false ) {
			$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
		}

		// <ac:structured-macro ac:name="code"> … <ac:plain-text-body>…</ac:plain-text-body> → <pre>
		$html = preg_replace(
			'/<ac:structured-macro[^>]*ac:name="code"[^>]*>.*?<ac:plain-text-body>(.*?)<\/ac:plain-text-body>.*?<\/ac:structured-macro>/si',
			'<pre>$1</pre>',
			$html
		) ?? $html;

		// <ac:structured-macro ac:name="info/note/warning/tip"> → <blockquote>
		$html = preg_replace(
			'/<ac:structured-macro[^>]*ac:name="(?:info|note|warning|tip)"[^>]*>(.*?)<\/ac:structured-macro>/si',
			'<blockquote>$1</blockquote>',
			$html
		) ?? $html;

		// <ac:image …><ri:attachment ri:filename="X" /></ac:image> → <img src="X" />
		// Must run BEFORE the generic <ac:*>/<ri:*> stripping so image refs survive.
		$html = preg_replace_callback(
			'/<ac:image([^>]*)>\s*<ri:attachment\s+[^>]*ri:filename="([^"]+)"[^>]*(?:\/>|>[\s\S]*?<\/ri:attachment>)\s*<\/ac:image>/si',
			static function ( array $m ): string {
				$attrs    = $m[1];
				// Storage uses XML entities. Pandoc expects a URL and preserves
				// its escaping in original-image-src. Encode the filename once.
				$filename = rawurlencode( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$imgAttrs = "src=\"$filename\"";
				if ( preg_match( '/ac:alt="([^"]*)"/', $attrs, $a ) ) {
					$imgAttrs .= ' alt="' . htmlspecialchars( $a[1], ENT_QUOTES ) . '"';
				}
				if ( preg_match( '/ac:width="(\d+)"/', $attrs, $w ) ) {
					$imgAttrs .= ' width="' . $w[1] . '"';
				}
				if ( preg_match( '/ac:height="(\d+)"/', $attrs, $h ) ) {
					$imgAttrs .= ' height="' . $h[1] . '"';
				}
				return "<img $imgAttrs />";
			},
			$html
		) ?? $html;

		// <ac:image …><ri:url ri:value="URL" /></ac:image> → <img src="URL" />
		$html = preg_replace_callback(
			'/<ac:image([^>]*)>\s*<ri:url\s+[^>]*ri:value="([^"]+)"[^>]*(?:\/>|>[\s\S]*?<\/ri:url>)\s*<\/ac:image>/si',
			static function ( array $m ): string {
				$attrs    = $m[1];
				$url      = htmlspecialchars( $m[2], ENT_QUOTES );
				$imgAttrs = "src=\"$url\"";
				if ( preg_match( '/ac:alt="([^"]*)"/', $attrs, $a ) ) {
					$imgAttrs .= ' alt="' . htmlspecialchars( $a[1], ENT_QUOTES ) . '"';
				}
				if ( preg_match( '/ac:width="(\d+)"/', $attrs, $w ) ) {
					$imgAttrs .= ' width="' . $w[1] . '"';
				}
				if ( preg_match( '/ac:height="(\d+)"/', $attrs, $h ) ) {
					$imgAttrs .= ' height="' . $h[1] . '"';
				}
				return "<img $imgAttrs />";
			},
			$html
		) ?? $html;

		// Strip remaining <ac:*> and <ri:*> tags (pass their inner text through).
		$html = preg_replace( '/<\/?ac:[^>]*>/si', '', $html ) ?? $html;
		$html = preg_replace( '/<\/?ri:[^>]*>/si', '', $html ) ?? $html;

		return $html;
	}

	/**
	 * Build the target MediaWiki page title from the Confluence page title and prefix.
	 *
	 * The prefix may take one of these forms:
	 *  - ''               → plain title: "PageTitle"
	 *  - 'sub'            → slash-separated: "sub/PageTitle"
	 *  - 'sub/'           → trailing slash kept: "sub/PageTitle"
	 *  - 'aa_'            → trailing separator used as-is: "aa_PageTitle"
	 *  - 'Namespace:'     → namespace only: "Namespace:PageTitle"
	 *  - 'Namespace:sub'  → namespace + sub-prefix: "Namespace:sub/PageTitle"
	 *  - 'Namespace:sub_' → namespace + separator prefix: "Namespace:sub_PageTitle"
	 *
	 * When the prefix (or sub-prefix after the namespace colon) ends with a
	 * non-alphanumeric character, that character serves as the separator and
	 * no extra slash is inserted.  When it ends with a letter or digit a
	 * forward slash is added automatically (backward-compatible behaviour).
	 */
	private function buildPageTitle( string $confluenceTitle, string $prefix ): string {
		if ( $prefix === '' ) {
			$title = $confluenceTitle;
		} else {
			$colonPos = strpos( $prefix, ':' );
			if ( $colonPos !== false ) {
				// Namespace-aware prefix: split on the first colon.
				$nsName = substr( $prefix, 0, $colonPos );
				$rest   = substr( $prefix, $colonPos + 1 );
				if ( $rest === '' ) {
					// "Namespace:" form – page goes directly into the namespace.
					$title = $nsName . ':' . $confluenceTitle;
				} else {
					// "Namespace:subprefix" form.
					$sep   = self::prefixSeparator( $rest );
					$title = $nsName . ':' . $rest . $sep . $confluenceTitle;
				}
			} else {
				// Plain prefix: honour any trailing separator character.
				$sep   = self::prefixSeparator( $prefix );
				$title = $prefix . $sep . $confluenceTitle;
			}
		}

		// MediaWiki page titles must not be longer than 255 bytes (not characters).
		if ( strlen( $title ) > 255 ) {
			$title = mb_strcut( $title, 0, 255, 'UTF-8' );
		}
		return $title;
	}

	/**
	 * Return the separator to insert between a prefix segment and a page title.
	 *
	 * If the segment already ends with a non-alphanumeric character (e.g. '/',
	 * '_', '-') that character acts as the separator, so an empty string is
	 * returned.  Otherwise '/' is returned so that a plain-word prefix like
	 * "Confluence/DOCS" becomes "Confluence/DOCS/PageTitle".
	 */
	private static function prefixSeparator( string $prefix ): string {
		return ctype_alnum( substr( $prefix, -1 ) ) ? '/' : '';
	}

	/**
	 * Filter a flat list of Confluence pages by user-supplied patterns.
	 *
	 * Each pattern may be:
	 *  - An exact page title (no wildcard characters): only that page is selected.
	 *  - A subtree pattern "pageName/*": the page whose title exactly matches
	 *    "pageName" is selected together with ALL of its descendants in the
	 *    Confluence hierarchy (direct and indirect children at every level).
	 *  - A glob-style pattern containing '*' or '?' (but not ending with '/*'):
	 *    every page whose title matches the glob is selected (title matching only,
	 *    no automatic descendant expansion).
	 *
	 * @param list<array{id: string, title: string, parentId: string|null}> $allPages
	 * @param string[] $patterns
	 * @return list<array{id: string, title: string, parentId: string|null}>
	 */
	public static function filterPagesByPatterns( array $allPages, array $patterns ): array {
		if ( $allPages === [] || $patterns === [] ) {
			return [];
		}

		// Build lookup and parent→children maps.
		$byId     = [];
		$children = [];
		foreach ( $allPages as $page ) {
			$byId[ $page['id'] ] = $page;
			if ( $page['parentId'] !== null ) {
				$children[ $page['parentId'] ][] = $page['id'];
			}
		}

		/** @var array<string, array{id: string, title: string, parentId: string|null}> $matched id → page */
		$matched = [];

		foreach ( $patterns as $pattern ) {
			$pattern = trim( $pattern );
			if ( $pattern === '' ) {
				continue;
			}

			// "pageName/*" — match pageName exactly and include the full subtree.
			if ( substr( $pattern, -2 ) === '/*' ) {
				$baseName = substr( $pattern, 0, -2 );
				if ( $baseName === '' ) {
					continue;
				}
				foreach ( $allPages as $page ) {
					if ( $page['title'] === $baseName ) {
						$matched[ $page['id'] ] = $page;
						self::collectDescendants( $page['id'], $children, $byId, $matched );
					}
				}
				continue;
			}

			// Glob or exact match — title matching only, no descendant expansion.
			foreach ( $allPages as $page ) {
				if ( fnmatch( $pattern, $page['title'] ) ) {
					$matched[ $page['id'] ] = $page;
				}
			}
		}

		return array_values( $matched );
	}

	/**
	 * Recursively add all descendants of $pageId to $matched.
	 *
	 * @param string                                                                     $pageId   ID of the root page whose descendants to collect
	 * @param array<string, list<string>>                                                $children id → child id list
	 * @param array<string, array{id: string, title: string, parentId: string|null}>     $byId     id → page
	 * @param array<string, array{id: string, title: string, parentId: string|null}>     $matched  id → page (mutated in place)
	 */
	private static function collectDescendants(
		string $pageId,
		array $children,
		array $byId,
		array &$matched
	): void {
		foreach ( $children[ $pageId ] ?? [] as $childId ) {
			if ( !isset( $matched[ $childId ] ) && isset( $byId[ $childId ] ) ) {
				$matched[ $childId ] = $byId[ $childId ];
				self::collectDescendants( $childId, $children, $byId, $matched );
			}
		}
	}

	// -----------------------------------------------------------------------
	// Auto-categorization
	// -----------------------------------------------------------------------

	/**
	 * Create MediaWiki categories that mirror the Confluence page hierarchy.
	 *
	 * For every page that has sub-pages a category is created with the same
	 * name.  The page itself and each of its direct children are added to
	 * that category.  When a child page also has children its own category
	 * page is placed inside the parent category, producing nested categories.
	 *
	 * @param list<array{id: string, title: string, parentId: string|null}> $pages
	 * @param string[] $migratedPages Titles actually saved by this job, keyed by source ID.
	 * @return int Number of category pages created/updated.
	 */
	private function applyCategories(
		array $pages,
		string $targetPrefix,
		MediaWikiServices $services,
		mixed $user,
		array $migratedPages,
		bool $overwrite
	): int {
		// Build lookup maps.
		$pagesById  = [];    // id → page array
		$childrenOf = [];    // parentId → [ childId, … ]
		// Map Confluence page id → wiki page title used during migration.
		$wikiTitles = [];

		foreach ( $pages as $page ) {
			$pagesById[ $page['id'] ] = $page;
			$wikiTitles[ $page['id'] ] = $this->buildPageTitle( $page['title'], $targetPrefix );
			if ( $page['parentId'] !== null && isset( $pagesById[ $page['parentId'] ] ) ) {
				$childrenOf[ $page['parentId'] ][] = $page['id'];
			}
		}

		// Second pass: some children may appear before their parents in the
		// flat list, so re-check parentId links now that all pages are indexed.
		foreach ( $pages as $page ) {
			if (
				$page['parentId'] !== null
				&& isset( $pagesById[ $page['parentId'] ] )
				&& !isset( $childrenOf[ $page['parentId'] ] )
			) {
				$childrenOf[ $page['parentId'] ] = [];
			}
			if (
				$page['parentId'] !== null
				&& isset( $pagesById[ $page['parentId'] ] )
				&& !in_array( $page['id'], $childrenOf[ $page['parentId'] ] ?? [], true )
			) {
				$childrenOf[ $page['parentId'] ][] = $page['id'];
			}
		}

		// Identify parent pages (pages that have at least one child within the space).
		$parentIds = array_keys( $childrenOf );

		if ( $parentIds === [] ) {
			return 0;
		}

		$categorySummary = wfMessage( 'confluencemigration-category-comment' )->text();
		$categoriesCreated = 0;

		foreach ( $parentIds as $parentId ) {
			$parentTitle = $wikiTitles[ $parentId ];
			$categoryTag = "\n[[" . 'Category:' . $parentTitle . ']]';

			// Retain the hierarchy of skipped pages, but never edit them.
			$tagged = false;
			foreach ( array_merge( [ $parentId ], $childrenOf[ $parentId ] ) as $id ) {
				if ( isset( $migratedPages[$id] ) ) {
					$this->appendToPage( $migratedPages[$id], $categoryTag, $services, $user, $categorySummary );
					$tagged = true;
				}
			}
			if ( !$tagged ) {
				continue;
			}

			// Create (or update) the category page.
			$categoryPageTitle = 'Category:' . $parentTitle;
			if ( !$overwrite && Title::newFromText( $categoryPageTitle )?->exists() ) {
				continue;
			}

			// If this parent is itself a child of another parent that also
			// has children, nest the category inside the grandparent category.
			$parentPage   = $pagesById[ $parentId ];
			$grandparent  = $parentPage['parentId'];
			$categoryBody = '';
			if ( $grandparent !== null && isset( $childrenOf[ $grandparent ] ) ) {
				$grandparentTitle = $wikiTitles[ $grandparent ];
				$categoryBody = '[[Category:' . $grandparentTitle . ']]';
			}

			$this->savePage( $categoryPageTitle, $categoryBody, $services, $user, $categorySummary, !$overwrite );
			$categoriesCreated++;
		}

		return $categoriesCreated;
	}

	/**
	 * Append text to an existing wiki page (creates a new revision).
	 *
	 * Skip pages deleted since the migration started.
	 */
	private function appendToPage(
		string $pageTitle,
		string $textToAppend,
		MediaWikiServices $services,
		mixed $user,
		string $summary
	): void {
		$title = Title::newFromText( $pageTitle );
		if ( $title === null || !$title->exists() ) {
			return;
		}

		$wikiPage = $services->getWikiPageFactory()->newFromTitle( $title );
		$content  = $wikiPage->getContent();
		if ( !( $content instanceof \WikitextContent ) ) {
			return;
		}

		$existingText = $content->getText();

		// Avoid adding a duplicate category tag if one is already present.
		if ( str_contains( $existingText, trim( $textToAppend ) ) ) {
			return;
		}

		$newText = $existingText . $textToAppend;
		$this->savePage( $pageTitle, $newText, $services, $user, $summary );
	}

	/**
	 * Save wikitext to a MediaWiki page, creating or overwriting it.
	 *
	 * @throws \RuntimeException If the title is invalid or the save fails.
	 */
	private function savePage(
		string $pageTitle,
		string $wikitext,
		MediaWikiServices $services,
		mixed $user,
		?string $summary = null,
		bool $createOnly = false
	): void {
		$title = Title::newFromText( $pageTitle );
		if ( $title === null ) {
			throw new \RuntimeException( "Invalid page title: $pageTitle" );
		}

		if ( $summary === null ) {
			$summary = wfMessage( 'confluencemigration-history-comment' )->text();
		}

		$wikiPage    = $services->getWikiPageFactory()->newFromTitle( $title );
		$pageUpdater = $wikiPage->newPageUpdater( $user );
		$content     = new \WikitextContent( $wikitext );
		$pageUpdater->setContent( SlotRecord::MAIN, $content );
		$pageUpdater->saveRevision(
			\CommentStoreComment::newUnsavedComment( $summary ),
			EDIT_INTERNAL | ( $createOnly ? EDIT_NEW : 0 )
		);
		if ( !$pageUpdater->wasSuccessful() ) {
			throw new \RuntimeException( "Failed to save page '$pageTitle'." );
		}
	}

	// -----------------------------------------------------------------------
	// Report page
	// -----------------------------------------------------------------------

	/**
	 * Write a migration report to a wiki page.
	 *
	 * @param string[] $migratedPages Titles of successfully migrated pages.
	 * @param string[] $skippedEmpty  Confluence page titles skipped due to empty body.
	 * @param string[] $errors Per-page error messages.
	 * @param string|null $fatalError If set, the migration failed entirely.
	 */
	private function writeReportPage(
		string $spaceKey,
		string $confluenceUrl,
		string $targetPrefix,
		int $migratedCount,
		array $migratedPages,
		array $skippedEmpty,
		array $errors,
		?string $fatalError,
		MediaWikiServices $services,
		mixed $user,
		int $categoriesCreated = 0
	): void {
		$datetime = date( 'Y-m-d H:i:s' );
		$pageTitle = "Migration from Confluence - $datetime";

		$lines = [];
		$lines[] = '== Migration Report ==';
		$lines[] = '';
		$lines[] = "* '''Space Key:''' $spaceKey";
		$lines[] = "* '''Confluence URL:''' $confluenceUrl";
		if ( $targetPrefix !== '' ) {
			$lines[] = "* '''Target Prefix:''' $targetPrefix";
		}
		$lines[] = "* '''Date:''' $datetime";
		$lines[] = '';

		if ( $fatalError !== null ) {
			$lines[] = '=== Fatal Error ===';
			$lines[] = '<div class="error">' . htmlspecialchars( $fatalError ) . '</div>';
		} else {
			$lines[] = "* '''Pages migrated:''' $migratedCount";
			if ( $categoriesCreated > 0 ) {
				$lines[] = "* '''Categories created:''' $categoriesCreated";
			}
			if ( count( $errors ) > 0 ) {
				$lines[] = "* '''Errors:''' " . count( $errors );
				$lines[] = '';
				$lines[] = '=== Errors ===';
				foreach ( $errors as $err ) {
					$lines[] = '* ' . htmlspecialchars( $err );
				}
			} else {
				$lines[] = '';
				$lines[] = 'Migration completed successfully with no errors.';
			}

			if ( count( $migratedPages ) > 0 ) {
				$lines[] = '';
				$lines[] = '=== Migrated pages ===';
				foreach ( $migratedPages as $mp ) {
					$lines[] = '* [[' . $mp . ']]';
				}
			}

			if ( count( $skippedEmpty ) > 0 ) {
				$lines[] = '';
				$lines[] = '=== Skipped (empty body) ===';
				foreach ( $skippedEmpty as $sp ) {
					$lines[] = '* ' . htmlspecialchars( $sp );
				}
			}
		}

		$wikitext = implode( "\n", $lines );

		try {
			$this->savePage( $pageTitle, $wikitext, $services, $user );
		} catch ( \RuntimeException $e ) {
			wfDebugLog( 'PandocUltimateConverter',
				'ConfluenceMigrationJob: failed to write report page: ' . $e->getMessage()
			);
		}
	}

	// -----------------------------------------------------------------------
	// Echo notifications
	// -----------------------------------------------------------------------

	/**
	 * Send an Echo notification to the user when the migration is complete.
	 *
	 * @param string[] $errors Per-page error messages (empty = all succeeded).
	 */
	private function notifyDone( mixed $user, string $spaceKey, int $count, array $errors ): void {
		if ( !class_exists( 'EchoEvent' ) ) {
			return;
		}

		\EchoEvent::create( [
			'type'  => 'confluence-migration-done',
			'title' => Title::newMainPage(),
			'extra' => [
				'spaceKey'      => $spaceKey,
				'migratedCount' => $count,
				'errorCount'    => count( $errors ),
			],
			'agent' => $user,
		] );
	}

	/**
	 * Send an Echo notification to the user when the migration fails entirely.
	 */
	private function notifyError( mixed $user, string $spaceKey, string $errorMessage ): void {
		if ( !class_exists( 'EchoEvent' ) ) {
			return;
		}

		\EchoEvent::create( [
			'type'  => 'confluence-migration-done',
			'title' => Title::newMainPage(),
			'extra' => [
				'spaceKey'      => $spaceKey,
				'migratedCount' => 0,
				'errorCount'    => 1,
				'fatalError'    => $errorMessage,
			],
			'agent' => $user,
		] );
	}
}
