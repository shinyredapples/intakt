<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\Branch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Branch::class)]
final class BranchTest extends TestCase
{
    public function testAReworkBranchIsItsHeadsLowercaseHexDigest(): void
    {
        self::assertMatchesRegularExpression('/^head-sha256\/[0-9a-f]{64}$/', Branch::of('intakt', 7, 'fix/API')->name);
        self::assertMatchesRegularExpression('/^head-sha256\/[0-9a-f]{64}$/', Branch::of('intakt', 8, 'fix/api')->name);
    }

    // A case-insensitive collation compares the keys as if lowercased, so the keys must still differ after lowercasing.
    public function testTwoHeadsThatDifferOnlyInCaseKeepDifferentKeysAfterLowercasing(): void
    {
        self::assertNotSame(
            strtolower(Branch::of('intakt', 7, 'fix/API')->name),
            strtolower(Branch::of('intakt', 8, 'fix/api')->name),
        );
    }

    public function testAFreshBuildIsNamedByItsIssue(): void
    {
        self::assertSame('issue/7', Branch::of('intakt', 7, null)->name);
    }
}
