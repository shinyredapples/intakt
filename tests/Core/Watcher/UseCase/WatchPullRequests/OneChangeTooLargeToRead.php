<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeTooLargeToRead;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

// Fails for the large commit as the query bus does over LocalGitForge, because the screening must see the cause through the bus's wrapper; every other commit has an empty change.
final readonly class OneChangeTooLargeToRead implements MessageBusInterface
{
    public function __construct(private CommitId $large, private CommitId $base)
    {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof MergeBaseAt || $message instanceof WholeChangeAt);

        if ($message->head->equals($this->large)) {
            throw new HandlerFailedException(new Envelope($message), [new ForgeReadFailed('The change is too large to read.', 0, new ChangeTooLargeToRead($this->base, 100))]);
        }

        return new Envelope($message, [new HandledStamp($message instanceof MergeBaseAt ? $this->base : new WholeChange(new Change($message->change, new CommitRange($this->base, $message->head), new Diff('', new ChangedFiles())), ''), 'handler')]);
    }
}
