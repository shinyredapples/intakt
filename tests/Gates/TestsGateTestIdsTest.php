<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GateResult;
use Intakt\Gates\JunitTestIds;
use Intakt\Gates\Mode;
use Intakt\Gates\PhpunitReport;
use Intakt\Gates\ProcessQueue;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\TestDurations;
use Intakt\Gates\TestJobs;
use Intakt\Gates\TestPorts;
use Intakt\Gates\TestsGate;
use Intakt\Gates\TestWorker;
use Intakt\Gates\TestWorkerCount;
use Intakt\Gates\TestWorkers;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(TestsGate::class)]
#[UsesClass(JunitTestIds::class)]
#[UsesClass(TestJobs::class)]
#[UsesClass(TestWorkerCount::class)]
#[UsesClass(ProcessQueue::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(TestWorker::class)]
#[UsesClass(TestWorkers::class)]
#[UsesClass(TestPorts::class)]
#[UsesClass(PhpunitReport::class)]
#[UsesClass(TestDurations::class)]
#[UsesClass(GateResult::class)]
#[UsesClass(Workspace::class)]
final class TestsGateTestIdsTest extends SandboxTestCase
{
    public function testTheGateNamesNoFailedTestIdsWhenTheParentDidNotAskForThem(): void
    {
        $result = $this->resultOf(new TestsGate());

        self::assertFalse($result->isPassing());
        self::assertSame('{"tests":[]}', $result->toTestIdsJson());
    }

    public function testTheGateNamesTheFailedTestIdsWhenTheParentAskedForThem(): void
    {
        $result = $this->resultOf(new TestsGate()->askingForTestIds());

        self::assertFalse($result->isPassing());
        self::assertSame('{"tests":["FailingTest::testRuns"]}', $result->toTestIdsJson());
    }

    private function resultOf(TestsGate $gate): GateResult
    {
        $sandbox = $this->sandboxWith('tests-clean');
        unlink($sandbox->root.'/tests/SampleTest.php');
        $sandbox->write('tests/FailingTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use PHPUnit\Framework\Attributes\CoversNothing;
            use PHPUnit\Framework\TestCase;

            #[CoversNothing]
            final class FailingTest extends TestCase
            {
                public function testRuns(): void
                {
                    self::fail('the forced failure');
                }
            }

            PHP);
        $workers = getenv(TestWorkerCount::VARIABLE);
        putenv(TestWorkerCount::VARIABLE.'=1');

        try {
            return $gate->run(new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null));
        } finally {
            putenv(false === $workers ? TestWorkerCount::VARIABLE : TestWorkerCount::VARIABLE.'='.$workers);
        }
    }
}
