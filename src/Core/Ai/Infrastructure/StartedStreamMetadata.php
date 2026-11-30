<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Override;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\StructuredOutput\Streaming\PartialObjectStreamListener;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The account's own stream keeps what its listeners report, such as the usage and the structured answer, so the stream handed on carries it once either ends; excluded from the container because TypedRejectionConverter builds one per stream.
#[Exclude]
final class StartedStreamMetadata extends AbstractStreamListener
{
    public function __construct(private readonly StreamResult $read)
    {
    }

    // The agent takes a streamed structured answer from the stream's listeners once the stream ended; it is handed on only then, because a listener on both streams would see every chunk twice.
    #[Override]
    public function onComplete(CompleteEvent $event): void
    {
        $event->getMetadata()->merge($this->read->getMetadata());
        foreach ($this->read->getListeners() as $listener) {
            if ($listener instanceof PartialObjectStreamListener) {
                $event->getResult()->addListener($listener);
            }
        }
    }

    #[Override]
    public function onError(ErrorEvent $event): void
    {
        $event->getMetadata()->merge($this->read->getMetadata());
    }
}
