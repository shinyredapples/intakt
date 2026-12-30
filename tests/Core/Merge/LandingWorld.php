<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\LandingBranches;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingReads;
use Intakt\Plugin\Forge\Contract\LandingTask;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use NoDiscard;

// Answers as the forge did for an approved head that already holds main by default; a test changes one answer, so each case shows the single re-read or merge step it fails.
final class LandingWorld implements LandingReads, HeadChecks, IssueOfChange, StartGuard, LandingBranches, ProtectedHeads, OwnerApprovals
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

    // Apart from the update time, because the push moves that time and leaves what people wrote alone.
    public string $pullContent = 'as handed over';

    public bool $pullOpenedByIntakt = true;

    public bool $pullDraft = false;

    public string $mainName = 'main';

    // Null leaves the state to $pullOpen, because only what follows a landing has to see a pull request reported merged.
    public ?BranchChangeState $pullState = null;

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

    // Null when the head lives in another repository, because the forge then names no branch Intakt may push to.
    public ?string $pullBranch = 'task';

    // By default the head already holds main, because most cases test a re-read; a test of the merge swaps in real git on a temporary repository.
    /** @var Closure(BranchMerge): (PreparedMerge|MainConflicts) */
    public Closure $preparing;

    /** @var list<BranchMerge> */
    public array $prepared = [];

    // Null means the push reached the branch, because most cases test what follows it; a test of the push swaps in real git or a failure.
    /** @var (Closure(PreparedMerge): void)|null */
    public ?Closure $publishing = null;

    /** @var list<PreparedMerge> */
    public array $published = [];

    // Every call, also one that failed or died, because the merges shown on the pull request do not tell how often the landing asked for the push.
    public int $publications = 0;

    // Apart from the approved head's CI and empty at first, because CI starts on the merged commit only after the push.
    /** @var list<CiRunState> */
    public array $mergedCi = [];

    // Only the changes whose branch differs from the shared one, because two heads that land in turn need a branch each.
    /** @var array<int|string, string> */
    public array $pullBranches = [];

    // The task of each change that has one of its own, with the labels that differ from the shared ones, so one waiting head can be urgent and another not.
    /** @var array<int|string, int> */
    public array $issues = [];

    /** @var array<int, Labels> */
    public array $labelsOfTask = [];

    // Only the heads whose CI differs from the shared answer, because two waiting heads can fail and pass apart.
    /** @var array<int|string, list<CiRunState>> */
    public array $ciOfHead = [];

    public bool $pullMissing = false;

    // Every push to main asked for, also one that was refused, because main alone does not tell how often it was pushed to.
    /** @var list<BranchMerge> */
    public array $moved = [];

    // By default main moves at once, because most cases test what leads to the push or follows it.
    /** @var Closure(BranchMerge): MainStanding */
    public Closure $movingMain;

    /** @var Closure(BranchMerge): MainStanding */
    public Closure $standing;

    public ?ProtectedChanges $protectedChanges = null;

    // Null answers with $protectedChanges, because only a test of the check itself needs real git or a moment inside it.
    /** @var (Closure(BranchMerge): ProtectedChanges)|null */
    public ?Closure $protecting = null;

    // What the forge holds of the owner's words on each head; a head left out has none the landing must hear of, because most tests write the ledger as the watcher left it.
    /** @var array<string, NewestOwnerDecision> */
    public array $ownerSaid = [];

    // Set to fail the owner's answers alone, because every other read of the landing would fail it before.
    public ForgeReadFailed|ForgeRateLimited|null $ownerUnread = null;

    // Runs while the forge is asked for the owner's answers, because a watcher pass that overlaps the landing can try to record what it read there.
    /** @var (Closure(): mixed)|null */
    public ?Closure $whileOwnerIsRead = null;

    public function __construct()
    {
        $this->movingMain = static fn (): MainStanding => MainStanding::Landed;
        $this->standing = static fn (): MainStanding => MainStanding::Unsettled;
        $this->taskLabels = new Labels('ready');
        $this->pullLabels = new Labels();
        $this->taskUpdatedAt = new DateTimeImmutable('2026-12-19T09:00:00+00:00');
        $this->pullUpdatedAt = new DateTimeImmutable('2026-12-19T09:00:00+00:00');
        $this->mainTip = static fn (): string => self::MAIN;
        $this->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, $merge->head);
    }

    public function pullRequestOf(string $project, ChangeId $change): LandingPullRequest
    {
        $this->reads[] = 'pull request';
        $this->failIfUnreachable();
        if ($this->pullMissing) {
            throw ChangeNotFound::named($change);
        }

        return new LandingPullRequest($this->pullState ?? ($this->pullOpen ? BranchChangeState::Open : BranchChangeState::ClosedUnmerged), new CommitId($this->pullHeads[$change->value] ?? LandingRig::FIRST), $this->base, $this->pullUpdatedAt, $this->pullLabels, $this->pullBranches[$change->value] ?? $this->pullBranch, $this->pullContent, $this->pullOpenedByIntakt, $this->pullDraft);
    }

    public function newestDecisionOn(string $project, ChangeId $change, CommitId $head): NewestOwnerDecision
    {
        return $this->newestDecisionsOnEarlier($project, $change, [$head])[$head->hash];
    }

    public function newestDecisionsOnEarlier(string $project, ChangeId $change, array $heads): array
    {
        if (null !== $this->ownerUnread) {
            throw $this->ownerUnread;
        }

        ($this->whileOwnerIsRead ?? static fn (): null => null)();

        $hashes = array_column($heads, 'hash');

        return array_combine($hashes, array_map(fn (string $head): NewestOwnerDecision => $this->ownerSaid[$head] ?? new NewestOwnerDecision(null), $hashes));
    }

    public function taskOf(string $project, int $number): LandingTask
    {
        $this->reads[] = 'task '.$number;
        $this->failIfUnreachable();

        return new LandingTask($this->taskOpen, $this->taskUpdatedAt, $this->labelsOfTask[$number] ?? $this->taskLabels);
    }

    public function mainOf(string $project): BranchTip
    {
        $this->reads[] = 'main';
        $this->failIfUnreachable();

        return new BranchTip($this->mainName, new CommitId(($this->mainTip)()));
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $this->reads[] = 'ci';
        $this->failIfUnreachable();
        $runs = array_any($this->published, static fn (PreparedMerge $merge): bool => $merge->merged === $head->hash) ? $this->mergedCi : $this->ciOfHead[$head->hash] ?? $this->ci;
        $answer = new CiState(new CommitId($this->ciHead ?? $head->hash), array_map(static fn (CiRunState $state): CiRun => new CiRun(new CiRunOrigin('check', 'pull_request', null), $state, new DateTimeImmutable('2026-12-19T09:30:00+00:00')), $runs));

        if ($this->duringCiRead instanceof Closure) {
            ($this->duringCiRead)();
        }

        return $answer;
    }

    public function issueOf(string $project, ChangeId $change): ?int
    {
        return $this->issues[$change->value] ?? $this->issue;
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

    // Turned into the forge's write failure as the forge plugin does, so a refused git step reaches the landing as it would in production.
    public function prepareMerge(BranchMerge $merge): PreparedMerge|MainConflicts
    {
        $this->prepared[] = $merge;

        try {
            return ($this->preparing)($merge);
        } catch (BranchNotPushed $failed) {
            throw new ForgeWriteFailed($failed->getMessage(), 0, $failed);
        }
    }

    public function publishMerge(PreparedMerge $merge): void
    {
        ++$this->publications;

        try {
            $this->publishing?->__invoke($merge);
        } catch (BranchNotPushed $failed) {
            throw new ForgeWriteFailed($failed->getMessage(), 0, $failed);
        }

        $this->showOnThePullRequest($merge);
    }

    public function moveMain(BranchMerge $landing): MainStanding
    {
        $this->moved[] = $landing;

        return $this->answered($this->movingMain, $landing);
    }

    public function standingOnMain(BranchMerge $landing): MainStanding
    {
        return $this->answered($this->standing, $landing);
    }

    #[NoDiscard]
    public function of(string $project, string $head): ProtectedChanges
    {
        return $this->protectedChanges ?? ProtectedChanges::touching(new Paths());
    }

    #[NoDiscard]
    public function ofLanding(BranchMerge $landing): ProtectedChanges
    {
        return $this->protecting instanceof Closure ? ($this->protecting)($landing) : $this->of($landing->project, $landing->head);
    }

    // Public, because a push whose answer was lost still shows on the pull request.
    public function showOnThePullRequest(PreparedMerge $merge): void
    {
        $this->published[] = $merge;
        $this->pullHeads = array_map(static fn (string $head): string => $head === $merge->head ? $merge->merged : $head, $this->pullHeads);
    }

    /**
     * @param Closure(BranchMerge): MainStanding $git
     */
    private function answered(Closure $git, BranchMerge $landing): MainStanding
    {
        try {
            return $git($landing);
        } catch (BranchNotPushed $failed) {
            throw new ForgeWriteFailed($failed->getMessage(), 0, $failed);
        }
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
