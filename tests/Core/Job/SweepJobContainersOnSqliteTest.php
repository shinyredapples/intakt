<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\JobContainer;
use Intakt\Core\Job\Infrastructure\JobLedger;
use Intakt\Core\Job\Infrastructure\JobLocks;
use Intakt\Core\Job\Infrastructure\JobNetwork;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Job\Infrastructure\OrphanedJobs;
use Intakt\Core\Job\UseCase\SweepJobContainers\SweepJobContainersCommand;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

// The sweep the entrypoint runs at every Docker-backed start, on the install's own ledger on SQLite and the file locks a live worker holds, so what it removes and keeps is shown where the dashboard reads it.
#[CoversClass(SweepJobContainersCommand::class)]
#[CoversClass(OrphanedJobs::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(EngineAnswer::class)]
#[UsesClass(JobContainer::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobLedger::class)]
#[UsesClass(JobLocks::class)]
#[UsesClass(JobNetwork::class)]
#[UsesClass(JobOutputDirectories::class)]
#[Group('persistence')]
final class SweepJobContainersOnSqliteTest extends KernelTestCase
{
    private string $root = '';

    public function testTheSweepRemovesAnOrphanedJobsContainerProxyAndNetworkAndKeepsTheOnesALiveJobHolds(): void
    {
        $engine = new FakeDockerEngine();
        $orphan = $engine->leaveRunning('build-7');
        $orphanProxy = $engine->leaveRunning('build-7', 'intakt-egress-');
        $engine->leaveNetwork('build-7');
        $live = $engine->leaveRunning('review-8');
        $liveProxy = $engine->leaveRunning('review-8', 'intakt-egress-');
        $engine->leaveNetwork('review-8');
        // Held through a lock factory of its own, as a running worker holds it in another process: a file lock is per open file, so the sweep finds it busy.
        $held = $this->locks()->of(new JobId('review-8'));
        self::assertTrue($held->acquire());

        try {
            $tester = $this->whenTheSweepRunsOn($engine);

            self::assertSame(Command::SUCCESS, $tester->getStatusCode());
            self::assertStringContainsString(sprintf('removed %s (job build-7)', $orphan), $tester->getDisplay());
            self::assertStringContainsString(sprintf('removed %s (job build-7)', $orphanProxy), $tester->getDisplay());
            self::assertStringContainsString('2 orphaned job containers removed.', $tester->getDisplay());
            self::assertSame([$live, $liveProxy], $engine->containerIds());
            self::assertSame(['intakt-job-review-8'], $engine->networkNames());
            self::assertSame(
                [
                    ['kind' => 'job_container_removed', 'payload' => sprintf('{"job":"build-7","container":"%s"}', $orphan)],
                    ['kind' => 'job_container_removed', 'payload' => sprintf('{"job":"build-7","container":"%s"}', $orphanProxy)],
                    ['kind' => 'job_network_removed', 'payload' => '{"job":"build-7","network":"intakt-job-build-7"}'],
                ],
                $this->manager()->getConnection()->fetchAllAssociative('SELECT kind, payload FROM ledger_event ORDER BY position'),
            );
        } finally {
            $held->release();
        }
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-sweep-on-sqlite-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->root.'/outputs', $this->root.'/locks']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    // A flock store as the install's services use, over this test's folder, because an in-memory store would not show that a lock held through another open file stops the sweep.
    private function locks(): JobLocks
    {
        return new JobLocks(new LockFactory(new FlockStore($this->root.'/locks')));
    }

    private function whenTheSweepRunsOn(FakeDockerEngine $fake): CommandTester
    {
        $manager = $this->manager();
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $engine = new DockerEngine($fake->client(), FakeDockerEngine::SOCKET);
        $application = new Application();
        $application->addCommand(new SweepJobContainersCommand(new OrphanedJobs($engine, new JobOutputDirectories($this->root.'/outputs'), $this->locks(), new JobLedger($ledger))));
        $tester = new CommandTester($application->find('intakt:job:sweep'));
        $tester->execute([]);

        return $tester;
    }

    private function manager(): EntityManagerInterface
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
