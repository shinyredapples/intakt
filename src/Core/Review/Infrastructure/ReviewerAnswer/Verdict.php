<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure\ReviewerAnswer;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\Verdict as ContractVerdict;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints\Valid;

// The reviewer's answer format and the stored rounds' decoding target, kept apart from the contract Verdict so the contract's types can change without changing the schema the reviewers get. Named Verdict because Symfony AI names the schema after the class, and property names are the JSON field names because its structured output ignores serializer name mapping.
final readonly class Verdict
{
    // The class's schema, shared with CitingVerdict, because both reviewers' forms must ask for the same classes in the same words.
    public const string CLASS_ASKED = 'The class of the protected part of the whole change at the head under review, never only of a re-review\'s delta: whether the whole change makes the rules those files enforce stricter ("tightens"), leaves them as they are ("neutral") or weakens them ("loosens"). null only when the whole change touches no protected path.';
    public const array CLASSES = [ProtectedClass::Tightens->value, ProtectedClass::Neutral->value, ProtectedClass::Loosens->value, null];
    public const string CLASS_REASON_ASKED = 'One sentence saying why the protected part of the whole change has that class. null only when "protected" is null.';

    /**
     * @param list<Finding> $findings
     * @param list<string>  $resolved
     * @param list<string>  $follow_ups
     */
    public function __construct(
        public Decision $verdict,
        #[Valid]
        public array $findings,
        public array $resolved,
        public array $follow_ups,
        // A string and not the enum, because an invalid class counts as no class, never as an answer to refuse; skipped while empty, because a stored or served verdict without a class stays as it was.
        #[Schema(description: self::CLASS_ASKED, enum: self::CLASSES)]
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $protected = null,
        #[Schema(description: self::CLASS_REASON_ASKED)]
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $protected_reason = null,
    ) {
    }

    public function toVerdict(): ContractVerdict
    {
        return new ContractVerdict(
            $this->verdict,
            $this->findings,
            array_map(static fn (string $id): ResolvedFinding => new ResolvedFinding($id), $this->resolved),
            array_map(static fn (string $text): FollowUpNote => new FollowUpNote($text), $this->follow_ups),
            protected: ProtectedClass::tryFrom($this->protected ?? ''),
            protected_reason: $this->protected_reason,
        );
    }

    public static function fromVerdict(ContractVerdict $verdict): self
    {
        return new self(
            $verdict->verdict,
            $verdict->findings,
            array_map(static fn (ResolvedFinding $resolved): string => $resolved->id, $verdict->resolved),
            array_map(static fn (FollowUpNote $note): string => $note->text, $verdict->follow_ups),
            $verdict->protected?->value,
            $verdict->protected_reason,
        );
    }
}
