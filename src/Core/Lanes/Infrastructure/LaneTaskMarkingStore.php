<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Domain\LaneTask;
use InvalidArgumentException;
use Override;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\MarkingStore\MarkingStoreInterface;

// The state lives in a database column of the subject, so a restarted consumer finds the task where it stopped.
final readonly class LaneTaskMarkingStore implements MarkingStoreInterface
{
    #[Override]
    public function getMarking(object $subject): Marking
    {
        return new Marking([$this->task($subject)->place() => 1]);
    }

    /**
     * @param array<mixed> $context
     */
    #[Override]
    public function setMarking(object $subject, Marking $marking, array $context = []): void
    {
        $place = array_key_first($marking->getPlaces());

        if (!is_string($place)) {
            throw new InvalidArgumentException('A state machine is in exactly one place.');
        }

        $this->task($subject)->moveTo($place);
    }

    private function task(object $subject): LaneTask
    {
        return $subject instanceof LaneTask ? $subject : throw new InvalidArgumentException('The subject is no lane task: '.$subject::class);
    }
}
