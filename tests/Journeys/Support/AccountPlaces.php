<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;

// The journey's own hold on the account's places, taken only on a quiet queue, because a worker gives its place back only after the platform handled the call's answer, which is after the scripted call's end record exists.
final readonly class AccountPlaces
{
    public function __construct(
        private SemaphoreFactory $semaphores,
        private string $key,
        private int $cap,
        private QuietQueue $quietQueue,
    ) {
    }

    /**
     * @return list<SemaphoreInterface>
     */
    public function allButOneOnceQuiet(): array
    {
        return $this->quietQueue->opened($this->allButOne(...));
    }

    // Each place already held is released before a failed acquire throws, so a broken run never keeps the account's places filled until their TTL ends.
    /**
     * @return list<SemaphoreInterface>
     */
    private function allButOne(): array
    {
        $held = [];

        for ($place = 1; $place < $this->cap; ++$place) {
            $semaphore = $this->semaphores->createSemaphore($this->key, $this->cap);

            if (!$semaphore->acquire()) {
                array_walk($held, static fn (SemaphoreInterface $taken): null => $taken->release());

                throw new AccountPlaceTaken($place, $this->cap);
            }

            $held[] = $semaphore;
        }

        return $held;
    }
}
