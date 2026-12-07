<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\InstanceBoot;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

// The boot as the container wires it from the shipped .env, because a default that starts no boot job turns the gate off on every install.
#[CoversClass(InstanceBoot::class)]
final class InstanceBootOnTheContainerTest extends KernelTestCase
{
    private const string IMAGE = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private TemporaryRepository $repository;

    public function testWithTheShippedSettingsAProjectWithAReviewJobImageBootsItsHeadInAJob(): void
    {
        self::assertSame('', new Dotenv()->parse((string) file_get_contents(dirname(__DIR__, 3).'/.env'))['INTAKT_CONTAINER_ENGINE'] ?? null);
        $main = new CommitId($this->repository->commitFile('bin/instance', "<?php\n"));
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');
        self::getContainer()->set(JobRunner::class, $jobs);

        $boot = self::getContainer()->get(InstanceBoot::class);
        self::assertInstanceOf(InstanceBoot::class, $boot);

        $outcome = $boot->of(new BootAt('alpha', new ChangeSource($this->repository->path, 'main'), $main, self::IMAGE), $main);

        self::assertSame(BootState::Booted, $outcome->state, $outcome->reason);
        self::assertCount(1, $jobs->specs);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/boot"}');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        parent::tearDown();
    }
}
