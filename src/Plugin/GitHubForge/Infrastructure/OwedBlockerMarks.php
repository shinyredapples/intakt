<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;

// The issue marks owed after their pull request was marked, kept in the ledger, because main may turn green before the next tick and then no tick confirms the claim to write the issue again.
final readonly class OwedBlockerMarks
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    /**
     * @throws ForgeWriteFailed
     */
    public function owe(string $project, string $issuePath, string $reason): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::BlockerMarkOwed, json_encode(['project' => $project, 'issue' => $issuePath, 'reason' => $reason], JSON_THROW_ON_ERROR), $this->subjectOf($project, $issuePath)));

        if (!$appended->succeeded()) {
            throw new ForgeWriteFailed(sprintf('The pull request was marked but not its issue %s (%s), and the ledger did not keep the owed mark: %s', $issuePath, $reason, (string) $appended->failure));
        }
    }

    /**
     * @throws ForgeWriteFailed
     */
    public function settle(string $project, string $issuePath): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::BlockerMarkOwed, json_encode(['project' => $project, 'issue' => $issuePath, 'settled' => 'marked'], JSON_THROW_ON_ERROR), $this->subjectOf($project, $issuePath)));

        if (!$appended->succeeded()) {
            throw new ForgeWriteFailed(sprintf('Issue %s was marked, but the ledger did not keep that, so the next tick marks it again: %s', $issuePath, (string) $appended->failure));
        }
    }

    // By the project exactly and the newest line of each issue, because the mention also matches a project whose name holds this one, and a settled mark is owed again only after a new split.
    /**
     * @return list<string>
     */
    public function of(string $project): array
    {
        $newest = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(json_encode($project, JSON_THROW_ON_ERROR)), LedgerEventKind::BlockerMarkOwed) as $line) {
            $fields = PayloadFields::of($line);
            $issue = $fields->text('issue');

            if ($fields->text('project') === $project && null !== $issue) {
                $newest[$issue] = $fields->lacks('settled');
            }
        }

        return array_keys(array_filter($newest));
    }

    // Length-prefixed, because a project name may end in text that looks like the start of an issue path.
    private function subjectOf(string $project, string $issuePath): string
    {
        return 'blocker-mark-owed-'.hash('sha256', strlen($project).':'.$project.$issuePath);
    }
}
