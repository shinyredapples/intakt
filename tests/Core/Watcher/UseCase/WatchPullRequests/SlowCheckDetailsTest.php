<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SlowCheckDetails::class)]
#[UsesClass(CheckTestReport::class)]
#[UsesClass(SlowTestFile::class)]
#[UsesClass(MainCiRun::class)]
final class SlowCheckDetailsTest extends TestCase
{
    private const string NOT_KNOWN = 'The slowest test files of CI run 31 (attempt 2), and whether its gates test pass ran, are not known: its log could not be read or holds no result of the tests.';

    private RecordedCheckTestReports $reports;

    private RecordingLogger $logger;

    public function testTheSlowestFilesAreListedWithTheirSecondsInTheOrderOfTheReport(): void
    {
        $this->reports->byRun[31] = new CheckTestReport([new SlowTestFile('tests/Gates/GateTest.php', 45.722), new SlowTestFile('tests/ATest.php', 12.0)], GatesTestPass::Ran);

        self::assertSame("The slowest test files of CI run 31 (attempt 2):\n\n- `tests/Gates/GateTest.php`: 45.7 seconds\n- `tests/ATest.php`: 12.0 seconds\n\nThe gates test pass ran.", $this->details());
    }

    /**
     * @return iterable<string, array{GatesTestPass, string}>
     */
    public static function passes(): iterable
    {
        yield 'ran' => [GatesTestPass::Ran, 'The gates test pass ran.'];
        yield 'skipped' => [GatesTestPass::Skipped, 'The gates test pass was skipped.'];
        yield 'left to another job' => [GatesTestPass::InAnotherJob, 'The gates test pass runs in the `gate-tests` job.'];
        yield 'unknown' => [GatesTestPass::Unknown, 'The log does not say whether the gates test pass ran.'];
    }

    #[DataProvider('passes')]
    public function testAReportWithoutFilesStillSaysWhatIsKnownOfTheGatesPass(GatesTestPass $pass, string $sentence): void
    {
        $this->reports->byRun[31] = new CheckTestReport([], $pass);

        self::assertSame('The log of CI run 31 (attempt 2) names no test files. '.$sentence, $this->details());
    }

    public function testACheckThatSaysNothingAboutItsTestsIsNamedAsNotKnown(): void
    {
        self::assertSame([self::NOT_KNOWN, []], [$this->details(), $this->logger->logged]);
    }

    public function testALogThatCannotBeReadIsNamedAsNotKnownAndLogged(): void
    {
        $this->reports->failure = new ForgeReadFailed('The job log download answered 410.');

        self::assertSame([self::NOT_KNOWN, ['The slow-check issue of {project} leaves out the slowest test files of CI run {run} (attempt {attempt}), because its log could not be read.']], [$this->details(), array_column($this->logger->logged, 0)]);
    }

    public function testARateLimitIsLeftToTheCaller(): void
    {
        $this->reports->failure = new ForgeRateLimited(new DateTimeImmutable('2026-11-02T10:00:00+00:00'));

        $this->expectExceptionObject($this->reports->failure);

        $this->details();
    }

    protected function setUp(): void
    {
        $this->reports = new RecordedCheckTestReports();
        $this->logger = new RecordingLogger();
    }

    private function details(): string
    {
        return new SlowCheckDetails($this->reports, $this->logger)->of('alpha', new MainCiRun(31, 2));
    }
}
