<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Generator;
use Override;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;

// Keeps what a stream hands its listeners, because a listener a caller adds must get each delta itself and never a wrapped one.
final class SeenDeltas extends AbstractStreamListener
{
    /**
     * @var list<mixed>
     */
    public array $deltas = [];

    #[Override]
    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();
        $this->deltas[] = $delta instanceof Generator ? 'wrapped' : $delta;
    }
}
