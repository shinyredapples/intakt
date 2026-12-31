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
        // Those of the findings, of any severity, that quote code of a file the change does not touch, because the verdict step cannot see where a quote stands and keeps such a finding only when the change makes its line wrong.
        public array $aboutUnchangedLines = [],
    ) {
    }
}
