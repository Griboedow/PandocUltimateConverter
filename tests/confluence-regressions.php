<?php
/**
 * Real HTTP -> ConfluenceMigrationJob -> Pandoc -> FileRepo/revision regression.
 * Run only on a disposable installed wiki. Cloud mode requires the explicit
 * hosts mapping: 127.0.0.1 puc-fixture.atlassian.net. No live services are used.
 *
 * MW_INSTALL_PATH=/path/to/wiki php tests/confluence-regressions.php \
 *     --mode all --artifacts /tmp/puc-confluence-evidence
 */
declare( strict_types=1 );
require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PandocUltimateConverter\Jobs\ConfluenceMigrationJob;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

class PandocConfluenceRegressions extends Maintenance {
	private int $checks = 0;
	private string $run;
	private string $artifacts;
	private array $fixture;
	private array $caseSummaries = [];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Exercise the actual Confluence job with local HTTP and real wiki persistence.' );
		$this->addOption( 'mode', 'all (default), server or cloud; selected modes are never silently skipped', false, true );
		$this->addOption( 'artifacts', 'Directory for HTTP logs, saved reports and regression summary', false, true );
	}

	private function check( bool $ok, string $message, bool $announce = true ): void {
		if ( !$ok ) {
			throw new RuntimeException( $message );
		}
		$this->checks++;
		if ( $announce ) {
			$this->output( "PASS: $message\n" );
		}
	}

	private function api( $user, array $params ): array {
		RequestContext::getMain()->setUser( $user );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user );
		$params['token'] = $user->getEditToken();
		$context->setRequest( new DerivativeRequest( $context->getRequest(), $params, true ) );
		$api = new ApiMain( $context, true );
		$api->execute();
		DeferredUpdates::doUpdates();
		return $api->getResult()->getResultData();
	}

	/** Read persisted state from primary storage, not a cached WikiPage object. */
	private function pageState( $services, string $name ): array {
		$title = Title::newFromText( $name );
		if ( !$title ) {
			throw new RuntimeException( 'Invalid fixture title: ' . $name );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->selectRow( 'page', [ 'page_id', 'page_latest' ], [
			'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey(),
		], __METHOD__ );
		if ( !$row ) {
			throw new RuntimeException( 'Expected stored page is missing: ' . $name );
		}
		$revision = $services->getRevisionLookup()->getRevisionById( (int)$row->page_latest );
		return [
			'latest' => (int)$row->page_latest,
			'revisions' => (int)$db->selectField( 'revision', 'COUNT(*)', [ 'rev_page' => $row->page_id ], __METHOD__ ),
			'text' => $revision->getContent( SlotRecord::MAIN )->getText(),
		];
	}

	private function report( $services, string $prefix, string $label ): string {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->select( 'page', [ 'page_title', 'page_latest' ], [ 'page_namespace' => NS_MAIN ],
			__METHOD__, [ 'ORDER BY' => 'page_latest DESC', 'LIMIT' => 25 ] );
		foreach ( $rows as $row ) {
			if ( !str_starts_with( $row->page_title, 'Migration_from_Confluence_-_' ) ) {
				continue;
			}
			$revision = $services->getRevisionLookup()->getRevisionById( (int)$row->page_latest );
			$text = $revision->getContent( SlotRecord::MAIN )->getText();
			if ( str_contains( $text, "* '''Target Prefix:''' $prefix" ) ) {
				file_put_contents( $this->artifacts . '/' . $label . '-report-' . $this->run . '.wiki', $text );
				return $text;
			}
		}
		throw new RuntimeException( 'Migration report was not persisted for ' . $label );
	}

	private function records(): array {
		return array_map( static fn ( string $line ): array => json_decode( $line, true, 512, JSON_THROW_ON_ERROR ),
			file( $this->fixture['requestLog'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) );
	}

	private function noSecrets( string $text, string $label ): void {
		foreach ( [ 'cloudToken', 'serverToken', 'llmKey', 'signedMarker', 'privateBodyMarker', 'refusalMarker' ] as $key ) {
			$this->check( !str_contains( $text, $this->fixture[$key] ), "$label does not expose $key", false );
		}
		$this->output( "PASS: $label contains no fixture credentials, signed query or private response body\n" );
	}

	/** Create unique, real PNG bytes so FileRepo deduplication cannot fake uploads. */
	private function png( string $path, string $seed ): void {
		$bytes = hash( 'sha256', $seed, true );
		$image = imagecreatetruecolor( 3, 2 );
		for ( $i = 0; $i < 6; $i++ ) {
			$color = imagecolorallocate( $image, ord( $bytes[$i * 3] ), ord( $bytes[$i * 3 + 1] ), ord( $bytes[$i * 3 + 2] ) );
			imagesetpixel( $image, $i % 3, intdiv( $i, 3 ), $color );
		}
		if ( !imagepng( $image, $path ) ) {
			throw new RuntimeException( 'Cannot generate fixture PNG' );
		}
		imagedestroy( $image );
	}

	private function buildFixture( array $modes, string $temporary ): void {
		$this->fixture = [
			'requestLog' => $this->artifacts . '/requests-' . $this->run . '.jsonl',
			'cloudUser' => 'local-fixture@example.test',
			'cloudToken' => 'CLOUD_ONLY_SYNTHETIC_' . $this->run,
			'serverToken' => 'SERVER_ONLY_SYNTHETIC_' . $this->run,
			'llmKey' => 'LLM_ONLY_SYNTHETIC_' . $this->run,
			'signedMarker' => 'PRIVATE_SIGNED_QUERY_' . $this->run,
			'privateBodyMarker' => 'PRIVATE_403_BODY_' . $this->run,
			'refusalMarker' => 'MODEL_REFUSAL_SENTINEL_' . $this->run,
			'llmMarker' => 'Raw first ' . $this->run,
			'cases' => [], 'pages' => [], 'files' => [],
		];
		file_put_contents( $this->fixture['requestLog'], '' );
		foreach ( $modes as $mode ) {
			$base = $mode === 'cloud' ? 10000 : 20000;
			$space = strtoupper( $mode ) . $this->run;
			$parent = 'Parent ' . $mode . ' ' . $this->run;
			$pages = [
				[ 'id' => (string)$base, 'title' => $parent, 'parentId' => null, 'body' => '<p>REMOTE PARENT MUST NOT REPLACE LOCAL TEXT</p>' ],
				[ 'id' => (string)( $base + 2 ), 'title' => 'Manual child ' . $mode . ' ' . $this->run,
					'parentId' => (string)$base, 'body' => '<p>REMOTE CHILD MUST NOT REPLACE LOCAL TEXT</p>' ],
				[ 'id' => (string)( $base + 1 ), 'title' => 'Gallery ' . $mode . ' ' . $this->run,
					'parentId' => (string)$base, 'body' => '<p>Gallery marker ' . $this->run . '</p><p><ac:link ac:anchor="Local section">'
					. '<ri:page ri:content-title="' . $parent . '"/><ac:plain-text-link-body><![CDATA[parent section]]>'
					. '</ac:plain-text-link-body></ac:link></p>' ],
				[ 'id' => (string)( $base + 3 ), 'title' => 'Tail article ' . $mode . ' ' . $this->run,
					'parentId' => (string)$base, 'body' => '<p>Tail marker ' . $this->run . ' proves later-page continuation.</p>' ],
			];
			$attachments = [];
			for ( $i = 1; $i <= 51; $i++ ) {
				$id = (string)( $base + 100 + $i );
				$name = $i === 51 ? 'Plan A & B+100%.png' : sprintf( $i === 50 ? 'denied-%02d.png' : 'image-%02d.png', $i );
				$path = $temporary . '/' . $mode . '-' . $i . '.png';
				$this->png( $path, $this->run . ':' . $mode . ':' . $i );
				$this->fixture['files'][$id] = [ 'mode' => $mode, 'name' => $name, 'path' => $path,
					'index' => $i, 'denied' => $i === 50 ];
				$attachments[] = $id;
				$pages[2]['body'] .= sprintf( '<p>Attachment %02d: <ac:image><ri:attachment ri:filename="%s"/></ac:image></p>',
					$i, htmlspecialchars( $name, ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
			}
			foreach ( $pages as &$page ) {
				$page['mode'] = $mode;
				$page['attachments'] = $page['id'] === (string)( $base + 1 ) ? $attachments : [];
				$this->fixture['pages'][$page['id']] = $page;
			}
			unset( $page );
			$this->fixture['cases'][$space] = [ 'mode' => $mode, 'pages' => $pages ];
		}
		$pages = [];
		for ( $i = 0; $i < 2; $i++ ) {
			$page = [ 'id' => (string)( 30000 + $i ), 'title' => 'Raw ' . ( $i === 0 ? 'first ' : 'second ' ) . $this->run,
				'parentId' => null, 'mode' => 'server', 'attachments' => [],
				'body' => '<p>Raw ' . ( $i === 0 ? 'first ' : 'second ' ) . $this->run . ' with <strong>complete content</strong>.</p>' ];
			$pages[] = $page;
			$this->fixture['pages'][$page['id']] = $page;
		}
		$this->fixture['cases']['LLM' . $this->run] = [ 'mode' => 'server', 'pages' => $pages ];
	}

	private function runAttachmentCase( $services, $user, string $mode, string $baseUrl ): void {
		$space = strtoupper( $mode ) . $this->run;
		$pages = $this->fixture['cases'][$space]['pages'];
		$prefix = 'Puc regression/' . $mode . '/' . $this->run;
		$parentTitle = $prefix . '/' . $pages[0]['title'];
		$category = 'Category:' . $parentTitle;
		$preserved = [];
		foreach ( [ $parentTitle, $prefix . '/' . $pages[1]['title'], $category ] as $name ) {
			$result = $this->api( $user, [ 'action' => 'edit', 'title' => $name, 'createonly' => true,
				'text' => "== Local section ==\nLocal edit $this->run on $name.\nDo not replace this description." ] );
			$this->check( ( $result['edit']['result'] ?? '' ) === 'Success', "$mode creates pre-existing local page $name", false );
			$preserved[$name] = $this->pageState( $services, $name );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$imagesBefore = (int)$db->selectField( 'image', 'COUNT(*)', [], __METHOD__ );
		$recordsBefore = count( $this->records() );
		$job = new ConfluenceMigrationJob( Title::newFromText( $parentTitle ), [
			'confluenceUrl' => $baseUrl, 'spaceKey' => $space, 'targetPrefix' => $prefix,
			'apiUser' => $mode === 'cloud' ? $this->fixture['cloudUser'] : '',
			'apiToken' => $this->fixture[$mode . 'Token'], 'overwrite' => false,
			'categorize' => true, 'llmPolish' => false, 'userId' => $user->getId(),
		] );
		$this->check( $job->run(), "$mode actual migration job completes despite one denied attachment" );
		DeferredUpdates::doUpdates();
		$report = $this->report( $services, $prefix, $mode );
		$this->check( str_contains( $report, "* '''Pages migrated:''' 2" ) && str_contains( $report, "* '''Errors:''' 1" )
			&& substr_count( $report, 'failed to import attachment' ) === 1 && str_contains( $report, 'denied-50.png' ),
			"$mode stored report records two migrated pages and exactly the one HTTP 403 attachment failure" );
		$this->noSecrets( $report, "$mode report" );
		foreach ( $preserved as $name => $before ) {
			$this->check( $this->pageState( $services, $name ) === $before,
				"$mode overwrite=false preserves local text, latest revision and history: $name", false );
		}
		$this->output( "PASS: $mode overwrite=false preserves the existing parent, child and category description\n" );
		$gallery = $this->pageState( $services, $prefix . '/' . $pages[2]['title'] )['text'];
		$tail = $this->pageState( $services, $prefix . '/' . $pages[3]['title'] )['text'];
		file_put_contents( $this->artifacts . '/' . $mode . '-gallery-' . $this->run . '.wiki', $gallery );
		$this->check( str_contains( $gallery, 'Gallery marker ' . $this->run )
			&& str_contains( $tail, 'Tail marker ' . $this->run ), "$mode saves the gallery and the page after the download failure" );
		$this->check( substr_count( $gallery, '[[' . $category . ']]' ) === 1
			&& substr_count( $tail, '[[' . $category . ']]' ) === 1,
			"$mode categorizes both new pages without changing existing pages" );
		$this->check( str_contains( str_replace( '_', ' ', $gallery ), '[[' . $parentTitle . '#Local section|parent section]]' ),
			"$mode preserves the rewritten local page link and section anchor" );

		$repo = $services->getRepoGroup()->getLocalRepo();
		$verified = [];
		foreach ( $pages[2]['attachments'] as $id ) {
			$expected = $this->fixture['files'][$id];
			$pattern = '/Attachment ' . sprintf( '%02d', $expected['index'] ) . ':\s*\[\[File:([^|\]\r\n]+)[^\]]*\]\]/';
			$this->check( (bool)preg_match( $pattern, $gallery, $match ), "$mode attachment $id has a published File reference", false );
			$title = Title::makeTitleSafe( NS_FILE, html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$this->check( $title !== null, "$mode attachment $id has a valid published file title", false );
			$file = $repo->newFile( $title );
			if ( $expected['denied'] ) {
				$this->check( !$file->exists(), "$mode denied attachment does not become an uploaded file", false );
				continue;
			}
			$this->check( $file->exists() && $file->getSha1() === FSFile::getSha1Base36FromPath( $expected['path'] ),
				"$mode attachment $id published reference resolves to the original FileRepo SHA-1", false );
			$this->check( hash_file( 'sha256', $file->getLocalRefPath() ) === hash_file( 'sha256', $expected['path'] ),
				"$mode attachment $id stored original has the exact downloaded bytes", false );
			$verified[] = [ 'attachment' => $id, 'name' => $expected['name'], 'published_file' => $file->getName(),
				'sha1_base36' => $file->getSha1(), 'sha256' => hash_file( 'sha256', $expected['path'] ) ];
		}
		$this->check( count( $verified ) === 50 && (int)$db->selectField( 'image', 'COUNT(*)', [], __METHOD__ ) - $imagesBefore === 50,
			"$mode uploads exactly 50 distinct actual PNGs and verifies all 50 published references and stored bytes" );
		$this->check( end( $verified )['name'] === 'Plan A & B+100%.png',
			"$mode the second batch preserves the escaped Plan A & B+100%.png attachment" );
		file_put_contents( $this->artifacts . '/' . $mode . '-files-' . $this->run . '.json',
			json_encode( $verified, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );

		$records = array_slice( $this->records(), $recordsBefore );
		$lists = array_values( array_filter( $records, static fn ( array $r ): bool =>
			( $r['operation'] ?? '' ) === 'attachments' && ( $r['page'] ?? '' ) === $pages[2]['id'] ) );
		$this->check( array_column( $lists, 'start' ) === [ 0, 50 ] && array_column( $lists, 'limit' ) === [ 50, 50 ],
			"$mode real client reaches the second attachment batch with start=50, limit=50" );
		$downloads = array_values( array_filter( $records, static fn ( array $r ): bool => ( $r['operation'] ?? '' ) === 'download' ) );
		$this->check( count( $downloads ) === 51 && array_column( $downloads, 'status' ) === array_merge( array_fill( 0, 49, 200 ), [ 403, 200 ] ),
			"$mode HTTP trace proves 51 real downloads, one 403, and successful continuation into batch two" );
		$skippedRequests = array_filter( $records, static fn ( array $r ): bool =>
			in_array( $r['page'] ?? '', [ $pages[0]['id'], $pages[1]['id'] ], true ) );
		$this->check( $skippedRequests === [], "$mode does not fetch or alter pre-existing parent and child bodies" );
		foreach ( $records as $record ) {
			$this->check( $record['authenticated'] && $record['auth_scheme'] === ( $mode === 'cloud' ? 'Basic' : 'Bearer' )
				&& ( $mode === 'cloud' ? str_starts_with( $record['path'], '/wiki/' ) : !str_starts_with( $record['path'], '/wiki/' ) ),
				"$mode real transport uses the expected authentication and URL prefix", false );
		}
		$this->output( "PASS: $mode all HTTP requests use the expected authentication and URL prefix\n" );
		$this->caseSummaries[$mode] = [ 'requests' => count( $records ), 'downloads' => count( $downloads ),
			'uploaded_files' => count( $verified ), 'attachment_starts' => array_column( $lists, 'start' ),
			'migrated_pages' => 2, 'report_errors' => 1, 'existing_pages_preserved' => 3 ];
	}

	private function runLlmCase( $services, $user, string $baseUrl ): void {
		$prefix = 'Puc regression/llm/' . $this->run;
		$settings = [ 'LlmProvider' => 'openai', 'LlmBaseUrl' => $baseUrl . '/llm/refused',
			'LlmApiKey' => $this->fixture['llmKey'], 'LlmModel' => 'puc-fixture-model' ];
		$original = [];
		foreach ( $settings as $key => $value ) {
			$global = 'wgPandocUltimateConverter_' . $key;
			$original[$global] = $GLOBALS[$global] ?? null;
			$GLOBALS[$global] = $value;
		}
		try {
			$config = $services->getConfigFactory()->makeConfig( 'PandocUltimateConverter' );
			$this->check( $config->get( 'PandocUltimateConverter_LlmBaseUrl' ) === $baseUrl . '/llm/refused',
				'Background LLM cleanup is explicitly restricted to the loopback fixture' );
			$recordsBefore = count( $this->records() );
			$job = new ConfluenceMigrationJob( Title::newFromText( $prefix ), [
				'confluenceUrl' => $baseUrl, 'spaceKey' => 'LLM' . $this->run, 'targetPrefix' => $prefix,
				'apiUser' => '', 'apiToken' => $this->fixture['serverToken'], 'overwrite' => false,
				'categorize' => false, 'llmPolish' => true, 'userId' => $user->getId(),
			] );
			$this->check( $job->run(), 'Actual background job completes after the local LLM refusal' );
			DeferredUpdates::doUpdates();
			$report = $this->report( $services, $prefix, 'llm' );
			foreach ( $this->fixture['cases']['LLM' . $this->run]['pages'] as $page ) {
				$state = $this->pageState( $services, $prefix . '/' . $page['title'] );
				$this->check( $state['revisions'] === 1 && str_contains( $state['text'], $page['title'] )
					&& str_contains( $state['text'], "'''complete content'''" )
					&& !str_contains( $state['text'], $this->fixture['refusalMarker'] ),
					'Background LLM refusal preserves exactly one complete raw revision: ' . $page['title'] );
			}
			$requests = array_values( array_filter( array_slice( $this->records(), $recordsBefore ),
				static fn ( array $r ): bool => ( $r['operation'] ?? '' ) === 'llm' ) );
			$this->check( count( $requests ) === 1 && $requests[0]['status'] === 200 && $requests[0]['authenticated']
				&& $requests[0]['valid_payload'] && $requests[0]['response_kind'] === 'refusal',
				'The real LLM HTTP call receives a valid refusal once; cleanup is disabled for subsequent pages' );
			$this->check( str_contains( $report, "* '''Pages migrated:''' 2" ) && str_contains( $report, "* '''Errors:''' 1" )
				&& substr_count( $report, 'AI cleanup failed on' ) === 1,
				'Background LLM report records two preserved pages and exactly one cleanup error' );
			$this->noSecrets( $report, 'Background LLM report' );
			$this->caseSummaries['llm_refusal'] = [ 'llm_requests' => 1, 'raw_pages_preserved' => 2,
				'revisions_per_page' => 1, 'report_errors' => 1 ];
		} finally {
			foreach ( $original as $global => $value ) {
				$GLOBALS[$global] = $value;
			}
		}
	}

	public function execute() {
		$mode = $this->getOption( 'mode', 'all' );
		$this->check( in_array( $mode, [ 'all', 'server', 'cloud' ], true ), 'Requested mode is all, server or cloud' );
		$modes = $mode === 'all' ? [ 'server', 'cloud' ] : [ $mode ];
		if ( in_array( 'cloud', $modes, true ) ) {
			$addresses = gethostbynamel( 'puc-fixture.atlassian.net' );
			$this->check( $addresses !== false && $addresses !== [] && array_unique( $addresses ) === [ '127.0.0.1' ],
				'Cloud fixture hostname must resolve exclusively to 127.0.0.1; add the explicit hosts entry before running' );
		}
		$this->check( (bool)ini_get( 'allow_url_fopen' ) && extension_loaded( 'gd' ) && extension_loaded( 'curl' ),
			'Real HTTP streams, PNG generation and LLM cURL transport are available' );
		$services = MediaWikiServices::getInstance();
		$this->run = bin2hex( random_bytes( 6 ) );
		$this->artifacts = $this->getOption( 'artifacts', sys_get_temp_dir() . '/puc-confluence-' . $this->run );
		if ( !is_dir( $this->artifacts ) && !mkdir( $this->artifacts, 0700, true ) ) {
			throw new RuntimeException( 'Cannot create Confluence test artifact directory' );
		}
		$temporary = sys_get_temp_dir() . '/puc-confluence-fixture-' . $this->run;
		if ( !mkdir( $temporary, 0700 ) ) {
			throw new RuntimeException( 'Cannot create Confluence fixture directory' );
		}
		$process = null;
		$status = 'failed';
		$failure = null;
		try {
			$this->buildFixture( $modes, $temporary );
			$configPath = $temporary . '/fixture.json';
			file_put_contents( $configPath, json_encode( $this->fixture, JSON_THROW_ON_ERROR ) );
			$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
			if ( !$socket ) {
				throw new RuntimeException( 'Cannot allocate loopback fixture port: ' . $error );
			}
			$address = stream_socket_get_name( $socket, false );
			fclose( $socket );
			$port = (int)substr( strrchr( $address, ':' ), 1 );
			$baseUrl = 'http://' . $address;
			$serverLog = $this->artifacts . '/server-' . $this->run . '.log';
			$process = proc_open( [ PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/confluence-server.php' ], [
				0 => [ 'pipe', 'r' ], 1 => [ 'file', $serverLog, 'a' ], 2 => [ 'file', $serverLog, 'a' ],
			], $pipes, __DIR__, array_merge( getenv(), [ 'PUC_CONFLUENCE_FIXTURE_FILE' => $configPath ] ) );
			if ( !is_resource( $process ) ) {
				throw new RuntimeException( 'Cannot start local Confluence HTTP fixture' );
			}
			fclose( $pipes[0] );
			$ready = false;
			$http = stream_context_create( [ 'http' => [ 'timeout' => 0.2 ] ] );
			for ( $i = 0; $i < 100; $i++ ) {
				if ( !proc_get_status( $process )['running'] ) {
					break;
				}
				if ( @file_get_contents( $baseUrl . '/__health', false, $http ) === '{"fixture":"puc-confluence"}' ) {
					$ready = true;
					break;
				}
				usleep( 50000 );
			}
			$this->check( $ready, 'Local Confluence HTTP fixture is ready' );
			$user = $services->getUserFactory()->newFromName( 'ConfluenceRegression' . $this->run );
			$user->addToDatabase();
			$user->saveSettings();
			$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
			$this->check( $user->isRegistered() && $user->getEmail() === '', 'Migration user is local, registered and has no email destination' );
			foreach ( $modes as $selected ) {
				$this->runAttachmentCase( $services, $user, $selected,
					$selected === 'cloud' ? 'http://puc-fixture.atlassian.net:' . $port : $baseUrl );
			}
			$this->runLlmCase( $services, $user, $baseUrl );
			$status = 'passed';
			$this->output( 'ALL CONFLUENCE REGRESSION CHECKS PASSED on ' . MW_VERSION . "\n" );
		} catch ( Throwable $e ) {
			$failure = $e->getMessage();
			throw $e;
		} finally {
			if ( is_resource( $process ) ) {
				if ( proc_get_status( $process )['running'] ) {
					proc_terminate( $process );
				}
				for ( $i = 0; $i < 50 && proc_get_status( $process )['running']; $i++ ) {
					usleep( 20000 );
				}
				if ( proc_get_status( $process )['running'] ) {
					proc_terminate( $process, 9 );
				}
				proc_close( $process );
			}
			foreach ( glob( $temporary . '/*' ) ?: [] as $path ) {
				unlink( $path );
			}
			rmdir( $temporary );
			file_put_contents( $this->artifacts . '/summary-' . $this->run . '.json', json_encode( [
				'mediawiki' => MW_VERSION, 'php' => PHP_VERSION, 'mode' => $mode, 'status' => $status,
				'checks' => $this->checks, 'cases' => $this->caseSummaries, 'failure' => $failure,
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		}
	}
}

$maintClass = PandocConfluenceRegressions::class;
require_once RUN_MAINTENANCE_IF_MAIN;
