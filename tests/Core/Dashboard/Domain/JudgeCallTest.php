<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\JudgeCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JudgeCall::class)]
final class JudgeCallTest extends TestCase
{
    use RemovedTeamNames;

    public function testAFindingOutsideBothListsReadsAsDroppedByTheCodeReviewersVerdictStep(): void
    {
        self::assertSame("Dropped: rejected or not marked by the Code reviewers' verdict step", JudgeCall::NotActedOn->inWords());
    }

    public function testNoCallInWordsNamesARemovedTeamName(): void
    {
        foreach (JudgeCall::cases() as $call) {
            self::assertNamesNoRemovedTeamName($call->inWords());
        }
    }
}
