<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Closure;
use Intakt\Core\Build\Contract\OutcomeCause;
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
     */
    private function __construct(
        public OutcomeCause $cause,
        public string $identity,
        public Paths $paths,
        public array $findings,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function shownBy(HeadDecisionContent $content): array
    {
        $decisions = [];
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
        );
    }

    // The identity kept, because it is a digest of the whole change and later heads are compared by it.
    /**
     * @param Closure(string): string $redact
     */
    public function redactedWith(Closure $redact): self
    {
        return clone($this, [
            'paths' => new Paths(...array_map($redact, iterator_to_array($this->paths, false))),
            'findings' => array_map(static fn (DependencyFinding $finding): DependencyFinding => new DependencyFinding($redact($finding->subject), $redact($finding->reason)), $this->findings),
        ]);
    }

    /**
     * @return array{decision: string, cause: string, paths: list<array{path: string}>, findings: list<array{subject: string, reason: string}>}
     */
    public function fields(): array
    {
        return [
            'decision' => $this->identity,
            'cause' => $this->cause->value,
            'paths' => array_map(static fn (string $path): array => ['path' => $path], iterator_to_array($this->paths, false)),
            'findings' => array_map(static fn (DependencyFinding $finding): array => ['subject' => $finding->subject, 'reason' => $finding->reason], $this->findings),
        ];
    }

    private static function named(OutcomeCause $cause, string $digest): string
    {
        return $cause->value.':'.$digest;
    }
}
