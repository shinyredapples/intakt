<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\RawResult;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CheckCommand::class)]
#[CoversClass(RawResult::class)]
final class CheckRawResultEdgesTest extends SandboxTestCase
{
    private const string RAW = '{"failed":["tests"],"tests":["SampleTest::testReportsAnAssertionFailure"]}';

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
        $home = $this->checkWithoutPackages();
        $raw = $this->emptySandbox()->root.'/raw.json';
        file_put_contents($raw, self::RAW);

        $run = new ProcessRunner()->run([PHP_BINARY, $home->root.'/bin/check'], $home->root, [RawResult::VARIABLE => $raw]);

        self::assertSame(2, $run->exitCode, $run->output);
        self::assertSame('{"error":"run composer install first"}'."\n", $run->output);
        self::assertFileDoesNotExist($raw);
    }

    public function testAnEarlierRawReportThatCannotBeRemovedStopsTheRunWithAnError(): void
    {
        $home = $this->checkWithoutPackages();
        $locked = $this->emptySandbox();
        $raw = $locked->root.'/raw.json';
        file_put_contents($raw, self::RAW);
        chmod($locked->root, 0o555);

        try {
            $run = new ProcessRunner()->run([PHP_BINARY, $home->root.'/bin/check'], $home->root, [RawResult::VARIABLE => $raw]);
        } finally {
            chmod($locked->root, 0o755);
        }

        self::assertSame(2, $run->exitCode, $run->output);
        self::assertSame('{"error":"cannot remove the earlier raw report"}'."\n", $run->output);
    }

    public function testNoEarlierRawReportLetsTheRunGoOn(): void
    {
        $raw = $this->emptySandbox()->root.'/raw.json';
        $before = getenv(RawResult::VARIABLE);
        putenv(RawResult::VARIABLE.'='.$raw);

        try {
            $removed = RawResult::removeEarlier();
        } finally {
            putenv(false === $before ? RawResult::VARIABLE : RawResult::VARIABLE.'='.$before);
        }

        self::assertTrue($removed);
    }

    public function testWithoutTheVariableOrWithAnEmptyOneNoRawReportIsAskedForAndNothingIsRemoved(): void
    {
        $before = getenv(RawResult::VARIABLE);
        $asked = [];
        $removed = [];

        try {
            foreach ([RawResult::VARIABLE, RawResult::VARIABLE.'='] as $setting) {
                putenv($setting);
                $asked[] = RawResult::asked();
                $removed[] = RawResult::removeEarlier();
            }
        } finally {
            putenv(false === $before ? RawResult::VARIABLE : RawResult::VARIABLE.'='.$before);
        }

        self::assertSame([null, null], $asked);
        self::assertSame([true, true], $removed);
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

    private function checkWithoutPackages(): Sandbox
    {
        $home = $this->emptySandbox();
        $home->copyCheckEntry();

        return $home;
    }
}
