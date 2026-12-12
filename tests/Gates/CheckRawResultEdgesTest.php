<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\JunitTestIds;
use Intakt\Gates\PhpunitReport;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\RawResult;
use Intakt\Gates\TestWorkerCount;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\NativeClock;

#[CoversClass(CheckCommand::class)]
#[CoversClass(RawResult::class)]
#[CoversClass(JunitTestIds::class)]
#[CoversClass(PhpunitReport::class)]
final class CheckRawResultEdgesTest extends SandboxTestCase
{
    private const string RAW = '{"failed":["tests"],"tests":["SampleTest::testReportsAnAssertionFailure"]}';

    public function testALaterFailedTestNamedInAnEarlierMessageKeepsItsPlainId(): void
    {
        $cache = $this->emptySandbox();
        $raw = $cache->root.'/raw.json';
        $sandbox = $this->sandboxWithTest(<<<'PHP'
                public function testFirstFailure(): void
                {
                    self::fail("first diagnostic\n\n1) SampleTest::testSecondFailure extra text");
                }

                public function testSecondFailure(): void
                {
                    self::fail('second diagnostic');
                }
            PHP);

        $run = $sandbox->checkWith($this->environment($cache, $raw), '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertSame('{"failed":["tests"],"tests":["SampleTest::testFirstFailure","SampleTest::testSecondFailure"]}', file_get_contents($raw));
    }

    public function testFailedDataProviderCasesAreNamedWithoutTheirDataAndAPassingTestNamedInTheirMessageIsNot(): void
    {
        $cache = $this->emptySandbox();
        $raw = $cache->root.'/raw.json';
        $sandbox = $this->sandboxWithTest(<<<'PHP'
                public static function rows(): iterable
                {
                    yield 'named row' => ['a'];
                    yield ['b'];
                }

                #[DataProvider('rows')]
                public function testFailsWithData(string $value): void
                {
                    self::fail("message {$value}\n\n1) SampleTest::testPasses");
                }

                public function testPasses(): void
                {
                    self::assertTrue(true);
                }
            PHP);

        $run = $sandbox->checkWith($this->environment($cache, $raw), '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertSame(
            ['failed' => ['tests'], 'tests' => ['SampleTest::testFailsWithData@named row', 'SampleTest::testFailsWithData#0']],
            json_decode((string) file_get_contents($raw), true),
        );
    }

    public function testTheTestIdsReachTheRawReportWhenTheTemporaryFolderIsInsideTheTree(): void
    {
        $cache = $this->emptySandbox();
        $raw = $cache->root.'/raw.json';
        $sandbox = $this->sandboxWithTest(<<<'PHP'
                public function testReportsAnAssertionFailure(): void
                {
                    self::fail(getenv('INTAKT_CHECK_RESULT') === false ? 'ordinary assertion failure' : 'the child saw the variable');
                }
            PHP);

        $run = $sandbox->checkWith(['TMPDIR' => $sandbox->root, ...$this->environment($cache, $raw)], '--only=tests');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString('ordinary assertion failure', $run->output());
        self::assertStringNotContainsString('"report":', $run->output());
        self::assertSame(self::RAW, file_get_contents($raw));
    }

    public function testReusingAPassReplacesAnEarlierRawReport(): void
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
        file_put_contents($raw, self::RAW);
        self::assertSame(0, $sandbox->check('--only=dashes')->exitCode());

        $reused = $sandbox->checkWith([RawResult::VARIABLE => $raw], '--only=dashes', '--reuse');

        self::assertSame(0, $reused->exitCode(), $reused->output());
        self::assertStringContainsString('"reused":true', $reused->output());
        self::assertSame('{"failed":[],"tests":[]}', file_get_contents($raw));
    }

    public function testARunThatStopsBeforeItsGatesLeavesNoEarlierRawReport(): void
    {
        $outside = $this->emptySandbox();
        $raw = $outside->root.'/raw.json';
        file_put_contents($raw, self::RAW);

        $run = $this->emptySandbox()->checkWith([RawResult::VARIABLE => $raw], '--only=no-such-gate');

        self::assertSame(2, $run->exitCode(), $run->output());
        self::assertFileDoesNotExist($raw);
    }

    public function testARunWithoutItsPackagesLeavesNoEarlierRawReport(): void
    {
        $home = $this->emptySandbox();
        $home->write('bin/check', (string) file_get_contents(dirname(__DIR__, 2).'/bin/check'));
        $raw = $this->emptySandbox()->root.'/raw.json';
        file_put_contents($raw, self::RAW);

        $run = new ProcessRunner()->run([PHP_BINARY, $home->root.'/bin/check'], $home->root, [RawResult::VARIABLE => $raw]);

        self::assertSame(2, $run->exitCode, $run->output);
        self::assertFileDoesNotExist($raw);
    }

    public function testAShortWriteLeavesNeitherAReportNorAPartialFile(): void
    {
        $folder = $this->emptySandbox();
        $raw = $folder->root.'/raw.json';
        $folder->write('short-write.php', sprintf(<<<'PHP'
            <?php

            declare(strict_types=1);

            require %s;

            pcntl_signal(SIGXFSZ, SIG_IGN);
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 8, 8) || exit(3);
            Intakt\Gates\RawResult::asked()?->write(['tests'], []);

            PHP, var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true)));

        $run = new ProcessRunner()->run([PHP_BINARY, $folder->root.'/short-write.php'], $folder->root, [RawResult::VARIABLE => $raw]);

        self::assertSame(0, $run->exitCode, $run->output.$run->errors);
        self::assertSame(['short-write.php'], array_values(array_diff((array) scandir($folder->root), ['.', '..'])));
    }

    public function testATargetNameNearTheFilenameLimitStillReceivesTheWholeReport(): void
    {
        $folder = $this->emptySandbox();
        $raw = $folder->root.'/'.str_repeat('r', 245).'.json';
        $before = getenv(RawResult::VARIABLE);
        putenv(RawResult::VARIABLE.'='.$raw);

        try {
            RawResult::asked()?->write(['tests'], []);
        } finally {
            putenv(false === $before ? RawResult::VARIABLE : RawResult::VARIABLE.'='.$before);
        }

        self::assertFileExists($raw);
        self::assertSame('{"failed":["tests"],"tests":[]}', file_get_contents($raw));
        self::assertSame([basename($raw)], array_values(array_diff((array) scandir($folder->root), ['.', '..'])));
    }

    private function sandboxWithTest(string $methods): Sandbox
    {
        $sandbox = $this->sandboxWith('tests-clean');
        $sandbox->write('tests/SampleTest.php', <<<PHP
            <?php

            declare(strict_types=1);

            use PHPUnit\\Framework\\Attributes\\CoversNothing;
            use PHPUnit\\Framework\\Attributes\\DataProvider;
            use PHPUnit\\Framework\\TestCase;

            #[CoversNothing]
            final class SampleTest extends TestCase
            {
            {$methods}
            }

            PHP);

        return $sandbox;
    }

    /**
     * @return array<string, string>
     */
    private function environment(Sandbox $cache, string $raw): array
    {
        return ['INTAKT_GATES_CACHE' => $cache->root, RawResult::VARIABLE => $raw, TestWorkerCount::VARIABLE => '1'];
    }
}
