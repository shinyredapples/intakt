<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Server\Infrastructure;

use Intakt\Core\Server\Infrastructure\ConsumerProcessesCheck;
use Intakt\Core\Server\Infrastructure\DoctorCheckVerdict;
use Intakt\Core\Server\Infrastructure\WorkerProcess;
use Intakt\Tests\Core\Server\FakeProcessRoot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConsumerProcessesCheck::class)]
#[CoversClass(DoctorCheckVerdict::class)]
#[CoversClass(WorkerProcess::class)]
#[UsesClass(FakeProcessRoot::class)]
final class ConsumerProcessesCheckTest extends TestCase
{
    private const string MISSING_FIX = 'restart the container with docker compose restart intakt; outside the container, start them with messenger:consume async, messenger:consume scheduler_watcher scheduler_retention scheduler_landing scheduler_blocker_stalls scheduler_stranded_claims scheduler_main_check scheduler_catch_up and messenger:consume scheduler_resume';
    private const string CANNOT_RUN_FIX = 'run the doctor inside the container: docker compose exec intakt php bin/console intakt:doctor';
    private const string UNVERIFIED_FIX = 'run the doctor as the user that runs the workers, so it may read their working directory (in the compose stack: docker compose exec intakt php bin/console intakt:doctor)';
    private const string NO_ASYNC = 'no async worker is running, so no review or build moves';
    private const string NO_WATCHER = 'the scheduler worker is not running, so pull requests are not watched';
    private const string NO_RESUME = 'the resume worker is not running, so steps an outage interrupted are not resumed';
    // Listed last in most process lists below, so a test about the other workers is not also about this one.
    private const array RESUME = ['php', 'bin/console', 'messenger:consume', 'scheduler_resume'];

    private ?FakeProcessRoot $root = null;

    public function testRunningAsyncSchedulerAndResumeConsumersPass(): void
    {
        $verdict = $this->check(FakeProcessRoot::healthy());

        self::assertTrue($verdict->passes());
        self::assertNull($verdict->fix);
    }

    public function testAMissingAsyncConsumerFailsWithItsFixText(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher', 'scheduler_retention'],
            self::RESUME,
        ]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
        self::assertSame(self::MISSING_FIX, $verdict->fix);
    }

    public function testAMissingSchedulerConsumerFailsWithItsFixText(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async', '--quiet'],
            ['php', 'bin/console', 'messenger:consume', 'async', '--quiet'],
            self::RESUME,
        ]));

        self::assertSame(self::NO_WATCHER, $verdict->problem);
        self::assertSame(self::MISSING_FIX, $verdict->fix);
    }

    public function testAMissingResumeConsumerFailsWithItsFixText(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async', '--quiet'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher', 'scheduler_retention', '--quiet'],
        ]));

        self::assertSame(self::NO_RESUME, $verdict->problem);
        self::assertSame(self::MISSING_FIX, $verdict->fix);
    }

    public function testAGrepForTheResumeWorkerDoesNotCountAsTheResumeWorker(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher', 'scheduler_retention'],
            ['grep', 'scheduler_resume'],
        ]));

        self::assertSame(self::NO_RESUME, $verdict->problem);
    }

    public function testNoConsumerAtAllNamesEveryMissingKindOnOneProblem(): void
    {
        $verdict = $this->check(new FakeProcessRoot([['frankenphp', 'run'], ['php', 'bin/console', 'intakt:doctor']]));

        self::assertSame(self::NO_ASYNC.'; '.self::NO_WATCHER.'; '.self::NO_RESUME, $verdict->problem);
    }

    public function testAReceiverNameBeforeTheConsumeCommandDoesNotCountAsAConsumer(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['grep', 'async', 'messenger:consume'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
    }

    public function testAGrepSearchingForTheWorkerDoesNotCountAsTheWorker(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['grep', '-e', 'messenger:consume', '-e', 'async'],
            ['grep', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
    }

    public function testAConsumerStartedWithAFullPhpPathAndIniOptionsCounts(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['/usr/local/bin/php', '-d', 'memory_limit=1G', FakeProcessRoot::INSTALL.'/bin/console', 'messenger:consume', 'async'],
            ['php8.5', 'bin/console', 'messenger:consume', 'scheduler_watcher', 'scheduler_retention'],
            self::RESUME,
        ], [0 => null]));

        self::assertTrue($verdict->passes());
    }

    public function testAnUnrelatedScriptNamedConsoleDoesNotCountAsAWorker(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', '/elsewhere/console', 'messenger:consume', 'async'],
            ['php', FakeProcessRoot::OTHER_INSTALL.'/bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
    }

    public function testAConsumerOfAnotherInstallDoesNotCountAsAWorker(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ], [0 => FakeProcessRoot::OTHER_INSTALL]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
    }

    public function testAConsumerWhoseWorkingDirectoryCannotBeReadFailsAsCannotRunInsteadOfStopped(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ], [1 => null]));

        self::assertSame('cannot run (the doctor may not read the working directory of a process that may be the scheduler_watcher worker)', $verdict->problem);
        self::assertSame(self::UNVERIFIED_FIX, $verdict->fix);
    }

    public function testAnUnverifiableConsumerFailsOnlyItsOwnReceiver(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', FakeProcessRoot::INSTALL.'/bin/console', 'messenger:consume', 'scheduler_watcher'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            ['php', 'bin/console', 'messenger:consume', 'async'],
            self::RESUME,
        ], [1 => null, 2 => null]));

        self::assertSame('cannot run (the doctor may not read the working directory of a process that may be the async worker)', $verdict->problem);
        self::assertSame(self::UNVERIFIED_FIX, $verdict->fix);
    }

    public function testAVerifiedConsumerPassesBesideAnUnverifiableOneForTheSameReceiver(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ], [0 => null]));

        self::assertTrue($verdict->passes());
    }

    public function testAnUnverifiableConsumerAndAMissingOneAreBothNamed(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            self::RESUME,
        ], [0 => null]));

        self::assertSame('cannot run (the doctor may not read the working directory of a process that may be the async worker); '.self::NO_WATCHER, $verdict->problem);
        self::assertSame(self::UNVERIFIED_FIX.'; '.self::MISSING_FIX, $verdict->fix);
    }

    public function testAnUnreadableWorkingDirectoryOfAProcessThatIsNotAConsoleStillReportsTheWorkerStopped(): void
    {
        $verdict = $this->check(new FakeProcessRoot([
            ['php', 'worker.php', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ], [0 => null]));

        self::assertSame(self::NO_ASYNC, $verdict->problem);
        self::assertSame(self::MISSING_FIX, $verdict->fix);
    }

    public function testAConsumerStartedThroughALinkToTheInstallCounts(): void
    {
        $this->root = new FakeProcessRoot([
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ]);
        symlink($this->root->install, $this->root->path.'/linked');

        $verdict = new ConsumerProcessesCheck($this->root->path.'/linked', $this->root->path)->run();

        self::assertTrue($verdict->passes());
    }

    public function testAnInstallWithoutItsConsoleCountsNoWorker(): void
    {
        $this->root = FakeProcessRoot::healthy();

        $verdict = new ConsumerProcessesCheck($this->root->path.'/no-install', $this->root->path)->run();

        self::assertSame(self::MISSING_FIX, $verdict->fix);
    }

    public function testEveryCommandLineUnreadableFailsAsCannotRun(): void
    {
        $this->root = FakeProcessRoot::healthy();
        $files = glob($this->root->path.'/[0-9]*/cmdline');
        self::assertNotFalse($files);
        foreach ($files as $file) {
            chmod($file, 0o000);
        }

        $verdict = $this->root->check()->run();

        self::assertStringStartsWith('cannot run (the process list under ', (string) $verdict->problem);
        self::assertSame(self::CANNOT_RUN_FIX, $verdict->fix);
    }

    public function testTheDoctorsOwnReadableCommandLineBesideHiddenOnesStillFailsAsCannotRun(): void
    {
        $this->root = new FakeProcessRoot([
            ['php', 'bin/console', 'intakt:doctor'],
            ['php', 'bin/console', 'messenger:consume', 'async'],
            ['php', 'bin/console', 'messenger:consume', 'scheduler_watcher'],
            self::RESUME,
        ]);
        chmod($this->root->path.'/101/cmdline', 0o000);
        chmod($this->root->path.'/102/cmdline', 0o000);
        chmod($this->root->path.'/103/cmdline', 0o000);

        $verdict = new ConsumerProcessesCheck($this->root->install, $this->root->path, 100)->run();

        self::assertStringStartsWith('cannot run (the process list under ', (string) $verdict->problem);
        self::assertSame(self::CANNOT_RUN_FIX, $verdict->fix);
    }

    public function testOneReadableEmptyCommandLineBesideUnreadableOnesReportsTheMissingWorkers(): void
    {
        $this->root = new FakeProcessRoot([[''], ['php', 'bin/console', 'messenger:consume', 'async']]);
        chmod($this->root->path.'/101/cmdline', 0o000);

        $verdict = $this->root->check()->run();

        self::assertSame(self::NO_ASYNC.'; '.self::NO_WATCHER.'; '.self::NO_RESUME, $verdict->problem);
    }

    public function testAMissingProcessRootFailsAsCannotRun(): void
    {
        $verdict = new ConsumerProcessesCheck(sys_get_temp_dir(), sys_get_temp_dir().'/intakt-no-such-proc')->run();

        self::assertSame('cannot run (the process list under '.sys_get_temp_dir().'/intakt-no-such-proc cannot be read)', $verdict->problem);
        self::assertSame(self::CANNOT_RUN_FIX, $verdict->fix);
    }

    public function testAnUnreadableProcessRootFailsAsCannotRun(): void
    {
        $this->root = FakeProcessRoot::healthy();
        chmod($this->root->path, 0o000);

        $verdict = $this->root->check()->run();

        self::assertStringStartsWith('cannot run (the process list under ', (string) $verdict->problem);
    }

    public function testAProcessRootWithoutAnyProcessFailsAsCannotRun(): void
    {
        $verdict = $this->check(new FakeProcessRoot([]));

        self::assertStringStartsWith('cannot run (', (string) $verdict->problem);
        self::assertSame(self::CANNOT_RUN_FIX, $verdict->fix);
    }

    protected function tearDown(): void
    {
        $this->root?->remove();
    }

    private function check(FakeProcessRoot $root): DoctorCheckVerdict
    {
        $this->root = $root;

        return $root->check()->run();
    }
}
