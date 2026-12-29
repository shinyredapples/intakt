<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Build\Contract\HandOff;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildErrorLog;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\UuidV7;
use Throwable;

// Stored and not only handed on, because a build that finds no other free account ends here and a later run of the task continues it.
final readonly class KeptHandOffs
{
    private const string OPEN_FINDINGS = "\nOpen findings: ";

    public function __construct(
        private HandOffNotes $notes,
        private MessageStoreInterface $conversations,
        private Redactor $redactor,
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    // Only at the note's own head, because the note says which commits are on the branch, and after a closed pull request or another push that is no longer true.
    public function of(BuildRun $run): ?HandOff
    {
        return $this->unlessAStoreFails($run, function () use ($run): ?HandOff {
            $note = $this->notes->of($run->project, $run->task);

            return $note instanceof HandOffNote && null !== $note->head && $note->head === $run->startHead ? new HandOff($this->withFindingsOf($run, $note->text), $this->saidIn($note->conversation)) : null;
        });
    }

    // Returned and never read back, because the next account of this run can go on with it also when it could not be stored.
    public function keep(BuildRun $run, string $branch, BuildJobOutcome $stopped): HandOff
    {
        // Redacted like every stored text, because the session could repeat what it read in a file.
        $progress = new HandOff($this->progressOf($run, $branch, $stopped), $this->redactor->redact($stopped->limit->conversation ?? ''));

        // The newest head the branch may be at; the run's start when no push of it got that far, because the branch then stays where the run found it.
        $head = $stopped->unconfirmedHead ?? $stopped->pushedHead ?? $run->startHead;

        $this->unlessAStoreFails($run, function () use ($run, $progress, $head): null {
            $this->store($run, $progress, $head);

            return null;
        });

        return new HandOff($this->withFindingsOf($run, $progress->note), $progress->conversation);
    }

    // Once a finished head is pushed, because the note then no longer says where the task stands.
    public function drop(BuildRun $run): void
    {
        $this->unlessAStoreFails($run, function () use ($run): null {
            $this->notes->drop($run->project, $run->task, $this->numberOf($run));

            return null;
        });
    }

    // From the run that reads the note, because a later rework has another act list; a note stored before this rule still ends with the findings of its own run, so they are cut off.
    private function withFindingsOf(BuildRun $run, string $progress): string
    {
        $findings = $run->rework instanceof Rework ? array_map(static fn (Finding $finding): string => $finding->listEntry(), $run->rework->actList) : [];

        return explode(self::OPEN_FINDINGS, $progress, 2)[0].self::OPEN_FINDINGS.([] === $findings ? 'none.' : "\n\n".implode("\n\n", $findings));
    }

    private function saidIn(UuidV7 $conversation): string
    {
        $texts = [];

        foreach ($this->conversations->load($conversation) as $message) {
            $texts[] = $message instanceof AssistantMessage ? (string) $message->asText() : '';
        }

        return implode("\n\n", $texts);
    }

    // Logged and not thrown, also for a conversation that no longer reads, because the note only helps the next session while a build that already ran must not be lost for it.
    /**
     * @template T
     *
     * @param Closure(): T $step
     *
     * @return T|null
     */
    private function unlessAStoreFails(BuildRun $run, Closure $step): mixed
    {
        try {
            return $step();
            // Boundary: the build, which must start and end whatever the hand-off store throws.
        } catch (Throwable $failure) {
            new BuildErrorLog($this->logger)->report('The hand-off note of task {task} of project {project} could not be read or written, so its build goes on without it.', ['task' => (string) $run->task, 'project' => $run->project], $failure);

            return null;
        }
    }

    // Only what Intakt itself knows, so nothing the stopped session wrote can pass for Intakt's word.
    private function progressOf(BuildRun $run, string $branch, BuildJobOutcome $stopped): string
    {
        $done = match (true) {
            $stopped->pushUnconfirmed => sprintf('it handed back commits, but their push is not confirmed; the branch %s shows what arrived', $branch),
            null === $stopped->pushedHead => 'it pushed no commit before it stopped',
            default => sprintf('its commits are pushed, the branch %s is at %s', $branch, $stopped->pushedHead),
        };

        return implode("\n", [
            sprintf('The build of issue %d stopped %s.', $run->task, $stopped->limit instanceof AccountLimit ? 'at a usage limit of the account it ran on' : 'when the vendor rejected the login it ran on'),
            sprintf('Done: %s.', $done),
            'Left: what the task asks and the branch does not hold yet, and the pull request text.',
        ]);
    }

    private function store(BuildRun $run, HandOff $progress, ?string $head): void
    {
        $conversation = new UuidV7();

        if ('' !== $progress->conversation) {
            $this->conversations->save(MessageBag::forId($conversation, new AssistantMessage(new Text($progress->conversation))));
        }

        $this->notes->keep(new HandOffNote($run->project, $run->task, $progress->note, $conversation, $this->numberOf($run), $head));
    }

    // By the runs' first rows in the ledger, whose order the start lock keeps, as ParkedTasks tells a later run; a run without a row counts as the earliest.
    private function numberOf(BuildRun $run): int
    {
        $runs = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $run->task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);

            if ($run->project === $payload->text('project') && (string) $run->task === $payload->text('task')) {
                $runs[$payload->text('run') ?? ''] = true;
            }
        }

        return (int) array_search($run->id, array_keys($runs), true);
    }
}
