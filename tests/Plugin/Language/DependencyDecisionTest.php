<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Language;

use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Intakt\Plugin\Language\Contract\NewPackage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DependencyDecision::class)]
#[UsesClass(DependencyFinding::class)]
#[UsesClass(NewPackage::class)]
final class DependencyDecisionTest extends TestCase
{
    public function testADecisionWithoutFindingsIsRoutine(): void
    {
        self::assertFalse(DependencyDecision::of([], [new NewPackage('symfony/uid')])->needsOwner());
    }

    public function testADecisionWithAFindingNeedsTheOwner(): void
    {
        self::assertTrue(DependencyDecision::of([new DependencyFinding('acme/tool', 'is not from a trusted vendor')], [])->needsOwner());
    }

    public function testAnUnreadableFileNeedsTheOwnerAndSaysWhy(): void
    {
        $decision = DependencyDecision::unreadable('composer.lock', 'composer.lock cannot be read: Syntax error');

        self::assertTrue($decision->needsOwner());
        self::assertEquals([new DependencyFinding('composer.lock', 'composer.lock cannot be read: Syntax error')], $decision->findings);
        self::assertSame([], $decision->newPackages);
    }

    public function testNewPackagesAreListedOnceByNameAndSortedByName(): void
    {
        $decision = DependencyDecision::of([], [new NewPackage('symfony/uid'), new NewPackage('acme/tool'), new NewPackage('symfony/uid')]);

        self::assertEquals([new NewPackage('acme/tool'), new NewPackage('symfony/uid')], $decision->newPackages);
    }

    public function testNewPackageNamesThatReadAsNumbersSortAsNumbers(): void
    {
        $decision = DependencyDecision::of([], [new NewPackage('php'), new NewPackage('10'), new NewPackage('9'), new NewPackage('10')]);

        self::assertSame(['9', '10', 'php'], array_map(static fn (NewPackage $package): string => $package->name, $decision->newPackages));
    }

    public function testCombinedDecisionsKeepEveryFindingAndPackageOnce(): void
    {
        $first = DependencyDecision::of([new DependencyFinding('acme/tool', 'is not from a trusted vendor')], [new NewPackage('acme/tool')]);
        $second = DependencyDecision::of([new DependencyFinding('acme/tool', 'is not from a trusted vendor'), new DependencyFinding('acme/other', 'was removed from composer.lock')], [new NewPackage('acme/tool')]);

        $combined = DependencyDecision::combined($first, $second);

        self::assertEquals([new DependencyFinding('acme/tool', 'is not from a trusted vendor'), new DependencyFinding('acme/other', 'was removed from composer.lock')], $combined->findings);
        self::assertEquals([new NewPackage('acme/tool')], $combined->newPackages);
    }

    // In either order, because git promises none for the merge bases.
    public function testCombinedDecisionsAreNamedByAllOfThemAndNotAtAllOnceOneIsUnread(): void
    {
        [$first, $second, $unread] = [DependencyDecision::of([], [], 'one'), DependencyDecision::of([], [], 'two'), DependencyDecision::of([], [])];

        self::assertSame('one', DependencyDecision::combined($first, $first)->identity);
        self::assertSame(DependencyDecision::combined($first, $second)->identity, DependencyDecision::combined($second, $first)->identity);
        self::assertNotContains(DependencyDecision::combined($first, $second)->identity, ['one', 'two', null]);
        self::assertNull(DependencyDecision::combined($first, $unread)->identity);
    }

    public function testAChangeComparedWithNothingNeedsTheOwnerAndHasNoIdentity(): void
    {
        $decision = DependencyDecision::combined();

        self::assertSame([true, null], [$decision->needsOwner(), $decision->identity]);
    }

    public function testFindingsWhoseSubjectAndReasonOnlyJoinAlikeStayApart(): void
    {
        $decision = DependencyDecision::of([new DependencyFinding('a', 'bc'), new DependencyFinding('ab', 'c')], []);

        self::assertCount(2, $decision->findings);
    }
}
