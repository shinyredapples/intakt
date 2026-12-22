<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConsumerState::class)]
#[UsesClass(ConsumerProcess::class)]
final class ConsumerStateTest extends TestCase
{
    public function testAConsumerIsToldToRunThenWithWhichCodeItExited(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ['php', '-r', 'sleep(30);'], []);

        try {
            $whileRunning = ConsumerState::inWords($consumer);
        } finally {
            $consumer->signal(SIGKILL);
            $consumer->endedWithin(30.0);
        }

        self::assertSame(['is still running', 'exited with code 137'], [$whileRunning, ConsumerState::inWords($consumer)]);
    }

    public function testAMissingConsumerIsToldAsNeverStarted(): void
    {
        self::assertSame('was never started', ConsumerState::inWords(null));
    }
}
