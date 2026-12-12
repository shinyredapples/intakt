<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\TestWorkerCount;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CheckCommand::class)]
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
            public function testReportsAnAssertionFailure(): void
            {
                self::fail('the distinctive assertion message');
            }
        }

        FIXTURE;

    public function testTheRawReportHoldsTheFailedGatesAndTestIdsAndNoMessage(): void
    {
        $cache = $this->emptySandbox();
        $raw = $cache->root.'/raw.json';

        $run = $this->failingSandbox()->checkWith(['INTAKT_GATES_CACHE' => $cache->root, 'INTAKT_CHECK_RESULT' => $raw, TestWorkerCount::VARIABLE => '1'], '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertSame('{"failed":["tests"],"tests":["SampleTest::testReportsAnAssertionFailure"]}', file_get_contents($raw));
        self::assertStringNotContainsString(self::MESSAGE, (string) file_get_contents($raw));
    }

    public function testWithoutTheVariableNothingIsWrittenAndTheMessageStaysInTheOutputAndTheFullReport(): void
    {
        $cache = $this->emptySandbox();
        $sandbox = $this->failingSandbox();

        $run = $sandbox->checkWith(['INTAKT_GATES_CACHE' => $cache->root, 'INTAKT_CHECK_RESULT' => '', TestWorkerCount::VARIABLE => '1'], '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString(self::MESSAGE, $run->findingsOf('tests'));
        self::assertSame([], glob($cache->root.'/raw*'));
        $reports = glob($sandbox->root.'/var/check/report-*.json');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        self::assertStringContainsString(self::MESSAGE, (string) file_get_contents($reports[0]));
        self::assertStringNotContainsString('"tests":', (string) file_get_contents($reports[0]));
    }

    public function testAPassingRunWritesEmptyLists(): void
    {
        $cache = $this->emptySandbox();
        $raw = $cache->root.'/raw.json';

        $run = $this->sandboxWith('tests-clean')->checkWith(['INTAKT_GATES_CACHE' => $cache->root, 'INTAKT_CHECK_RESULT' => $raw, TestWorkerCount::VARIABLE => '1'], '--only=tests');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertSame('{"failed":[],"tests":[]}', file_get_contents($raw));
    }

    private function failingSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('tests-clean');
        $sandbox->write('tests/SampleTest.php', self::FAILING_TEST);

        return $sandbox;
    }
}
