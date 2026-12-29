<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\PartIssue;
use Symfony\Component\Lock\LockFactory;

// The issue number each create of a part returned, kept in the ledger, because GitHub may store a part whose answer lacks its marker, and no search by the marker would find that part again.
final readonly class CreatedParts
{
    public function __construct(
        private Ledger $ledger,
        private LockFactory $locks,
    ) {
    }

    // Not waited for, because the busy run would only find the part the other one is filing, and its caller retries.
    /**
     * @template T
     *
     * @param Closure(): T $filing
     *
     * @return T
     *
     * @throws ForgeWriteFailed
     */
    public function whileHeld(PartPlace $place, PartIssue $part, Closure $filing): mixed
    {
        $lock = $this->locks->createLock($this->subjectOf($place, $part));

        if (!$lock->acquire()) {
            throw new ForgeWriteFailed('Another run is filing this part.');
        }

        try {
            return $filing();
        } finally {
            $lock->release();
        }
    }

    // Of the repository named, because an issue number belongs to one repository and a project alias may be remapped to another before a retry.
    /**
     * @throws ForgeReadFailed
     */
    public function numberOf(PartPlace $place, PartIssue $part): ?int
    {
        $number = null;

        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::PartIssueCreated, $this->subjectOf($place, $part)) as $kept) {
            $fields = PayloadFields::of($kept);

            if ($fields->lacks('issue')) {
                continue;
            }

            if ($fields->text('repository') !== $place->repository) {
                throw new ForgeReadFailed('The ledger kept this part\'s issue number for another repository than the project\'s now.');
            }

            $number = $fields->number('issue');

            if (null === $number || $number < 1) {
                throw new ForgeReadFailed('The ledger kept a created part without its issue number.');
            }
        }

        return $number;
    }

    // By the project, its repository and the number exactly, because the same issue number in another project is another task, and a project alias may be remapped to another repository whose issue of that number is no part. With a split key, the marker must name it between spaces, as every marker does, so one key never matches inside a longer one. Never a follow-up task, because it is filed the same way but is no part of a split.
    public function holds(PartPlace $place, int $issue, ?string $splitKey = null): bool
    {
        $kept = $this->ledger->readOfKindsMentioning(new Mentions(json_encode($place->project, JSON_THROW_ON_ERROR)), LedgerEventKind::PartIssueCreated);

        return array_any([...$kept], static function (RecordedEvent $line) use ($place, $issue, $splitKey): bool {
            $fields = PayloadFields::of($line);
            $marker = (string) $fields->text('marker');

            return $fields->text('project') === $place->project && $fields->text('repository') === $place->repository && $fields->number('issue') === $issue
                && !str_starts_with($marker, PartIssue::FOLLOW_UP_OPENS)
                && (null === $splitKey || str_contains($marker, ' '.$splitKey.' '));
        });
    }

    // Whether the part's last line is anything but a refusal, because a create whose number was never kept may still have stored the part, while a create GitHub refused stored nothing and may be sent again.
    public function attempted(PartPlace $place, PartIssue $part): bool
    {
        $unresolved = false;

        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::PartIssueCreated, $this->subjectOf($place, $part)) as $kept) {
            $unresolved = PayloadFields::of($kept)->lacks('refused');
        }

        return $unresolved;
    }

    // The moment of the part's first line, because the intent is kept before the create, so no create of this part is older than it, whatever moment a retry brings.
    public function firstTriedAt(PartPlace $place, PartIssue $part): ?DateTimeImmutable
    {
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::PartIssueCreated, $this->subjectOf($place, $part)) as $kept) {
            return $kept->recordedAt;
        }

        return null;
    }

    // Before the create, so a retry that finds no number and no marker stops instead of filing the part a second time.
    /**
     * @throws ForgeWriteFailed
     */
    public function intend(PartPlace $place, PartIssue $part): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::PartIssueCreated, json_encode(['project' => $place->project, 'repository' => $place->repository, 'marker' => $part->marker], JSON_THROW_ON_ERROR), $this->subjectOf($place, $part)));

        if (!$appended->succeeded()) {
            throw new ForgeWriteFailed(sprintf('Nothing was filed, because the ledger did not keep the intent to file the part: %s', (string) $appended->failure));
        }
    }

    // After a create GitHub certainly did not store, so the intent before it no longer stops the next run from filing the part.
    /**
     * @throws ForgeWriteFailed
     */
    public function refuse(PartPlace $place, PartIssue $part, string $reason): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::PartIssueCreated, json_encode(['project' => $place->project, 'repository' => $place->repository, 'marker' => $part->marker, 'refused' => $reason], JSON_THROW_ON_ERROR), $this->subjectOf($place, $part)));

        if (!$appended->succeeded()) {
            throw new ForgeWriteFailed(sprintf('Nothing was filed (%s), but the ledger did not keep that, so the next run stops until a person has checked the issues: %s', $reason, (string) $appended->failure));
        }
    }

    /**
     * @throws ForgeWriteFailed
     */
    public function keep(PartPlace $place, PartIssue $part, int $number): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::PartIssueCreated, json_encode(['project' => $place->project, 'repository' => $place->repository, 'issue' => $number, 'marker' => $part->marker], JSON_THROW_ON_ERROR), $this->subjectOf($place, $part)));

        if (!$appended->succeeded()) {
            throw new ForgeWriteFailed(sprintf('GitHub filed part #%d, but the ledger did not keep its number: %s', $number, (string) $appended->failure));
        }
    }

    // Length-prefixed, because a project name may end in text that looks like the start of a marker.
    private function subjectOf(PartPlace $place, PartIssue $part): string
    {
        return 'part-issue-'.hash('sha256', strlen($place->project).':'.$place->project.$part->marker);
    }
}
