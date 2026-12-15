<?php
/** Local HTTP fixture. Never forwards requests to a real model provider. */
declare( strict_types=1 );

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
header( 'Content-Type: application/json' );
if ( $path === '/health' && $_SERVER['REQUEST_METHOD'] === 'GET' ) {
	echo '{"fixture":"puc-llm"}';
	return;
}
if ( $_SERVER['REQUEST_METHOD'] !== 'POST'
	|| !preg_match( '~^/(openai|claude)/(empty|refusal|truncated|complete)$~D', $path, $match )
) {
	http_response_code( 404 );
	echo '{"error":"Unknown local fixture request"}';
	return;
}
$request = json_decode( file_get_contents( 'php://input' ), true, 512, JSON_THROW_ON_ERROR );
if ( !is_array( $request['messages'] ?? null ) ) {
	http_response_code( 400 );
	echo '{"error":"Missing messages"}';
	return;
}
$record = [ 'path' => $path, 'messages' => $request['messages'] ];
file_put_contents( getenv( 'PUC_LLM_REQUEST_LOG' ), json_encode( $record ) . "\n", FILE_APPEND | LOCK_EX );
[ , $provider, $scenario ] = $match;
$text = $scenario === 'empty' ? " \n\t\u{00a0}" :
	( $scenario === 'complete' ? "== Preserved ==\n\nPolished fixture content.\n[[Main Page]]" :
		'UNSAFE PARTIAL OR REFUSED CONTENT' );
if ( $provider === 'openai' ) {
	$message = [ 'role' => 'assistant', 'content' => $text ];
	if ( $scenario === 'refusal' ) {
		$message['refusal'] = 'Synthetic provider refusal';
	}
	$response = [ 'choices' => [ [
		'finish_reason' => $scenario === 'truncated' ? 'length' : 'stop',
		'message' => $message,
	] ] ];
} else {
	$response = [
		'stop_reason' => [ 'refusal' => 'refusal', 'truncated' => 'max_tokens' ][$scenario] ?? 'end_turn',
		'content' => [ [ 'type' => 'text', 'text' => $text ] ],
	];
}
echo json_encode( $response, JSON_THROW_ON_ERROR );
