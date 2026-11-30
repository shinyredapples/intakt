<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\WorkSource\Contract;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PassedOverTasks::class)]
final class PassedOverTasksTest extends TestCase
{
    public function testAddingATaskLeavesTheOriginalAsItWas(): void
    {
        $passedOver = new PassedOverTasks(7);
        $more = $passedOver->with(8);

        self::assertSame([true, false], [$passedOver->contains(7), $passedOver->contains(8)]);
        self::assertSame([true, true, false], [$more->contains(7), $more->contains(8), $more->contains(9)]);
    }
}
