<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

// The sheet is read as text, as WaitingStylesTest does, because no page is needed to see a rule.
#[CoversNothing]
final class ProjectDetailStylesTest extends TestCase
{
    private const string NARROW = 'max-width: 1100px';
    private const string PHONE = 'max-width: 760px';

    public function testTheProjectSummaryShowsThreeColumnsOnAWideScreen(): void
    {
        $sheet = $this->sheet();
        preg_match_all('/@media \('.preg_quote(self::NARROW, '/').'\) \{(.*?)\n\}/s', $sheet, $narrow);

        self::assertMatchesRegularExpression('/display:\s*grid;\s*grid-template-columns:\s*repeat\(3, minmax\(0, 1fr\)\);/', $this->rulesOf(str_replace($narrow[0], '', $sheet))['.psum'] ?? '');
    }

    public function testTheProjectSummaryStacksInOneColumnBelow1100Wide(): void
    {
        self::assertMatchesRegularExpression('/grid-template-columns:\s*1fr;/', $this->rulesOf($this->mediaBlocks(self::NARROW))['.psum'] ?? '');
    }

    public function testTheStatusRowSetsItsDotBesideTheWords(): void
    {
        self::assertMatchesRegularExpression('/display:\s*flex;/', $this->rulesOf($this->sheet())['.status-row'] ?? '');
    }

    // Because DESIGN.md (Phone) wants every touch target at least 44 px tall.
    public function testOnAPhoneTheReviewLinksOfTheProjectPageAndTheCardLinkToItAreAtLeast44PxTall(): void
    {
        $phone = $this->rulesOf($this->mediaBlocks(self::PHONE));

        self::assertMatchesRegularExpression('/min-height:\s*44px;/', $phone['.section .now a, .section .all-reviews'] ?? '');
        self::assertMatchesRegularExpression('/min-height:\s*44px;/', $phone['.pblock .pdetail'] ?? '');
    }

    private function sheet(): string
    {
        $sheet = file_get_contents(__DIR__.'/../../../../assets/styles/components.css');
        self::assertIsString($sheet);

        return $sheet;
    }

    private function mediaBlocks(string $query): string
    {
        preg_match_all('/@media \('.preg_quote($query, '/').'\) \{(.*?)\n\}/s', $this->sheet(), $blocks);

        return [] === $blocks[1] ? self::fail($query) : implode("\n", $blocks[1]);
    }

    /**
     * @return array<string, string>
     */
    private function rulesOf(string $sheet): array
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', (string) preg_replace('~/\*.*?\*/~s', '', $sheet), $rules, PREG_SET_ORDER);

        return array_column(array_map(static fn (array $rule): array => [trim($rule[1]), $rule[2]], $rules), 1, 0);
    }
}
