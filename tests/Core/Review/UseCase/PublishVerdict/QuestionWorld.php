<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\FloorDecision;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedDiff;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadBases;
use Intakt\Plugin\Forge\Contract\PostedOwnerRequest;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewComment;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFinding;

// Every head shows the same protected diff and the same new package, and the reads are counted, so a test sees what a pass repeats.
final class QuestionWorld implements DecisionHeads, ChangeAuthorship, ForgeWrites, PublishedAnswers, HeadBases
{
    public bool $isReadable = true;

    public bool $takesPosts = true;

    public bool $byDependencyBot = false;

    public bool $namesTheAuthor = true;

    public int $contentReads = 0;

    public int $authorReads = 0;

    public string $path = 'bin/check';

    public ?FloorDecision $floor = null;

    public string $subject = 'acme/tool';

    public string $reason = 'is not from a trusted vendor';

    /** @var array<string, CommitId> */
    public array $posted = [];

    /** @var list<string> */
    public array $texts = [];

    /** @var ?Closure(): void */
    public ?Closure $afterThePost = null;

    public function newestMainIn(string $project, ChangeId $change, CommitId $head): CommitId
    {
        return new CommitId('a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1');
    }

    public function of(string $project, string $head, string $newestMainInHead): ?HeadDecisionContent
    {
        ++$this->contentReads;

        return $this->isReadable ? new HeadDecisionContent(new ProtectedDiff(new Paths($this->path), 'diff', $this->floor), DependencyDecision::of([new DependencyFinding($this->subject, $this->reason)], [], 'change')) : null;
    }

    public function isCreatedByIntakt(ChangeId $change): bool
    {
        return !$this->byDependencyBot;
    }

    public function isCreatedByMaintainer(ChangeId $change): bool
    {
        return false;
    }

    public function isCreatedByDependencyBot(ChangeId $change): bool
    {
        ++$this->authorReads;

        return $this->namesTheAuthor ? $this->byDependencyBot : throw new ForgeReadFailed('GitHub did not answer.');
    }

    public function postReview(string $project, Change $change, ReviewComment $comment): void
    {
    }

    public function publishVerdict(string $project, ChangeId $change, PublishedVerdict $verdict): bool
    {
        $this->texts[] = implode("\n", [...$verdict->ownerAsks]);
        if (!$this->takesPosts) {
            throw new ForgeWriteFailed('GitHub answered 502 to a write.');
        }

        $this->posted[(string) $verdict->askedDecision] ??= $verdict->head;
        if ($this->afterThePost instanceof Closure) {
            ($this->afterThePost)();
        }

        return true;
    }

    public function arePublished(ChangeId $change, PublishedVerdict $verdict): bool
    {
        return true;
    }

    public function headAskedAbout(ChangeId $change, string $decision): ?CommitId
    {
        return $this->posted[$decision] ?? null;
    }

    // None, because these tests post questions about decisions alone.
    public function requestPostedAbout(ChangeId $change, CommitId $head): ?PostedOwnerRequest
    {
        return null;
    }
}
