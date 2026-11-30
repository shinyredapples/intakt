<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\MarkVerdictsStale;

use Closure;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Intakt\Core\Review\Domain\ReviewRound;

// Runs the opening once, when the withdrawal first loads a round other than the one it marks, so a re-review opens while the handler reads the change's rounds.
final class OpenOnTheFirstOtherRound
{
    private bool $ran = false;

    public function __construct(
        private readonly string $marked,
        private readonly Closure $open,
    ) {
    }

    public function postLoad(PostLoadEventArgs $event): void
    {
        $round = $event->getObject();

        if (!$this->ran && $round instanceof ReviewRound && $round->id()->toRfc4122() !== $this->marked) {
            $this->ran = true;
            ($this->open)();
        }
    }
}
