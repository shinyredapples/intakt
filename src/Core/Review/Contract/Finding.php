<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

// Property names are the JSON field names because Symfony AI's structured output ignores serializer name mapping; excluded because that output builds it, not the container.
#[Exclude]
final readonly class Finding
{
    public const string PROPOSAL = 'Proposal:';

    public const string NEEDS_THE_OWNER = 'Needs the owner:';

    // One home for the example the schema and the reviewer prompt give, so it cannot drift past the title's own rules.
    public const string TITLE_EXAMPLE = 'A large cart loses its discount';

    /**
     * @param list<FindingTag> $tags
     */
    public function __construct(
        #[NotBlank]
        public string $id,
        public Severity $severity,
        public ?string $file,
        // Not Positive, because Symfony AI describes that with a boolean exclusiveMinimum: upstream/ai-platform-positive-boolean-exclusive-minimum
        #[GreaterThanOrEqual(1)]
        public ?int $line,
        public ?string $symbol,
        #[NotBlank]
        public string $text,
        public FixableBy $fixable_by,
        public bool $repeat,
        public ?string $requirement,
        #[Valid]
        public ?Evidence $evidence,
        public bool $regression = false,
        // A field of the output contract rather than words in the text, because plain code is to route a gap in a gate that passed without parsing prose.
        public bool $gate_gap = false,
        // Nullable only because a finding stored before reviewers named one has none, so NotNull still refuses a reviewer's answer without it; Symfony AI's schema keeps null in the type despite NotNull: upstream/ai-platform-not-null-promoted-property
        #[NotNull]
        #[NotBlank]
        // Not Symfony's WordCount, because it counts a punctuation mark as a word, so "tidy-up" would be three: upstream/validator-word-count-counts-punctuation
        #[Callback([self::class, 'refuseOutsideThreeToSixWords'])]
        #[Schema(description: 'The problem in 3 to 6 plain words, for example "'.self::TITLE_EXAMPLE.'".')]
        public ?string $title = null,
        #[NotNull]
        #[Schema(description: 'What sort of problem this is.')]
        public ?FindingKind $kind = null,
        // Empty by default, because a finding stored before reviewers tagged risks has none.
        #[Schema(description: 'Every risk the problem carries: "security", "data loss" or "concurrency"; empty when it carries none.')]
        public array $tags = [],
        // Null by default, because a finding stored before reviewers recorded their search has none, and an ordinary finding claims nothing is missing.
        #[Valid]
        #[Schema(description: 'Only when the finding claims a name, file or test is missing or not implemented: what you searched for. null otherwise.')]
        public ?SearchTarget $search_target = null,
        // Ignored, so the schema never asks a reviewer for it and an answer naming it is refused; only plain code merges findings, and StoredFindingNormalizer keeps it in stored JSON.
        #[Ignore]
        public FindingIds $merged = new FindingIds(),
        // Ignored, so the schema never asks a reviewer for it, because only the judge's reason for a rejected or deferred P1 or P2 belongs here; private, so the MCP answers that json_encode findings keep their shape; StoredFindingNormalizer keeps it in stored JSON.
        #[Ignore]
        private ?string $verdict_note = null,
    ) {
    }

    // One meaning of a word for both limits: a part between spaces that holds a letter or a decimal digit, so "tidy-up" and "src/Cart.php" are one word each and ". . ." and "¼ ½ ¾" are none.
    public static function refuseOutsideThreeToSixWords(?string $title, ExecutionContextInterface $context): void
    {
        if (null === $title) {
            return;
        }

        $words = preg_match_all('/[^\s\p{L}\p{Nd}]*[\p{L}\p{Nd}]\S*/u', $title);

        if ($words < 3) {
            $context->buildViolation('At least three words of the title must hold a letter or a digit.')->addViolation();
        }

        if ($words > 6) {
            $context->buildViolation('At most six words of the title may hold a letter or a digit.')->addViolation();
        }
    }

    public function judgeNote(): ?string
    {
        return $this->verdict_note;
    }

    public function withJudgeNote(string $note): self
    {
        return clone ($this, ['verdict_note' => $note]);
    }

    // Under the id the change's finding ledger keeps it by, because only a repeat of a known id is no new finding there.
    public function asRepeatOf(string $id): self
    {
        return clone ($this, ['id' => $id, 'repeat' => true]);
    }

    public function withSeverity(Severity $severity): self
    {
        return clone ($this, ['severity' => $severity]);
    }

    public function withEvidence(?Evidence $evidence): self
    {
        return clone ($this, ['evidence' => $evidence]);
    }

    // Not a repeat, so the ledger starts it under a new id instead of keeping the severity the open finding was first stored with.
    public function asNewFinding(): self
    {
        return clone ($this, ['repeat' => false]);
    }

    // The security kind counts as its tag, because a reviewer that names the kind has named the risk; ignored, so stored JSON and the schema never hold it.
    #[Ignore]
    public function isTagged(): bool
    {
        return [] !== $this->tags || FindingKind::Security === $this->kind;
    }

    // A repeat keeps every tag it was first stored with, and the security tag an earlier security kind stood for, because a reviewer that leaves one out or names another kind on a later head must not lift the risk.
    public function withTagsOf(self $open): self
    {
        $tags = [...$open->tags, ...(FindingKind::Security === $open->kind ? [FindingTag::Security] : []), ...$this->tags];

        return clone ($this, ['tags' => array_values(array_combine(array_map(static fn (FindingTag $tag): string => $tag->value, $tags), $tags))]);
    }

    // Only the owner decides the user guide's structure and the docs gate's limits, so the Technical writer's proposal on them is a P3 follow-up the builder never acts on (docs/design/05-architecture/07-reviews.md#the-technical-writer).
    public function proposesToOwner(): bool
    {
        return Severity::P3 === $this->severity && FixableBy::Owner === $this->fixable_by && $this->namesProposal();
    }

    public function namesProposal(): bool
    {
        return 0 === stripos(ltrim($this->requirement ?? ''), self::PROPOSAL);
    }

    // An Evidence item the task marks as the owner's, which the builder cannot produce (docs/design/05-architecture/07-reviews.md, owner-proved evidence).
    public function namesOwnerEvidence(): bool
    {
        return 0 === stripos(ltrim($this->requirement ?? ''), self::NEEDS_THE_OWNER);
    }

    public function asksTheOwnerForEvidence(): bool
    {
        return FixableBy::Owner === $this->fixable_by && $this->namesOwnerEvidence();
    }

    // One home for an open owner finding, because the publication marks the head as waiting on the owner and the send-back stays silent by the same rule; never a P3, because an owner P3 alone is a suggestion that waits on nobody (issue #5045, decision 3).
    public function waitsOnTheOwner(): bool
    {
        return FixableBy::Owner === $this->fixable_by && Severity::P3 !== $this->severity;
    }

    public function withFixableBy(FixableBy $fixableBy): self
    {
        return clone ($this, ['fixable_by' => $fixableBy]);
    }

    // The requirement too, because it holds the proposal marker the next round reads the routing from.
    public function withRoutingOf(self $open): self
    {
        return clone ($this, ['severity' => $open->severity, 'fixable_by' => $open->fixable_by, 'requirement' => $open->requirement]);
    }

    public function withMerged(FindingIds $ids): self
    {
        return clone ($this, ['merged' => $ids]);
    }

    public function withId(string $id): self
    {
        return clone ($this, ['id' => $id]);
    }

    // Every text of the model, one by one, because a redaction of the encoded finding could run past a value's closing quote.
    /**
     * @param Closure(string): string $redact
     */
    public function redactedWith(Closure $redact): self
    {
        $redacted = static fn (?string $text): ?string => null === $text ? null : $redact($text);

        return clone ($this, [
            'id' => $redact($this->id),
            'file' => $redacted($this->file),
            'symbol' => $redacted($this->symbol),
            'text' => $redact($this->text),
            'requirement' => $redacted($this->requirement),
            'evidence' => $this->evidence instanceof Evidence ? new Evidence($redact($this->evidence->probe), $redact($this->evidence->output)) : null,
            'title' => $redacted($this->title),
            'search_target' => $this->search_target instanceof SearchTarget ? new SearchTarget($this->search_target->kind, $redact($this->search_target->value)) : null,
        ]);
    }

    // One home for how a prompt lists a finding, so the reviewer's open findings and the builder's act list read alike.
    public function listEntry(): string
    {
        return sprintf(
            "%s [%s] %s:%s%s\nrequirement: %s\n%s",
            $this->id,
            $this->severity->value,
            $this->file ?? '-',
            $this->line ?? '-',
            null === $this->symbol ? '' : ' '.$this->symbol,
            $this->requirement ?? '-',
            $this->text,
        );
    }
}
