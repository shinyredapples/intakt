<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use Intakt\Core\Maintainer\Contract\FlowFinding;
use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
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

// No toolbox and no message store, because the weekly session only returns a typed answer and must find nothing to act with: docs/design/05-architecture/14-threat-model.md#maintainer-agent
final readonly class FlowReviewAgent implements FlowReviewer
{
    public function __construct(private FlowReviewPrompt $prompt)
    {
    }

    #[Override]
    public function review(FlowReviewRequest $request, PlatformInterface $platform, string $model): ?FlowReviewAnswer
    {
        $agent = new Agent($platform, $model, name: 'maintainer');
        $execution = $agent->call($this->prompt->messagesFor($request), [PlatformSubscriber::RESPONSE_FORMAT => FlowReviewAnswer::class]);

        return $this->answerIn($execution);
    }

    // Anything the Validator or the mapping refuses is no answer; a failed call is not the session's answer, so it stays an error.
    private function answerIn(ExecutionInterface $execution): ?FlowReviewAnswer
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

        return $answer instanceof FlowReviewAnswer && $this->holdsOnlyTheAnswersFields($execution->getResult()) ? $answer : null;
    }

    // Checked on the answer's JSON, because the mapping drops a field it does not know, keeps the last of a field given twice and takes an object for the list, and an answer of another shape than the schema asks for is a steered one.
    private function holdsOnlyTheAnswersFields(ResultInterface $result): bool
    {
        $text = $result instanceof ObjectResult ? ($result->getText() ?? '') : '';
        // Decoded as objects, because as arrays `{"0": ...}` and `{}` would read as lists.
        $fields = json_decode($text);

        if (!$fields instanceof stdClass || $this->fieldsOf(FlowReviewAnswer::class) !== $this->namesIn($fields) || !is_array($fields->findings)) {
            return false;
        }

        $findingFields = $this->fieldsOf(FlowFinding::class);

        return array_all($fields->findings, fn (mixed $finding): bool => $finding instanceof stdClass && $findingFields === $this->namesIn($finding))
            && 1 + count($findingFields) * count($fields->findings) === $this->fieldNamesWrittenIn($text);
    }

    // Taken from the constructor, because the answer's fields are the schema's and must not be typed a second time here.
    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function fieldsOf(string $class): array
    {
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->name, new ReflectionMethod($class, '__construct')->getParameters());
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function namesIn(stdClass $object): array
    {
        $names = array_map(strval(...), array_keys(get_object_vars($object)));
        sort($names);

        return $names;
    }

    // Counted on the text, because decoding leaves one of a name written twice. Every string of the text is matched whole from its opening quote, so a quote or a colon inside one starts no match, and a string is a field name exactly when a colon follows it.
    private function fieldNamesWrittenIn(string $json): int
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"(?<colon>\s*:)?/', $json, $strings);

        return count(array_filter($strings['colon'], static fn (string $colon): bool => '' !== $colon));
    }
}
