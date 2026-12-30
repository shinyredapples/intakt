<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Kernel;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

// Boots the test environment's container, because the journey's workers read the folder from the variables of their own process.
#[CoversClass(ScriptedForge::class)]
#[CoversClass(TaskSubstitutes::class)]
#[UsesClass(TaskInstall::class)]
final class TaskContainerTest extends TestCase
{
    private ?Kernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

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

    private function container(): TestContainer
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(TestContainer::class, $container);

        return $container;
    }
}
