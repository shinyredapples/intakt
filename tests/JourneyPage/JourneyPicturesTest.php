<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class JourneyPicturesTest extends TestCase
{
    private const string DOCS = __DIR__.'/../../docs/';
    private const string PICTURE = '~^<picture><source media="\(prefers-color-scheme: dark\)" srcset="(?<dark>pages/assets/[^"/]+)"><img src="(?<light>pages/assets/[^"/]+)" alt="[^"]+" width="\d+"></picture>$~m';
    private const string ANY_IMAGE = '~<img\b|!\[~';

    public function testEveryChapterHasExactlyOnePictureInALightAndADarkVersion(): void
    {
        foreach ($this->chapters() as $title => $text) {
            self::assertSame(1, preg_match_all(self::PICTURE, $text), 'the chapter "'.$title.'" needs one <picture> line with a dark and a light file from pages/assets/, an alt text and a width');
            self::assertSame(1, preg_match_all(self::ANY_IMAGE, $text), 'the chapter "'.$title.'" shows more than its one picture');
        }
    }

    public function testEveryPictureNamesTheLightAndTheDarkFileOfOneDrawingInThePageAssets(): void
    {
        foreach ($this->pictures() as $picture) {
            self::assertFileExists(self::DOCS.$picture['light']);
            self::assertFileExists(self::DOCS.$picture['dark']);
            self::assertStringContainsString('-dark', $picture['dark']);
            self::assertSame(str_replace('-light', '', $picture['light']), str_replace('-dark', '', $picture['dark']));
        }
    }

    public function testThePageNamesThePageAssetsOnlyInItsPictures(): void
    {
        self::assertSame(2 * count($this->pictures()), substr_count($this->page(), 'pages/'), 'bin/pages rewrites only the quoted paths of a picture, so any other path under pages/ would not resolve on the site');
    }

    public function testThePageShowsAtMostThreeCharts(): void
    {
        self::assertLessThanOrEqual(3, preg_match_all('~\]\(journey/[^)\s]+\.svg~', $this->page()));
    }

    /**
     * @return array<string, string>
     */
    private function chapters(): array
    {
        $page = $this->page();
        self::assertStringContainsString("\n## The story so far\n", $page);
        $story = explode("\n## ", explode("\n## The story so far\n", $page)[1])[0];
        $chapters = [];

        foreach (array_slice(explode("\n### ", $story), 1) as $chapter) {
            [$title, $text] = explode("\n", $chapter, 2);
            $chapters[$title] = $text;
        }

        self::assertNotSame([], $chapters);

        return $chapters;
    }

    /**
     * @return list<array{light: string, dark: string}>
     */
    private function pictures(): array
    {
        preg_match_all(self::PICTURE, $this->page(), $found, PREG_SET_ORDER);
        self::assertNotSame([], $found);

        return array_map(static fn (array $picture): array => ['light' => $picture['light'], 'dark' => $picture['dark']], $found);
    }

    private function page(): string
    {
        return (string) file_get_contents(self::DOCS.'journey.md');
    }
}
