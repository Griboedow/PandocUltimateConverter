<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\Api;

use ApiBase;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

/**
 * Action API module: action=pandocconfluencejobs
 *
 * Returns pending/in-progress Confluence migration jobs from the MediaWiki job
 * queue for the current user.  Once a job finishes it is removed from the queue,
 * so only queued or running jobs are shown.
 */
class ApiConfluenceJobs extends ApiBase {

	private const JOB_LIMIT = 50;

	/** @inheritDoc */
	public function execute(): void {
		$this->checkUserRightsAny( 'read' );

		$userId = $this->getUser()->getId();
		if ( $userId === 0 ) {
			$this->dieWithError( 'apierror-mustbeloggedin-generic', 'notloggedin' );
		}

		$jobs    = self::fetchPendingJobs( $userId );
		$reports = self::fetchReportPages();

		$this->getResult()->addValue( null, $this->getModuleName(), [
			'jobs'    => $jobs,
			'reports' => $reports,
		] );
	}

	/**
	 * Ownership is stored inside the serialized job_params blob. Iterate newest
	 * first in bounded batches so other users' jobs do not consume the limit.
	 */
	private static function pendingJobRows(): \Generator {
		$services = MediaWikiServices::getInstance();
		// In particular, MediaWiki's SQLite installer puts jobs in a separate
		// database. The main wiki also has a job table, but it stays empty.
		$queues = $services->getMainConfig()->get( 'JobTypeConf' );
		$config = $queues['confluenceMigration'] ?? $queues['default'];
		$server = $config['server'] ?? null;
		if ( isset( $server['type'] ) ) {
			$dbr = $services->getDatabaseFactory()->create( $server['type'], $server );
		} elseif ( isset( $config['cluster'] ) ) {
			$dbr = $services->getDBLoadBalancerFactory()->getExternalLB( $config['cluster'] )
				->getConnection( DB_REPLICA );
		} else {
			$dbr = $services->getConnectionProvider()->getReplicaDatabase();
		}
		$before = null;
		do {
			$query = $dbr->newSelectQueryBuilder()
				->select( [
					'job_id', 'job_params', 'job_timestamp', 'job_attempts',
					'job_token', 'job_token_timestamp',
				] )
				->from( 'job' )
				->where( [ 'job_cmd' => 'confluenceMigration' ] )
				->orderBy( 'job_id', 'DESC' )
				->limit( self::JOB_LIMIT )
				->caller( __METHOD__ );
			if ( $before !== null ) {
				$query->andWhere( $dbr->expr( 'job_id', '<', $before ) );
			}
			$batchSize = 0;
			foreach ( $query->fetchResultSet() as $row ) {
				$batchSize++;
				$before = (int)$row->job_id;
				yield $row;
			}
		} while ( $batchSize === self::JOB_LIMIT );
	}

	/** @return array[] The current user's most recent queued or running migrations. */
	public static function fetchPendingJobs( int $userId ): array {
		if ( $userId <= 0 ) {
			return [];
		}

		$jobs = [];
		foreach ( self::pendingJobRows() as $row ) {
			// Ignore empty or corrupt entries, and legacy jobs without an owner.
			$params = @unserialize( (string)$row->job_params, [ 'allowed_classes' => false ] );
			$owner = is_array( $params ) ? ( $params['userId'] ?? null ) : null;
			if ( $owner !== $userId && $owner !== (string)$userId ) {
				continue;
			}

			// A non-empty job_token means the job runner has claimed it (running).
			$isRunning = ( (string)$row->job_token !== '' );

			$jobs[] = [
				'id'           => (int)$row->job_id,
				'spaceKey'     => $params['spaceKey'] ?? '',
				'confluenceUrl' => $params['confluenceUrl'] ?? '',
				'targetPrefix' => $params['targetPrefix'] ?? '',
				'overwrite'    => !empty( $params['overwrite'] ),
				'status'       => $isRunning ? 'running' : 'queued',
				'attempts'     => (int)$row->job_attempts,
				'queuedAt'     => $row->job_timestamp
					? wfTimestamp( TS_ISO_8601, $row->job_timestamp )
					: null,
				'claimedAt'    => $row->job_token_timestamp
					? wfTimestamp( TS_ISO_8601, $row->job_token_timestamp )
					: null,
			];
			if ( count( $jobs ) === self::JOB_LIMIT ) {
				break;
			}
		}

		return $jobs;
	}

	/**
	 * Fetch wiki pages whose title starts with "Migration from Confluence - ".
	 *
	 * @return array[] Each element has 'title', 'pageId', and 'timestamp'.
	 */
	public static function fetchReportPages(): array {
		$prefix = 'Migration from Confluence - ';
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();

		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title', 'page_touched' ] )
			->from( 'page' )
			->where( [
				'page_namespace' => NS_MAIN,
				$dbr->expr( 'page_title', IExpression::LIKE,
					new LikeValue( str_replace( ' ', '_', $prefix ), $dbr->anyString() )
				),
			] )
			->orderBy( 'page_id', 'DESC' )
			->limit( 50 )
			->caller( __METHOD__ )
			->fetchResultSet();

		$reports = [];
		foreach ( $res as $row ) {
			$title = str_replace( '_', ' ', $row->page_title );
			// Extract the datetime portion from the title.
			$datetime = substr( $title, strlen( $prefix ) );
			$reports[] = [
				'pageId'    => (int)$row->page_id,
				'title'     => $title,
				'datetime'  => $datetime,
				'url'       => Title::newFromText( $title )->getLocalURL(),
				'touched'   => $row->page_touched
					? wfTimestamp( TS_ISO_8601, $row->page_touched )
					: null,
			];
		}

		return $reports;
	}

	/** @inheritDoc */
	public function isReadMode(): bool {
		return true;
	}
}
