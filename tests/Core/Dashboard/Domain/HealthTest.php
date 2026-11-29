<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Health::class)]
#[UsesClass(HealthPiece::class)]
final class HealthTest extends TestCase
{
    public function testAHealthyInstallReportsNoBrokenPieces(): void
    {
        $health = new Health([HealthPiece::working('Hub', 'Healthy.'), HealthPiece::idle('Forge', 'No App.')]);

        self::assertSame([0, 1, 1], [$health->brokenCount(), $health->workingCount(), $health->idleCount()]);
    }

    public function testBrokenPiecesComeFirstInTheOrderTheyWereGiven(): void
    {
        $health = new Health([HealthPiece::working('Hub', 'Healthy.'), HealthPiece::broken('Forge', 'down'), HealthPiece::broken('Threads', 'none')]);

        self::assertSame(['Forge', 'Threads', 'Hub'], array_map(static fn (HealthPiece $piece): string => $piece->name, $health->pieces));
        self::assertSame(2, $health->brokenCount());
    }
}
