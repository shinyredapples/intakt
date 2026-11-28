<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Contract;

use Intakt\Core\Dashboard\Contract\LiveEvent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LiveEvent::class)]
final class LiveEventTest extends TestCase
{
    public function testAnEventCarriesItsTopicAndItsTurboStream(): void
    {
        $event = new LiveEvent('dashboard/projects', '<turbo-stream action="refresh"></turbo-stream>');

        self::assertSame(['dashboard/projects', '<turbo-stream action="refresh"></turbo-stream>', null], [$event->topic, $event->turboStream, $event->id]);
    }

    public function testAnEventMayCarryTheIdTheHubKnowsItBy(): void
    {
        self::assertSame('urn:uuid:0196e3a0-0000-7000-8000-000000000001', new LiveEvent('dashboard/history', '<turbo-stream action="refresh"></turbo-stream>', 'urn:uuid:0196e3a0-0000-7000-8000-000000000001')->id);
    }

    public function testAnEventWithABlankIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LiveEvent('dashboard/history', '<turbo-stream action="refresh"></turbo-stream>', ' ');
    }

    public function testAnEventWithoutATopicIsRefusedBecauseNoPageCouldEverReceiveIt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LiveEvent('', '<turbo-stream action="refresh"></turbo-stream>');
    }

    public function testAnEventWithABlankTopicIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LiveEvent(' ', '<turbo-stream action="refresh"></turbo-stream>');
    }
}
