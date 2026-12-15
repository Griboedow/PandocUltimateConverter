<?php
/**
 * Scheduling hook for the real MediaWiki repository race test.
 *
 * Only the timing changes: both independent workers finish the native SHA-1
 * lookup before either can upload. SQL, FileBackend, LocalFile and file locks
 * remain MediaWiki's real implementations.
 */
class PandocPipelineBarrierRepo extends LocalRepo {
	private bool $waited = false;

	public function findBySha1( $hash ) {
		$files = parent::findBySha1( $hash );
		$config = json_decode( file_get_contents( getenv( 'PUC_PIPELINE_WORKER' ) ), true );
		if ( !$this->waited && $config['mode'] === 'race' && $hash === $config['sha1'] ) {
			$this->waited = true;
			file_put_contents( $config['ready'] . '.tmp', json_encode( [ 'matches' => count( $files ) ] ) );
			rename( $config['ready'] . '.tmp', $config['ready'] );
			$deadline = microtime( true ) + 45;
			while ( !is_file( $config['release'] ) ) {
				if ( microtime( true ) > $deadline ) {
					throw new RuntimeException( 'Timed out waiting for the upload race barrier' );
				}
				usleep( 10000 );
				clearstatcache( true, $config['release'] );
			}
		}
		return $files;
	}
}
