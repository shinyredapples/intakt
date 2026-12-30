<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\Paths;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

#[Exclude]
final readonly class VerdictStepRequest
{
    /**
     * @param list<Finding> $findings
     * @param list<Finding> $aboutUnchangedLines
     */
    public function __construct(
        public string $task,
        public array $findings,
        // Carried to the call's usage row, because a round's token count reads its calls by the round id.
        public Uuid $round,
        // Because only a file the change already touches makes a P3 edit local, and the verdict step cannot see the diff.
        public Paths $changedFiles,
        // Those of the findings whose quotes only the head holds, because plain code found them outside the change and the verdict step keeps one only when the change makes its line wrong.
        public array $aboutUnchangedLines = [],
    ) {
    }
}
