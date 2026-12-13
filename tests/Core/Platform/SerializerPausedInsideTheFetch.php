<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Closure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// Runs a probe when Doctrine's receiver decodes a row, because that happens inside the real get(): after the row is marked delivered and before the tracked receiver takes its lock.
final readonly class SerializerPausedInsideTheFetch implements SerializerInterface
{
    /**
     * @param Closure(): void $probe
     */
    public function __construct(private Closure $probe, private PhpSerializer $serializer = new PhpSerializer())
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        ($this->probe)();

        return $this->serializer->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->serializer->encode($envelope);
    }
}
