<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewComment;
use LogicException;

// Records each publication the forge took, so a test sees the exact head, status and description; a refusal throws as a forge that cannot be reached does.
final class RecordingForgeWrites implements ForgeWrites
{
    /** @var list<array{project: string, change: string, verdict: PublishedVerdict}> */
    public array $published = [];
    public bool $refuses = false;

    public function postReview(string $project, Change $change, ReviewComment $comment): void
    {
        throw new LogicException('The watcher posts no review.');
    }

    public function publishVerdict(string $project, ChangeId $change, PublishedVerdict $verdict): bool
    {
        if ($this->refuses) {
            throw new ForgeWriteFailed('The forge refused the status.');
        }

        $this->published[] = ['project' => $project, 'change' => $change->value, 'verdict' => $verdict];

        return true;
    }
}
