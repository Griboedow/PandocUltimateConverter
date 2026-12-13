<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter;

use DOMDocument;
use DOMElement;

/** Translate storage-format page references before the generic ac:/ri: tags are stripped. */
final class ConfluencePageLinks {
	/** @param array<string,string> $targets Selected Confluence titles mapped to their actual wiki titles. */
	public function __construct(
		private string $spaceKey,
		private array $targets,
		private string $baseUrl
	) {
	}

	public function rewrite( string $html ): string {
		// Isolate storage elements without reserializing the whole document.
		$pattern = <<<'REGEX'
			~
			<!\[CDATA\[.*?\]\]>(*SKIP)(*F)     # Leave code samples alone.
			| <ac:link(?=[\s>]) [^>]*?
			  (?: />
			    | > (?: [^<]++ | <!\[CDATA\[.*?\]\]> | <(?!/ac:link>) )*+ </ac:link>
			  )                                 # A literal closing tag inside CDATA is part of the label.
			| <ac:structured-macro\s [^>]* \bac:name=["']anchor["'] [^>]*> .*? </ac:structured-macro>
			~sx
			REGEX;
		return preg_replace_callback(
			$pattern,
			fn ( array $match ): string => $this->rewriteElement( $match[0] ),
			$html
		) ?? $html;
	}

	private function rewriteElement( string $source ): string {
		$doc = new DOMDocument();
		// Storage XHTML can contain named HTML entities such as &nbsp; that XML does not define.
		$fragment = preg_replace_callback(
			'~<!\[CDATA\[.*?\]\]>(*SKIP)(*F)|&[a-zA-Z][a-zA-Z0-9]+;~s',
			static fn ( array $m ): string => htmlspecialchars(
				html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5 ), ENT_QUOTES | ENT_XML1
			),
			$source
		) ?? $source;
		$xml = '<root xmlns:ac="urn:ac" xmlns:ri="urn:ri">' . $fragment . '</root>';
		if ( !$doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			return $source;
		}

		$link = $doc->documentElement->firstChild;
		if ( $link->nodeName === 'ac:structured-macro' ) {
			$name = trim( $link->getElementsByTagNameNS( 'urn:ac', 'parameter' )->item( 0 )?->textContent ?? '' );
			if ( $name === '' ) {
				return $source;
			}
			return '<span id="' . htmlspecialchars( str_replace( ' ', '_', $name ), ENT_QUOTES ) . '"></span>';
		}
		$anchor = $link->getAttribute( 'ac:anchor' );
		$title = '';
		$space = $this->spaceKey;
		$label = '';
		foreach ( $link->childNodes as $child ) {
			if ( !( $child instanceof DOMElement ) ) {
				continue;
			}
			switch ( $child->nodeName ) {
				case 'ri:page':
					$title = $child->getAttribute( 'ri:content-title' );
					$space = $child->getAttribute( 'ri:space-key' ) ?: $this->spaceKey;
					if ( $title === '' ) {
						return $source;
					}
					break;
				case 'ac:plain-text-link-body':
					$label = htmlspecialchars( $child->textContent, ENT_QUOTES );
					break;
				case 'ac:link-body':
					foreach ( $child->childNodes as $node ) {
						$label .= $doc->saveXML( $node );
					}
					break;
				default:
					// An attachment can itself contain a ri:page. It is not a page link.
					return $source;
			}
		}
		if ( $title === '' && $anchor === '' ) {
			return $source;
		}
		if ( trim( $label ) === '' ) {
			$label = htmlspecialchars( $title !== '' ? $title : $anchor, ENT_QUOTES );
		}

		// Only links to selected pages in this space should point at the local wiki.
		$target = $title === '' ? '' : ( $this->targets[$title] ?? null );
		if ( strcasecmp( $space, $this->spaceKey ) !== 0 || $target === null ) {
			$url = $this->baseUrl . '/display/' . rawurlencode( $space ) . '/' . urlencode( $title );
			if ( $anchor !== '' ) {
				$url .= '#' . rawurlencode( $anchor );
			}
			return '<a href="' . htmlspecialchars( $url, ENT_QUOTES ) . '">' . $label . '</a>';
		}
		// A leading colon prevents Category: and File: targets from embedding content.
		if ( str_contains( $target, ':' ) ) {
			$target = ':' . ltrim( $target, ':' );
		}
		if ( $anchor !== '' ) {
			$target .= '#' . $anchor;
		}
		// Pandoc URL-encodes spaces in href attributes. MediaWiki expects underscores.
		$href = htmlspecialchars( str_replace( ' ', '_', $target ), ENT_QUOTES );
		return '<a href="' . $href . '" title="wikilink">' . $label . '</a>';
	}
}
