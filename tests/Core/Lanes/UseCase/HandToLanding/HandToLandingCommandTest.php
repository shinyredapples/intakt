<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\HandToLanding;

use Intakt\Core\Lanes\UseCase\HandToLanding\HandToLandingCommand;
use Intakt\Core\Lanes\UseCase\HandToLanding\HandToLandingInput;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[CoversClass(HandToLandingCommand::class)]
#[CoversClass(HandToLandingInput::class)]
final class HandToLandingCommandTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';

    private BufferedOutput $output;

    public function testAReadyHeadOfAConfiguredProjectIsHandedToTheLandingQueue(): void
    {
        $landing = $this->createMock(LandingQueue::class);
        $landing->expects($this->once())->method('handReadyHead')->with('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame(Command::SUCCESS, $this->hand($landing, 'alpha', '7', self::HEAD));
        self::assertStringContainsString('Handed pull request 7 at '.self::HEAD.' of project alpha to landing', (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    #[TestWith(['unknown', '7', self::HEAD, 'No project named "unknown" is configured.'], 'an unknown project')]
    #[TestWith(['alpha', ' ', self::HEAD, 'A change id is not empty.'], 'an empty change')]
    #[TestWith(['alpha', '7', 'abc123', 'A commit id is a full lowercase hexadecimal hash.'], 'a short head')]
    #[TestWith(['alpha', '7', '111111111111111111111111111111111111111G', 'A commit id is a full lowercase hexadecimal hash.'], 'a head with a letter outside hex')]
    public function testARefusedHandOffQueuesNothing(string $project, string $change, string $head, string $why): void
    {
        $landing = $this->createMock(LandingQueue::class);
        $landing->expects($this->never())->method('handReadyHead');

        self::assertSame(Command::FAILURE, $this->hand($landing, $project, $change, $head));
        self::assertStringContainsString($why, $this->output->fetch());
    }

    private function hand(LandingQueue $landing, string $project, string $change, string $head): int
    {
        $this->output = new BufferedOutput();
        $input = new HandToLandingInput();
        $input->project = $project;
        $input->change = $change;
        $input->head = $head;

        return new HandToLandingCommand($landing, ['alpha' => ['repository' => 'repos/alpha']])(new SymfonyStyle(new ArrayInput([]), $this->output), $input);
    }
}
