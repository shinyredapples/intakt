<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Domain;

use Intakt\Core\Maintainer\Domain\Advisory;
use Intakt\Core\Maintainer\Domain\AdvisoryBlockerText;
use Intakt\Core\Maintainer\Domain\AdvisoryFinding;
use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdvisoryBlockerText::class)]
#[CoversClass(AdvisoryFinding::class)]
#[UsesClass(Advisory::class)]
#[UsesClass(AdvisoryBlocker::class)]
#[UsesClass(CommitId::class)]
final class AdvisoryBlockerTextTest extends TestCase
{
    public function testTheSetIsTheSameInAnyOrderAndTheTitleNamesEachPackageOnce(): void
    {
        $one = $this->text(new Advisory('A', 'b/b'), new Advisory('B', 'a/a'), new Advisory('C', 'a/a'));
        $other = $this->text(new Advisory('C', 'a/a'), new Advisory('A', 'b/b'), new Advisory('B', 'a/a'));

        self::assertSame($one->set, $other->set);
        self::assertNotSame($one->set, $this->text(new Advisory('A', 'b/b'))->set);
        self::assertSame('Update a/a, b/b: security advisories on main', $one->title);
    }

    public function testTheLongestNamesLeaveATitleGitHubStores(): void
    {
        $title = $this->text(new Advisory('A', str_repeat('a', 200)), new Advisory('B', str_repeat('b', 200)))->title;

        self::assertStringEndsWith('a and 1 more: security advisories on main', $title);
        self::assertLessThanOrEqual(256, strlen($title));
    }

    public function testAHundredAdvisoriesAreListedAndTheRestIsCounted(): void
    {
        $advisories = array_map(static fn (int $number): Advisory => new Advisory('id-'.$number, 'a/a'), range(1, 101));

        self::assertStringNotContainsString('more', $this->text(...array_slice($advisories, 0, 100))->body);
        self::assertStringContainsString("- `a/a`: `id-100`\n- and 1 more\n", $this->text(...$advisories)->body);
    }

    // Neither place named, because main's own CI may still be green when two open heads started the audit.
    public function testTheTextSaysThatCiFailsTheAuditAndNamesNoPlaceItFailed(): void
    {
        self::assertStringStartsWith('CI fails the dependency audit on the packages main locks. Intakt audited the `composer.lock` of main at '.str_repeat('a', 40).' itself', $this->text(new Advisory('A', 'a/a'))->body);
    }

    public function testABacktickInANameCannotEndItsCodeSpan(): void
    {
        self::assertStringContainsString("- `a/a'@all`: `A'`\n", $this->text(new Advisory('A`', 'a/a`@all'))->body);
    }

    private function text(Advisory $first, Advisory ...$more): AdvisoryBlocker
    {
        return AdvisoryBlockerText::of(new AdvisoryFinding('widget', new CommitId(str_repeat('a', 40)), '2026-12-21T09:00:00+00:00', [$first, ...array_values($more)]));
    }
}
