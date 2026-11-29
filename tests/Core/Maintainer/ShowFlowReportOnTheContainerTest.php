<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Domain\BugPart;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Maintainer\UseCase\ShowFlowReport\ShowFlowReportCommand;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\GitHubWorkSource;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\OpenWorkOfPlan;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

// The command as an install on SQLite runs it: the owner's file read, the recorded issues, comments and milestones in GitHub's shape served by the test environment, and the parked questions stored in the install's database.
#[CoversClass(ShowFlowReportCommand::class)]
#[UsesClass(FlowReport::class)]
#[UsesClass(GitHubWorkSource::class)]
#[UsesClass(OpenWorkOfPlan::class)]
#[UsesClass(StoredParkedQuestions::class)]
final class ShowFlowReportOnTheContainerTest extends KernelTestCase
{
    private const array VARIABLES = ['INTAKT_CONFIG', 'BUILD_RECORDING'];

    private string $file = '';

    /** @var array<string, mixed> */
    private array $saved = [];

    private ?CompiledContainers $containers = null;

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    public function testTheRecordedProjectPrintsItsHandOversOverdueMilestonesAndPriorityMixWithTheOwnersThreshold(): void
    {
        $tester = $this->show('urgent_share: 0.25');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(<<<'TEXT'
            Flow report of project alpha:
            Hand-overs by what they hold:
              #1 Read the part comments: parked on a question for a session, holds 3 open tasks
              #6 Name the dashboard clock: parked on a question for a session, holds 0 open tasks
            Overdue milestones with open work:
              v1 (#10, due 2026-11-01): 2 open tasks
              v2 (#11, due 2026-11-01): 1 open tasks
              v0 (#9, due 2026-10-01): no open item, one to close (the owner decides)
            Priority mix of the open tasks:
              urgent: 2 (33.3%)
              high: 0 (0%)
              normal: 4 (66.7%)
              low: 0 (0%)
              finding for the session: more than 25% of the open tasks are urgent (maintainer.urgent_share)

            TEXT, $tester->getDisplay());
    }

    public function testWithoutTheOwnersThresholdAThirdUrgentIsNoFinding(): void
    {
        $tester = $this->show('');

        self::assertStringNotContainsString('finding for the session', $tester->getDisplay());
    }

    protected function setUp(): void
    {
        // Taken before any boot points the cache elsewhere, so tearing down restores the folder the other kernel tests use.
        $this->containers = self::compiledContainers();
        $this->saved = array_intersect_key($_SERVER, array_flip(self::VARIABLES));
        $this->file = sys_get_temp_dir().'/intakt-flow-report-'.bin2hex(random_bytes(4)).'.yaml';
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->saved];

        parent::tearDown();
        $this->containers?->restoreTheSharedCache();
        new Filesystem()->remove($this->file);
    }

    private function show(string $maintainer): CommandTester
    {
        $contents = ('' === $maintainer ? '' : 'maintainer: { '.$maintainer." }\n")."projects:\n    alpha:\n        watch: { repository: repos/alpha, base: main, task: Review the pull request. }\n";
        new Filesystem()->dumpFile($this->file, $contents);
        $_SERVER['INTAKT_CONFIG'] = $_ENV['INTAKT_CONFIG'] = $this->file;
        $_SERVER['BUILD_RECORDING'] = $_ENV['BUILD_RECORDING'] = __DIR__.'/Fixtures/flow_report.json';
        // Keyed by the content, because the path changes per test while the content is the only build input this class sets.
        $this->containers?->useFor([$contents]);
        $kernel = self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        foreach ([1, 6] as $task) {
            $record = new ParkedTaskRecord('alpha', $task, BuildQuestion::forMissingBugParts([BugPart::When]), new DateTimeImmutable('2026-11-19', new DateTimeZone('UTC')), null);
            $connection->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
        }
        // Split plans as intakt:build:size records them, so 2, 3 and 5 are umbrellas whose part comments are read.
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        foreach ([2, 3, 5] as $umbrella) {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::TaskSplitPlanned, sprintf('{"project":"alpha","task":"%d","size":"split","run":"r1","parts":[],"labels":[]}', $umbrella), 'split-'.$umbrella))->succeeded());
        }

        $tester = new CommandTester(new Application($kernel)->find('intakt:maintainer:flow-report'));
        $tester->execute(['project' => 'alpha'], ['capture_stderr_separately' => true]);

        return $tester;
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'flow-report');
    }
}
