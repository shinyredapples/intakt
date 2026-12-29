<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MainAtCiRun;
use LogicException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// For the lane tests whose projects live on no forge: they have no main a head could be behind, so a question to the clone would fail the test loudly.
final class NoMainToHold
{
    public static function create(): MainAtCiRun
    {
        return new MainAtCiRun([], self::noQueries(), []);
    }

    private static function noQueries(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new LogicException('No clone is asked without a main.');
            }
        };
    }
}
