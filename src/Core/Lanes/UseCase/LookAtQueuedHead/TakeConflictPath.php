<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use NoDiscard;
use Psr\Log\LoggerInterface;

// A conflicting head leaves the queue at once, before any CI read, because a forge runs no pull request workflow on it and the lane must not wait for CI that never comes: see docs/design/05-architecture/08-merge.md#waiting-for-ci.
final readonly class TakeConflictPath
{
    // A head a build of this install pushed goes back to the builder, because the work source ranks its task as a merge of main.
    public const string MERGE_MAIN = 'merge_main';
    // A pull request no build of this install opened gets one notice, because Intakt never reworks it.
    public const string NOTICE = 'notice';
    // Below GitHub's limit of 65,536 characters a comment, with room for the key's marker, because GitHub refuses a longer comment every time and the head would stay due for a notice that never posts; the ledger row keeps every file.
    private const int NOTICE_MAX_CHARACTERS = 60000;

    public function __construct(
        private HeadConflicts $forge,
        private IssueOfChange $issues,
        private ConflictingFiles $files,
        private TaskComments $comments,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    // True for a conflicting head, which then reads no CI; a look without a number found its entry replaced or taken, so it writes nothing.
    #[NoDiscard('a conflicting head must not wait for its CI')]
    public function __invoke(ReviewLaneHead $queued, ?int $look): bool
    {
        if (!$this->conflicts($queued)) {
            return false;
        }

        if (null !== $look) {
            $this->take($queued, $look);
        }

        return true;
    }

    // A read that fails is no conflict, because then the CI decides, as it did before this read existed.
    private function conflicts(ReviewLaneHead $queued): bool
    {
        try {
            return $this->forge->conflictsAtHead($queued->project, new ChangeId($queued->change), $queued->commitId());
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            $this->logger->warning('Could not read whether a queued head conflicts with main, so its CI decides.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return false;
        }
    }

    private function take(ReviewLaneHead $conflicting, int $look): void
    {
        if (null !== $this->issues->issueOf($conflicting->project, new ChangeId($conflicting->change))) {
            $this->leaveTheQueue($conflicting, $look, ['route' => self::MERGE_MAIN]);

            return;
        }

        $files = $this->noticed($conflicting, $look);
        if (null !== $files) {
            $this->leaveTheQueue($conflicting, $look, ['route' => self::NOTICE, 'files' => $files]);
        }
    }

    /**
     * @param array{route: string, files?: list<string>} $route
     */
    private function leaveTheQueue(ReviewLaneHead $conflicting, int $look, array $route): void
    {
        $this->heads->atomically(fn (): bool => $this->heads->sendBack($conflicting, $look) && $this->recorded($conflicting, $route));
    }

    // Once per head, because a green read by the watcher queues the same head again and the lane must not record its conflict on every turn.
    /**
     * @param array{route: string, files?: list<string>} $route
     */
    private function recorded(ReviewLaneHead $conflicting, array $route): bool
    {
        if ($this->isRecorded($conflicting)) {
            return true;
        }

        $payload = json_encode(['project' => $conflicting->project, 'change' => $conflicting->change, 'head' => $conflicting->head, ...$route], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadConflictsWithMain, $payload, $conflicting->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The conflict of a queued head with main was not recorded, so the head stays queued and the next turn takes the conflict path again.', ['project' => $conflicting->project, 'change' => $conflicting->change, 'head' => $conflicting->head, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }

    private function isRecorded(ReviewLaneHead $conflicting): bool
    {
        foreach ($this->ledger->readOfKindsMentioning(new Mentions($conflicting->head), LedgerEventKind::HeadConflictsWithMain) as $earlier) {
            $payload = json_decode($earlier->event->payload, true);
            if (is_array($payload) && [$conflicting->project, $conflicting->change, $conflicting->head] === [$payload['project'] ?? null, $payload['change'] ?? null, $payload['head'] ?? null]) {
                return true;
            }
        }

        return false;
    }

    // Posted before the head leaves the queue and keyed by the head, so a turn that fails after the post posts nothing again; a notice that cannot be posted, or whose files cannot be listed whole, leaves the head queued and due.
    /**
     * @return list<string>|null
     */
    private function noticed(ReviewLaneHead $conflicting, int $look): ?array
    {
        $number = ChangeAddress::pullRequestNumber($conflicting->change);

        try {
            $compared = null === $number ? null : $this->files->of($conflicting);
            if (null === $number || !$compared instanceof ComparedFiles) {
                $this->logger->warning('Could not name the files of a conflicting pull request, so it stays queued and the next turn tries again.', ['project' => $conflicting->project, 'change' => $conflicting->change, 'head' => $conflicting->head]);

                return null;
            }

            if (!$this->stillConflicting($conflicting, $look, $compared)) {
                $this->logger->info('A conflicting pull request or main changed while its files were compared, so this look posts no notice and a later look decides.', ['project' => $conflicting->project, 'change' => $conflicting->change, 'head' => $conflicting->head]);

                return null;
            }

            $files = $compared->paths;
            $this->comments->postOnce($conflicting->project, (int) $number, new KeyedComment(self::noticeOf($conflicting, $files), 'main-conflict-'.$conflicting->head));
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not post the notice of a conflicting pull request, so it stays queued and the next turn tries again.', ['project' => $conflicting->project, 'change' => $conflicting->change, 'head' => $conflicting->head, 'reason' => $failure->getMessage()]);

            return null;
        }

        return $files;
    }

    // Asked again right before the post, because a push during the comparison replaces the queued entry or moves the pull request's head, and a notice about the old head would ask its author for a push they already made; a main that moved may share other files with the head, so the notice would name a stale list.
    private function stillConflicting(ReviewLaneHead $conflicting, int $look, ComparedFiles $compared): bool
    {
        return $this->heads->isLatestLook($conflicting, $look) && $this->conflicts($conflicting) && $this->files->isMainStillAt($conflicting->project, $compared->main);
    }

    // Each path in a code span with its backticks and line breaks replaced, because the paths come from the forge and must not end the span or start a new paragraph.
    /**
     * @param list<string> $files
     */
    private static function noticeOf(ReviewLaneHead $conflicting, array $files): string
    {
        $intro = sprintf("This pull request conflicts with main at %s, so its pull request checks do not run and Intakt does not review it.\n\n", $conflicting->head);
        $outro = "\n\nMerge main into the branch, or rebase it, and push: Intakt reviews the new head.";
        if ([] === $files) {
            return $intro.'No file was changed on both sides, so Intakt cannot name the conflicting files.'.$outro;
        }

        $heading = "Files both this pull request and main changed since they parted:\n";
        $room = self::NOTICE_MAX_CHARACTERS - mb_strlen($intro.$heading.$outro.self::omitted(count($files)));
        $listed = [];
        foreach ($files as $path) {
            $line = "\n- `".str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $path).'`';
            $room -= mb_strlen($line);
            if ($room < 0) {
                break;
            }

            $listed[] = $line;
        }

        $left = count($files) - count($listed);

        return $intro.$heading.implode('', $listed).(0 === $left ? '' : self::omitted($left)).$outro;
    }

    private static function omitted(int $left): string
    {
        return sprintf("\n- and %d more, which this comment has no room for", $left);
    }
}
