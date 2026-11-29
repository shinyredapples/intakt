<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Core\Build\Contract\FinishedSplit;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\GitHubWorkSource\Domain\ClosedUmbrellas;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Psr\Log\LoggerInterface;

// The parts come from the finished split's record, never from the umbrella's comment, a `Waits for` line or a label, because anyone can write those: docs/design/05-architecture/03-choosing-work.md ("A split happens once").
final readonly class UmbrellaClosing
{
    private const string COMMENT_KEY = 'umbrella-closed';

    public function __construct(
        private SplitUmbrellas $umbrellas,
        private TaskParts $parts,
        private TaskCloses $closes,
        private LoggerInterface $logger,
    ) {
    }

    // Over a complete listing only, which the plan stands for, because a part a short listing leaves out is still open.
    public function closeFinished(string $project, IntakePlan $plan): ClosedUmbrellas
    {
        $closed = [];
        $stayedOpen = [];

        foreach ($this->umbrellas->finishedOf($project)->all() as $split) {
            if (isset($closed[$split->umbrella]) || isset($stayedOpen[$split->umbrella]) || !$this->isCandidate($project, $split, $plan)) {
                continue;
            }

            $outcome = $this->outcomeOfClosing($project, $split);
            if (true === $outcome) {
                $closed[$split->umbrella] = $split;
            } elseif (is_string($outcome)) {
                $stayedOpen[$split->umbrella] = $outcome;
            }
        }

        return new ClosedUmbrellas(array_values($closed), $stayedOpen);
    }

    // Each part must have been filed in this project's current repository under this split's marker, because after a remap another split there may have filed parts under the same numbers. The umbrella's own number is checked only against the current repository's open listing, so a split recorded before a remap can close only an open issue whose parts that repository filed under its key.
    private function isCandidate(string $project, FinishedSplit $split, IntakePlan $plan): bool
    {
        return $plan->isOpen($split->umbrella)
            && !array_any($split->parts, $plan->isOpen(...))
            && array_all($split->parts, fn (int $part): bool => $this->parts->isFiledPartOf($project, $part, $split->key));
    }

    // True once closed, false while a part is not closed here or the close is not this run's to make, else why it stayed open; a failed read or close is only logged, because the umbrella stays in the open listing and the next tick tries again.
    private function outcomeOfClosing(string $project, FinishedSplit $split): bool|string
    {
        $parts = implode(', ', array_map(static fn (int $part): string => '#'.$part, $split->parts));

        try {
            // Each part is read on its own, because the listing also leaves out a part transferred away and one filed by a split that finished after the listing was read.
            if (!array_all($split->parts, fn (int $part): bool => $this->closes->isClosedHere($project, $part))) {
                return false;
            }

            $outcome = $this->closes->closeAsCompleted($project, $split->umbrella, new KeyedComment(sprintf('All parts are closed (%s), so this umbrella is closed.', $parts), self::COMMENT_KEY));
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Umbrella #{number} of project {project} has no part open in the listing but was not closed, so the next tick tries again: {reason}', ['number' => $split->umbrella, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure->getMessage();
        }

        // Left alone and not reported as a fault, because a busy close is another run's, and a person with access reopened an umbrella that carries the close comment on purpose.
        if (CloseOutcome::Reopened === $outcome) {
            $this->logger->info('Umbrella #{number} of project {project} was reopened after its close, so it is left open.', ['number' => $split->umbrella, 'project' => $project]);
        }

        if (CloseOutcome::Closed !== $outcome) {
            return false;
        }

        $this->logger->info('Umbrella #{number} of project {project} is closed: its parts {parts} are closed.', ['number' => $split->umbrella, 'project' => $project, 'parts' => $parts]);

        return true;
    }
}
