<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter;

/**
 * HTTP client for the Confluence REST API (v1).
 *
 * Supports both Confluence Cloud (https://*.atlassian.net) and
 * Confluence Server / Data Center (any other HTTPS host).
 *
 * Authentication:
 *  - Cloud:  HTTP Basic Auth — email address + API token.
 *  - Server: HTTP Basic Auth — username + password (when username is provided),
 *            or Bearer token (PAT) — leave the username empty to use a Personal
 *            Access Token with "Authorization: Bearer <token>".
 *
 * The same REST API endpoints work on both variants; only the base path and
 * auth details differ.
 */
class ConfluenceClient {

	/** Number of pages fetched per API request. */
	private const PAGINATION_LIMIT = 50;

	/** Connection / read timeout in seconds for regular API calls. */
	private const TIMEOUT = 30;

	/** Connection / read timeout in seconds for file downloads. */
	private const DOWNLOAD_TIMEOUT = 120;

	private string $baseUrl;
	private string $apiUser;
	private string $apiToken;
	private bool $isCloud;

	/**
	 * @param string $baseUrl   Confluence base URL, e.g. "https://example.atlassian.net"
	 *                          or "https://confluence.example.com".
	 * @param string $apiUser   Email (Cloud) or username (Server). Pass an empty string on
	 *                          Server/Data Center to use PAT Bearer-token authentication.
	 * @param string $apiToken  API token (Cloud), password (Server Basic auth), or Personal
	 *                          Access Token (Server Bearer auth when $apiUser is empty).
	 */
	public function __construct( string $baseUrl, string $apiUser, string $apiToken ) {
		$this->baseUrl  = rtrim( $baseUrl, '/' );
		$this->apiUser  = $apiUser;
		$this->apiToken = $apiToken;
		$this->isCloud  = $this->detectCloud( $baseUrl );
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Detect whether the given URL points to a Confluence Cloud instance.
	 *
	 * Cloud instances are hosted under *.atlassian.net.
	 */
	private function detectCloud( string $url ): bool {
		$host = strtolower( (string)parse_url( $url, PHP_URL_HOST ) );
		return str_ends_with( $host, '.atlassian.net' );
	}

	/**
	 * Return the REST API v1 base URL.
	 *
	 * Cloud adds the "/wiki" prefix before "/rest/api".
	 */
	private function apiBase(): string {
		return $this->isCloud
			? $this->baseUrl . '/wiki/rest/api'
			: $this->baseUrl . '/rest/api';
	}

	/**
	 * Return the value of the Authorization header.
	 *
	 * - Cloud or Server with username: HTTP Basic Auth (Base64 user:token).
	 * - Server without username: Bearer token (Personal Access Token / PAT).
	 */
	private function authHeader(): string {
		if ( !$this->isCloud && $this->apiUser === '' ) {
			// Strip any embedded newlines to prevent HTTP header injection.
			$safeToken = str_replace( [ "\r", "\n" ], '', $this->apiToken );
			return 'Bearer ' . $safeToken;
		}
		return 'Basic ' . base64_encode( $this->apiUser . ':' . $this->apiToken );
	}

	/**
	 * Build an HTTP stream context for use with file_get_contents().
	 *
	 * @param int $timeout Timeout in seconds.
	 */
	private function makeContext( int $timeout ): mixed {
		return stream_context_create( [
			'http' => [
				'method'         => 'GET',
				'header'         => implode( "\r\n", [
					'Authorization: ' . $this->authHeader(),
					'Accept: application/json',
					'X-Atlassian-Token: no-check',
				] ),
				'ignore_errors'  => true,
				'timeout'        => $timeout,
			],
			'ssl'  => [
				'verify_peer'      => true,
				'verify_peer_name' => true,
			],
		] );
	}

	/**
	 * Make an HTTP GET request and return the decoded JSON body.
	 *
	 * @param string               $endpoint Relative path, e.g. "/content".
	 * @param array<string,string> $params   Query-string parameters.
	 * @return array<string,mixed> Decoded JSON object.
	 * @throws \RuntimeException On connection error, HTTP error, or invalid JSON.
	 */
	private function get( string $endpoint, array $params = [] ): array {
		$url = $this->apiBase() . $endpoint;
		if ( $params !== [] ) {
			$url .= '?' . http_build_query( $params );
		}

		[ $statusCode, $body ] = $this->readResponse( $url, $this->makeContext( self::TIMEOUT ) );
		if ( $statusCode === 401 || $statusCode === 403 ) {
			throw new \RuntimeException(
				"Confluence API authentication failed (HTTP $statusCode). " .
				"Check your email/username and API token/password."
			);
		}
		if ( $statusCode < 200 || $statusCode >= 300 ) {
			throw new \RuntimeException( "Confluence API error (HTTP $statusCode): " . substr( $body, 0, 300 ) );
		}

		$data = json_decode( $body, true );
		if ( !is_array( $data ) ) {
			throw new \RuntimeException(
				'Confluence API returned invalid JSON: ' . substr( $body, 0, 200 )
			);
		}

		return $data;
	}

	/**
	 * @param resource $context
	 * @return array{int, string} HTTP status and response body.
	 */
	protected function readResponse( string $url, $context ): array {
		// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions.file_get_contents
		$body = file_get_contents( $url, false, $context );
		if ( $body === false ) {
			throw new \RuntimeException( 'Failed to connect to Confluence.' );
		}
		// phpcs:ignore MediaWiki.NamingConventions.ValidGlobalName.wgPrefix
		return [ $this->parseStatusCode( $http_response_header ?? [] ), $body ];
	}

	/**
	 * Extract the numeric HTTP status code from the response header array.
	 *
	 * @param string[] $headers The $http_response_header pseudo-array.
	 */
	private function parseStatusCode( array $headers ): int {
		// PHP appends a new status line for each followed redirect.
		foreach ( array_reverse( $headers ) as $header ) {
			if ( preg_match( '/^HTTP\/\S+\s+(\d{3})/', $header, $m ) ) {
				return (int)$m[1];
			}
		}
		return 0;
	}

	// -----------------------------------------------------------------------
	// Public API
	// -----------------------------------------------------------------------

	/**
	 * Fetch the IDs and titles of all pages in a Confluence space.
	 *
	 * Handles pagination automatically and returns a flat list.
	 * Each page includes its immediate parent ID (null for top-level pages).
	 *
	 * @param string $spaceKey The Confluence space key (e.g. "DOCS").
	 * @return list<array{id: string, title: string, parentId: string|null}> Pages with id, title, and parentId.
	 * @throws \RuntimeException On API error.
	 */
	public function fetchAllPages( string $spaceKey ): array {
		$pages = [];
		$start = 0;

		do {
			$data = $this->get( '/content', [
				'spaceKey' => $spaceKey,
				'type'     => 'page',
				'start'    => (string)$start,
				'limit'    => (string)self::PAGINATION_LIMIT,
				'expand'   => 'ancestors',
			] );

			$results = $data['results'] ?? [];
			foreach ( $results as $result ) {
				// The ancestors array is ordered from the root to the immediate parent.
				// The last element is the direct parent of this page.
				$ancestors = $result['ancestors'] ?? [];
				$parentId  = $ancestors !== []
					? (string)$ancestors[ count( $ancestors ) - 1 ]['id']
					: null;

				$pages[] = [
					'id'       => (string)$result['id'],
					'title'    => (string)$result['title'],
					'parentId' => $parentId,
				];
			}

			$fetched = count( $results );
			$start  += $fetched;
			// Confluence REST API v1 does not expose a grand "totalSize" field — it
			// only returns the count of results on the current page ("size").  The
			// correct way to detect more pages is to check whether a full page was
			// returned: if we got fewer results than the requested limit, we have
			// reached the end of the result set.
		} while ( $fetched === self::PAGINATION_LIMIT );

		return $pages;
	}

	/**
	 * Fetch the storage-format HTML body of a single Confluence page.
	 *
	 * The "storage format" is Confluence's XHTML-based content representation;
	 * it is the closest input Pandoc can work with for HTML conversion.
	 *
	 * @param string $pageId The Confluence page ID (numeric string).
	 * @return string HTML content in Confluence storage format.
	 * @throws \RuntimeException On API error.
	 */
	public function fetchPageBody( string $pageId ): string {
		$data = $this->get( "/content/$pageId", [
			'expand' => 'body.storage',
		] );

		return (string)( $data['body']['storage']['value'] ?? '' );
	}

	/**
	 * Fetch the list of file attachments for a given Confluence page.
	 *
	 * @param string $pageId The Confluence page ID.
	 * @return list<array{id: string, title: string, downloadUrl: string, mediaType: string}>
	 * @throws \RuntimeException On API error.
	 */
	public function fetchAttachments( string $pageId ): array {
		return iterator_to_array( $this->iterateAttachments( $pageId ), false );
	}

	/**
	 * Stream batches so the job can keep the files from earlier batches if a later request fails.
	 *
	 * @return \Generator<int, array{id: string, title: string, downloadUrl: string, mediaType: string}>
	 */
	public function iterateAttachments( string $pageId ): \Generator {
		$start = 0;
		$seen = [];
		$base = $this->isCloud ? $this->baseUrl . '/wiki' : $this->baseUrl;
		do {
			$data = $this->get( "/content/$pageId/child/attachment", [
				'start' => (string)$start,
				'limit' => (string)self::PAGINATION_LIMIT,
			] );
			$results = $data['results'] ?? null;
			if ( !is_array( $results ) ) {
				throw new \RuntimeException( 'Missing Confluence attachment list.' );
			}

			$previousCount = count( $seen );
			foreach ( $results as $result ) {
				if ( !isset( $result['id'], $result['title'] ) ) {
					throw new \RuntimeException( 'Invalid Confluence attachment.' );
				}
				$id = (string)$result['id'];
				if ( isset( $seen[$id] ) ) {
					continue;
				}
				$seen[$id] = true;
				$downloadPath = $result['_links']['download'] ?? '';
				yield [
					'id'          => $id,
					'title'       => (string)$result['title'],
					'downloadUrl' => $downloadPath === '' ? '' : $base . $downloadPath,
					'mediaType'   => (string)( $result['metadata']['mediaType'] ?? 'application/octet-stream' ),
				];
			}

			$fetched = count( $results );
			$start += $fetched;
			$hasNext = !empty( $data['_links']['next'] );
			if ( ( $fetched || $hasNext ) && count( $seen ) === $previousCount ) {
				throw new \RuntimeException( 'Confluence attachment pagination did not advance.' );
			}
		} while ( $hasNext || $fetched === self::PAGINATION_LIMIT );
	}

	/**
	 * Download a file from Confluence (e.g. an attachment) and return its raw bytes.
	 *
	 * The same authentication credentials (Basic or Bearer) are sent with the request.
	 *
	 * @param string $url Absolute URL of the file to download.
	 * @return string Raw file content.
	 * @throws \RuntimeException On download failure.
	 */
	public function downloadFile( string $url ): string {
		$context = stream_context_create( [
			'http' => [
				'method'        => 'GET',
				'header'        => 'Authorization: ' . $this->authHeader(),
				'ignore_errors' => true,
				'timeout'       => self::DOWNLOAD_TIMEOUT,
			],
			'ssl'  => [
				'verify_peer'      => true,
				'verify_peer_name' => true,
			],
		] );

		[ $statusCode, $data ] = $this->readResponse( $url, $context );
		if ( $statusCode < 200 || $statusCode >= 300 ) {
			throw new \RuntimeException( "Failed to download Confluence file (HTTP $statusCode)." );
		}

		return $data;
	}

	/**
	 * Fetch a subset of pages from a Confluence space by their exact titles.
	 *
	 * For each requested title one API call is made (Confluence does not
	 * support bulk title lookup in a single request).  Titles that do not
	 * match any page in the space are silently skipped.
	 *
	 * Note: when importing a large number of pages, prefer {@see fetchAllPages()}
	 * which retrieves all pages in one paginated batch to avoid excessive API calls.
	 *
	 * @param string   $spaceKey The Confluence space key (e.g. "DOCS").
	 * @param string[] $titles   Exact page titles to fetch (may be untrimmed).
	 * @return list<array{id: string, title: string, parentId: string|null}>
	 * @throws \RuntimeException On API error.
	 */
	public function fetchPagesByTitles( string $spaceKey, array $titles ): array {
		$pages = [];

		foreach ( $titles as $title ) {
			$title = trim( $title );
			if ( $title === '' ) {
				continue;
			}

			$data = $this->get( '/content', [
				'spaceKey' => $spaceKey,
				'type'     => 'page',
				'title'    => $title,
				'expand'   => 'ancestors',
				'limit'    => '1',
			] );

			foreach ( $data['results'] ?? [] as $result ) {
				$ancestors = $result['ancestors'] ?? [];
				$parentId  = $ancestors !== []
					? (string)$ancestors[ count( $ancestors ) - 1 ]['id']
					: null;

				$pages[] = [
					'id'       => (string)$result['id'],
					'title'    => (string)$result['title'],
					'parentId' => $parentId,
				];
			}
		}

		return $pages;
	}

	/**
	 * Lightweight connectivity and authentication check.
	 *
	 * Fetches one page from the space to verify that the credentials work
	 * and the space exists.  Throws RuntimeException on failure.
	 *
	 * @param string $spaceKey The Confluence space key.
	 * @throws \RuntimeException On auth failure, bad space key, or network error.
	 */
	public function validateAccess( string $spaceKey ): void {
		$this->get( '/content', [
			'spaceKey' => $spaceKey,
			'type'     => 'page',
			'start'    => '0',
			'limit'    => '1',
		] );
	}

	/**
	 * Returns true when the configured Confluence instance is Cloud-hosted.
	 */
	public function isCloud(): bool {
		return $this->isCloud;
	}
}
