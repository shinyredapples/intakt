<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedBlockers;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Override;
use Psr\Log\LoggerInterface;

// In the ledger, because the head's entry in the review lane, which holds the mark for admission, leaves when its review starts, long before a stall can show.
final readonly class LedgerMarkedBlockers implements MarkedBlockers
{
    public function __construct(
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    // Logged, never thrown, because the labels are written already and the head's admission must go on; only the stall check and the landing order miss such a head.
    public function record(MarkedBlocker $blocker): void
    {
        $payload = json_encode([
            'project' => $blocker->project,
            'issue' => $blocker->issue,
            'change' => $blocker->change,
            'head' => $blocker->head,
            'green_at' => $blocker->greenAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::BlockerMarked, $payload));

        if (!$appended->succeeded()) {
            $this->logger->error('Could not record a marked blocker, so the stall check and the landing order do not see this head.', ['project' => $blocker->project, 'change' => $blocker->change, 'head' => $blocker->head, 'reason' => $appended->failure]);
        }
    }

    #[Override]
    public function headsOfEachChange(): array
    {
        $marked = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::BlockerMarked) as $recorded) {
            $blocker = $this->blockerIn(PayloadFields::of($recorded));

            if ($blocker instanceof MarkedBlocker) {
                $marked[json_encode([$blocker->project, ChangeAddress::canonical($blocker->change)], JSON_THROW_ON_ERROR)][$blocker->head] = $blocker;
            }
        }

        return array_map(static fn (array $marks): MarkedHeads => new MarkedHeads(array_first($marks)->project, array_first($marks)->change, array_values($marks)), array_values($marked));
    }

    private function blockerIn(PayloadFields $fields): ?MarkedBlocker
    {
        [$project, $change, $head] = [$fields->text('project'), $fields->text('change'), $fields->text('head')];
        $issue = $fields->number('issue');
        $greenAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $fields->text('green_at') ?? '', new DateTimeZone('UTC'));

        if (!isset($project, $change, $head, $issue) || !$greenAt instanceof DateTimeImmutable) {
            return null;
        }

        return new MarkedBlocker($project, $issue, $change, $head, $greenAt);
    }
}
