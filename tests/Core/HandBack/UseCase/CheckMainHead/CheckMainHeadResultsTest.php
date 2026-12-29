<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Domain\CheckResultLine;
use Intakt\Core\HandBack\Domain\CheckResultRecord;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(CheckMainHead::class)]
#[UsesClass(CheckHeadInJob::class)]
#[UsesClass(StoredCheckResults::class)]
#[UsesClass(CheckResultLine::class)]
#[UsesClass(CheckResultRecord::class)]
#[UsesClass(HeadCheckResult::class)]
#[UsesClass(PassedGates::class)]
final class CheckMainHeadResultsTest extends KernelTestCase
{
    private const string FIRST_STEP = "\$ composer install\n";

    private const string LAST_STEP = "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"tests\",\"ok\":false}\n{\"result\":\"fail\",\"failed\":[\"tests\"]}\n";

    private BuildHistory $history;

    // Because that check runs only the gates that fill the cache, and a result would claim the whole check.
    public function testACheckOfMainThatOnlyFillsTheCacheStoresNoResultForMainsCommit(): void
    {
        $main = $this->mainMovesWith('added-on-main.txt');

        $this->checkOfMain(static function (): void {}, null);

        self::assertNull($this->results()->ofHead($main));
    }

    public function testACheckOfMainWithAConfiguredCommandStoresItsVerdictAndPassedGatesUnderMainsCommit(): void
    {
        $main = $this->mainMovesWith('added-on-main.txt');

        $this->checkOfMain(static function (): void {}, 'make check');

        $result = $this->results()->ofHead($main);
        self::assertSame(CheckVerdict::Failed, $result?->verdict);
        self::assertInstanceOf(PassedGates::class, $result->passedGates);
        self::assertSame(['cs'], iterator_to_array($result->passedGates, false));
    }

    public function testAMainThatMovesDuringTheJobGetsNoResultOfTheCommitCheckedBefore(): void
    {
        $checked = $this->mainMovesWith('added-on-main.txt');
        $newer = '';

        $this->checkOfMain(function () use (&$newer): void {
            $newer = $this->mainMovesWith('added-during-the-job.txt');
        }, 'make check');

        self::assertSame($newer, $this->history->inMirror('rev-parse', 'HEAD'));
        self::assertNull($this->results()->ofHead($newer));
        self::assertSame(CheckVerdict::Failed, $this->results()->ofHead($checked)?->verdict);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->history = new BuildHistory();
    }

    protected function tearDown(): void
    {
        $this->history->remove();
        parent::tearDown();
    }

    private function mainMovesWith(string $path): string
    {
        $this->history->checkout('main');
        $main = $this->history->commitFile($path, "on main\n", 'Move main');
        $this->history->push('main');

        return $main;
    }

    /**
     * @param callable(): void $duringTheJob
     */
    private function checkOfMain(callable $duringTheJob, ?string $configuredCommand): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function () use ($duringTheJob): JobResult {
            $duringTheJob();

            return new JobResult(new JobEnd(JobCause::Exited, 1), OutputFiles::of([
                'check-result' => "failed 1\n",
                'check.log' => self::FIRST_STEP.self::LAST_STEP,
                'check-step' => strlen(self::FIRST_STEP)."\n",
            ]));
        });

        $outcome = new CheckMainHead(new RepositoryGit(new HardenedGit()), new CheckJobsFor($this->history->folder, $this->results())->headInJob($runner))
            ->run($this->history->mirror, 'job-image', $configuredCommand);

        self::assertInstanceOf(CheckJobOutcome::class, $outcome);
    }

    private function results(): StoredCheckResults
    {
        $results = self::getContainer()->get(StoredCheckResults::class);
        self::assertInstanceOf(StoredCheckResults::class, $results);

        return $results;
    }
}
