<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\HandOff;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\UuidV7;

// Stored and not only handed on, because a build that finds no other free account ends here and a later run of the task continues it.
final readonly class KeptHandOffs
{
    public function __construct(
        private HandOffNotes $notes,
        private MessageStoreInterface $conversations,
        private Redactor $redactor,
    ) {
    }

    public function of(BuildRun $run): ?HandOff
    {
        $note = $this->notes->of($run->project, $run->task);

        return $note instanceof HandOffNote ? new HandOff($note->text, $this->saidIn($note->conversation)) : null;
    }

    public function keep(BuildRun $run, string $branch, BuildJobOutcome $stopped): void
    {
        $conversation = new UuidV7();
        // Redacted like every stored text, because the session could repeat what it read in a file.
        $said = $this->redactor->redact($stopped->limit->conversation ?? '');

        if ('' !== $said) {
            $this->conversations->save(MessageBag::forId($conversation, new AssistantMessage(new Text($said))));
        }

        $this->notes->keep(new HandOffNote($run->project, $run->task, $this->noteOf($run, $branch, $stopped), $conversation));
    }

    // Once a build finished its work, because the note then no longer says where the task stands.
    public function drop(BuildRun $run): void
    {
        $this->notes->drop($run->project, $run->task);
    }

    private function saidIn(UuidV7 $conversation): string
    {
        $texts = [];

        foreach ($this->conversations->load($conversation) as $message) {
            $texts[] = $message instanceof AssistantMessage ? (string) $message->asText() : '';
        }

        return implode("\n\n", $texts);
    }

    // Only what Intakt itself knows, so nothing the stopped session wrote can pass for Intakt's word.
    private function noteOf(BuildRun $run, string $branch, BuildJobOutcome $stopped): string
    {
        $done = null === $stopped->pushedHead ? 'it pushed no commit before it stopped' : sprintf('its commits are pushed, the branch %s is at %s', $branch, $stopped->pushedHead);
        $findings = $run->rework instanceof Rework ? array_map(static fn (Finding $finding): string => $finding->listEntry(), $run->rework->actList) : [];

        return implode("\n", [
            sprintf('The build of issue %d stopped at a usage limit of the account it ran on.', $run->task),
            sprintf('Done: %s.', $done),
            'Left: what the task asks and the branch does not hold yet, and the pull request text.',
            sprintf('Open findings: %s', [] === $findings ? 'none.' : "\n\n".implode("\n\n", $findings)),
        ]);
    }
}
