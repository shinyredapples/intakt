<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiFeedback;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiFeedback;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Serves the recorded CI feedback per head, because the local git forge runs no CI and has no log; a head the recording does not name, or no recording, reads as a failed read, so the rework gets the one line it gets then.
/**
 * @phpstan-type Feedback array{failed_jobs: int, excerpt: ?string}
 */
final readonly class RecordedCiFeedback implements FailedCiFeedback
{
    public function __construct(
        #[Autowire('%env(REWORK_CI_FEEDBACK)%')]
        private string $recording,
    ) {
    }

    #[Override]
    public function of(string $project, ChangeId $change, CommitId $head): CiFeedback
    {
        $recorded = $this->read()[$head->hash] ?? throw new ForgeReadFailed('No CI feedback is recorded for the head.');

        return null === $recorded['excerpt'] ? CiFeedback::withheld($recorded['failed_jobs']) : CiFeedback::excerpt($recorded['failed_jobs'], $recorded['excerpt']);
    }

    /**
     * @return array<string, Feedback>
     */
    private function read(): array
    {
        if ('' === $this->recording) {
            return [];
        }

        $file = is_file($this->recording) ? $this->recording : throw new LogicException('REWORK_CI_FEEDBACK names no recording file.');

        /** @var array<string, Feedback> $recorded */
        $recorded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return $recorded;
    }
}
