<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReceiveSendBacks;

use Intakt\Core\Maintainer\Domain\MaintainerPrompt;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Standard output holds the Maintainer's input and nothing else, so a session can be started from it as it is; everything said to a person goes to standard error.
#[AsCommand(name: 'intakt:maintainer:sent-back', description: 'Print the Maintainer\'s input for its own pull requests the owner sent back: each head with the owner\'s fenced note')]
final readonly class ReceiveSendBacksCommand
{
    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        private StandingSendBacks $sendBacks,
        private MaintainerPrompt $prompt,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The project, as named in the configuration')] string $project): int
    {
        if (!array_key_exists($project, $this->projects)) {
            $io->getErrorStyle()->error(sprintf('No project named "%s" is configured.', $project));

            return Command::FAILURE;
        }

        try {
            $sentBack = $this->sendBacks->ofTheMaintainer($project);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $io->getErrorStyle()->error('The pull requests the owner sent back could not be confirmed, so none is shown: '.$failure->getMessage());

            return Command::FAILURE;
        }

        if ([] === $sentBack) {
            $io->getErrorStyle()->writeln('No open pull request of the Maintainer is sent back.');

            return Command::SUCCESS;
        }

        $io->writeln($this->terminalSafe($this->prompt->textFor(...$sentBack)), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    // Each control byte other than a line break or tab shown as `\xNN` (a C1 control as `\u{NN}`), because the note could otherwise move the cursor or rewrite the terminal; a Windows line end, which GitHub's comment box sends, becomes a line break first.
    private function terminalSafe(string $prompt): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $control): string => 1 === strlen($control[0]) ? sprintf('\x%02X', ord($control[0])) : sprintf('\u{%02X}', ord($control[0][1])),
            str_replace("\r\n", "\n", $prompt),
        );
    }
}
