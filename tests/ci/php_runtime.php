<?php
/** Selected settings from the HTTP process. No environment, secrets or phpinfo. */
$ini = [];
foreach ( [ 'opcache.enable', 'opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size' ] as $key ) {
	$ini[$key] = ini_get( $key );
}
$extensions = get_loaded_extensions();
sort( $extensions );
$status = function_exists( 'opcache_get_status' ) ? opcache_get_status( false ) : false;
header( 'Content-Type: application/json' );
echo json_encode( [
	'pid' => getmypid(),
	'sapi' => PHP_SAPI,
	'php_version' => PHP_VERSION,
	'zend_version' => zend_version(),
	'extensions' => $extensions,
	'ini_loaded_file' => php_ini_loaded_file(),
	'ini_scanned_files' => php_ini_scanned_files(),
	'ini' => $ini,
	'opcache_extension_loaded' => extension_loaded( 'Zend OPcache' ),
	'opcache_enabled' => $status['opcache_enabled'] ?? false,
	'jit' => $status['jit'] ?? null,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
