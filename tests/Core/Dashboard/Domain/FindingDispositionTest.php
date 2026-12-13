<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\FindingDisposition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindingDisposition::class)]
final class FindingDispositionTest extends TestCase
{
    use RemovedTeamNames;

    public function testAFindingOutsideBothListsReadsAsDroppedByTheCodeReviewersVerdictStep(): void
    {
        self::assertSame("Dropped: rejected or not marked by the Code reviewers' verdict step", FindingDisposition::NotActedOn->inWords());
    }

    public function testNoCallInWordsNamesARemovedTeamName(): void
    {
        foreach (FindingDisposition::cases() as $call) {
            self::assertNamesNoRemovedTeamName($call->inWords());
        }
    }
}
