<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;

// Keeps each close instead of sending it, so an install in the test environment closes umbrellas without GitHub and a test reads what it would have closed.
final class RecordedTaskCloses implements TaskCloses
{
    /** @var list<array{project: string, number: int, comment: KeyedComment}> */
    public array $closed = [];

    // Settable, because a test makes GitHub refuse every close to prove the umbrella stays open and is named.
    public ?ForgeWriteFailed $refusal = null;

    // The issues GitHub would answer as not closed in the project's repository (still open, or transferred away), though the listing leaves them out; every other one is closed.
    /** @var list<int> */
    public array $notClosedHere = [];

    public ?ForgeReadFailed $unreadable = null;

    // By number, because a test makes another run hold one umbrella's close or a person reopen it after its close.
    /** @var array<int, CloseOutcome> */
    public array $leftAlone = [];

    public function closeAsCompleted(string $project, int $number, KeyedComment $comment): CloseOutcome
    {
        if ($this->refusal instanceof ForgeWriteFailed) {
            throw $this->refusal;
        }

        if (isset($this->leftAlone[$number])) {
            return $this->leftAlone[$number];
        }

        $this->closed[] = ['project' => $project, 'number' => $number, 'comment' => $comment];

        return CloseOutcome::Closed;
    }

    public function isClosedHere(string $project, int $number): bool
    {
        if ($this->unreadable instanceof ForgeReadFailed) {
            throw $this->unreadable;
        }

        return !in_array($number, $this->notClosedHere, true);
    }
}
