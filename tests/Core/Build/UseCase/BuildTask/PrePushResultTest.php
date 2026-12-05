<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\HandBack\Contract\RegressionRun;
use Intakt\Core\HandBack\Contract\RegressionRuns;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrePushResult::class)]
#[UsesClass(RegressionRuns::class)]
#[UsesClass(Paths::class)]
final class PrePushResultTest extends TestCase
{
    public function testAFailedCheckNeverReachesTheNextCheckAndKeepsItsSeconds(): void
    {
        $checked = new PrePushResult('the check command failed (exit code 2)', null, 90);

        $result = $checked->thenFailedBy(static fn (): never => throw new LogicException('the next check ran after a failed one'));

        self::assertSame($checked, $result);
    }

    public function testANextCheckThatFailsAPassedHeadKeepsTheCheckJobsSecondsAndDropsTheRuns(): void
    {
        $checked = new PrePushResult(null, new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed), 250);

        $result = $checked->thenFailedBy(static fn (): PrePushResult => new PrePushResult('the pull request text is sent back to the builder', null, cause: OutcomeCause::FailedChecks));

        self::assertSame(['the pull request text is sent back to the builder', null, 250, OutcomeCause::FailedChecks], [$result->failure, $result->runs, $result->checkSeconds, $result->cause]);
    }

    public function testANextCheckThatCouldNotRunFailsThePassedHeadWithoutACause(): void
    {
        $checked = new PrePushResult(null, null, 250);

        $result = $checked->thenFailedBy(static fn (): PrePushResult => new PrePushResult('the repository cannot be found', null));

        self::assertSame(['the repository cannot be found', 250, null], [$result->failure, $result->checkSeconds, $result->cause]);
    }

    public function testANextCheckThatPassesLeavesThePassedResultAsItWas(): void
    {
        $checked = new PrePushResult(null, null, 250);

        self::assertSame($checked, $checked->thenFailedBy(static fn (): ?PrePushResult => null));
    }
}
