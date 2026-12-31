<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class PagesCommandTest extends TestCase
{
    private const string BIN = __DIR__.'/../../bin';
    private const string FIXTURES = __DIR__.'/Fixtures';
    private const string JOURNEY_PAGE = __DIR__.'/../../docs/journey.md';
    private const string PAGE_SOURCES = __DIR__.'/../../docs/pages';
    private const string HEAD = "<link rel=\"icon\" href=\"assets/favicon-32.png\">\n<script src=\"assets/theme.js\"></script>\n<link rel=\"stylesheet\" href=\"assets/site.css\">\n";
    private const array FRONT_PAGE = [
        'index.html' => "<!doctype html>\n<title>Front</title>\n".self::HEAD,
        'team.html' => "<!doctype html>\n<title>Team</title>\n".self::HEAD,
        '_layouts/default.html' => "<!doctype html>\n<title>{{ page.title }}</title>\n".self::HEAD.'{{ content }}',
        'assets/site.css' => "body { color: #111; }\n",
        'assets/theme.js' => "document.documentElement.dataset.theme = 'light';\n",
        'assets/favicon-32.png' => "png\n",
        'assets/cook-light.webp' => "light cook\n",
        'assets/cook-dark.webp' => "dark cook\n",
    ];
    private const array ASSETS = ['assets/site.css', 'assets/theme.js', 'assets/favicon-32.png', 'assets/cook-light.webp', 'assets/cook-dark.webp'];
    // The merges chart runs to the real clock's day, so only its presence is checked here; JourneyPageTest checks its numbers with a fixed clock.
    private const array DRAWINGS = ['merges-per-week', ...self::PINNED_DRAWINGS];
    private const array PINNED_DRAWINGS = ['tokens-per-merge', 'issues-closed-and-open'];

    private string $root = '';

    public function testThePagesCommandIsExecutable(): void
    {
        self::assertTrue(is_executable(self::BIN.'/pages'));
    }

    // The checks below share one build of the unchanged fixture, because each build launches PHP three times and they only read its result.
    public function testTheFixtureBuildsWithoutAnError(): void
    {
        $build = self::fixtureBuild();

        self::assertSame(0, $build['exit'], $build['error']);
    }

    public function testTheHighlightsPageHoldsTheRowsAndLinksTheJourneyPageRelatively(): void
    {
        $build = self::fixtureBuild();

        self::assertStringContainsString('| Clock | done |', $build['site']['highlights/index.md']);
        self::assertStringStartsWith("# Highlights\n\nHow Intakt was built, with its merges, token use and issue flow: [the journey](../journey/).\n\nA feature row reads done when every issue and pull request its Where cell names is closed or merged, and in progress when one is open; rows written planned and rows naming none keep their written status.\n\n## Tooling\n", $build['site']['highlights/index.md']);
    }

    public function testTheJourneyPageShowsEveryDrawingAsAnImageAndHoldsNoPathOnlyDocsResolves(): void
    {
        $build = self::fixtureBuild();

        $page = $build['site']['journey/index.md'];

        self::assertMatchesRegularExpression('/\| Pull requests merged \| 3 counted \(to \d{4}-\d{2}-\d{2}\) \|/', $page);

        foreach (self::DRAWINGS as $name) {
            self::assertStringContainsString('('.$name.'.svg)', $page, $name);
        }

        self::assertStringNotContainsString('](journey/', $page);
    }

    public function testThePublishedJourneyPageShowsItsPicturesFromTheCopiedAssets(): void
    {
        $site = self::fixtureBuild()['site'];

        // The theme button chooses the picture by its class, so a picture the system's setting chooses would not follow it.
        preg_match_all('/<img class="(dk|lt)" src="([^"]*)"/', $site['journey/index.md'], $pictures);

        self::assertSame(['dk', 'lt'], $pictures[1]);
        self::assertSame(['../assets/cook-dark.webp', '../assets/cook-light.webp'], $pictures[2]);
        self::assertStringNotContainsString('<picture>', $site['journey/index.md']);

        foreach ($pictures[2] as $picture) {
            self::assertArrayHasKey(substr($picture, strlen('../')), $site, $picture);
        }
    }

    public function testThePublishedJourneyPageHoldsTheWeekLineTheWeeklyMergesAndTheDaysOfTheTokenFigures(): void
    {
        $page = self::fixtureBuild()['site']['journey/index.md'];

        self::assertMatchesRegularExpression('/^\*\*Where we are this week\*\* \(from Monday \d{4}-\d{2}-\d{2} to \d{4}-\d{2}-\d{2}\): pull requests merged: \d+ counted /m', $page);
        self::assertStringContainsString('<th>Pull requests merged (counted)</th></tr><tr><td>11-01</td><td>3</td></tr>', $page);
        self::assertStringContainsString('merges, both from 2026-10-26 to 2026-10-28', $page);
    }

    public function testEveryDrawingLiesBesideTheJourneyPage(): void
    {
        $build = self::fixtureBuild();

        self::assertStringContainsString('<title>Pull requests merged per week (counted)</title>', $build['site']['journey/merges-per-week.svg']);

        foreach (self::PINNED_DRAWINGS as $name) {
            self::assertSame($this->expected($name), $build['site']['journey/'.$name.'.svg'], $name);
        }
    }

    public function testEveryAssetIsCopiedUnchangedToTheSiteRoot(): void
    {
        $build = self::fixtureBuild();

        foreach (self::ASSETS as $path) {
            self::assertSame(self::FRONT_PAGE[$path], $build['site'][$path], $path);
        }
    }

    public function testEveryPublishedPageLinksTheScriptAndStylesheetWithTheirVersionAndTheFaviconPlain(): void
    {
        $build = self::fixtureBuild();

        $css = substr(hash('sha256', $build['site']['assets/site.css']), 0, 8);
        $js = substr(hash('sha256', $build['site']['assets/theme.js']), 0, 8);

        foreach (['index.html', 'team.html'] as $page) {
            self::assertStringContainsString('<script src="assets/theme.js?v='.$js.'"></script>', $build['site'][$page], $page);
            self::assertStringContainsString('<link rel="stylesheet" href="assets/site.css?v='.$css.'">', $build['site'][$page], $page);
            self::assertStringContainsString('<link rel="icon" href="assets/favicon-32.png">', $build['site'][$page], $page);
        }
    }

    public function testTheLayoutOfTheMarkdownPagesLinksTheAssetsOneFolderUpWithTheirVersion(): void
    {
        $site = self::fixtureBuild()['site'];

        self::assertStringContainsString('<script src="../assets/theme.js?v='.substr(hash('sha256', $site['assets/theme.js']), 0, 8).'"></script>', $site['_layouts/default.html']);
        self::assertStringContainsString('<link rel="stylesheet" href="../assets/site.css?v='.substr(hash('sha256', $site['assets/site.css']), 0, 8).'">', $site['_layouts/default.html']);
        self::assertStringNotContainsString('"assets/', $site['_layouts/default.html']);
    }

    public function testTheUpstreamPageHoldsTheTableOfTheReproductionsAsCards(): void
    {
        self::assertStringContainsString('[Quote breaks search](https://github.com/shinyredapples/intakt/tree/main/upstream/quote/)', self::fixtureBuild()['site']['upstream/index.md']);
    }

    public function testThePageSourcesKeepTheirPlainLinks(): void
    {
        $build = self::fixtureBuild();

        foreach ($build['sources'] as $page => $source) {
            self::assertSame(self::FRONT_PAGE[$page], $source, $page);
        }
    }

    public function testTheSiteHoldsOnlyThePagesTheirAssetsAndTheDrawings(): void
    {
        $build = self::fixtureBuild();

        $expected = [...array_keys(self::FRONT_PAGE), 'highlights/index.md', 'journey/index.md', 'upstream/index.md', ...array_map(static fn (string $name): string => 'journey/'.$name.'.svg', self::DRAWINGS)];
        sort($expected);

        self::assertSame($expected, array_keys($build['site']));
    }

    public function testASecondBuildChangesNothingAndSaysTheSiteIsCurrent(): void
    {
        $build = self::fixtureBuild();

        $second = self::runPagesIn(self::fixtureRoot(), ['bin/pages', 'site', '--recorded='.self::FIXTURES.'/api']);

        self::assertSame(0, $second->getExitCode(), $second->getErrorOutput());
        self::assertSame($build['site'], self::siteContentsIn(self::fixtureRoot()));
        self::assertStringEndsWith("site is current\n", $second->getOutput());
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

    public function testNoPublishedHtmlPageOfTheRepositoryHoldsALiquidOpening(): void
    {
        $openings = [];
        foreach (new Finder()->files()->in(self::PAGE_SOURCES)->depth(0)->name('*.html')->sortByName() as $page) {
            preg_match_all('/\{[{%]/', $page->getContents(), $found);
            $openings[$page->getFilename()] = $found[0];
        }

        self::assertArrayHasKey('index.html', $openings);
        self::assertArrayHasKey('team.html', $openings);
        self::assertSame([], array_filter($openings), 'Jekyll would run these as Liquid once the page has front matter');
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
        // LIBMOUNT_FORCE_MOUNT2, because CI's seccomp profile refuses open_tree and move_mount but allows mount(2), as in ProbeSandbox; a skip still fails CI's tests gate (--fail-on-skipped).
        $mount2 = ['LIBMOUNT_FORCE_MOUNT2' => 'always'];
        $probe = new Process(['unshare', '--map-root-user', '--mount', 'mount', '--bind', $mounted, 'alias'], $this->root, $mount2);
        $probe->run();

        if (!$probe->isSuccessful()) {
            self::markTestSkipped('no mount namespace here to give the sources a second path: '.trim($probe->getErrorOutput()));
        }

        $run = new Process(['unshare', '--map-root-user', '--mount', 'sh', '-c', 'mount --bind "$1" alias && exec "$0" bin/pages "$2" --recorded="$3"', PHP_BINARY, $mounted, $folder, self::FIXTURES.'/api'], $this->root, $mount2);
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
        // A missing recording stops a build whose guard broke before it writes, so the test never writes into the machine's /.
        $run = $this->runPages($this->root.'/no-recording', $folder);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString("'".$folder."' names the root folder, which holds the sources: build into a folder below it", $run->getErrorOutput());
        self::assertFileDoesNotExist($this->root.'/docs/highlights.md');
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

    #[DataProvider('generatorOutputs')]
    public function testAGeneratorOutputThatIsASymlinkIsRefusedBeforeTheGeneratorsRun(string $output, string $target): void
    {
        new Filesystem()->remove($this->root.'/'.$output);
        new Filesystem()->mkdir(dirname($this->root.'/'.$output));
        self::assertTrue(symlink($target, $this->root.'/'.$output));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString($output.' is a symlink, which could lead bin/highlights or bin/journey to write over another file', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertSame([], $this->siteFiles());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function generatorOutputs(): iterable
    {
        yield 'the highlights page' => ['docs/highlights.md', 'pages/index.html'];
        yield 'the journey page' => ['docs/journey.md', 'pages/index.html'];
        yield 'a drawing' => ['docs/journey/tokens-per-merge.svg', '../pages/index.html'];
    }

    #[DataProvider('hardLinkedGeneratorOutputs')]
    public function testAGeneratorOutputHardLinkedToAPageSourceIsRefusedBeforeTheGeneratorsRun(string $output): void
    {
        new Filesystem()->remove($this->root.'/'.$output);
        new Filesystem()->mkdir(dirname($this->root.'/'.$output));
        self::assertTrue(link($this->root.'/docs/pages/index.html', $this->root.'/'.$output));

        $run = $this->runPages();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString($output.' has another hard link, which bin/highlights or bin/journey would write over too', $run->getErrorOutput());
        self::assertSame(self::FRONT_PAGE['index.html'], file_get_contents($this->root.'/docs/pages/index.html'));
        self::assertSame([], $this->siteFiles());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hardLinkedGeneratorOutputs(): iterable
    {
        yield 'the highlights page' => ['docs/highlights.md'];
        yield 'the journey page' => ['docs/journey.md'];
        yield 'a drawing' => ['docs/journey/tokens-per-merge.svg'];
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

    public function testAnAssetInASubfolderArrivesUnchangedAtItsRelativePathAndAScriptThereIsLinkedWithItsVersion(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/pages/assets/icons/logo.svg', "<svg/>\n");
        new Filesystem()->dumpFile($this->root.'/docs/pages/assets/js/menu.js', "menu();\n");
        file_put_contents($this->root.'/docs/pages/index.html', "<!doctype html>\n<script defer src='assets/js/menu.js'></script>\n");

        $run = $this->runPages();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("<svg/>\n", $this->site('assets/icons/logo.svg'));
        self::assertSame("menu();\n", $this->site('assets/js/menu.js'));
        self::assertStringContainsString("src='assets/js/menu.js?v=".$this->version('assets/js/menu.js')."'", $this->site('index.html'));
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
        self::assertSame($this->expected('tokens-per-merge'), $this->site('journey/tokens-per-merge.svg'));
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

    // Clears what a crashed earlier run with the same pid left, so every run builds the fixture afresh.
    public static function setUpBeforeClass(): void
    {
        new Filesystem()->remove(self::fixtureRoot());
    }

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::fixtureRoot());
    }

    protected function setUp(): void
    {
        $this->root = self::prepareRoot();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private static function prepareRoot(): string
    {
        // Resolved, so an absolute site folder holds no symlink when the temporary folder lies behind one (/tmp on macOS).
        $root = realpath(sys_get_temp_dir()).'/intakt-pages-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$root.'/docs/journey', $root.'/docs/highlights.d']);

        foreach (['pages', 'highlights', 'journey'] as $command) {
            $files->copy(self::BIN.'/'.$command, $root.'/bin/'.$command);
        }

        $files->symlink((string) realpath(__DIR__.'/../../vendor'), $root.'/vendor');

        foreach (self::FRONT_PAGE as $path => $content) {
            $files->dumpFile($root.'/docs/pages/'.$path, $content);
        }

        $files->copy(self::FIXTURES.'/journey.md', $root.'/docs/journey.md');
        $files->copy(self::FIXTURES.'/usage.jsonl', $root.'/docs/journey/usage.jsonl');
        $files->dumpFile($root.'/docs/highlights.d/layout.md', "# Highlights\n\n## Tooling\n\n| Feature | Status |\n|---|---|\n");
        $files->dumpFile($root.'/upstream/README.md', "| symfony/ai | [Quote breaks search](quote/) | `symfony/ai#1` Intakt's, merged |\n");
        $files->dumpFile($root.'/docs/highlights.d/1-clock.md', "## Tooling\n| Clock | done |\n");

        return $root;
    }

    // Named after the PHPUnit process, so the checks of one run share the folder and parallel runs never meet.
    private static function fixtureRoot(): string
    {
        return realpath(sys_get_temp_dir()).'/intakt-pages-fixture-'.getmypid();
    }

    // Built on first use, not in setUpBeforeClass(), so a failing build fails only the checks that read it.
    /**
     * @return array{exit: int|null, error: string, site: array<string, string>, sources: array<string, string>}
     */
    private static function fixtureBuild(): array
    {
        $root = self::fixtureRoot();
        $result = $root.'/first-build.json';

        if (!is_file($result)) {
            new Filesystem()->remove($root);
            new Filesystem()->rename(self::prepareRoot(), $root);
            $run = self::runPagesIn($root, ['bin/pages', 'site', '--recorded='.self::FIXTURES.'/api']);
            $sources = [];

            foreach (['index.html', 'team.html'] as $page) {
                $sources[$page] = (string) file_get_contents($root.'/docs/pages/'.$page);
            }

            // Kept in a file, because the gates forbid static properties and the idempotence test rebuilds the site the other checks read.
            file_put_contents($result, json_encode(['exit' => $run->getExitCode(), 'error' => $run->getErrorOutput(), 'site' => self::siteContentsIn($root), 'sources' => $sources], JSON_THROW_ON_ERROR));
        }

        /** @var array{exit: int|null, error: string, site: array<string, string>, sources: array<string, string>} $build */
        $build = json_decode((string) file_get_contents($result), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $build['exit'], $build['error']);

        return $build;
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

        return self::runPagesIn($this->root, [...$settings, 'bin/pages', $folder, '--recorded='.$recorded]);
    }

    /**
     * @param list<string> $arguments
     */
    private static function runPagesIn(string $root, array $arguments): Process
    {
        $process = new Process([PHP_BINARY, ...$arguments], $root);
        $process->run();

        return $process;
    }

    private function site(string $path): string
    {
        return (string) file_get_contents($this->root.'/site/'.$path);
    }

    private function expected(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES.'/expected/'.$name.'.svg');
    }

    private function version(string $asset): string
    {
        return substr(hash('sha256', $this->site($asset)), 0, 8);
    }

    /**
     * @return array<string, string>
     */
    private static function siteContentsIn(string $root): array
    {
        $files = self::siteFilesIn($root);

        return array_combine($files, array_map(static fn (string $file): string => (string) file_get_contents($root.'/site/'.$file), $files));
    }

    /**
     * @return list<string>
     */
    private function siteFiles(): array
    {
        return self::siteFilesIn($this->root);
    }

    /**
     * @return list<string>
     */
    private static function siteFilesIn(string $root): array
    {
        $paths = [...(array) glob($root.'/site/*.*'), ...(array) glob($root.'/site/_layouts/*'), ...(array) glob($root.'/site/assets/*'), ...(array) glob($root.'/site/highlights/*'), ...(array) glob($root.'/site/journey/*'), ...(array) glob($root.'/site/upstream/*')];
        $files = array_map(static fn (string $path): string => substr($path, strlen($root.'/site/')), array_filter($paths, is_string(...)));
        sort($files);

        return $files;
    }
}
