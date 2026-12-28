<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CatchUpState
{
    /**
     * @param list<FollowUpNote> $followUps
     */
    public function __construct(
        public CatchUpDue $due,
        public CatchUpStatus $status,
        public int $tries,
        // Why the last try or the filing of its task failed, never in the reviewer's words, because the owner's page takes none of those for a failure.
        public ?string $problem = null,
        public ?int $task = null,
        // Of an approval only, because a rejection's task holds its own.
        public array $followUps = [],
    ) {
    }
}
