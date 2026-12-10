<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PullRequestBase::class)]
final class PullRequestBaseTest extends TestCase
{
    public function testTheBaseOfThePullRequestIsReadInLowerCase(): void
    {
        self::assertSame(str_repeat('a', 40), PullRequestBase::of($this->runOf(['number' => 7, 'base' => ['sha' => str_repeat('A', 40)]]), 7));
    }

    public function testAnotherPullRequestOnTheSameRunDoesNotLendItsBase(): void
    {
        self::assertNull(PullRequestBase::of($this->runOf(['number' => 8, 'base' => ['sha' => str_repeat('a', 40)]]), 7));
    }

    public function testTwoEntriesOfThePullRequestThatNameDifferentBasesGiveNone(): void
    {
        self::assertNull(PullRequestBase::of($this->runOf(['number' => 7, 'base' => ['sha' => str_repeat('a', 40)]], ['number' => 7, 'base' => ['sha' => str_repeat('b', 40)]]), 7));
    }

    public function testAnEntryWithoutABaseGivesNone(): void
    {
        self::assertNull(PullRequestBase::of($this->runOf(['number' => 7]), 7));
    }

    public function testABaseThatIsNotACommitHashGivesNone(): void
    {
        self::assertNull(PullRequestBase::of($this->runOf(['number' => 7, 'base' => ['sha' => 'main']]), 7));
    }

    public function testASha256BaseIsRead(): void
    {
        self::assertSame(str_repeat('c', 64), PullRequestBase::of($this->runOf(['number' => 7, 'base' => ['sha' => str_repeat('c', 64)]]), 7));
    }

    /**
     * @param array<string, mixed> ...$pulls
     *
     * @return array<string, mixed>
     */
    private function runOf(array ...$pulls): array
    {
        return ['id' => 511, 'pull_requests' => $pulls];
    }
}
