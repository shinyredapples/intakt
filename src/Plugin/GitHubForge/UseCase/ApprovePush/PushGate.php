<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\UseCase\ApprovePush;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubForge\Domain\ChangeNotShown;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorChange;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\Lock\LockFactory;

// A risky CI change stays local until the owner's account approves exactly its head, because the forge runs a pushed workflow before anyone looked. Its wait is recorded, because it takes one of the owner's few places: docs/design/05-architecture/08-merge.md
final readonly class PushGate
{
    public function __construct(
        private MirrorChange $changes,
        private MirrorWorkflows $workflows,
        private CiScan $scan,
        // Built when first used, so a head that needs no approval is decided on an install without GitHub settings.
        #[Lazy]
        private GitHubIssueComments $comments,
        private OwnerPushAnswer $answer,
        private PushRequest $request,
        private SecretScan $secrets,
        private HeldPushWaits $waits,
        private LockFactory $locks,
    ) {
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     * @throws ChangeNotShown
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws HeldPushNotRecorded
     */
    public function decide(string $repository, string $head, TaskIssue $issue): PushOutcome
    {
        // One lock per issue and not per commit, because the issue has one wait, which every commit of its change replaces. Not waited for, because the busy run's caller tries again and then finds what the other one decided. Without an expiry, because the many git reads under it can together outlast one.
        $lock = $this->locks->createLock($this->lockKey($issue), ttl: null);
        if (!$lock->acquire()) {
            throw new ForgeWriteFailed('Another run is deciding about a push of this issue.');
        }

        try {
            return $this->decideAlone($repository, $head, $issue);
        } finally {
            $lock->release();
        }
    }

    // The project name is length-prefixed, because a project name may hold the dots that separate the other parts.
    private function lockKey(TaskIssue $issue): string
    {
        return sprintf('%s%d:%s.%d', GitHubForgeServices::PUSH_REQUEST_LOCK_PREFIX, strlen($issue->project), $issue->project, $issue->number);
    }

    // The head is resolved only under the lock, because a commit read before it can be superseded and decided about meanwhile without leaving a wait that shows it.
    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     * @throws ChangeNotShown
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws HeldPushNotRecorded
     */
    private function decideAlone(string $repository, string $head, TaskIssue $issue): PushOutcome
    {
        // The head is resolved once and the scan reads that commit, so a branch moved meanwhile cannot slip another commit past the approval.
        $change = $this->changes->of($repository, $head);
        $scan = $this->scan->of($this->workflows->of($repository, $change->commit));

        return new PushOutcome($this->decisionOn($change, $scan, $issue), $change->commit, $scan);
    }

    /**
     * @throws ChangeNotShown
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws HeldPushNotRecorded
     */
    private function decisionOn(HeldChange $change, CiScanResult $scan, TaskIssue $issue): PushDecision
    {
        try {
            $decision = $scan->holdsThePush() ? $this->askTheOwner($change, $scan, $issue) : PushDecision::Free;
        } catch (ChangeNotShown $goesBack) {
            $this->endTheWaitOf($issue);

            throw $goesBack;
        }

        if (!$decision->leavesItWaiting()) {
            $this->endTheWaitOf($issue);
        }

        return $decision;
    }

    /**
     * @throws ChangeNotShown
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws HeldPushNotRecorded
     */
    private function askTheOwner(HeldChange $change, CiScanResult $scan, TaskIssue $issue): PushDecision
    {
        // Built before any approval is read, so a change the issue cannot show in full stays held even when an approve for it stands.
        $request = $this->shownRequest($change, $scan);
        $comments = $this->comments->of($issue);
        $asked = $this->requestIndex($comments, $request);
        $answer = $this->answer->in($comments, $asked, $change->commit);
        if ($answer instanceof OwnerDecisionKind) {
            return OwnerDecisionKind::Approval === $answer ? PushDecision::Approved : PushDecision::SentBack;
        }

        // Before the post, because a request whose record failed would wait for the owner without being counted.
        $held = new HeldPush($issue->project, $issue->number, $change->commit);
        $this->waits->begin($held);
        if (null === $asked) {
            $this->post($held, $issue, $request);

            return PushDecision::Asked;
        }

        return PushDecision::StillAsked;
    }

    /**
     * @throws ChangeNotShown
     * @throws ForgeWriteFailed
     */
    private function shownRequest(HeldChange $change, CiScanResult $scan): string
    {
        $body = $this->request->for($change, $scan);

        // The diff is the builder's text, and an issue comment is public, so a credential in it is never posted.
        return $this->secrets->findsSecretIn($body) ? throw ChangeNotShown::because('the diff holds text the secret scan finds, so it is not posted') : $body;
    }

    /**
     * @param list<IssueComment> $comments
     */
    // Only the request exactly as built now, never edited, counts, because the owner approves the diff the issue shows, and an admin can replace or edit a comment of the App.
    private function requestIndex(array $comments, string $request): ?int
    {
        return array_find_key($comments, static fn (IssueComment $comment): bool => $comment->byThisApp && null === $comment->editedAt && $request === $comment->body);
    }

    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws HeldPushNotRecorded
     */
    private function post(HeldPush $held, TaskIssue $issue, string $request): void
    {
        try {
            $this->comments->post($issue, $request);
        } catch (ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->endUnlessPosted($held, $issue, $request);

            throw $failure;
        }
    }

    // Kept while the forge cannot say, because GitHub can store a request and lose its answer, and the owner then reads it; the next look at the push settles it.
    /**
     * @throws HeldPushNotRecorded
     */
    private function endUnlessPosted(HeldPush $held, TaskIssue $issue, string $request): void
    {
        try {
            $posted = null !== $this->requestIndex($this->comments->of($issue), $request);
        } catch (ForgeReadFailed|ForgeRateLimited) {
            return;
        }

        if (!$posted) {
            $this->waits->end($held);
        }
    }

    // Whichever commit it names, because the change the owner was asked about is not the one the task now holds.
    /**
     * @throws HeldPushNotRecorded
     */
    private function endTheWaitOf(TaskIssue $issue): void
    {
        $standing = $this->waits->of($issue->project, $issue->number);
        if ($standing instanceof HeldPush) {
            $this->waits->end($standing);
        }
    }
}
