<?php
/** Real API/revision regression; run only on a disposable installed wiki. */
declare( strict_types=1 );
require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

class PandocLlmPersistence extends Maintenance {
	private int $checks = 0;

	public function __construct() {
		parent::__construct();
		$this->addOption( 'artifacts', 'Fixture HTTP logs and regression summary', false, true );
	}

	private function check( bool $ok, string $message ): void {
		if ( !$ok ) {
			throw new RuntimeException( $message );
		}
		$this->checks++;
		$this->output( "PASS: $message\n" );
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

	/** Read persisted state from the primary database, avoiding a stale WikiPage object. */
	private function pageState( $services, string $name ): array {
		$title = Title::newFromText( $name );
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->selectRow( 'page', [ 'page_id', 'page_latest' ], [
			'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey(),
		], __METHOD__ );
		if ( !$row ) {
			throw new RuntimeException( 'Fixture page is missing: ' . $name );
		}
		$revision = $services->getRevisionLookup()->getRevisionById( (int)$row->page_latest );
		return [
			'latest' => (int)$row->page_latest,
			'revisions' => (int)$db->selectField( 'revision', 'COUNT(*)', [ 'rev_page' => $row->page_id ], __METHOD__ ),
			'text' => $revision->getContent( SlotRecord::MAIN )->getText(),
		];
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$admin = $services->getUserFactory()->newFromName( 'Admin' );
		$this->check( $admin && $admin->isRegistered(), 'Disposable wiki administrator exists' );
		$run = bin2hex( random_bytes( 6 ) );
		$artifacts = $this->getOption( 'artifacts', sys_get_temp_dir() . '/puc-llm-' . $run );
		if ( !is_dir( $artifacts ) && !mkdir( $artifacts, 0700, true ) ) {
			throw new RuntimeException( 'Cannot create LLM test artifacts directory' );
		}
		$requestLog = $artifacts . '/requests-' . $run . '.jsonl';
		$serverLog = $artifacts . '/server-' . $run . '.log';
		file_put_contents( $requestLog, '' );
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
		if ( !$socket ) {
			throw new RuntimeException( "Cannot allocate fixture port: $error" );
		}
		$address = stream_socket_get_name( $socket, false );
		fclose( $socket );
		$baseUrl = 'http://' . $address;
		$env = array_merge( getenv(), [ 'PUC_LLM_REQUEST_LOG' => $requestLog ] );
		$process = proc_open( [ PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/llm-server.php' ], [
			0 => [ 'pipe', 'r' ], 1 => [ 'file', $serverLog, 'a' ], 2 => [ 'file', $serverLog, 'a' ],
		], $pipes, __DIR__, $env );
		if ( !is_resource( $process ) ) {
			throw new RuntimeException( 'Cannot start local LLM HTTP fixture' );
		}
		fclose( $pipes[0] );
		$settings = [
			'wgPandocUltimateConverter_LlmProvider',
			'wgPandocUltimateConverter_LlmBaseUrl',
			'wgPandocUltimateConverter_LlmApiKey',
		];
		$originalSettings = [];
		foreach ( $settings as $key ) {
			$originalSettings[$key] = $GLOBALS[$key] ?? null;
		}
		try {
			$ready = false;
			$http = stream_context_create( [ 'http' => [ 'timeout' => 0.2 ] ] );
			for ( $i = 0; $i < 100; $i++ ) {
				if ( !proc_get_status( $process )['running'] ) {
					break;
				}
				if ( @file_get_contents( $baseUrl . '/health', false, $http ) === '{"fixture":"puc-llm"}' ) {
					$ready = true;
					break;
				}
				usleep( 50000 );
			}
			$this->check( $ready, 'Local LLM HTTP fixture is ready' );
			$requests = 0;
			foreach ( [ 'openai', 'claude' ] as $provider ) {
				foreach ( [ 'empty', 'refusal', 'truncated', 'complete' ] as $scenario ) {
					$name = 'LLM persistence ' . $run . ' ' . $provider . ' ' . $scenario;
					$original = "== Original ==\nComplete source article $run.\n[[Main Page]]";
					$this->api( $admin, [ 'action' => 'edit', 'title' => $name, 'text' => $original, 'createonly' => true ] );
					$before = $this->pageState( $services, $name );
					$GLOBALS['wgPandocUltimateConverter_LlmProvider'] = $provider;
					$GLOBALS['wgPandocUltimateConverter_LlmBaseUrl'] = "$baseUrl/$provider/$scenario";
					$GLOBALS['wgPandocUltimateConverter_LlmApiKey'] = 'local-fixture-never-a-real-key';
					$caught = null;
					$result = null;
					try {
						$result = $this->api( $admin, [ 'action' => 'pandocllmpolish', 'pagename' => $name ] );
					} catch ( RuntimeException $e ) {
						$caught = $e;
					}
					$records = file( $requestLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
					$this->check( count( $records ) === ++$requests, "$provider/$scenario reaches the real HTTP transport once" );
					$record = json_decode( end( $records ), true, 512, JSON_THROW_ON_ERROR );
					$this->check( $record['path'] === "/$provider/$scenario"
						&& end( $record['messages'] )['content'] === $original,
						"$provider/$scenario sends the complete original article to the local fixture" );
					$after = $this->pageState( $services, $name );
					if ( $scenario === 'complete' ) {
						$this->check( $caught === null && ( $result['pandocllmpolish']['result'] ?? '' ) === 'success',
							"$provider positive control succeeds through the real API" );
						$this->check( $after['latest'] > $before['latest'] && $after['revisions'] === $before['revisions'] + 1
							&& $after['text'] === "== Preserved ==\n\nPolished fixture content.\n[[Main Page]]",
							"$provider positive control persists exactly one complete new revision" );
					} else {
						$expected = $scenario === 'empty' ? 'LLM returned empty wikitext.' :
							( $provider === 'openai' ? 'OpenAI' : 'Claude' ) . ' API did not complete the cleanup.';
						$this->check( $caught !== null && $caught->getMessage() === $expected,
							"$provider/$scenario is rejected for the expected provider response" );
						$this->check( $after === $before,
							"$provider/$scenario preserves the exact stored article, latest revision and revision count" );
					}
				}
			}
			file_put_contents( $artifacts . '/summary-' . $run . '.json', json_encode( [
				'mediawiki' => MW_VERSION, 'php' => PHP_VERSION, 'checks' => $this->checks,
				'http_requests' => $requests, 'status' => 'passed',
			], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n" );
			$this->output( "ALL LLM PERSISTENCE CHECKS PASSED on " . MW_VERSION . "\n" );
		} finally {
			foreach ( $originalSettings as $key => $value ) {
				$GLOBALS[$key] = $value;
			}
			if ( proc_get_status( $process )['running'] ) {
				proc_terminate( $process );
			}
			proc_close( $process );
		}
	}
}
$maintClass = PandocLlmPersistence::class;
require_once RUN_MAINTENANCE_IF_MAIN;
