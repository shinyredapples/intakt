<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure\ReviewerAnswer;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ProtectedClass;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\Valid;

// The answer form of a review job whose CLI has no tool that reads a file (Codex): its events can show no read, so the lines it cites are the only proof plain code can check that it read the change. A form of its own, so the Claude Code job and every reviewer in the app's own process keep theirs unchanged.
#[Exclude]
final readonly class CitingVerdict
{
    /**
     * @param list<Finding>   $findings
     * @param list<string>    $resolved
     * @param list<string>    $follow_ups
     * @param list<CitedLine> $cited
     */
    public function __construct(
        public Decision $verdict,
        #[Valid]
        public array $findings,
        public array $resolved,
        public array $follow_ups,
        #[Valid]
        #[Schema(description: 'Lines of the change you read to reach the verdict, each with the path the diff names, its line number and its side: "added" with the number in the changed file for a line the diff adds, "removed" with the old path and the number in the old file for a line it removes. An approval counts only when at least one of them is such a line of its side, or a finding\'s file and line is a line the diff adds.')]
        public array $cited,
        #[Schema(description: 'Only when the change touches protected paths: whether it makes the rules those files enforce stricter ("tightens"), leaves them as they are ("neutral") or weakens them ("loosens"). null otherwise.', enum: [ProtectedClass::Tightens->value, ProtectedClass::Neutral->value, ProtectedClass::Loosens->value, null])]
        public ?string $protected = null,
        #[Schema(description: 'One sentence saying why the protected part has that class. null when "protected" is null.')]
        public ?string $protected_reason = null,
    ) {
    }

    public function withoutCitations(): Verdict
    {
        return new Verdict($this->verdict, $this->findings, $this->resolved, $this->follow_ups, $this->protected, $this->protected_reason);
    }

    // Each citation is matched only against the lines of its own side, and a finding's place only against the added ones, because it is a place in the changed file: an unchanged line there can have the number a removed line had in the old file, and the diff shows the reviewer its context lines without them being part of the change.
    /**
     * @param list<array{string, int}> $added
     * @param list<array{string, int}> $removed
     */
    public function citesALineOf(array $added, array $removed): bool
    {
        return array_any($this->cited, static fn (CitedLine $cited): bool => in_array([$cited->file, $cited->line], DiffSide::Added === $cited->side ? $added : $removed, true))
            || array_any($this->findings, static fn (Finding $finding): bool => in_array([$finding->file, $finding->line], $added, true));
    }
}
