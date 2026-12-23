<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Maintainer\Contract\HeldBy;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Intakt\Core\Maintainer\Contract\StallHold;
use Intakt\Core\Review\Contract\ChangeAddress;
use Override;
use Psr\Log\LoggerInterface;

// Recorded by the timed check instead of judged on each read, because the You badge asks on every page and judging a stall reads rounds, heads and locks.
final readonly class LedgerStalledBlockers implements StalledBlockers
{
    public function __construct(
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    // A pull request's newest line decides, so a stall raised again after it ended, or with another hold, stands once.
    #[Override]
    public function standingOldestFirst(): array
    {
        $standing = [];

        foreach ($this->ledger->readOfKinds(LedgerEventKind::BlockerStalled, LedgerEventKind::BlockerStallEnded) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $key = json_encode([$fields->text('project'), ChangeAddress::canonical($fields->text('change') ?? '')], JSON_THROW_ON_ERROR);
            $stalled = LedgerEventKind::BlockerStalled === $recorded->event->kind ? $this->stalledIn($fields) : null;
            unset($standing[$key]);

            if ($stalled instanceof StalledBlocker) {
                $standing[$key] = $stalled;
            }
        }

        return array_values($standing);
    }

    // False when the ledger refuses the line, so the next check raises the stall again.
    public function raise(StalledBlocker $stalled): bool
    {
        return $this->append(LedgerEventKind::BlockerStalled, $stalled, [
            'head' => $stalled->head,
            'held_by' => $stalled->hold->by->value,
            ...array_filter(['finding' => $stalled->hold->finding, 'finding_id' => $stalled->hold->findingId], is_string(...)),
            'green_at' => $this->text($stalled->greenAt),
            'since' => $this->text($stalled->since),
        ]);
    }

    // False when the ledger refuses the line, so the next check ends the stall again.
    public function end(StalledBlocker $stalled): bool
    {
        return $this->append(LedgerEventKind::BlockerStallEnded, $stalled, []);
    }

    private function stalledIn(PayloadFields $fields): ?StalledBlocker
    {
        [$project, $change, $head, $hold] = [$fields->text('project'), $fields->text('change'), $fields->text('head'), $this->holdIn($fields)];
        [$greenAt, $since] = [$this->moment($fields->text('green_at')), $this->moment($fields->text('since'))];

        if (!isset($project, $change, $head, $hold, $greenAt, $since)) {
            return null;
        }

        return new StalledBlocker($project, $change, $head, $hold, $greenAt, $since);
    }

    // A line without a hold names a finding, because lines written before #5474 knew no other.
    private function holdIn(PayloadFields $fields): ?StallHold
    {
        [$finding, $findingId] = [$fields->text('finding'), $fields->text('finding_id')];

        return match ($fields->has('held_by') ? HeldBy::tryFrom($fields->text('held_by') ?? '') : HeldBy::Finding) {
            HeldBy::Finding => isset($finding, $findingId) ? StallHold::ofFinding($finding, $findingId) : null,
            HeldBy::MissingApproval => StallHold::missingApproval(),
            HeldBy::RedCheck => StallHold::redCheck(),
            null => null,
        };
    }

    private function moment(?string $text): ?DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $text ?? '', new DateTimeZone('UTC'));

        return $moment instanceof DateTimeImmutable ? $moment : null;
    }

    private function text(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /**
     * @param array<string, string> $fields
     */
    private function append(LedgerEventKind $kind, StalledBlocker $stalled, array $fields): bool
    {
        $payload = json_encode(['project' => $stalled->project, 'change' => $stalled->change, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload));

        if (!$appended->succeeded()) {
            $this->logger->error('Could not record a change of a stalled blocker, so the next check tries it again.', ['kind' => $kind->value, 'project' => $stalled->project, 'change' => $stalled->change, 'reason' => $appended->failure]);
        }

        return $appended->succeeded();
    }
}
