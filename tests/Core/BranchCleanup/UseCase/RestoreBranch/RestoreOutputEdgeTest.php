<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\BranchCleanup\UseCase\RestoreBranch;

use Intakt\Core\BranchCleanup\UseCase\RestoreBranch\RestoreBranch;
use Intakt\Core\BranchCleanup\UseCase\RestoreBranch\RestoreBranchCommand;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\BranchArchive;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(RestoreBranchCommand::class)]
#[UsesClass(RestoreBranch::class)]
final class RestoreOutputEdgeTest extends TestCase
{
    public function testTheSuccessOutputRetainsTheLiteralBranchAndRef(): void
    {
        $branch = 'topic/<info>example</info>';
        $ref = 'refs/intakt/archive/20261205T202020Z/'.$branch;
        $commit = str_repeat('a', 40);
        $archive = self::createStub(BranchArchive::class);
        $archive->method('newestOf')->willReturn(new ArchivedBranch($ref, new BranchHead($branch, $commit), new MockClock()->now()));
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn(self::createStub(ForgeBranches::class));
        $app = new Application();
        $app->addCommand(new RestoreBranchCommand(new RestoreBranch($archive, [$forge])));
        $test = new CommandTester($app->find('intakt:branches:restore'));

        self::assertSame(0, $test->execute(['project' => 'alpha', 'branch' => $branch]));
        self::assertSame("restored $branch at $commit from $ref\n", $test->getDisplay());
    }
}
