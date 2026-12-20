<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

// In process, because each bin/pages run launches PHP three times; PagesCommandTest keeps the runs for publishing, the folder guards and the failures.
#[CoversClass(PageLinks::class)]
final class PageLinksTest extends TestCase
{
    private const array FILES = [
        'index.html' => "<!doctype html>\n",
        'assets/site.css' => "body { color: #111; }\n",
        'assets/theme.js' => "document.documentElement.dataset.theme = 'light';\n",
        'assets/favicon-32.png' => "png\n",
        'assets/js/menu.js' => "menu();\n",
    ];
    private const string HEAD = "<link rel=\"icon\" href=\"assets/favicon-32.png\">\n<script src=\"assets/theme.js\"></script>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";

    public function testOtherQuotedSpellingsAreVersionedAndEverythingElseIsLeftByteForByte(): void
    {
        $left = "<!-- <link rel=\"stylesheet\" href=\"assets/site.css\"> -->\n"
            ."<link data-rel=\"stylesheet\" href=\"assets/site.css\">\n"
            ."<script>var a = '<link rel=\"stylesheet\" href=\"assets/site.css\">';</script>\n"
            ."<textarea><script src=\"assets/theme.js\"></script></textarea>\n"
            ."<script-widget src=\"assets/theme.js\"></script-widget>\n"
            ."<script src=\"assets/theme.js?v=old\"></script>\n"
            ."<link rel=\"stylesheet\" href=\"assets/site.css#top\">\n"
            ."<link rel=stylesheet href=assets/site.css>\n"
            ."<script src=assets/theme.js></script>\n";

        self::assertSame(
            "<!doctype html>\n<link title=\"a>b\" rel='Stylesheet' href='assets/site.css?v=".$this->version('assets/site.css')."'>\n<SCRIPT SRC = \"assets/theme.js?v=".$this->version('assets/theme.js')."\"></SCRIPT>\n".$left,
            $this->versioned("<!doctype html>\n<link title=\"a>b\" rel='Stylesheet' href='assets/site.css'>\n<SCRIPT SRC = \"assets/theme.js\"></SCRIPT>\n".$left),
        );
    }

    public function testALinkToAnAssetThatIsNeitherStylesheetNorScriptKeepsItsPlainPath(): void
    {
        self::assertStringContainsString('<link rel="icon" href="assets/favicon-32.png">', $this->versioned(self::HEAD));
    }

    public function testAScriptInAnAssetSubfolderIsLinkedWithItsVersion(): void
    {
        self::assertSame(
            "<script defer src='assets/js/menu.js?v=".$this->version('assets/js/menu.js')."'></script>\n",
            $this->versioned("<script defer src='assets/js/menu.js'></script>\n"),
        );
    }

    public function testALinkToAFileOutsideTheAssetsKeepsItsPlainPath(): void
    {
        $page = "<!doctype html>\n<link rel=\"stylesheet\" href=\"index.html\">\n<script src=\"https://example.com/x.js\"></script>\n<script src=\"assets/missing.js\"></script>\n";

        self::assertSame($page, $this->versioned($page));
    }

    public function testATagInsideAQuotedValueOfAnotherElementIsPublishedByteForByte(): void
    {
        $attributes = "<!doctype html>\n<div data-example='<script src=\"assets/theme.js\"></script>'></div>\n"
            ."<p title=\"<link rel='stylesheet' href='assets/site.css'>\">text</p>\n";

        self::assertSame(
            $attributes.'<link rel="stylesheet" href="assets/site.css?v='.$this->version('assets/site.css')."\">\n"
            .'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n",
            $this->versioned($attributes."<link rel=\"stylesheet\" href=\"assets/site.css\">\n<script src=\"assets/theme.js\"></script>\n"),
        );
    }

    public function testAClosingTagInsideAQuotedValueOfATextElementDoesNotEndItsText(): void
    {
        $page = "<!doctype html>\n<textarea data-example=\"</textarea>\"><script src=\"assets/theme.js\"></script></textarea>\n"
            ."<title data-x='</title>'><link rel=\"stylesheet\" href=\"assets/site.css\"></title>\n";

        self::assertSame($page.'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n", $this->versioned($page."<script src=\"assets/theme.js\"></script>\n"));
    }

    public function testAnUnquotedValueEndingInASlashDoesNotCloseATextElement(): void
    {
        // HTML reads that slash as part of the value, and a slash before > does not close a text element in HTML either, so the example stays text.
        $page = "<textarea data-path=/docs/><script src=\"assets/theme.js\"></textarea>\n<title/><script src=\"assets/theme.js\"></title>\n";

        self::assertSame(
            $page.'<link rel="stylesheet" href="assets/site.css?v='.$this->version('assets/site.css')."\">\n",
            $this->versioned($page."<link rel=\"stylesheet\" href=\"assets/site.css\">\n"),
        );
    }

    public function testTheRestOfThePageAfterAnUnclosedTextElementIsPublishedByteForByte(): void
    {
        $page = "<!doctype html>\n<textarea>\n<script src=\"assets/theme.js\"></script>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";

        self::assertSame($page, $this->versioned($page));
    }

    public function testTheRestOfThePageAfterAnUnclosedScriptIsPublishedByteForByte(): void
    {
        $body = "const example = '<link rel=\"stylesheet\" href=\"assets/site.css\">';\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";

        self::assertSame("<!doctype html>\n<script src=\"assets/theme.js?v=".$this->version('assets/theme.js')."\">\n".$body, $this->versioned("<!doctype html>\n<script src=\"assets/theme.js\">\n".$body));
    }

    public function testAnUnquotedStylesheetRelStillVersionsAQuotedHref(): void
    {
        $css = $this->version('assets/site.css');

        self::assertSame(
            '<link rel=stylesheet href="assets/site.css?v='.$css."\">\n<link REL = Stylesheet href='assets/site.css?v=".$css."'>\n",
            $this->versioned("<link rel=stylesheet href=\"assets/site.css\">\n<link REL = Stylesheet href='assets/site.css'>\n"),
        );
    }

    public function testAnEndTagWithAttributesIsSkippedWithItsQuotedValues(): void
    {
        $attributes = "<!doctype html>\n<div></div data-example='<script src=\"assets/theme.js\"></script>'>\n";

        self::assertSame($attributes.'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n", $this->versioned($attributes."<script src=\"assets/theme.js\"></script>\n"));
    }

    public function testAnAttributeRightAfterAQuotedValueIsStillRead(): void
    {
        self::assertSame(
            '<link rel="stylesheet"href="assets/site.css?v='.$this->version('assets/site.css')."\">\n<script type='module'src='assets/theme.js?v=".$this->version('assets/theme.js')."'></script>\n",
            $this->versioned("<link rel=\"stylesheet\"href=\"assets/site.css\">\n<script type='module'src='assets/theme.js'></script>\n"),
        );
    }

    public function testASelfClosingSvgTitleDoesNotHideTheLinksAfterIt(): void
    {
        self::assertSame(
            "<svg><title/></svg>\n<link rel=\"stylesheet\" href=\"assets/site.css?v=".$this->version('assets/site.css')."\">\n",
            $this->versioned("<svg><title/></svg>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n"),
        );
    }

    public function testAScriptTagInsideAnSvgCdataSectionIsPublishedByteForByteAndHidesNoLinkAfterIt(): void
    {
        $cdata = "<svg><text><![CDATA[<script src=\"assets/theme.js\">]]></text></svg>\n";

        self::assertSame($cdata.$this->versionedHead(), $this->versioned($cdata.self::HEAD));
    }

    public function testAClosingTagInsideACdataSectionOfAnSvgStyleDoesNotEndItsText(): void
    {
        $cdata = "<svg><style><![CDATA[/* </style><script src=\"assets/theme.js\"> */]]></style></svg>\n";

        self::assertSame($cdata.$this->versionedHead(), $this->versioned($cdata.self::HEAD));
    }

    public function testACdataSectionOutsideSvgAndMathmlIsNoSectionAndHidesNoLink(): void
    {
        $page = "<script>const a=\"<![CDATA[\"</script><link rel=\"stylesheet\" href=\"assets/site.css\"><script>const b=\"]]>\"</script>\n"
            ."<p><![CDATA[ a</p>\n<script src=\"assets/theme.js\"></script>\n<p>]]></p>\n";

        self::assertSame(str_replace(['assets/site.css', 'assets/theme.js'], ['assets/site.css?v='.$this->version('assets/site.css'), 'assets/theme.js?v='.$this->version('assets/theme.js')], $page), $this->versioned($page));
    }

    public function testTenKibibytesOfInlineStyleAndScriptAreReadWithPcresJit(): void
    {
        // JIT stays on, as PHP has it by default, because its stack is what such a page once exhausted.
        self::assertSame('1', ini_get('pcre.jit'), 'this test needs PCRE JIT on');
        $inline = '<style>'.str_repeat(".a { color: #111; }\n", 520)."</style>\n<script>".str_repeat("var a = '<b>';\n", 700)."</script>\n";
        self::assertGreaterThan(10_240, strlen($inline));

        self::assertSame($inline.$this->versionedHead(), $this->versioned($inline.self::HEAD));
    }

    private function version(string $asset): string
    {
        return substr(hash('sha256', self::FILES[$asset]), 0, 8);
    }

    private function versioned(string $page): string
    {
        return new PageLinks(self::FILES)->versioned($page);
    }

    private function versionedHead(): string
    {
        return str_replace(['assets/site.css', 'assets/theme.js'], ['assets/site.css?v='.$this->version('assets/site.css'), 'assets/theme.js?v='.$this->version('assets/theme.js')], self::HEAD);
    }
}
