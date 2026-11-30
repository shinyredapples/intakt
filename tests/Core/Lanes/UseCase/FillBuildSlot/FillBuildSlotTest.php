<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[CoversClass(FillBuildSlot::class)]
final class FillBuildSlotTest extends TestCase
{
    // The previous release queued a fill with its project first; the body is built from this release's own encoding, so only the message's shape differs.
    public function testAFillThePreviousReleaseQueuedStillDecodesToItsSlot(): void
    {
        $serializer = new PhpSerializer();
        $envelope = new Envelope(new FillBuildSlot(1));
        $class = FillBuildSlot::class;
        $previous = sprintf('O:%d:"%s":2:{s:7:"project";s:5:"alpha";s:4:"slot";i:1;}', strlen($class), $class);
        $body = str_replace(serialize($envelope->getMessage()), $previous, serialize($envelope), $replaced);
        self::assertSame(1, $replaced);

        $decoded = $serializer->decode(['body' => addslashes($body)])->getMessage();

        self::assertEquals(new FillBuildSlot(1, 'alpha'), $decoded);
    }

    public function testAFillThisReleaseQueuesStillNamesAProjectForThePreviousRelease(): void
    {
        $serializer = new PhpSerializer();

        $body = $serializer->encode(new Envelope(new FillBuildSlot(2, 'beta')))['body'];

        self::assertStringContainsString('s:7:"project";s:4:"beta";', stripslashes($body));
    }
}
