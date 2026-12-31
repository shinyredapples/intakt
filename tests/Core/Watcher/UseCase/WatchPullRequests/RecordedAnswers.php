<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\PostedOwnerRequest;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Override;

// Reads back what the recording forge took, so a later tick finds an answer shown exactly when an earlier one published it.
final readonly class RecordedAnswers implements PublishedAnswers
{
    public function __construct(
        private RecordingForgeWrites $forge,
    ) {
    }

    #[Override]
    public function arePublished(ChangeId $change, PublishedVerdict $verdict): bool
    {
        return array_any($this->forge->published, static fn (array $published): bool => $published['change'] === $change->value && self::shownBy($published['verdict']) === self::shownBy($verdict));
    }

    #[Override]
    public function headAskedAbout(ChangeId $change, string $decision): ?CommitId
    {
        return array_find($this->forge->published, static fn (array $published): bool => $published['change'] === $change->value && $published['verdict']->askedDecision === $decision)['verdict']->head ?? null;
    }

    #[Override]
    public function requestPostedAbout(ChangeId $change, CommitId $head): ?PostedOwnerRequest
    {
        $request = array_find($this->forge->published, static fn (array $published): bool => $published['change'] === $change->value && $published['verdict']->head->hash === $head->hash && null === $published['verdict']->askedDecision && [] !== [...$published['verdict']->ownerAsks]);

        return null === $request ? null : new PostedOwnerRequest($request['verdict']->raisedBy);
    }

    /**
     * @return array{string, string, string, list<string>}
     */
    private static function shownBy(PublishedVerdict $verdict): array
    {
        return [$verdict->head->hash, $verdict->status->value, $verdict->description, iterator_to_array($verdict->comments(), false)];
    }
}
