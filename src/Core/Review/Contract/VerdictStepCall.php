<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\Valid;

// Property names are the JSON field names because Symfony AI's structured output ignores serializer name mapping; excluded because that output builds it, not the container.
#[Exclude]
final readonly class VerdictStepCall
{
    // Private and set only by the fallback, so the answer schema (public properties) and the deserializer leave it out and a model can never claim it.
    private bool $fallback;

    // Private because the answer schema reads public properties, so a model cannot claim the plain code path.
    private VerdictPath $path;

    // Private and set only by plain code, which alone knows where a finding's quotes stand, so no model can claim that a blocking finding is about an unchanged line.
    private FindingIds $unchangedLines;

    /**
     * @param list<DecidedFinding> $marks
     */
    public function __construct(
        #[Valid]
        public array $marks,
    ) {
        $this->fallback = false;
        $this->path = VerdictPath::Model;
        $this->unchangedLines = new FindingIds();
    }

    // Every blocking finding is act, because a verdict step answer that cannot be read must never drop one; a P3 gets no mark and so never reaches the builder.
    /**
     * @param list<Finding> $findings
     */
    public static function everyBlockingFindingActs(array $findings): self
    {
        $blocking = array_filter($findings, static fn (Finding $finding): bool => Severity::P3 !== $finding->severity);

        return clone (new self(array_values(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Act), $blocking))), ['fallback' => true]);
    }

    // Every finding is act and the fallback flag stays off, because agreeing reviewers hand plain code only P1 and P2 findings the model would have nothing to sort in; the same causes name the finding each is one defect with.
    /**
     * @param list<Finding> $findings
     */
    public static function agreed(array $findings, SameCause $sameCauses): self
    {
        return clone (new self(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Act, $sameCauses->causeOf($finding->id)), $findings)), ['path' => VerdictPath::PlainCode]);
    }

    // True for the fallback for an answer that cannot be read, whatever it marks, because a fallback over P1 and P2 findings alone marks every one of them.
    public function fallback(): bool
    {
        return $this->fallback;
    }

    public function path(): VerdictPath
    {
        return $this->path;
    }

    public function isAboutUnchangedLine(string $id): bool
    {
        return $this->unchangedLines->contains($id);
    }

    // The findings about an unchanged line of a file the change does not touch, so their marks count whatever their severity.
    public function withUnchangedLines(FindingIds $ids): self
    {
        return clone ($this, ['unchangedLines' => $ids]);
    }

    // Keeps whether this is the fallback, because a check that rewrites the marks must not turn the fallback into the verdict step's answer.
    /**
     * @param list<DecidedFinding> $marks
     */
    public function withMarks(array $marks): self
    {
        return clone ($this, ['marks' => $marks]);
    }
}
