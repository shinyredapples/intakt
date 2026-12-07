<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\UseCase\TestNotice;

use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'intakt:notifier:test', description: 'Send one test owner notice through the configured notifier and record its delivery')]
final readonly class TestNoticeCommand
{
    // The install itself, because a test notice belongs to no project.
    private const string PROJECT = 'intakt';

    public function __construct(
        private Notices $notices,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $delivery = $this->notices->send($this->testNotice());

        if (!$delivery instanceof Delivery) {
            $io->writeln('not sent: another test notice is being sent right now, or the ledger did not record the attempt (see the log)');

            return Command::FAILURE;
        }

        if (!$delivery->confirmed()) {
            $io->writeln(sprintf('not delivered through %s: %s', $delivery->notifier, $delivery->failure));

            return Command::FAILURE;
        }

        $io->writeln('delivered through '.$delivery->notifier);

        return Command::SUCCESS;
    }

    // A random state, so every run is a new state that pushes once, also two runs within the same second.
    private function testNotice(): Notice
    {
        return new Notice(NoticeKind::Owner, self::PROJECT, 'test notice', Uuid::v4()->toRfc4122(), 'Intakt test notice: notices reach this device.');
    }
}
