<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeAuthorship;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// Whether the head merges into main and whether a dependency bot opened its pull request, because GitHub's answer alone decides both before the owner is asked.
#[CoversClass(GitHubPullRequestBranches::class)]
#[CoversClass(GitHubChangeAuthorship::class)]
#[CoversClass(OutcomeCause::class)]
final class FinalAskReadsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/12';
    private const string HEAD = 'cccccccccccccccccccccccccccccccccccccccc';

    #[TestWith([true, 'main', true])]
    #[TestWith([false, 'main', false])]
    #[TestWith([true, 'release/1.x', false])]
    #[TestWith([false, 'release/1.x', false])]
    public function testOnlyAPullRequestIntoMainThatGitHubCanMergeMergesIntoMain(bool $mergeable, string $base, bool $merges): void
    {
        self::assertSame($merges, $this->mergesIntoMain(['mergeable' => $mergeable, 'base' => ['ref' => $base, 'repo' => ['default_branch' => 'main']]]));
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[TestWith([['mergeable' => null]])]
    #[TestWith([['state' => 'closed']])]
    #[TestWith([['head' => ['sha' => 'dddddddddddddddddddddddddddddddddddddddd']]])]
    #[TestWith([['base' => null]])]
    public function testAnAnswerThatDoesNotSpeakOfTheOpenHeadFailsTheMergeRead(array $answer): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->mergesIntoMain($answer);
    }

    public function testAPullRequestOfAnotherRepositoryIsNotReadForItsMerge(): void
    {
        $this->expectException(ChangeNotFound::class);

        $this->mergesIntoMain([], 'https://github.com/acme/gadgets/pull/12');
    }

    public function testTheNewestMainInAHeadIsTheMergeBaseGitHubNames(): void
    {
        self::assertSame('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', $this->newestMainIn(['merge_base_commit' => ['sha' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee']]));
    }

    /**
     * @param array<string, mixed> $comparison
     */
    #[TestWith([[]])]
    #[TestWith([['merge_base_commit' => ['sha' => 'main']]])]
    public function testAComparisonWithoutAMergeBaseFailsTheRead(array $comparison): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->newestMainIn($comparison);
    }

    #[TestWith([RecordedTrust::PULL_BY_FOREIGN_BOT, true])]
    #[TestWith([RecordedTrust::PULL_BY_WRITER, false])]
    #[TestWith([RecordedTrust::PULL_BY_MAINTAINER, false])]
    #[TestWith([RecordedTrust::PULL_BY_OWN_IDENTITY, false])]
    public function testOnlyTheForgesOwnDependencyBotCountsAsOne(string $change, bool $isBot): void
    {
        self::assertSame($isBot, $this->isCreatedByDependencyBot($change));
    }

    public function testAnUnknownAuthorFailsTheReadOfADependencyBot(): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->isCreatedByDependencyBot(RecordedTrust::PULL_WITHOUT_AUTHOR);
    }

    public function testTheCauseOfADependencyBotsRequestKeepsItsStoredValue(): void
    {
        self::assertSame(OutcomeCause::DependencyBot, OutcomeCause::tryFrom('dependency_bot'));
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function mergesIntoMain(array $answer, string $change = self::PULL): bool
    {
        $ready = ['number' => 12, 'state' => 'open', 'head' => ['sha' => self::HEAD], 'base' => ['ref' => 'main', 'repo' => ['default_branch' => 'main']], 'mergeable' => true];
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode([...$ready, ...$answer], JSON_THROW_ON_ERROR)];

        return $api->pullRequestBranches()->mergesIntoMain('alpha', new ChangeId($change), new CommitId(self::HEAD));
    }

    // One recorded page answers both reads, the pull request and the comparison, because each looks only at its own fields.
    /**
     * @param array<string, mixed> $comparison
     */
    private function newestMainIn(array $comparison): string
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode(['number' => 12, 'state' => 'open', 'head' => ['sha' => self::HEAD], 'base' => ['ref' => 'main', 'repo' => ['default_branch' => 'main']], ...$comparison], JSON_THROW_ON_ERROR)];
        $newest = $api->pullRequestBranches()->newestMainIn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD))->hash;
        self::assertStringContainsString('/compare/main...'.self::HEAD, array_last($api->requests) ?? '');

        return $newest;
    }

    private function isCreatedByDependencyBot(string $change): bool
    {
        $wiring = TrustChecks::wiring(new RecordedTrust(TrustChecks::clock())->client());

        return new GitHubChangeAuthorship(new TrustAnswers($wiring->calls), $wiring->tokens, $wiring->identities)->isCreatedByDependencyBot(new ChangeId($change));
    }
}
