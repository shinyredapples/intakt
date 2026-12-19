<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

use NoDiscard;
use Symfony\Component\Uid\Uuid;

interface Ledger
{
    #[NoDiscard('a failed append is only reported through the result')]
    public function append(LedgerEvent $event): AppendResult;

    public function readInOrder(): RecordedEvents;

    public function readOfKind(LedgerEventKind $kind): RecordedEvents;

    // Several kinds in one read and in append order, because a reader that compares rows of different kinds by their place (a close after a start) must not read every other line; no kind reads nothing.
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents;

    // From the event with that id on, so a caller that needs only the rows of recent events reads them by the kind and place index instead of comparing the text of every older row; only the rows appended about one of the subjects or without one, so a later row about another subject is never loaded; one query, so the rows come from one state of the ledger in its order; no kind, or an id the ledger does not hold, reads nothing.
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents;

    // At most limit rows of the kind appended after the event with that id, or from the first when it is null, in append order, so a caller that must go through a whole kind holds one page at a time instead of the kind; an id the ledger does not hold reads nothing.
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents;

    // Matched on the subject the event was appended with, exactly, so an event appended without one is never read here.
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents;

    // Fetched as one row, because a caller that needs only the latest state of a subject must not read its whole history; the subject matches exactly, as in readOfKindAbout().
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent;

    // One row of one kind, whatever its subject, because a state told by rows about many subjects, such as the network's, is its newest row alone. One kind per call, because a newest row picked across kinds read one after another may be a row that was never the newest in any committed state.
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent;

    // Kept apart from readOfKindAbout(), because rows stored before the ledger had a subject carry none and are never back-filled, so a caller reads them only as a fallback.
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents;

    // Matched on the stored payload text, so a caller gets every event that names one of the texts and must still decode and check each one; no text reads nothing.
    public function readMentioning(Mentions $texts): RecordedEvents;

    // Narrowed by kind in the query, because a caller that needs only some kinds of a busy project must not read its other lines; no kind or no text reads nothing. Rows come back in append order, so a caller may break a tie of equal times on that order.
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents;
}
