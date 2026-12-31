<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(UpstreamPage::class)]
final class UpstreamPageTest extends TestCase
{
    private const string README = __DIR__.'/../../upstream/README.md';

    #[DataProvider('statuses')]
    public function testEachStatusStandsInItsGroup(string $status, string $group): void
    {
        self::assertStringContainsString('## '.$group." (1)\n", $this->page($status));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statuses(): iterable
    {
        yield 'own fix merged' => ["`symfony/ai#1` Intakt's, merged; replaced by `symfony/ai#2`", 'Fixed by Intakt'];
        yield 'own fix open' => ["`symfony/ai#1` Intakt's, open", 'Waiting for upstream'];
        yield 'own report' => ["`symfony/ai#1` Intakt's, reported", 'Waiting for upstream'];
        yield 'own report, fixed by others' => ["`symfony/ai#1` Intakt's, reported; fixed upstream by `symfony/ai#2`, merged", 'Fixed upstream by others'];
        yield 'partly fixed, own note merged' => ["partly fixed upstream by `symfony/symfony#1`; documentation `symfony/symfony-docs#2` Intakt's, merged", 'Fixed upstream by others'];
        yield 'nothing sent' => ['passes, nothing to file', 'Looked into, nothing to send'];
    }

    public function testACardLinksTheReproductionAndTheUpstreamNumberWithoutTheNotesOfTheTable(): void
    {
        self::assertStringContainsString('<li markdown="span"><b>symfony/ai</b> [Quote breaks search](https://github.com/shinyredapples/intakt/tree/main/upstream/quote/)<small>[#1](https://github.com/symfony/ai/issues/1) merged (8.3, not released)</small></li>', $this->page("`symfony/ai#1` Intakt's, merged (8.3, not released, checked 2026-12-24) <!-- upstream-link: note -->"));
    }

    public function testAPullRequestThatFixesTwoBugsIsCountedOnce(): void
    {
        $row = "| symfony/ai | [Bug](bug/) | `symfony/ai#1` Intakt's, merged |\n";

        self::assertStringContainsString('1 pull requests are merged so far, fixing 2 bugs.', new UpstreamPage()->markdown($row.$row));
    }

    public function testEveryReproductionOfTheTableIsACardAndTheCountsMatchTheOverview(): void
    {
        $readme = (string) file_get_contents(self::README);
        $page = new UpstreamPage()->markdown($readme);

        self::assertSame(preg_match_all('/^\| .+\/\) \| /m', $readme), substr_count($page, '<li '));

        if (1 !== preg_match('/(\d+) pull requests are merged so far, fixing (\d+) bugs/', $page, $counts)) {
            self::fail('The page states no counts.');
        }

        self::assertMatchesRegularExpression('/led to '.$counts[1].' pull requests .+? which fix '.$counts[2].' of the bugs/', $readme);
    }

    private function page(string $status): string
    {
        return new UpstreamPage()->markdown('| symfony/ai | [Quote breaks search](quote/) | '.$status." |\n");
    }
}
