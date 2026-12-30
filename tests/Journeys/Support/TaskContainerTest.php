<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Kernel;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskCloses;
use Intakt\Tests\Core\Build\LocalRemoteMainAdvance;
use Intakt\Tests\Core\Build\LocalRemoteMainMerge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Boots the test environment's container, because the journey's workers read the folder from the variables of their own process.
#[CoversClass(ScriptedForge::class)]
#[CoversClass(TaskSubstitutes::class)]
#[UsesClass(LocalRemoteMainAdvance::class)]
#[UsesClass(LocalRemoteMainMerge::class)]
#[UsesClass(ScriptedGitHub::class)]
#[UsesClass(TaskInstall::class)]
final class TaskContainerTest extends TestCase
{
    private ?Kernel $kernel = null;

    public function testTheTestContainersForgeAndMirrorsFollowTheJourneyFolderOfTheProcess(): void
    {
        $before = $_SERVER;
        $_SERVER['INTAKT_JOURNEY_TASK'] = '/journey';

        try {
            $container = $this->container();
            $mirrors = $container->get(Mirrors::class);

            self::assertInstanceOf(ScriptedForge::class, $container->get(ChangeOpening::class));
            self::assertInstanceOf(Mirrors::class, $mirrors);
            self::assertSame('/journey/mirrors', $mirrors->directory);
        } finally {
            $_SERVER = $before;
        }
    }

    // Asked through GitHub's own scoped client, because that one is built past http_client and a stand-in it does not pass would let a worker reach GitHub.
    public function testTheTestContainersGithubClientAndLandingFollowTheJourneyFolderOfTheProcess(): void
    {
        $before = $_SERVER;
        $_SERVER['INTAKT_JOURNEY_TASK'] = '/journey';

        try {
            $container = $this->container();
            $github = $container->get('github.client');

            self::assertInstanceOf(HttpClientInterface::class, $github);
            self::assertSame('intakt-journey', $github->request('GET', '/app')->toArray()['slug'] ?? null);
            self::assertInstanceOf(LocalRemoteMainMerge::class, $container->get(MainMerge::class));
            self::assertInstanceOf(LocalRemoteMainAdvance::class, $container->get(MainAdvance::class));
            self::assertInstanceOf(GitHubTaskCloses::class, $container->get(TaskCloses::class));
        } finally {
            $_SERVER = $before;
        }
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

    private function container(): TestContainer
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(TestContainer::class, $container);

        return $container;
    }
}
