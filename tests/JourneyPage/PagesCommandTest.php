<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class PagesCommandTest extends TestCase
{
    private const string BIN = __DIR__.'/../../bin';
    private const string FIXTURES = __DIR__.'/Fixtures';
    private const string JOURNEY_PAGE = __DIR__.'/../../docs/journey.md';
    private const string HEAD = "<link rel=\"icon\" href=\"assets/favicon-32.png\">\n<script src=\"assets/theme.js\"></script>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";
    private const array FRONT_PAGE = [
        'index.html' => "<!doctype html>\n<title>Front</title>\n".self::HEAD,
        'team.html' => "<!doctype html>\n<title>Team</title>\n".self::HEAD,
        'assets/site.css' => "body { color: #111; }\n",
        'assets/theme.js' => "document.documentElement.dataset.theme = 'light';\n",
        'assets/favicon-32.png' => "png\n",
    ];
    private const array ASSETS = ['assets/site.css', 'assets/theme.js', 'assets/favicon-32.png'];
    private const array DRAWINGS = ['tokens-by-lane', 'tokens-by-account', 'tokens-per-merge', 'issues-per-day', 'open-issues', 'timeline'];

    private string $root = '';

    public function testThePagesCommandIsExecutable(): void
    {
        self::assertTrue(is_executable(self::BIN.'/pages'));
    }

    public function testItWritesTheHighlightsPageAndTheJourneyPageFromTheRecordedAnswersAndTheUsageFile(): void
    {
        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString('| Clock | done |', $this->site('highlights/index.md'));
        self::assertMatchesRegularExpression('/\| Pull requests merged \| 3 counted \(to \d{4}-\d{2}-\d{2}\) \|/', $this->site('journey/index.md'));
    }

    public function testEveryChartAndTheTimelineIsAnImageOfTheJourneyPageAndLiesBesideIt(): void
    {
        $this->runPages();

        foreach (self::DRAWINGS as $name) {
            self::assertStringContainsString('('.$name.'.svg)', $this->site('journey/index.md'));
            self::assertSame($this->expected($name), $this->site('journey/'.$name.'.svg'));
        }
    }

    public function testTheJourneyPageHoldsNoPathThatOnlyResolvesFromDocs(): void
    {
        $this->runPages();

        self::assertStringNotContainsString('](journey/', $this->site('journey/index.md'));
    }

    public function testTheRepositorysJourneyPageLinksNothingUnderJourneyButTheDrawingsThePagesSiteHolds(): void
    {
        preg_match_all('/\]\(journey\/([^)\s]*)/', (string) file_get_contents(self::JOURNEY_PAGE), $links);

        self::assertNotSame([], $links[1]);

        foreach ($links[1] as $target) {
            self::assertMatchesRegularExpression('/^[^\/]+\.svg$/', $target, 'bin/pages copies only docs/journey/*.svg beside the page, so journey/'.$target.' would not resolve on the site');
            self::assertContains(basename($target, '.svg'), self::DRAWINGS, 'the site holds no drawing journey/'.$target);
        }
    }

    public function testTheTimelineImageTakesThePlaceOfTheMermaidBlockThatPagesCannotRender(): void
    {
        $this->runPages();

        self::assertStringNotContainsString('```mermaid', $this->site('journey/index.md'));
        self::assertStringContainsString("\n![Timeline](timeline.svg)\n", $this->site('journey/index.md'));
    }

    public function testTheHighlightsPageLinksTheJourneyPageRelatively(): void
    {
        $this->runPages();

        self::assertStringStartsWith("# Highlights\n\nHow Intakt was built, with its milestones, token use and issue flow: [the journey](../journey/).\n\nA feature row reads done when every issue and pull request its Where cell names is closed or merged, and in progress when one is open; rows written planned and rows naming none keep their written status.\n\n## Tooling\n", $this->site('highlights/index.md'));
    }

    public function testWithoutAnyIssueStateTheHighlightsPageKeepsEveryStatusAsWrittenAndStatesNoRule(): void
    {
        $this->writeFeatureRows();
        $api = $this->recordingWithoutStates();
        file_put_contents($api.'/'.IssueStates::FILE, '[]');

        $run = $this->runPages($api);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $page = $this->site('highlights/index.md');
        self::assertStringContainsString('| Open | what | done | #14 |', $page);
        self::assertStringContainsString('| Shut | what | in progress | #10 |', $page);
        self::assertStringNotContainsString('A feature row reads', $page);
    }

    public function testWithoutAStateFileTheSiteIsStillBuiltWithEveryStatusAsWritten(): void
    {
        $this->writeFeatureRows();

        $run = $this->runPages($this->recordingWithoutStates());

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $page = $this->site('highlights/index.md');
        self::assertStringContainsString('| Open | what | done | #14 |', $page);
        self::assertStringNotContainsString('A feature row reads', $page);
        self::assertStringContainsString('| Pull requests merged |', $this->site('journey/index.md'));
    }

    public function testWithARecordedIssueStateFileTheHighlightsPageShowsSettledStatuses(): void
    {
        $this->writeFeatureRows();
        $this->runPages(self::FIXTURES.'/api');

        $page = $this->site('highlights/index.md');
        self::assertStringContainsString('| Shut | what | done | #10 |', $page);
        self::assertStringContainsString('| Open | what | in progress | #14 |', $page);
        self::assertStringContainsString('| Planned | what | planned | #10 |', $page);
        self::assertStringContainsString('| Unnamed | what | in progress | T1 |', $page);
    }

    public function testTheAssetsOfTheFrontPageAreCopiedUnchangedToTheSiteRoot(): void
    {
        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());

        foreach (self::ASSETS as $path) {
            self::assertSame(self::FRONT_PAGE[$path], $this->site($path), $path);
        }
    }

    public function testThePublishedPagesLinkTheStylesheetAndTheScriptWithTheHashOfThePublishedFile(): void
    {
        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());

        foreach (['index.html', 'team.html'] as $page) {
            self::assertStringContainsString('<script src="assets/theme.js?v='.$this->version('assets/theme.js').'"></script>', $this->site($page), $page);
            self::assertStringContainsString('<link rel="stylesheet" href="assets/site.css?v='.$this->version('assets/site.css').'">', $this->site($page), $page);
        }
    }

    public function testChangedAssetContentChangesTheVersionInEveryPublishedPage(): void
    {
        $first = $this->runPages();

        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $beforeCss = $this->version('assets/site.css');
        $beforeJs = $this->version('assets/theme.js');
        file_put_contents($this->root.'/docs/pages/assets/site.css', "body { color: #222; }\n");
        file_put_contents($this->root.'/docs/pages/assets/theme.js', "document.documentElement.dataset.theme = 'dark';\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertNotSame($beforeCss, $this->version('assets/site.css'));
        self::assertNotSame($beforeJs, $this->version('assets/theme.js'));

        foreach (['index.html', 'team.html'] as $page) {
            self::assertStringContainsString('assets/theme.js?v='.$this->version('assets/theme.js').'"', $this->site($page), $page);
            self::assertStringContainsString('assets/site.css?v='.$this->version('assets/site.css').'"', $this->site($page), $page);
        }
    }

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
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n<link title=\"a>b\" rel='Stylesheet' href='assets/site.css'>\n<SCRIPT SRC = \"assets/theme.js\"></SCRIPT>\n".$left);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $css = $this->version('assets/site.css');
        $js = $this->version('assets/theme.js');
        self::assertSame("<!doctype html>\n<link title=\"a>b\" rel='Stylesheet' href='assets/site.css?v=".$css."'>\n<SCRIPT SRC = \"assets/theme.js?v=".$js."\"></SCRIPT>\n".$left, $this->site('index.html'));
    }

    public function testATagInsideAQuotedValueOfAnotherElementIsPublishedByteForByte(): void
    {
        $attributes = "<!doctype html>\n<div data-example='<script src=\"assets/theme.js\"></script>'></div>\n"
            ."<p title=\"<link rel='stylesheet' href='assets/site.css'>\">text</p>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $attributes."<link rel=\"stylesheet\" href=\"assets/site.css\">\n<script src=\"assets/theme.js\"></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(
            $attributes.'<link rel="stylesheet" href="assets/site.css?v='.$this->version('assets/site.css')."\">\n"
            .'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n",
            $this->site('index.html'),
        );
    }

    public function testAClosingTagInsideAQuotedValueOfATextElementDoesNotEndItsText(): void
    {
        $page = "<!doctype html>\n<textarea data-example=\"</textarea>\"><script src=\"assets/theme.js\"></script></textarea>\n"
            ."<title data-x='</title>'><link rel=\"stylesheet\" href=\"assets/site.css\"></title>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $page."<script src=\"assets/theme.js\"></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame($page.'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n", $this->site('index.html'));
    }

    public function testTheRestOfThePageAfterAnUnclosedTextElementIsPublishedByteForByte(): void
    {
        $rest = "<textarea>\n<script src=\"assets/theme.js\"></script>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n".$rest);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<!doctype html>\n".$rest, $this->site('index.html'));
    }

    public function testTheRestOfThePageAfterAnUnclosedScriptIsPublishedByteForByte(): void
    {
        $body = "const example = '<link rel=\"stylesheet\" href=\"assets/site.css\">';\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n<script src=\"assets/theme.js\">\n".$body);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<!doctype html>\n<script src=\"assets/theme.js?v=".$this->version('assets/theme.js')."\">\n".$body, $this->site('index.html'));
    }

    public function testAnUnquotedStylesheetRelStillVersionsAQuotedHref(): void
    {
        file_put_contents($this->root.'/docs/pages/index.html', "<link rel=stylesheet href=\"assets/site.css\">\n<link REL = Stylesheet href='assets/site.css'>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $css = $this->version('assets/site.css');
        self::assertSame('<link rel=stylesheet href="assets/site.css?v='.$css."\">\n<link REL = Stylesheet href='assets/site.css?v=".$css."'>\n", $this->site('index.html'));
    }

    public function testAnEndTagWithAttributesIsSkippedWithItsQuotedValues(): void
    {
        $attributes = "<!doctype html>\n<div></div data-example='<script src=\"assets/theme.js\"></script>'>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $attributes."<script src=\"assets/theme.js\"></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame($attributes.'<script src="assets/theme.js?v='.$this->version('assets/theme.js')."\"></script>\n", $this->site('index.html'));
    }

    public function testAnAttributeRightAfterAQuotedValueIsStillRead(): void
    {
        file_put_contents($this->root.'/docs/pages/index.html', "<link rel=\"stylesheet\"href=\"assets/site.css\">\n<script type='module'src='assets/theme.js'></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(
            '<link rel="stylesheet"href="assets/site.css?v='.$this->version('assets/site.css')."\">\n<script type='module'src='assets/theme.js?v=".$this->version('assets/theme.js')."'></script>\n",
            $this->site('index.html'),
        );
    }

    public function testASelfClosingSvgTitleDoesNotHideTheLinksAfterIt(): void
    {
        file_put_contents($this->root.'/docs/pages/index.html', "<svg><title/></svg>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<svg><title/></svg>\n<link rel=\"stylesheet\" href=\"assets/site.css?v=".$this->version('assets/site.css')."\">\n", $this->site('index.html'));
    }

    public function testAScriptTagInsideAnSvgCdataSectionIsPublishedByteForByteAndHidesNoLinkAfterIt(): void
    {
        $cdata = "<svg><text><![CDATA[<script src=\"assets/theme.js\">]]></text></svg>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $cdata.self::HEAD);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringStartsWith($cdata, $this->site('index.html'));
        self::assertStringContainsString('<script src="assets/theme.js?v='.$this->version('assets/theme.js').'">', $this->site('index.html'));
        self::assertStringContainsString('href="assets/site.css?v='.$this->version('assets/site.css').'">', $this->site('index.html'));
    }

    public function testAClosingTagInsideACdataSectionOfAnSvgStyleDoesNotEndItsText(): void
    {
        $cdata = "<svg><style><![CDATA[/* </style><script src=\"assets/theme.js\"> */]]></style></svg>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $cdata.self::HEAD);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringStartsWith($cdata, $this->site('index.html'));
        self::assertStringContainsString('<script src="assets/theme.js?v='.$this->version('assets/theme.js').'">', $this->site('index.html'));
        self::assertStringContainsString('href="assets/site.css?v='.$this->version('assets/site.css').'">', $this->site('index.html'));
    }

    public function testACdataSectionOutsideSvgAndMathmlIsNoSectionAndHidesNoLink(): void
    {
        $page = "<script>const a=\"<![CDATA[\"</script><link rel=\"stylesheet\" href=\"assets/site.css\"><script>const b=\"]]>\"</script>\n"
            ."<p><![CDATA[ a</p>\n<script src=\"assets/theme.js\"></script>\n<p>]]></p>\n";
        file_put_contents($this->root.'/docs/pages/index.html', $page);

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(str_replace(['assets/site.css', 'assets/theme.js'], ['assets/site.css?v='.$this->version('assets/site.css'), 'assets/theme.js?v='.$this->version('assets/theme.js')], $page), $this->site('index.html'));
    }

    public function testTenKibibytesOfInlineStyleAndScriptAreReadWithPcresJit(): void
    {
        $inline = '<style>'.str_repeat(".a { color: #111; }\n", 520)."</style>\n<script>".str_repeat("var a = '<b>';\n", 700)."</script>\n";
        self::assertGreaterThan(10_240, strlen($inline));
        file_put_contents($this->root.'/docs/pages/index.html', $inline.self::HEAD);

        $run = $this->runPages(ini: ['pcre.jit=1']);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringStartsWith($inline, $this->site('index.html'));
        self::assertStringContainsString('href="assets/site.css?v='.$this->version('assets/site.css').'">', $this->site('index.html'));
    }

    public function testAPcreFailureWhileReadingAStylesheetRelFailsTheBuildBeforeAnythingIsWritten(): void
    {
        file_put_contents($this->root.'/docs/pages/index.html', '<link title="'.str_repeat('a', 1_000_001)."\" rel=\"stylesheet\" href=\"assets/site.css\">\n");

        // The limit is set here, so a PHP configured with a higher one still fails on this input.
        $run = $this->runPages(ini: ['pcre.backtrack_limit=1000000', 'pcre.jit=0']);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('cannot version the links of index.html: ', $run->getErrorOutput());
        self::assertSame([], $this->siteFiles());
    }

    #[DataProvider('pageSourceFolders')]
    public function testBuildingIntoThePageSourcesIsRefusedAndLeavesThemUnchanged(string $folder): void
    {
        $run = $this->runPages(folder: $folder);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString($folder.' is or lies inside docs/pages, whose sources the site would overwrite', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertDirectoryDoesNotExist($this->root.'/docs/pages/out');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageSourceFolders(): iterable
    {
        yield 'the folder itself' => ['docs/pages'];
        yield 'a path resolving to it' => ['docs//pages/'];
        yield 'a new folder inside it' => ['docs/pages/out'];
    }

    #[DataProvider('secondPathsToTheSources')]
    public function testAFolderNamingTheSourcesByASecondPathIsRefusedAndLeavesThemUnchanged(string $mounted, string $folder, string $refusal): void
    {
        // On a case-insensitive file system docs/Pages names docs/pages and realpath() keeps that spelling; a bind mount gives Linux such a second path.
        mkdir($this->root.'/alias');
        $probe = new Process(['unshare', '--map-root-user', '--mount', 'mount', '--bind', $mounted, 'alias'], $this->root);
        $probe->run();

        if (!$probe->isSuccessful()) {
            self::markTestSkipped('no mount namespace here to give the sources a second path: '.trim($probe->getErrorOutput()));
        }

        $run = new Process(['unshare', '--map-root-user', '--mount', 'sh', '-c', 'mount --bind "$1" alias && exec "$0" bin/pages "$2" --recorded="$3"', PHP_BINARY, $mounted, $folder, self::FIXTURES.'/api'], $this->root);
        $run->run();

        self::assertSame(1, $run->getExitCode(), $run->getOutput());
        self::assertStringContainsString($refusal, $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertDirectoryDoesNotExist($this->root.'/docs/pages/out');
        self::assertFileDoesNotExist($this->root.'/docs/index.html');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function secondPathsToTheSources(): iterable
    {
        yield 'the page sources' => ['docs/pages', 'alias', 'alias is or lies inside docs/pages'];
        yield 'a new folder inside them' => ['docs/pages', 'alias/out', 'alias/out is or lies inside docs/pages'];
        yield 'the folder holding every source' => ['docs', 'alias', 'lies inside alias, so the build would read what it writes'];
    }

    #[DataProvider('rootFolders')]
    public function testTheRootFolderIsRefusedBeforeAnythingIsWritten(string $folder): void
    {
        $run = $this->runPages(folder: $folder);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString("'".$folder."' names the root folder, which holds the sources: build into a folder below it", $run->getErrorOutput());
        self::assertFileDoesNotExist('/highlights/index.md');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rootFolders(): iterable
    {
        yield 'a slash' => ['/'];
        yield 'slashes' => ['//'];
    }

    public function testAStreamUrlToThePageSourcesIsRefusedAndLeavesThemUnchanged(): void
    {
        $folder = 'file://'.$this->root.'/docs/pages';

        $run = $this->runPages(folder: $folder);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString($folder.' is a stream URL: build into a plain folder path', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
    }

    public function testASiteFileSymlinkedToASourceIsRefusedAndLeavesTheSourceUnchanged(): void
    {
        mkdir($this->root.'/site');
        $source = $this->root.'/docs/pages/index.html';
        self::assertTrue(symlink($source, $this->root.'/site/index.html'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('site/index.html is a symlink, which could lead the write to a source of the site', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($source));
        self::assertSame(['index.html'], $this->siteFiles());
    }

    public function testADanglingSymlinkThatTheBuildsOwnFolderWouldResolveIsRefusedBeforeAnythingIsWritten(): void
    {
        mkdir($this->root.'/site');
        // Resolves to the front page source only once site/assets exists, which the build would make before writing.
        self::assertTrue(symlink('assets/../../docs/pages/index.html', $this->root.'/site/index.html'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('site/index.html is a symlink', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertDirectoryDoesNotExist($this->root.'/site/assets');
    }

    public function testASymlinkedSubfolderOfTheSiteIsRefused(): void
    {
        mkdir($this->root.'/site');
        self::assertTrue(symlink($this->root.'/docs/pages/assets', $this->root.'/site/assets'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('site/assets is a symlink', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['assets/site.css'], file_get_contents($this->root.'/docs/pages/assets/site.css'));
    }

    #[DataProvider('foldersWithDotParts')]
    public function testAFolderThatIsEmptyOrHoldsADotPartIsRefusedBeforeAnythingIsWritten(string $folder): void
    {
        mkdir($this->root.'/site');

        $run = $this->runPages(folder: $folder);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString("'".$folder."' is empty or holds a . or .. part: name the folder without them", $run->getErrorOutput());
        self::assertFileDoesNotExist($this->root.'/index.html');
        self::assertSame([], $this->siteFiles());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foldersWithDotParts(): iterable
    {
        yield 'empty' => [''];
        yield 'the working directory' => ['.'];
        yield 'a dot first' => ['./site'];
        yield 'a dot last' => ['site/.'];
        yield 'a missing folder and back' => ['site/highlights/..'];
        yield 'back and in again' => ['site/../site'];
    }

    public function testASymlinkedFolderAboveTheSiteIsRefused(): void
    {
        mkdir($this->root.'/elsewhere');
        self::assertTrue(symlink($this->root.'/elsewhere', $this->root.'/alias'));

        $run = $this->runPages(folder: 'alias/site');

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('alias is a symlink', $run->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->root.'/elsewhere/site');
    }

    public function testASiteFolderThatIsItselfASymlinkIsRefused(): void
    {
        mkdir($this->root.'/elsewhere');
        self::assertTrue(symlink($this->root.'/elsewhere', $this->root.'/site'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('site is a symlink', $run->getErrorOutput());
        self::assertSame(['.', '..'], scandir($this->root.'/elsewhere'));
    }

    public function testASymlinkedSiteFolderNamedZeroIsRefused(): void
    {
        mkdir($this->root.'/elsewhere');
        self::assertTrue(symlink($this->root.'/elsewhere', $this->root.'/0'));

        $run = $this->runPages(folder: '0');

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('0 is a symlink', $run->getErrorOutput());
        self::assertFileDoesNotExist($this->root.'/elsewhere/index.html');
    }

    public function testASiteFolderNamedZeroIsBuilt(): void
    {
        $run = $this->runPages(folder: '0');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString('assets/site.css?v=', (string) file_get_contents($this->root.'/0/index.html'));
    }

    public function testAnAbsoluteSiteFolderAsTheDeployWorkflowPassesIsBuilt(): void
    {
        $run = $this->runPages(folder: $this->root.'/page');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertFileExists($this->root.'/page/highlights/index.md');
        self::assertStringContainsString('assets/site.css?v=', (string) file_get_contents($this->root.'/page/index.html'));
    }

    public function testAPageSourceSymlinkedToAnOrdinarySiteFileIsRefusedAndTheSiteFileKeepsItsContent(): void
    {
        mkdir($this->root.'/site');
        file_put_contents($this->root.'/site/index.html', self::FRONT_PAGE['index.html']);
        unlink($this->root.'/docs/pages/index.html');
        self::assertTrue(symlink('../../site/index.html', $this->root.'/docs/pages/index.html'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('docs/pages/index.html is a symlink or lies inside site, so the build would read what it writes', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], $this->site('index.html'));
    }

    public function testASourceFolderResolvingIntoTheSiteIsRefusedBeforeAnythingIsWritten(): void
    {
        mkdir($this->root.'/site');
        rename($this->root.'/docs/pages/assets', $this->root.'/site/assets');
        self::assertTrue(symlink('../../site/assets', $this->root.'/docs/pages/assets'));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('lies inside site, so the build would read what it writes', $run->getErrorOutput());
        self::assertFileDoesNotExist($this->root.'/site/index.html');
    }

    public function testASiteFileHardLinkedToASourceIsReplacedAndTheSourceKeepsItsPlainLinks(): void
    {
        mkdir($this->root.'/site');
        $source = $this->root.'/docs/pages/index.html';
        self::assertTrue(link($source, $this->root.'/site/index.html'));

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($source));
        self::assertStringContainsString('assets/site.css?v='.$this->version('assets/site.css'), $this->site('index.html'));
    }

    public function testASiteFileHardLinkedToTheRecordedIssueStatesLeavesTheRecordingUnchanged(): void
    {
        $api = $this->root.'/api';
        new Filesystem()->mirror(self::FIXTURES.'/api', $api);
        $states = (string) file_get_contents($api.'/'.IssueStates::FILE);
        mkdir($this->root.'/site/highlights', recursive: true);
        self::assertTrue(link($api.'/'.IssueStates::FILE, $this->root.'/site/highlights/index.md'));

        $run = $this->runPages($api);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame($states, file_get_contents($api.'/'.IssueStates::FILE));
        self::assertStringStartsWith("# Highlights\n", $this->site('highlights/index.md'));
    }

    public function testTwoHardLinkedSiteAssetsGetTheirOwnContentWhenOnlyOneSourceChanges(): void
    {
        $same = "document.title = 'same';\n";
        file_put_contents($this->root.'/docs/pages/assets/a.js', $same);
        file_put_contents($this->root.'/docs/pages/assets/b.js', $same);
        file_put_contents($this->root.'/docs/pages/index.html', "<script src=\"assets/a.js\"></script><script src=\"assets/b.js\"></script>\n");
        $first = $this->runPages();
        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        unlink($this->root.'/site/assets/b.js');
        self::assertTrue(link($this->root.'/site/assets/a.js', $this->root.'/site/assets/b.js'));
        file_put_contents($this->root.'/docs/pages/assets/a.js', "document.title = 'changed';\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame($same, $this->site('assets/b.js'));
        self::assertSame("document.title = 'changed';\n", $this->site('assets/a.js'));
        self::assertStringContainsString('assets/b.js?v='.$this->version('assets/b.js').'"', $this->site('index.html'));
    }

    public function testTheSourcePagesKeepTheirPlainLinks(): void
    {
        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], (string) file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertSame(self::FRONT_PAGE['team.html'], (string) file_get_contents($this->root.'/docs/pages/team.html'));
    }

    public function testALinkToAnAssetThatIsNeitherStylesheetNorScriptKeepsItsPlainPath(): void
    {
        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString('<link rel="icon" href="assets/favicon-32.png">', $this->site('index.html'));
    }

    public function testAScriptInAnAssetSubfolderIsLinkedWithItsVersion(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/pages/assets/js/menu.js', "menu();\n");
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n<script defer src='assets/js/menu.js'></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString("src='assets/js/menu.js?v=".$this->version('assets/js/menu.js')."'", $this->site('index.html'));
    }

    public function testALinkToAFileOutsideTheAssetsKeepsItsPlainPath(): void
    {
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n<link rel=\"stylesheet\" href=\"team.html\">\n<script src=\"https://example.com/x.js\"></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<!doctype html>\n<link rel=\"stylesheet\" href=\"team.html\">\n<script src=\"https://example.com/x.js\"></script>\n", $this->site('index.html'));
    }

    public function testAnAssetInASubfolderArrivesUnchangedAtItsRelativePath(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/pages/assets/icons/logo.svg', "<svg/>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<svg/>\n", $this->site('assets/icons/logo.svg'));
    }

    public function testAPageBesideTheFrontPageArrivesUnchangedAtTheSiteRootEvenFromACheckoutPathWithBrackets(): void
    {
        // A glob on the checkout path would read [review] as a character class and miss team.html while index.html still arrives.
        rename($this->root, $this->root.'[review]');
        $this->root .= '[review]';
        new Filesystem()->dumpFile($this->root.'/docs/pages/team.html', "<!doctype html>\n<title>Team</title>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<!doctype html>\n<title>Team</title>\n", $this->site('team.html'));
        self::assertSame($this->expected('timeline'), $this->site('journey/timeline.svg'));
    }

    public function testAMissingFrontPageSourceExitsNamingTheFileAndWritesNoIndexHtml(): void
    {
        unlink($this->root.'/docs/pages/index.html');

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('cannot read '.$this->root.'/docs/pages/index.html', $run->getErrorOutput());
        self::assertSame([], $this->siteFiles());
    }

    public function testAFolderHoldingAnOldRootIndexMdIsRefusedBeforeAnythingIsWritten(): void
    {
        mkdir($this->root.'/site');
        file_put_contents($this->root.'/site/index.md', "# old\n");

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('the front page replaces it: remove it or build into a fresh folder', $run->getErrorOutput());
        self::assertSame(['index.md'], $this->siteFiles());
        self::assertSame("# old\n", $this->site('index.md'));
    }

    public function testTheSiteHoldsOnlyThePagesAndTheirDrawings(): void
    {
        $this->runPages();

        $expected = [...array_keys(self::FRONT_PAGE), 'highlights/index.md', 'journey/index.md', ...array_map(static fn (string $name): string => 'journey/'.$name.'.svg', self::DRAWINGS)];
        sort($expected);
        self::assertSame($expected, $this->siteFiles());
    }

    public function testASecondRunWithTheSameInputsChangesNothing(): void
    {
        $this->runPages();
        $first = array_map($this->site(...), $this->siteFiles());

        $second = $this->runPages();

        self::assertSame($first, array_map($this->site(...), $this->siteFiles()));
        self::assertStringEndsWith("site is current\n", $second->getOutput());
    }

    public function testAFailingJourneyRunExitsWithoutWritingTheSite(): void
    {
        $run = $this->runPages($this->root.'/no-recording');

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('no recorded answer issues.json', $run->getErrorOutput());
        self::assertSame([], $this->siteFiles());
    }

    public function testAFailingHighlightsRunExitsWithoutRunningTheJourney(): void
    {
        file_put_contents($this->root.'/docs/highlights.d/2-broken.md', "| Clock | done |\n");

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertSame([], $this->siteFiles());
        self::assertSame([], glob($this->root.'/docs/journey/*.svg'));
    }

    public function testAMissingFolderIsAUsageError(): void
    {
        $run = new Process([PHP_BINARY, 'bin/pages', '--recorded=x'], $this->root);
        $run->run();

        self::assertSame(2, $run->getExitCode());
        self::assertSame("usage: bin/pages <folder> [--recorded=<folder with the recorded API answers>]\n", $run->getErrorOutput());
    }

    protected function setUp(): void
    {
        // Resolved, so an absolute site folder holds no symlink when the temporary folder lies behind one (/tmp on macOS).
        $this->root = realpath(sys_get_temp_dir()).'/intakt-pages-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->root.'/docs/journey', $this->root.'/docs/highlights.d']);

        foreach (['pages', 'highlights', 'journey'] as $command) {
            $files->copy(self::BIN.'/'.$command, $this->root.'/bin/'.$command);
        }

        $files->symlink((string) realpath(__DIR__.'/../../vendor'), $this->root.'/vendor');

        foreach (self::FRONT_PAGE as $path => $content) {
            $files->dumpFile($this->root.'/docs/pages/'.$path, $content);
        }

        $files->copy(self::FIXTURES.'/journey.md', $this->root.'/docs/journey.md');
        $files->copy(self::FIXTURES.'/usage.jsonl', $this->root.'/docs/journey/usage.jsonl');
        $files->dumpFile($this->root.'/docs/highlights.d/layout.md', "# Highlights\n\n## Tooling\n\n| Feature | Status |\n|---|---|\n");
        $files->dumpFile($this->root.'/docs/highlights.d/1-clock.md', "## Tooling\n| Clock | done |\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function writeFeatureRows(): void
    {
        $rows = "## Tooling\n| Shut | what | in progress | #10 |\n| Open | what | done | #14 |\n| Planned | what | planned | #10 |\n| Unnamed | what | in progress | T1 |\n";
        new Filesystem()->dumpFile($this->root.'/docs/highlights.d/2-rows.md', $rows);
    }

    private function recordingWithoutStates(): string
    {
        $api = $this->root.'/api-without-states';
        new Filesystem()->mirror(self::FIXTURES.'/api', $api);
        unlink($api.'/'.IssueStates::FILE);

        return $api;
    }

    /**
     * @param list<string> $ini
     */
    private function runPages(string $recorded = self::FIXTURES.'/api', string $folder = 'site', array $ini = []): Process
    {
        $settings = array_merge(...array_map(static fn (string $setting): array => ['-d', $setting], $ini));
        $process = new Process([PHP_BINARY, ...$settings, 'bin/pages', $folder, '--recorded='.$recorded], $this->root);
        $process->run();

        return $process;
    }

    private function site(string $path): string
    {
        return (string) file_get_contents($this->root.'/site/'.$path);
    }

    /**
     * @return list<string>
     */
    private function siteFiles(): array
    {
        $paths = [...(array) glob($this->root.'/site/*.*'), ...(array) glob($this->root.'/site/assets/*'), ...(array) glob($this->root.'/site/highlights/*'), ...(array) glob($this->root.'/site/journey/*')];
        $files = array_map(fn (string $path): string => substr($path, strlen($this->root.'/site/')), array_filter($paths, is_string(...)));
        sort($files);

        return $files;
    }

    private function version(string $asset): string
    {
        return substr(hash('sha256', $this->site($asset)), 0, 8);
    }

    private function expected(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES.'/expected/'.$name.'.svg');
    }
}
