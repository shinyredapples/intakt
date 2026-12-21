<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingReads;
use Intakt\Plugin\Forge\Contract\LandingTask;

// Answers as the forge did for an approved head by default; a test changes one answer, so each case shows the single re-read it fails.
final class LandingWorld implements LandingReads, HeadChecks, IssueOfChange, StartGuard
{
    public const string MAIN = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    /** @var array<int|string, string> */
    public array $pullHeads = [];

    public ?int $issue = 12;

    public bool $taskOpen = true;

    public bool $pullOpen = true;

    public Labels $taskLabels;

    public Labels $pullLabels;

    public string $base = 'main';

    public DateTimeImmutable $taskUpdatedAt;

    public DateTimeImmutable $pullUpdatedAt;

    /** @var list<CiRunState> */
    public array $ci = [CiRunState::Succeeded];

    public ?string $ciHead = null;

    public StartDecision $merges = StartDecision::Start;

    public bool $unreachable = false;

    public ?DateTimeImmutable $rateLimitedUntil = null;

    /** @var Closure(): string */
    public Closure $mainTip;

    public ?Closure $duringCiRead = null;

    /** @var list<string> */
    public array $reads = [];

    public function __construct()
    {
        $this->taskLabels = new Labels('ready');
        $this->pullLabels = new Labels();
        $this->taskUpdatedAt = new DateTimeImmutable('2026-12-19T09:00:00+00:00');
        $this->pullUpdatedAt = new DateTimeImmutable('2026-12-19T09:00:00+00:00');
        $this->mainTip = static fn (): string => self::MAIN;
    }

    public function pullRequestOf(string $project, ChangeId $change): LandingPullRequest
    {
        $this->reads[] = 'pull request';
        $this->failIfUnreachable();

        return new LandingPullRequest($this->pullOpen ? BranchChangeState::Open : BranchChangeState::ClosedUnmerged, new CommitId($this->pullHeads[$change->value] ?? LandingRig::FIRST), $this->base, $this->pullUpdatedAt, $this->pullLabels, 'task');
    }

    public function taskOf(string $project, int $number): LandingTask
    {
        $this->reads[] = 'task '.$number;
        $this->failIfUnreachable();

        return new LandingTask($this->taskOpen, $this->taskUpdatedAt, $this->taskLabels);
    }

    public function mainOf(string $project): BranchTip
    {
        $this->reads[] = 'main';
        $this->failIfUnreachable();

        return new BranchTip('main', new CommitId(($this->mainTip)()));
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $this->reads[] = 'ci';
        $this->failIfUnreachable();
        $answer = new CiState(new CommitId($this->ciHead ?? $head->hash), array_map(static fn (CiRunState $state): CiRun => new CiRun(new CiRunOrigin('check', 'pull_request', null), $state, new DateTimeImmutable('2026-12-19T09:30:00+00:00')), $this->ci));

        if ($this->duringCiRead instanceof Closure) {
            ($this->duringCiRead)();
        }

        return $answer;
    }

    public function issueOf(string $project, ChangeId $change): ?int
    {
        return $this->issue;
    }

    public function decide(Account $account, int $callsRunning): StartDecision
    {
        return StartDecision::Start;
    }

    public function decideMerge(): StartDecision
    {
        return $this->merges;
    }

    public function decideRound(): StartDecision
    {
        return StartDecision::Start;
    }

    private function failIfUnreachable(): void
    {
        if ($this->rateLimitedUntil instanceof DateTimeImmutable) {
            throw new ForgeRateLimited($this->rateLimitedUntil);
        }

        if ($this->unreachable) {
            throw new ForgeReadFailed('GitHub did not answer.');
        }
    }
}
