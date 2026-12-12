<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Contract\ListedOpenPullRequests;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ListedOpenPullRequests::class)]
#[UsesClass(ChangeAddress::class)]
final class ListedOpenPullRequestsTest extends TestCase
{
    public function testAPullRequestTheListingNamesInAnotherSpellingIsHeld(): void
    {
        $listed = new ListedOpenPullRequests('https://github.com/Acme/Widgets/pull/7');

        self::assertTrue($listed->holds('https://github.com/acme/widgets/pull/7/'));
    }

    public function testAPullRequestWhoseNumberOnlyStartsLikeAListedOneIsNotHeld(): void
    {
        $listed = new ListedOpenPullRequests('https://github.com/acme/widgets/pull/123');

        self::assertFalse($listed->holds('https://github.com/acme/widgets/pull/12'));
    }

    public function testAnEmptyListingHoldsNothing(): void
    {
        self::assertFalse(new ListedOpenPullRequests()->holds('https://github.com/acme/widgets/pull/7'));
    }

    public function testALocalBranchIsHeldOnlyInItsExactSpelling(): void
    {
        $listed = new ListedOpenPullRequests('feat/Local');

        self::assertSame([true, false], [$listed->holds('feat/Local'), $listed->holds('feat/local')]);
    }
}
