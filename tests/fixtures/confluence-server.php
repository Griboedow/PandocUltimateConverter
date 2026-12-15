<?php
/** Deterministic loopback HTTP service for confluence-regressions.php. */
declare( strict_types=1 );

$configPath = getenv( 'PUC_CONFLUENCE_FIXTURE_FILE' );
if ( !$configPath || !is_readable( $configPath ) ) {
	http_response_code( 500 );
	exit( 'Missing local fixture configuration' );
}
$fixture = json_decode( file_get_contents( $configPath ), true, 512, JSON_THROW_ON_ERROR );
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$method = $_SERVER['REQUEST_METHOD'];
if ( $path === '/__health' && $method === 'GET' ) {
	header( 'Content-Type: application/json' );
	exit( '{"fixture":"puc-confluence"}' );
}

// Store only the auth scheme and comparison result, never credential values.
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$record = [
	'method' => $method,
	'path' => $path,
	'auth_scheme' => explode( ' ', $authorization, 2 )[0],
	'authenticated' => false,
];
$respond = static function ( int $status, $body, string $type = 'application/json' ) use ( &$record, $fixture ): void {
	$record['status'] = $status;
	file_put_contents( $fixture['requestLog'], json_encode( $record, JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND | LOCK_EX );
	http_response_code( $status );
	header( 'Content-Type: ' . $type );
	echo $type === 'application/json' ? json_encode( $body, JSON_THROW_ON_ERROR ) : $body;
	exit;
};

if ( $path === '/llm/refused' ) {
	$record['operation'] = 'llm';
	$record['authenticated'] = hash_equals( 'Bearer ' . $fixture['llmKey'], $authorization );
	$payload = json_decode( file_get_contents( 'php://input' ), true );
	$messages = $payload['messages'] ?? [];
	$last = $messages ? end( $messages ) : [];
	$record['valid_payload'] = is_array( $payload ) && ( $payload['model'] ?? '' ) === 'puc-fixture-model'
		&& ( $last['role'] ?? '' ) === 'user' && str_contains( $last['content'] ?? '', $fixture['llmMarker'] );
	if ( $method !== 'POST' || !$record['authenticated'] || !$record['valid_payload'] ) {
		$respond( 400, [ 'error' => 'Unexpected local LLM request' ] );
	}
	$record['response_kind'] = 'refusal';
	$respond( 200, [ 'choices' => [ [ 'finish_reason' => 'stop', 'message' => [
		'content' => $fixture['refusalMarker'], 'refusal' => 'Synthetic fixture refusal',
	] ] ] ] );
}

if ( $method !== 'GET' ) {
	$respond( 405, [ 'error' => 'GET required' ] );
}
$mode = str_starts_with( $path, '/wiki/' ) ? 'cloud' : 'server';
$record['mode'] = $mode;
$route = $mode === 'cloud' ? substr( $path, 5 ) : $path;
$expected = $mode === 'cloud'
	? 'Basic ' . base64_encode( $fixture['cloudUser'] . ':' . $fixture['cloudToken'] )
	: 'Bearer ' . $fixture['serverToken'];
$record['authenticated'] = hash_equals( $expected, $authorization );
if ( !$record['authenticated'] ) {
	$respond( 401, [ 'error' => 'Synthetic fixture credentials required' ] );
}

if ( $route === '/rest/api/content' ) {
	$space = $_GET['spaceKey'] ?? '';
	$case = $fixture['cases'][$space] ?? null;
	$record += [ 'operation' => 'pages', 'space' => $space, 'start' => (int)( $_GET['start'] ?? 0 ),
		'limit' => (int)( $_GET['limit'] ?? 0 ) ];
	if ( !$case || $case['mode'] !== $mode || ( $_GET['type'] ?? '' ) !== 'page'
		|| ( $_GET['expand'] ?? '' ) !== 'ancestors' || $record['limit'] !== 50 ) {
		$respond( 400, [ 'error' => 'Unexpected page-list request' ] );
	}
	$pages = [];
	foreach ( array_slice( $case['pages'], $record['start'], $record['limit'] ) as $page ) {
		$pages[] = [ 'id' => $page['id'], 'title' => $page['title'],
			'ancestors' => $page['parentId'] === null ? [] : [ [ 'id' => $page['parentId'] ] ] ];
	}
	$respond( 200, [ 'results' => $pages ] );
}

if ( preg_match( '#^/rest/api/content/(\d+)(/child/attachment)?$#', $route, $match ) ) {
	$page = $fixture['pages'][$match[1]] ?? null;
	$record['page'] = $match[1];
	if ( !$page || $page['mode'] !== $mode ) {
		$respond( 404, [ 'error' => 'Unknown fixture page' ] );
	}
	if ( empty( $match[2] ) ) {
		$record['operation'] = 'body';
		if ( ( $_GET['expand'] ?? '' ) !== 'body.storage' ) {
			$respond( 400, [ 'error' => 'Storage body must be requested' ] );
		}
		$respond( 200, [ 'body' => [ 'storage' => [ 'value' => $page['body'] ] ] ] );
	}
	$record += [ 'operation' => 'attachments', 'start' => (int)( $_GET['start'] ?? 0 ),
		'limit' => (int)( $_GET['limit'] ?? 0 ) ];
	if ( $record['limit'] !== 50 || !in_array( $record['start'], [ 0, 50 ], true ) ) {
		$respond( 400, [ 'error' => 'Unexpected attachment pagination' ] );
	}
	$attachments = [];
	foreach ( array_slice( $page['attachments'], $record['start'], $record['limit'] ) as $id ) {
		$file = $fixture['files'][$id];
		$download = '/download/' . $id;
		if ( $file['denied'] ) {
			$download .= '?signature=' . rawurlencode( $fixture['signedMarker'] );
		}
		$attachments[] = [ 'id' => $id, 'title' => $file['name'], '_links' => [ 'download' => $download ] ];
	}
	$next = $record['start'] + count( $attachments );
	$links = $next < count( $page['attachments'] )
		? [ 'next' => '/rest/api/content/' . $match[1] . '/child/attachment?start=' . $next . '&limit=50' ] : [];
	$respond( 200, [ 'results' => $attachments, '_links' => $links ] );
}

if ( preg_match( '#^/download/(\d+)$#', $route, $match ) ) {
	$file = $fixture['files'][$match[1]] ?? null;
	$record += [ 'operation' => 'download', 'attachment' => $match[1] ];
	if ( !$file || $file['mode'] !== $mode ) {
		$respond( 404, [ 'error' => 'Unknown fixture attachment' ] );
	}
	if ( $file['denied'] ) {
		$respond( 403, $fixture['privateBodyMarker'], 'text/plain' );
	}
	$respond( 200, file_get_contents( $file['path'] ), 'image/png' );
}
$respond( 404, [ 'error' => 'Unexpected fixture route' ] );
