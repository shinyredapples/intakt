<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Closure;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorDecision;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One thing the owner decides, named by its content and not by its head, because a later head that keeps it asks nothing.
#[Exclude]
final readonly class ShownDecision
{
    /**
     * @param list<DependencyFinding> $findings
     * @param list<FloorHit>          $floors
     */
    private function __construct(
        public OutcomeCause $cause,
        public string $identity,
        public Paths $paths,
        public array $findings,
        public array $floors = [],
        // Whether a name or a reason reads otherwise here than in git, because another one can then read the same.
        public bool $hidden = false,
    ) {
    }

    // The floor paths apart from the other protected ones, because their approval holds for another change of the head.
    /**
     * @return list<self>
     */
    public static function shownBy(HeadDecisionContent $content): array
    {
        $decisions = [];
        $floor = $content->protected->floor;
        if ($floor instanceof FloorDecision) {
            $paths = new Paths(...array_column($floor->hits, 'path'));
            // Still a protected decision by its cause, because a verdict may ask about a head that shows one.
            $decisions[] = new self(OutcomeCause::ProtectedPaths, self::named(OutcomeCause::ProtectedPaths, 'floors:'.$floor->identity), $paths, [], $floor->hits);
        }

        if (!$content->protected->paths->isEmpty()) {
            $decisions[] = new self(OutcomeCause::ProtectedPaths, self::named(OutcomeCause::ProtectedPaths, $content->protected->digest), $content->protected->paths, []);
        }

        if ($content->dependencies->needsOwner() && null !== $content->dependencies->identity) {
            $decisions[] = new self(OutcomeCause::DependencyChange, self::named(OutcomeCause::DependencyChange, $content->dependencies->identity), new Paths(), $content->dependencies->findings);
        }

        return $decisions;
    }

    // From the ledger, because a question the forge refused is asked again without a second reading of the head.
    public static function recorded(PayloadFields $entry): self
    {
        return new self(
            OutcomeCause::DependencyChange->value === $entry->text('cause') ? OutcomeCause::DependencyChange : OutcomeCause::ProtectedPaths,
            $entry->text('decision') ?? '',
            new Paths(...array_map(static fn (PayloadFields $path): string => $path->text('path') ?? '', $entry->each('paths'))),
            array_map(static fn (PayloadFields $finding): DependencyFinding => new DependencyFinding($finding->text('subject') ?? '', $finding->text('reason') ?? ''), $entry->each('findings')),
            array_map(static fn (PayloadFields $hit): FloorHit => new FloorHit($hit->text('path') ?? '', array_map(static fn (PayloadFields $on): ApprovalFloor => ApprovalFloor::from($on->text('floor') ?? ''), $hit->each('floors'))), $entry->each('floors')),
            $entry->has('hidden'),
        );
    }

    // The identity kept, because it is a digest of the whole change and later heads are compared by it. Marked as hidden also for a name that is not UTF-8, because the ledger line substitutes its bytes, and still marked when a recorded decision is redacted again.
    /**
     * @param Closure(string): string $redact
     */
    public function redactedWith(Closure $redact): self
    {
        $redacted = clone($this, [
            'paths' => new Paths(...array_map($redact, iterator_to_array($this->paths, false))),
            'findings' => array_map(static fn (DependencyFinding $finding): DependencyFinding => new DependencyFinding($redact($finding->subject), $redact($finding->reason)), $this->findings),
            'floors' => array_map(static fn (FloorHit $hit): FloorHit => new FloorHit($redact($hit->path), $hit->floors), $this->floors),
        ]);

        return clone($redacted, ['hidden' => $this->hidden || $redacted->fields() !== $this->fields() || !mb_check_encoding($this->fields(), 'UTF-8')]);
    }

    /**
     * @return array{decision: string, cause: string, paths: list<array{path: string}>, findings: list<array{subject: string, reason: string}>, floors?: non-empty-list<array{path: string, floors: list<array{floor: string}>}>, hidden?: true}
     */
    public function fields(): array
    {
        $floors = array_map(static fn (FloorHit $hit): array => ['path' => $hit->path, 'floors' => array_map(static fn (ApprovalFloor $floor): array => ['floor' => $floor->value], $hit->floors)], $this->floors);

        return [
            'decision' => $this->identity,
            'cause' => $this->cause->value,
            'paths' => array_map(static fn (string $path): array => ['path' => $path], iterator_to_array($this->paths, false)),
            'findings' => array_map(static fn (DependencyFinding $finding): array => ['subject' => $finding->subject, 'reason' => $finding->reason], $this->findings),
            ...[] === $floors ? [] : ['floors' => $floors],
            ...$this->hidden ? ['hidden' => true] : [],
        ];
    }

    private static function named(OutcomeCause $cause, string $digest): string
    {
        return $cause->value.':'.$digest;
    }
}
