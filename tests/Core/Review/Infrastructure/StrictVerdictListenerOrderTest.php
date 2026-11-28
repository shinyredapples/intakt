<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\StrictVerdictSubscriber;
use Intakt\Kernel;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[CoversClass(StrictVerdictSubscriber::class)]
#[UsesClass(Kernel::class)]
final class StrictVerdictListenerOrderTest extends KernelTestCase
{
    public function testTheContainerRunsTheStrictVerdictListenerOnTheResultEventAtPriorityTen(): void
    {
        $events = $this->events();
        $listener = array_find($events->getListeners(ResultEvent::class), static fn (mixed $listener): bool => is_array($listener) && $listener[0] instanceof StrictVerdictSubscriber);

        self::assertIsArray($listener);
        self::assertSame('processResult', $listener[1]);
        self::assertSame(10, $events->getListenerPriority(ResultEvent::class, $listener));
    }

    public function testTheContainerRunsTheStrictVerdictListenerBeforeSymfonyAisStructuredOutput(): void
    {
        $order = array_map(
            static fn (mixed $listener): string => is_array($listener) ? get_debug_type($listener[0]) : get_debug_type($listener),
            $this->events()->getListeners(ResultEvent::class),
        );

        self::assertSame([StrictVerdictSubscriber::class, PlatformSubscriber::class], array_values(array_intersect($order, [StrictVerdictSubscriber::class, PlatformSubscriber::class])));
    }

    private function events(): EventDispatcherInterface
    {
        $events = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $events);

        return $events;
    }
}
