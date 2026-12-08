<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Moment;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

// The owner types the moment, and UTC is what Intakt stores, so a typed moment without a zone is read as UTC.
final readonly class AheadMoment
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws MomentNotAccepted
     */
    public function parse(string $text): DateTimeImmutable
    {
        try {
            $moment = new DateTimeImmutable($text, new DateTimeZone('UTC'));
        } catch (DateMalformedStringException) {
            throw MomentNotAccepted::unreadable($text);
        }

        if ($moment <= $this->clock->now()) {
            throw MomentNotAccepted::notAhead();
        }

        return $moment;
    }
}
