<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Infrastructure;

use Intakt\Core\Build\Contract\PartLine;
use Intakt\Core\Build\Contract\Sizer;
use Intakt\Core\Build\Contract\SizingRequest;
use Intakt\Core\Build\Contract\SizingVerdict;
use Intakt\Core\Build\Domain\SplitLines;
use JsonException;
use Override;
use ReflectionMethod;
use ReflectionParameter;
use stdClass;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\UnexpectedResultTypeException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

final readonly class SizingAgent implements Sizer
{
    public function __construct(private SizingPrompt $prompt)
    {
    }

    #[Override]
    public function size(SizingRequest $request, PlatformInterface $platform, string $model): ?SizingVerdict
    {
        $agent = new Agent($platform, $model, name: 'sizer');
        $execution = $agent->call($this->prompt->messagesFor($request), [PlatformSubscriber::RESPONSE_FORMAT => SizingVerdict::class]);

        $verdict = $this->answerIn($execution);

        // A split out of the line form is no answer either, so it splits nothing and is recorded as invalid.
        return $verdict instanceof SizingVerdict && $verdict->agreesWithItself() && ([] === $verdict->parts || null !== SplitLines::partsIn($this->linesOf($verdict))) ? $verdict : null;
    }

    // Anything the Validator or the mapping refuses is no answer; a failed call is not the sizer's answer, so it stays an error.
    private function answerIn(ExecutionInterface $execution): ?SizingVerdict
    {
        try {
            $answer = $execution->getContent();
        } catch (ValidationException) {
            return null;
        } catch (RuntimeException $exception) {
            $cause = $exception->getPrevious();
            if ($exception instanceof UnexpectedResultTypeException || $cause instanceof JsonException || $cause instanceof ExceptionInterface) {
                return null;
            }

            throw $exception;
        }

        return $answer instanceof SizingVerdict && $this->holdsOnlyTheVerdictsFields($execution->getResult()) ? $answer : null;
    }

    // Checked on the answer's JSON, because the mapping drops a field it does not know, keeps the last of a field given twice and takes an object for the list, and an answer of another shape than the schema asks for is a steered one.
    private function holdsOnlyTheVerdictsFields(ResultInterface $result): bool
    {
        $text = $result instanceof ObjectResult ? ($result->getText() ?? '') : '';
        $fields = json_decode($text);

        if (!$fields instanceof stdClass) {
            return false;
        }

        $expected = array_map(static fn (ReflectionParameter $parameter): string => $parameter->name, new ReflectionMethod(SizingVerdict::class, '__construct')->getParameters());
        $answered = array_keys(get_object_vars($fields));
        sort($expected);
        sort($answered);

        // Decoded as objects, because as arrays `{"0": ...}` and `{}` would read as lists.
        return $expected === $answered && is_array($fields->missing) && is_array($fields->parts) && $this->holdsOnlyLines($fields->parts) && count($expected) + count($fields->parts) === $this->fieldNamesWrittenIn($text);
    }

    // Each part an object with its line and nothing else, because the mapping would drop any other field.
    /**
     * @param array<mixed> $parts
     */
    private function holdsOnlyLines(array $parts): bool
    {
        return array_all($parts, static fn (mixed $part): bool => $part instanceof stdClass && ['line'] === array_keys(get_object_vars($part)));
    }

    // Counted on the text, because decoding leaves one of a name written twice. Every string of the text is matched whole from its opening quote, so a quote or a colon inside one starts no match, and a string is a field name exactly when a colon follows it; names inside a nested object count too, so the count allows one `line` per part and nothing more.
    private function fieldNamesWrittenIn(string $json): int
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"(?<colon>\s*:)?/', $json, $strings);

        return count(array_filter($strings['colon'], static fn (string $colon): bool => '' !== $colon));
    }

    /**
     * @return list<string>
     */
    private function linesOf(SizingVerdict $verdict): array
    {
        return array_map(static fn (PartLine $part): string => $part->line, $verdict->parts);
    }
}
