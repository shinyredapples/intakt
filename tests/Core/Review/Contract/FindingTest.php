<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Finding::class)]
final class FindingTest extends TestCase
{
    public function testAnOwnerP2WaitsOnTheOwner(): void
    {
        self::assertTrue($this->finding(Severity::P2, FixableBy::Owner)->waitsOnTheOwner());
    }

    public function testAnOwnerP3WaitsOnNobody(): void
    {
        self::assertFalse($this->finding(Severity::P3, FixableBy::Owner)->waitsOnTheOwner());
    }

    public function testADeveloperP1DoesNotWaitOnTheOwner(): void
    {
        self::assertFalse($this->finding(Severity::P1, FixableBy::Developer)->waitsOnTheOwner());
    }

    private function finding(Severity $severity, FixableBy $fixableBy): Finding
    {
        return new Finding('F1', $severity, 'docs/plan.md', 3, null, 'The owner evidence E2 is missing.', $fixableBy, false, 'Needs the owner: E2', null);
    }
}
