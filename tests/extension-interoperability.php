<?php
/** Run only on a disposable wiki with Echo and Moderation installed. */
require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Extension\PandocUltimateConverter\Jobs\ConfluenceMigrationJob;
use MediaWiki\Extension\PandocUltimateConverter\PandocWrapper;
use MediaWiki\Extension\PandocUltimateConverter\SpecialPages\SpecialPandocExport;

class PandocInteroperability extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption( 'fixture', 'DOCX fixture', true, true );
	}
	private function check( bool $ok, string $message ): void {
		if ( !$ok ) {
			throw new RuntimeException( $message );
		}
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
		clearstatcache();
		return $api->getResult()->getResultData();
	}
	private function stash( $stash, string $suffix = 'docx' ) {
		$path = sys_get_temp_dir() . '/pandoc-' . bin2hex( random_bytes( 8 ) ) . '.' . $suffix;
		copy( $this->getOption( 'fixture' ), $path );
		try {
			return $stash->stashFile( $path, 'file' );
		} finally {
			unlink( $path );
		}
	}
	private function checkConfluenceCategories( $s, $admin, string $run ): void {
		$parent = 'Manual parent ' . $run;
		$child = 'Imported child ' . $run;
		$other = 'Manual child ' . $run;
		$category = 'Category:' . $parent;
		$manual = [ $parent => 'Local article', $other => 'Local child', $category => 'Local description' ];
		foreach ( $manual + [ $child => 'Imported text' ] as $title => $text ) {
			$this->api( $admin, [ 'action' => 'edit', 'title' => $title, 'text' => $text, 'createonly' => true ] );
		}

		$job = new ConfluenceMigrationJob( Title::newMainPage(), [ 'overwrite' => false ] );
		// A page may appear between the initial existence check and the write.
		$save = new ReflectionMethod( $job, 'savePage' );
		$blocked = false;
		try {
			$save->invoke( $job, $parent, 'Unwanted replacement', $s, $admin, null, true );
		} catch ( RuntimeException $e ) {
			$blocked = true;
		}
		$this->check( $blocked, 'A create-only save rejects an existing page' );
		$pages = [
			[ 'id' => '1', 'title' => $parent, 'parentId' => null ],
			[ 'id' => '2', 'title' => $child, 'parentId' => '1' ],
			[ 'id' => '3', 'title' => $other, 'parentId' => '1' ],
		];
		$apply = new ReflectionMethod( $job, 'applyCategories' );
		$count = $apply->invoke( $job, $pages, '', $s, $admin, [ '2' => $child ], false );
		DeferredUpdates::doUpdates();
		$this->check( $count === 0, 'Existing category not counted as created' );
		$getText = static function ( $title ) use ( $s ) {
			return $s->getWikiPageFactory()->newFromTitle( Title::newFromText( $title ) )->getContent()->getText();
		};
		foreach ( $manual as $title => $text ) {
			$this->check( $getText( $title ) === $text, 'Overwrite disabled preserves ' . $title );
		}
		$this->check( $getText( $child ) === "Imported text\n[[$category]]", 'New child joins its existing category' );
	}
	private function checkMediaImports( $s, $admin, string $run ): void {
		$wrapper = new PandocWrapper( $s->getConfigFactory()->makeConfig( 'PandocUltimateConverter' ), $s, $admin );
		$source = tempnam( sys_get_temp_dir(), 'puc-html-' );
		$name = 'Import-' . $run;
		$dirs = [];
		try {
			file_put_contents( $source, '<p>Article</p><img src="absent-' . $run . '.png">' );
			for ( $i = 0; $i < 2; $i++ ) {
				$output = $wrapper->convertInternal( $source, $name, 'html' );
				$dirs[] = $output['mediaFolder'];
				$this->check( str_contains( $output['text'], 'Article' ) && !str_contains( $output['text'], '[WARNING]' ),
					'Pandoc diagnostics stay out of imported text' );
			}
			$this->check( $dirs[0] !== $dirs[1], 'Same-name conversions have private media folders' );

			$names = [];
			foreach ( $dirs as $index => $dir ) {
				$path = $dir . '/diagram.png';
				$image = imagecreatetruecolor( 2, 1 );
				imagesetpixel( $image, 0, 0, hexdec( substr( $run, 0, 6 ) ) );
				imagesetpixel( $image, 1, 0, hexdec( substr( $run, 6 ) ) ^ $index );
				imagepng( $image, $path );
				$names[] = $wrapper->processImages( $dir, $name )[realpath( $path )];
			}
			$this->check( $names[0] !== $names[1], 'Different files with the same name get separate wiki titles' );
			$repo = $s->getRepoGroup()->getLocalRepo();
			foreach ( $dirs as $index => $dir ) {
				$path = $dir . '/diagram.png';
				$stored = $repo->newFile( Title::makeTitleSafe( NS_FILE, $names[$index] ) );
				$this->check( $stored->getSha1() === FSFile::getSha1Base36FromPath( $path ), 'Original image bytes preserved' );
				$this->check( $wrapper->processImages( $dir, 'Other-' . $name )[realpath( $path )] === $names[$index],
					'Identical content is reused across different imports' );
			}
			$this->checkExport( $admin, $run, $names[0] );
		} finally {
			unlink( $source );
			foreach ( $dirs as $dir ) {
				PandocWrapper::deleteDirectory( $dir );
			}
		}
	}

	private function checkExport( $admin, string $run, string $image ): void {
		$first = "Guide$run/Steps";
		$second = "Guide$run:Steps";
		$alias = lcfirst( $second );
		$this->api( $admin, [ 'action' => 'edit', 'title' => $first,
			'text' => "Alpha [[$second|continue]] [[$alias|next]] [[$alias#Steps]]\n\n"
				. "<nowiki>[[$alias#Steps]]</nowiki>\n\n[[file:$image|thumb|Diagram]]" ] );
		$this->api( $admin, [ 'action' => 'edit', 'title' => $second, 'text' => "== Steps ==\nBeta [[$first|back]]" ] );
		$export = new SpecialPandocExport();
		$file = ( new ReflectionMethod( $export, 'doExport' ) )->invoke( $export, [ $first, $second ], 'html' );
		try {
			$html = file_get_contents( $file );
			$this->check( str_contains( $html, 'src="data:image/png;base64,' ), 'HTML includes local image bytes' );
			$dom = new DOMDocument();
			$dom->loadHTML( $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			$links = [];
			foreach ( $dom->getElementsByTagName( 'a' ) as $link ) {
				$links[$link->textContent] = $link->getAttribute( 'href' );
			}
			$this->check( str_starts_with( $links['continue'], '#' ) && str_starts_with( $links['back'], '#' )
				&& $links['continue'] !== $links['back'], 'Combined export links both chapters' );
			$samePage = Title::newFromText( $alias )->equals( Title::newFromText( $second ) );
			$this->check( $links['next'] === ( $samePage ? $links['continue'] : $alias ),
				'Chapter links honor MediaWiki capitalization' );
			$this->check( $links["$alias#Steps"] === ( $samePage ? '#steps' : "$alias#Steps" ),
				'Unpiped chapter links keep the label and section' );
			$this->check( str_contains( $html, "[[$alias#Steps]]" ), 'Literal links stay unchanged' );
		} finally {
			PandocWrapper::deleteDirectory( dirname( $file ) );
		}
		$file = ( new ReflectionMethod( $export, 'doExportSeparate' ) )->invoke( $export, [ $first, $second ], 'txt' );
		try {
			$zip = new ZipArchive();
			$this->check( $zip->open( $file ) === true && $zip->numFiles === 2, 'ZIP keeps both colliding titles' );
			$this->check( str_contains( $zip->getFromIndex( 0 ), 'Alpha' ) && str_contains( $zip->getFromIndex( 1 ), 'Beta' ),
				'ZIP entries contain the corresponding pages' );
			$zip->close();
		} finally {
			PandocWrapper::deleteDirectory( dirname( $file ) );
		}
	}

	public function execute() {
		$s = MediaWikiServices::getInstance();
		$db = $s->getDBLoadBalancer()->getConnection( DB_PRIMARY );
		$run = substr( bin2hex( random_bytes( 6 ) ), 0, 12 );
		$admin = $s->getUserFactory()->newFromName( 'Admin' );
		$user = $s->getUserFactory()->newFromName( 'Importer' . $run );
		$user->addToDatabase();
		$user->saveSettings();
		$stash = $s->getRepoGroup()->getLocalRepo()->getUploadStash( $user );
		$this->check( !$s->getPermissionManager()->userHasRight( $user, 'delete' ), 'Importer has no delete right' );
		$decisions = [];
		foreach ( [ 'approve', 'reject' ] as $action ) {
			$title = 'Pandoc ' . $action . ' ' . $run;
			$file = $this->stash( $stash, $action === 'approve' ? 'tmp' : 'docx' );
			$key = $file->getFileKey();
			$path = $file->getLocalRefPath();
			$result = $this->api( $user, [ 'action' => 'pandocconvert', 'filekey' => $key,
				'sourcefilename' => 'original.docx', 'pagename' => $title ] );
			$this->check( $result['pandocconvert']['result'] === 'queued', 'Reports pending moderation' );
			$this->check( !Title::newFromText( $title )->exists(), 'Not published before approval' );
			$this->check( !file_exists( $path ), 'Private DOCX removed from disk without delete right' );
			$this->check( !$db->selectField( 'uploadstash', 'us_id', [ 'us_key' => $key ], __METHOD__ ), 'Private DOCX removed from database' );
			$row = $db->selectRow( 'moderation', [ 'mod_id', 'mod_text' ], [ 'mod_title' => str_replace( ' ', '_', $title ) ], __METHOD__ );
			$this->check( $row && strpos( $row->mod_text, 'Preserved text' ) !== false && strpos( $row->mod_text, 'Alpha' ) !== false,
				'Queued document contains body and table' );
			$decisions[] = [ $action, $row->mod_id, $title ];
		}
		// Other users cannot consume or remove someone else's private source.
		$file = $this->stash( $stash );
		$key = $file->getFileKey();
		try {
			$this->api( $admin, [ 'action' => 'pandocconvert', 'filekey' => $key, 'pagename' => 'Wrong owner ' . $run ] );
			throw new RuntimeException( 'Cross-user stash access succeeded' );
		} catch ( UploadStashWrongOwnerException | \MediaWiki\Upload\Exception\UploadStashWrongOwnerException $e ) {
			$this->check( file_exists( $file->getLocalRefPath() ), 'Wrong-owner rejection preserves source' );
		}
		// A normal unmoderated import also cleans up, with a real published revision.
		$adminStash = $s->getRepoGroup()->getLocalRepo()->getUploadStash( $admin );
		$adminFile = $this->stash( $adminStash );
		$result = $this->api( $admin, [ 'action' => 'pandocconvert', 'filekey' => $adminFile->getFileKey(), 'pagename' => 'Published ' . $run ] );
		$this->check( $result['pandocconvert']['result'] === 'success' && !file_exists( $adminFile->getLocalRefPath() ), 'Unmoderated conversion publishes and cleans source' );
		// createonly prevents accidental overwrite and leaves the source available for retry.
		try {
			$this->api( $user, [ 'action' => 'pandocconvert', 'filekey' => $key, 'pagename' => 'Published ' . $run ] );
			throw new RuntimeException( 'Overwrite unexpectedly succeeded' );
		} catch ( \MediaWiki\Api\ApiUsageException $e ) {
			$this->check( file_exists( $file->getLocalRefPath() ), 'Failed save preserves private source for retry' );
		}
		$this->api( $admin, [ 'action' => 'protect', 'title' => 'Published ' . $run,
			'protections' => 'edit=sysop', 'reason' => 'Interop test' ] );
		try {
			$this->api( $user, [ 'action' => 'pandocconvert', 'filekey' => $key,
				'pagename' => 'Published ' . $run, 'forceoverwrite' => true ] );
			throw new RuntimeException( 'Protected page was overwritten' );
		} catch ( \MediaWiki\Api\ApiUsageException $e ) {
			$this->check( file_exists( $file->getLocalRefPath() ), 'Protected page rejects import and retains source' );
		}
		$s->getHookContainer()->register( 'EditFilterMergedContent', static function ( $context, $content, $status ) {
			if ( strpos( $context->getTitle()->getText(), 'Refused ' ) === 0 ) {
				$status->fatal( 'badaccess-group0' );
				return false;
			}
			return true;
		} );
		try {
			$this->api( $user, [ 'action' => 'pandocconvert', 'filekey' => $key,
				'pagename' => 'Refused ' . $run ] );
			throw new RuntimeException( 'Edit filter was bypassed' );
		} catch ( \MediaWiki\Api\ApiUsageException $e ) {
			$this->check( file_exists( $file->getLocalRefPath() ), 'Extension edit filter rejects import and retains source' );
		}
		$stash->removeFile( $key );
		foreach ( $decisions as [ $action, $id, $title ] ) {
			$this->api( $admin, [ 'action' => 'moderation', 'modaction' => $action, 'modid' => $id ] );
			$exists = (bool)$db->selectField( 'page', 'page_id', [ 'page_namespace' => 0,
				'page_title' => str_replace( ' ', '_', $title ) ], __METHOD__ );
			$this->check( $exists === ( $action === 'approve' ), 'Moderator ' . $action . ' works after source cleanup' );
		}
		$this->checkConfluenceCategories( $s, $admin, $run );
		// Invoke the job's actual completion paths, then inspect Echo's rendered API output.
		$job = new ConfluenceMigrationJob( Title::newMainPage(), [] );
		foreach ( [ [ 'notifyDone', [ $user, 'SUCCESS-' . $run, 3, [] ] ],
			[ 'notifyDone', [ $user, 'PARTIAL-' . $run, 2, [ 'failure' ] ] ],
			[ 'notifyError', [ $user, 'ERROR-' . $run, 'Synthetic error' ] ] ] as [ $method, $args ] ) {
			$m = new ReflectionMethod( $job, $method );
			$m->setAccessible( true );
			$m->invokeArgs( $job, $args );
		}
		DeferredUpdates::doUpdates();
		$notifications = $this->api( $user, [ 'action' => 'query', 'meta' => 'notifications',
			'notprop' => 'list', 'notformat' => 'model', 'notlimit' => 50 ] );
		$text = json_encode( $notifications );
		foreach ( [ 'SUCCESS-', 'PARTIAL-', 'ERROR-' ] as $prefix ) {
			$this->check( strpos( $text, $prefix . $run ) !== false, 'Echo rendered and delivered ' . $prefix . 'to job initiator' );
		}
		$this->checkMediaImports( $s, $admin, $run );
		$this->output( "ALL INTEROPERABILITY CHECKS PASSED on " . MW_VERSION . "\n" );
	}
}
$maintClass = PandocInteroperability::class;
require_once RUN_MAINTENANCE_IF_MAIN;
