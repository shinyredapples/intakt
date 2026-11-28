<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Generator;
use Override;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\StructuredOutput\Streaming\PartialObjectStreamListener;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// Needed because a streamed answer reports its provider's limit only when its first delta is read, after the conversion returned: the account's stream is read up to its first delta while the call can still move to the next account, and the rest is passed on as a stream of its own, because a StreamResult read twice would hand its first delta to its listeners twice. Listens to that stream to copy the account's stream metadata onto it, because the account's own listeners keep the usage deltas to themselves; excluded from the container because TypedRejectionConverter builds one per streamed answer.
#[Exclude]
final class StartedStream extends AbstractStreamListener
{
    private ?DeltaInterface $hidden = null;

    public function __construct(private readonly StreamResult $answer)
    {
    }

    /**
     * @throws RateLimitExceededException
     */
    public function result(): StreamResult
    {
        $deltas = $this->answer->getContent();
        $failure = null;

        try {
            $deltas->valid();
        } catch (RateLimitExceededException $limited) {
            throw $limited;
            // Boundary: any other failure of the first read is kept for the reader of the stream, because only a limit moves the call and every other failure must surface where it did before.
        } catch (Throwable $notALimit) {
            $failure = $notALimit;
        }

        $started = new StreamResult($this->from($deltas, $failure));
        $started->getMetadata()->set($this->answer->getMetadata()->all());
        $raw = $this->answer->getRawResult();
        if ($raw instanceof RawResultInterface) {
            $started->setRawResult($raw);
        }

        // The agent and DeferredResult::asObject() look the streamed object up on the listeners of the stream they are given, so the account's stream's object listener is listed on the passed-on stream too. It was already fed by the account's stream, so this listener stands before it to hide each delta from it and after it to show the delta again to the listeners a caller adds.
        $started->addListener($this);
        foreach ($this->answer->getListeners() as $listener) {
            if ($listener instanceof PartialObjectStreamListener) {
                $started->addListener($listener);
            }
        }
        $started->addListener($this);

        return $started;
    }

    #[Override]
    public function onDelta(DeltaEvent $event): void
    {
        $event->getMetadata()->merge($this->answer->getMetadata());
        $delta = $event->getDelta();

        if ($this->hidden instanceof DeltaInterface || !$delta instanceof DeltaInterface) {
            $event->setDelta($this->hidden ?? $delta);
            $this->hidden = null;

            return;
        }

        $this->hidden = $delta;
        $event->setDelta($this->wrapped($delta));
    }

    #[Override]
    public function onComplete(CompleteEvent $event): void
    {
        $event->getMetadata()->merge($this->answer->getMetadata());
    }

    #[Override]
    public function onError(ErrorEvent $event): void
    {
        $event->getMetadata()->merge($this->answer->getMetadata());
    }

    /**
     * @param Generator<DeltaInterface> $deltas
     *
     * @return Generator<DeltaInterface>
     */
    private function from(Generator $deltas, ?Throwable $failure): Generator
    {
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        // Read by hand, because the generator already stands on its first delta and a loop that rewinds it would refuse.
        while ($deltas->valid()) {
            yield $deltas->current();
            $deltas->next();
        }
    }

    // In a generator, because a listener that collects text deltas takes none from one.
    /**
     * @return Generator<DeltaInterface>
     */
    private function wrapped(DeltaInterface $delta): Generator
    {
        yield $delta;
    }
}
