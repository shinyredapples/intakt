<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Override;

// Runs the given work right before its second answer, the one a reviewer waits for right before its call, so a test forces what other workers commit between that worker's read of its round and the watcher's answer.
final class ReplacedHeadsAskedLate implements ReplacedHeads
{
    private int $asked = 0;

    /**
     * @param Closure(): void $meanwhile
     */
    public function __construct(private readonly ReplacedHeads $heads, private readonly Closure $meanwhile)
    {
    }

    #[Override]
    public function wasReplaced(string $roundId): bool
    {
        if (2 === ++$this->asked) {
            ($this->meanwhile)();
        }

        return $this->heads->wasReplaced($roundId);
    }
}
