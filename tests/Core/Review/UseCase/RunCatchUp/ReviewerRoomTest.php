<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunCatchUp;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpAttempt;
use Intakt\Core\Review\UseCase\RunCatchUp\ReviewerRoom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewerRoom::class)]
#[UsesClass(CatchUpAttempt::class)]
#[UsesClass(CatchUpDue::class)]
final class ReviewerRoomTest extends TestCase
{
    private const string OWN = 'acme/reviewer:first';

    private const string FALLBACK = 'acme/reviewer:second';

    private const string FAILED_ON = 'openai_compatible.default';

    public function testAFreePinnedFallbackGivesRoomWhileTheOwnModelIsOutOnEveryAccount(): void
    {
        $room = $this->roomWith([self::OWN => ['' => 60, self::FAILED_ON => 60]]);

        self::assertSame(self::OWN, $room->freeModelFor($this->attemptBeside(self::FAILED_ON))?->model);
    }

    // The selection still sends such a call for the own model, because it sees the refused account free, and the call would be refused after its change was cloned.
    public function testAFreePinnedFallbackGivesNoRoomWhileTheOwnModelIsFreeOnlyOnTheRefusedAccount(): void
    {
        $room = $this->roomWith([self::OWN => ['' => 0, self::FAILED_ON => 60]]);

        self::assertNull($room->freeModelFor($this->attemptBeside(self::FAILED_ON)));
        self::assertSame(self::OWN, $room->freeModelFor($this->attemptBeside(null))?->model);
    }

    /**
     * @param array<string, array<string, int>> $waits
     */
    private function roomWith(array $waits): ReviewerRoom
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'openai_compatible', 'model' => self::OWN, 'substitutes' => [['provider' => 'openai_compatible', 'model' => self::FALLBACK]]]]]], []);
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('secondsUntilFree')->willReturnCallback(static fn (ResolvedModel $model, ?string $except = null): int => $waits[$model->model][$except ?? ''] ?? 0);

        return new ReviewerRoom($resolver, $tiers);
    }

    private function attemptBeside(?string $except): CatchUpAttempt
    {
        return new CatchUpAttempt(new CatchUpDue('round', 'reviewer', 'role', Tier::Standard, 'alpha', 'change', 'head', 'main', 'landed', new DateTimeImmutable('2026-10-28T10:00:00+00:00'), false), $except);
    }
}
