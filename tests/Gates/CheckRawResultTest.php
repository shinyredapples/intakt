<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\GateSlots;
use Intakt\Gates\JunitTestIds;
use Intakt\Gates\PhpunitReport;
use Intakt\Gates\RawResult;
use Intakt\Gates\TestWorkerCount;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\NativeClock;

#[CoversClass(CheckCommand::class)]
#[CoversClass(RawResult::class)]
#[CoversClass(JunitTestIds::class)]
#[CoversClass(PhpunitReport::class)]
final class CheckRawResultTest extends SandboxTestCase
{
    private const string MESSAGE = 'the distinctive assertion message';

    private const string FAILING_TEST = <<<'FIXTURE'
        <?php

        declare(strict_types=1);

        use PHPUnit\Framework\Attributes\CoversNothing;
        use PHPUnit\Framework\TestCase;

        #[CoversNothing]
        final class SampleTest extends TestCase
        {
            public function testFirstFailure(): void
            {
                self::fail("the distinctive assertion message\n\n1) SampleTest::testSecondFailure extra text");
            }

            public function testSecondFailure(): void
            {
                self::fail(getenv('INTAKT_CHECK_RESULT') === false ? 'second diagnostic' : 'the child saw the variable');
            }
        }

        FIXTURE;

    private const string STALE = '{"failed":["tests"],"tests":["SampleTest::testStale"]}';

    // Because each nested check costs the gate suite seconds, this one run also covers a later test named in an earlier message and a temporary folder inside the tree, where there is no scratch folder for the whole result.
    public function testTheRawReportHoldsTheFailedGatesAndOnlyThePlainTestIds(): void
    {
        $outside = $this->emptySandbox();
        $raw = $outside->root.'/raw.json';
        file_put_contents($raw, self::STALE);
        $sandbox = $this->failingSandbox();

        $run = $sandbox->checkWith(['TMPDIR' => $sandbox->root, 'INTAKT_GATES_CACHE' => $outside->root, RawResult::VARIABLE => $raw, TestWorkerCount::VARIABLE => '1'], '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString('second diagnostic', $run->output());
        self::assertSame('{"failed":["tests"],"tests":["SampleTest::testFirstFailure","SampleTest::testSecondFailure"]}', file_get_contents($raw));
        self::assertSame([], glob($outside->root.'/.raw-*'));
    }

    public function testWithoutTheVariableNothingIsWrittenAndTheMessageStaysInTheOutputAndTheFullReport(): void
    {
        $cache = $this->emptySandbox();
        $sandbox = $this->failingSandbox();

        $run = $sandbox->checkWith(['INTAKT_GATES_CACHE' => $cache->root, RawResult::VARIABLE => '', TestWorkerCount::VARIABLE => '1'], '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString(self::MESSAGE, $run->findingsOf('tests'));
        self::assertSame([], glob($cache->root.'/raw*'));
        $reports = glob($sandbox->root.'/var/check/report-*.json');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        self::assertStringContainsString(self::MESSAGE, (string) file_get_contents($reports[0]));
        self::assertStringNotContainsString('"tests":', (string) file_get_contents($reports[0]));
    }

    public function testReusingAPassReplacesAnEarlierRawReportWithEmptyLists(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', "/var/\n");
        mkdir($sandbox->root.'/var');
        $sandbox->commitAll('feat: start');
        // Because the fingerprint reads file times in whole seconds, a pass recorded in the second of the last write is not reused.
        $clock = new NativeClock();
        $clock->sleep(1.02 - (float) $clock->now()->format('0.u'));
        $outside = $this->emptySandbox();
        $raw = $outside->root.'/raw.json';
        file_put_contents($raw, self::STALE);
        self::assertSame(0, $sandbox->checkWith([GateSlots::VARIABLE => '1'], '--only=dashes')->exitCode());

        $reused = $sandbox->checkWith([GateSlots::VARIABLE => '1', RawResult::VARIABLE => $raw], '--only=dashes', '--reuse');

        self::assertSame(0, $reused->exitCode(), $reused->output());
        self::assertStringContainsString('"reused":true', $reused->output());
        self::assertSame('{"failed":[],"tests":[]}', file_get_contents($raw));
    }

    private function failingSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('tests-clean');
        $sandbox->write('tests/SampleTest.php', self::FAILING_TEST);

        return $sandbox;
    }
}
