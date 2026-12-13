<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\PandocUltimateConverter\Tests\Unit;

use MediaWiki\Extension\PandocUltimateConverter\ConfluencePageLinks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfluencePageLinks::class )]
class ConfluencePageLinksTest extends TestCase {
	private ConfluencePageLinks $links;

	protected function setUp(): void {
		$this->links = new ConfluencePageLinks(
			'DOCS',
			[ 'A & B' => 'Handbook/A & B', 'Guide' => 'Category:Guide' ],
			'https://example.test/wiki'
		);
	}

	public function testUsesMappedTitleAndSuppliesMissingLabel(): void {
		$source = '<ac:link><ri:page ri:content-title="A &amp; B" ri:space-key="docs" /></ac:link>';
		$this->assertSame(
			'<a href="Handbook/A_&amp;_B" title="wikilink">A &amp; B</a>',
			$this->links->rewrite( $source )
		);
	}

	public function testPlainTextLabelRemainsLiteralAndNamespaceLinkDoesNotTransclude(): void {
		$source = '<ac:link ac:anchor="Section 2"><ri:page ri:content-title="Guide"/>'
			. '<ac:plain-text-link-body><![CDATA[</ac:link> &nbsp;]]></ac:plain-text-link-body></ac:link>';
		$this->assertSame(
			'<a href=":Category:Guide#Section_2" title="wikilink">&lt;/ac:link&gt; &amp;nbsp;</a>',
			$this->links->rewrite( $source )
		);
	}

	public function testOtherSpaceAndUnselectedPageStayInConfluence(): void {
		$source = '<ac:link><ri:page ri:content-title="Guide" ri:space-key="TEAM" /></ac:link>'
			. '<ac:link><ri:page ri:content-title="A + B"/><ac:link-body>More&nbsp;<em>help</em></ac:link-body></ac:link>';
		$this->assertSame(
			'<a href="https://example.test/wiki/display/TEAM/Guide">Guide</a>'
			. '<a href="https://example.test/wiki/display/DOCS/A+%2B+B">More' . "\u{a0}" . '<em>help</em></a>',
			$this->links->rewrite( $source )
		);
	}

	public function testSkipsCodeAndOtherStorageElements(): void {
		$source = '<ac:structured-macro ac:name="code"><ac:plain-text-body><![CDATA['
			. '<ac:link><ri:page ri:content-title="Guide"/></ac:link>'
			. ']]></ac:plain-text-body></ac:structured-macro>'
			. '<ac:link><ri:attachment ri:filename="diagram.png"><ri:page ri:content-title="Guide"/>'
			. '</ri:attachment></ac:link><ac:image><ri:attachment ri:filename="img.png"/></ac:image>'
			. '<p><a href="https://example.test">Website</a>&nbsp;</p>';
		$this->assertSame( $source, $this->links->rewrite( $source ) );
	}
}
