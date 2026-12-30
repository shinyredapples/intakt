<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitingVerdict;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use JsonException;
use SensitiveParameter;
use stdClass;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use TypeError;

// One home for reading an answer's text as a verdict, so a platform's answer and a review job's answer are held to the same rules; built by its users, which know the answer form.
#[Exclude]
final readonly class VerdictInText
{
    // The schema sent to the model requires every field, forbids others and tells objects from lists, so the mapping holds the answer to the same rules.
    private const array STRICT = [
        AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true,
        JsonDecode::ASSOCIATIVE => false,
    ];

    private const array CLASS_FIELDS = ['protected', 'protected_reason'];

    public function __construct(
        private SerializerInterface $serializer,
        private AnswerForm $form,
    ) {
    }

    // The text may hold a job's login in an escaped spelling until it is redacted, so no trace of a failure keeps it, nor the redactor, which holds the login's request.
    /**
     * @param (Closure(string): string)|null $redacted
     *
     * @throws RuntimeException
     */
    public function verdictOf(#[SensitiveParameter] string $content, #[SensitiveParameter] ?Closure $redacted = null): ReviewerAnswer
    {
        return $this->answerOf($content, $redacted, ReviewerAnswer::class);
    }

    // The same rules for the answer form that also cites lines, so a citing answer is read no more loosely than a plain one.
    /**
     * @param (Closure(string): string)|null $redacted
     *
     * @throws RuntimeException
     */
    public function citingVerdictOf(#[SensitiveParameter] string $content, #[SensitiveParameter] ?Closure $redacted = null): CitingVerdict
    {
        return $this->answerOf($content, $redacted, CitingVerdict::class);
    }

    /**
     * @template T of ReviewerAnswer|CitingVerdict
     *
     * @param (Closure(string): string)|null $redacted
     * @param class-string<T>                $form
     *
     * @return T
     *
     * @throws RuntimeException
     */
    private function answerOf(#[SensitiveParameter] string $content, #[SensitiveParameter] ?Closure $redacted, string $form): ReviewerAnswer|CitingVerdict
    {
        try {
            $json = AnswerForm::ProseAroundBlock === $this->form ? $this->fencedBlockOf($content) : $content;

            return $this->deserialized($redacted instanceof Closure ? $redacted($this->unescaped($json)) : $json, $form);
        } catch (ExceptionInterface $exception) {
            // Named after the contract Verdict, the serializer's detail too, because both reach VerdictUnreadable and the reviewers' failure texts must not change.
            $detail = new UnexpectedValueException(strtr($exception->getMessage(), [$form => Verdict::class]), $exception->getCode(), $exception);

            throw new RuntimeException(sprintf('Cannot deserialize the content into the "%s" class.', Verdict::class), $exception->getCode(), previous: $detail);
        }
    }

    // The subscription CLIs cannot hold the answer to a schema, so the model writes prose and one fenced block. The rule is deliberately simpler than Markdown and fails closed: anything but one plain top-level block leaves the text as it is, which then fails as invalid, because refusing a verdict costs a review while reading the wrong one of two costs the change.
    private function fencedBlockOf(#[SensitiveParameter] string $content): string
    {
        // Counted anywhere, whatever comes before it on the line, so a second block in any Markdown form, or a mention in the prose, makes the answer ambiguous.
        if (1 !== preg_match_all('/(?:`{3,}|~{3,})[ \t]*json\b/i', $content)) {
            return $content;
        }

        if (1 !== preg_match('/^```json[ \t]*\r?\n(.*?)\r?\n```[ \t]*(?=\r?\n|\z)/ms', $content, $block, PREG_OFFSET_CAPTURE)) {
            return $content;
        }

        return $this->isNested(substr($content, 0, $block[0][1])) ? $content : $block[1][0];
    }

    // Refused because a block inside another fence is an example in the prose, not the answer; the odd count is the maintainer's rule, the open fence also catches a fence line with an info string, which never closes a block.
    private function isNested(#[SensitiveParameter] string $before): bool
    {
        return $this->aFenceIsLeftOpenIn($before) || 1 === (int) preg_match_all('/^.*(?:`{3}|~{3}).*$/m', $before) % 2;
    }

    private function aFenceIsLeftOpenIn(#[SensitiveParameter] string $text): bool
    {
        preg_match_all('/^([ \t>*+\-\d.)]*)(`{3,}|~{3,})[ \t]*(.*?)[ \t]*\r?$/m', $text, $lines, PREG_SET_ORDER);
        $open = null;
        foreach ($lines as [, $prefix, $run, $info]) {
            $line = FenceLine::of($prefix, $run, $info);
            $open = match (true) {
                !$open instanceof FenceLine => $line,
                $line->closes($open) => null,
                default => $open,
            };
        }

        return $open instanceof FenceLine;
    }

    // The same JSON without its optional escapes, so a redactor sees each key and value as it will be read; empty, which is no verdict, when it cannot be read or written again (a number like 1e999), because text kept with its escapes could hide what is redacted.
    private function unescaped(#[SensitiveParameter] string $json): string
    {
        try {
            return json_encode(json_decode($json, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return '';
        }
    }

    /**
     * @template T of ReviewerAnswer|CitingVerdict
     *
     * @param class-string<T> $form
     *
     * @return T
     *
     * @throws ExceptionInterface
     */
    private function deserialized(string $content, string $form): ReviewerAnswer|CitingVerdict
    {
        try {
            $answer = $this->serializer->deserialize($this->withoutInvalidClass($content), $form, JsonEncoder::FORMAT, self::STRICT);
        } catch (TypeError $error) {
            // Kept so a constructor's type error still fails the mapping, because serializers before 8.2.0-BETA2 passed an object on as a list of findings: upstream/serializer-object-collection-accepts-any-object
            throw new UnexpectedValueException($error->getMessage(), $error->getCode(), $error);
        }

        // Checked, because the serializer types its result only for a class it is given as a literal.
        return $answer instanceof $form ? $answer : throw new UnexpectedValueException(sprintf('The content was not deserialized into the "%s" class.', $form));
    }

    // Null in place of a class or reason that is no text, because no valid class counts as loosening, while a refused answer would be a failed review that asks the owner nothing. Every other answer stays as the model wrote it, and one that cannot be written again becomes empty, which is refused.
    private function withoutInvalidClass(#[SensitiveParameter] string $json): string
    {
        $answer = json_decode($json);
        if (!$answer instanceof stdClass) {
            return $json;
        }

        $invalid = array_filter(self::CLASS_FIELDS, static fn (string $field): bool => isset($answer->{$field}) && !is_string($answer->{$field}));
        foreach ($invalid as $field) {
            $answer->{$field} = null;
        }

        return [] === $invalid ? $json : (string) json_encode($answer, JSON_PRESERVE_ZERO_FRACTION);
    }
}
