<?php

/**
 * Check special-page permissions and constructor compatibility on a real wiki.
 *
 * Run with MW_INSTALL_PATH set to a disposable MediaWiki 1.42+ installation
 * that has this extension enabled and an administrator account named Admin:
 * php tests/special-page-compatibility.php [--admin-user Admin]
 */

require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PandocUltimateConverter\Api\ApiConfluenceJobs;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;

class PandocSpecialPageCompatibility extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Check Pandoc special-page compatibility and access restrictions.' );
		$this->addOption( 'admin-user', 'Existing administrator username', false, true );
	}

	private function check( bool $condition, string $message ): void {
		if ( !$condition ) {
			throw new RuntimeException( $message );
		}
	}

	/** Exercise both listing paths with the actual SQLite job table on the disposable wiki. */
	private function checkMigrationJobs( $admin, $anonymous ): void {
		$services = MediaWikiServices::getInstance();
		$queues = $services->getMainConfig()->get( 'JobTypeConf' );
		$server = ( $queues['confluenceMigration'] ?? $queues['default'] )['server'] ?? null;
		$db = isset( $server['type'] )
			? $services->getDatabaseFactory()->create( $server['type'], $server )
			: $services->getConnectionProvider()->getPrimaryDatabase();
		$fixture = [ 'job_cmd' => 'confluenceMigration', 'job_title' => 'PucJobs' . bin2hex( random_bytes( 6 ) ) ];
		$owner = $admin->getId();
		$rows = [];
		// One matching job is older than a full batch of other users' jobs.
		for ( $i = 0; $i <= 53; $i++ ) {
			$params = [ 'spaceKey' => "TEST$i", 'apiToken' => 'never-return' ];
			if ( $i !== 52 ) {
				$params['userId'] = $i === 0 || $i === 53 ? $owner : $owner + 1;
			}
			$rows[] = $fixture + [
				'job_namespace' => NS_MAIN, 'job_params' => serialize( $params ),
				'job_token' => $i === 53 ? 'claimed' : '',
			];
		}
		try {
			$db->newInsertQueryBuilder()->insertInto( 'job' )->rows( $rows )->caller( __METHOD__ )->execute();
			// Check the fixture against the queue actually used by MediaWiki's job runner.
			$queue = $services->getJobQueueGroup()->get( 'confluenceMigration' );
			$this->check( $queue->getSize() >= 53, 'Test rows must be visible to MediaWiki.' );
			$expected = [ 'TEST53', 'TEST0' ];
			foreach ( [ $admin, $anonymous ] as $user ) {
				$page = $services->getSpecialPageFactory()->getPage( 'ConfluenceMigration' );
				$context = new RequestContext();
				$context->setUser( $user );
				$context->setTitle( $page->getPageTitle() );
				$page->setContext( $context );
				$page->execute( null );
				$jobs = $context->getOutput()->getJsConfigVars()['confluenceMigrationJobs'];
				$this->check( array_column( $jobs, 'spaceKey' ) === ( $user->isRegistered() ? $expected : [] ),
					'Initial job list must only show migrations belonging to the current registered user.' );
			}
			$context = new RequestContext();
			$context->setUser( $admin );
			$context->setRequest( new FauxRequest( [ 'action' => 'pandocconfluencejobs' ] ) );
			$api = new ApiMain( $context );
			$api->execute();
			$jobs = $api->getResult()->getResultData( [ 'pandocconfluencejobs', 'jobs' ] );
			$this->check( array_column( $jobs, 'spaceKey' ) === $expected, 'API job list must match the initial view.' );
			$this->check( array_column( $jobs, 'status' ) === [ 'running', 'queued' ], 'Job states must be preserved.' );
			$this->check( !str_contains( json_encode( $jobs ), 'never-return' ), 'Job list must omit credentials.' );
			$this->check( count( ApiConfluenceJobs::fetchPendingJobs( $owner + 1 ) ) === 50, 'Limit applies per user.' );
			$this->output( "PASS: Confluence migration job visibility and pagination\n" );
		} finally {
			$db->newDeleteQueryBuilder()->deleteFrom( 'job' )->where( $fixture )->caller( __METHOD__ )->execute();
		}
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$factory = $services->getSpecialPageFactory();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$admin = $services->getUserFactory()->newFromName( $this->getOption( 'admin-user', 'Admin' ) );
		$this->check( $admin !== null && $admin->isRegistered(), 'Administrator account must exist.' );
		$this->check(
			$services->getPermissionManager()->userHasRight( $admin, 'editinterface' ),
			'Administrator must have the editinterface right.'
		);

		$setting = 'wgPandocUltimateConverter_PandocCustomUserRight';
		$originalRight = $GLOBALS[$setting];
		$originalLimit = $GLOBALS['wgDeprecationReleaseLimit'];
		$GLOBALS['wgDeprecationReleaseLimit'] = false;

		// Fail on the reported constructor warning or deprecated property access,
		// without making this focused regression depend on unrelated MW warnings.
		set_error_handler( static function ( $severity, $message, $file, $line ) {
			if ( $severity === E_USER_DEPRECATED && strpos( $message, 'SpecialPage' ) !== false &&
				( strpos( $message, 'constructor parameters' ) !== false ||
					strpos( $message, 'mRestriction' ) !== false )
			) {
				throw new ErrorException( $message, 0, $severity, $file, $line );
			}
			return false;
		} );

		try {
			$GLOBALS[$setting] = '';
			$this->checkMigrationJobs( $admin, $anonymous );
			foreach ( [ null, '', 'editinterface' ] as $configuredRight ) {
				$GLOBALS[$setting] = $configuredRight;
				$expectedRight = $configuredRight ?? '';
				foreach ( [ 'PandocExport', 'PandocUltimateConverter', 'ConfluenceMigration' ] as $name ) {
					// MediaWiki deduplicates deprecations; each case must observe them.
					MWDebug::clearLog();
					$this->check( $factory->exists( $name ), "$name must be registered." );
					$page = $factory->getPage( $name );
					$this->check( $page !== null, "$name must instantiate." );
					$this->check( $page->getRestriction() === $expectedRight, "$name must retain the configured right." );
					$this->check( $page->isRestricted() === ( $expectedRight !== '' ), "$name restricted listing is incorrect." );

					foreach ( [ 'anonymous' => $anonymous, 'admin' => $admin ] as $label => $user ) {
						$allowed = $expectedRight === '' || $label === 'admin';
						$this->check( $page->userCanExecute( $user ) === $allowed, "$name access is incorrect for $label." );
						$context = new RequestContext();
						$context->setUser( $user );
						$page->setContext( $context );
						$denied = false;
						try {
							$page->checkPermissions();
						} catch ( \PermissionsError | \MediaWiki\Exception\PermissionsError $e ) {
							$denied = true;
						}
						$this->check( $denied === !$allowed, "$name permission enforcement is incorrect for $label." );
					}
					$this->output( 'PASS: ' . $name . ' right=' . var_export( $configuredRight, true ) . "\n" );
				}
			}
		} finally {
			restore_error_handler();
			$GLOBALS[$setting] = $originalRight;
			$GLOBALS['wgDeprecationReleaseLimit'] = $originalLimit;
		}
	}
}

$maintClass = PandocSpecialPageCompatibility::class;
require_once RUN_MAINTENANCE_IF_MAIN;
