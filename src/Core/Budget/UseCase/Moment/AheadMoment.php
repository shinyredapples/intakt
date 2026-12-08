<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Moment;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

// The owner types the moment, and UTC is what Intakt stores, so a typed moment without a zone is read as UTC.
final readonly class AheadMoment
{
    private const array FORMATS = ['Y-m-d\\TH:i', 'Y-m-d\\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'];

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws MomentNotAccepted
     */
    public function parse(string $text): DateTimeImmutable
    {
        $moment = $this->read($text);
        if ($moment <= $this->clock->now()) {
            throw MomentNotAccepted::notAhead();
        }

        return $moment;
    }

    // A date that overflows (the 31st of June) is a warning, not a failure, so the warnings are refused too.
    private function read(string $text): DateTimeImmutable
    {
        foreach (self::FORMATS as $format) {
            $moment = DateTimeImmutable::createFromFormat('!'.$format, $text, new DateTimeZone('UTC'));
            if ($moment instanceof DateTimeImmutable && false === DateTimeImmutable::getLastErrors()) {
                return $moment;
            }
        }

        throw MomentNotAccepted::unreadable($text);
    }
}
