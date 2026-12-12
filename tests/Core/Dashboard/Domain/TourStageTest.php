<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\TourStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TourStage::class)]
final class TourStageTest extends TestCase
{
    use RemovedTeamNames;

    public function testTheWeighingStageNamesTheCodeReviewersVerdictStep(): void
    {
        self::assertSame("The Code reviewers' verdict step checks every finding.", TourStage::VerdictStepWeighs->sentence());
    }

    public function testNoTourStageSentenceNamesARemovedTeamName(): void
    {
        foreach (TourStage::cases() as $stage) {
            self::assertNamesNoRemovedTeamName($stage->sentence());
        }
    }
}
