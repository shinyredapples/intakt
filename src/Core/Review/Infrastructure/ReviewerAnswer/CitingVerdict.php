<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure\ReviewerAnswer;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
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
        #[Schema(description: 'Lines of the change you read to reach the verdict, each as the path the diff names and its line number: in the changed file for a line the diff adds, in the old file for a line it removes. An approval counts only when at least one of them, or a finding\'s file and line, is a line the diff adds or removes.')]
        public array $cited,
    ) {
    }

    public function withoutCitations(): Verdict
    {
        return new Verdict($this->verdict, $this->findings, $this->resolved, $this->follow_ups);
    }

    // A finding's place counts too, because it is the same typed file and line; a line only near the change does not, because the diff shows the reviewer its context lines without them being part of the change.
    /**
     * @param list<array{string, int}> $changed
     */
    public function citesALineOf(array $changed): bool
    {
        $places = [
            ...array_map(static fn (CitedLine $cited): array => [$cited->file, $cited->line], $this->cited),
            ...array_map(static fn (Finding $finding): array => [$finding->file, $finding->line], $this->findings),
        ];

        return array_any($places, static fn (array $place): bool => in_array($place, $changed, true));
    }
}
