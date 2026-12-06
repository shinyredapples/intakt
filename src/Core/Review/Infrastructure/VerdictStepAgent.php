<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Finding;
use JsonException;
use Override;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\UnexpectedResultTypeException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

final readonly class VerdictStepAgent implements VerdictStep
{
    public function __construct(private VerdictStepPrompt $prompt)
    {
    }

    #[Override]
    public function decide(VerdictStepRequest $request, PlatformInterface $platform, string $model): VerdictStepCall
    {
        $agent = new Agent($platform, $model, name: 'judge');
        $execution = $agent->call($this->prompt->messagesFor($request), [PlatformSubscriber::RESPONSE_FORMAT => VerdictStepCall::class]);

        $call = $this->answerIn($execution);

        return $call instanceof VerdictStepCall && $this->marksEachFindingOnce($request->findings, $call) && $this->linksOnlyOtherGivenFindings($request->findings, $call) ? $call : VerdictStepCall::everyBlockingFindingActs($request->findings);
    }

    // Anything the Validator or the mapping refuses is no answer; a failed call is not the verdict step's answer, so it stays an error.
    private function answerIn(ExecutionInterface $execution): ?VerdictStepCall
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

        return $answer instanceof VerdictStepCall ? $answer : null;
    }

    // Plain code checks the ids, because only the request knows which findings were given; an id the verdict step invented or left out must not decide what the builder fixes.
    /**
     * @param list<Finding> $findings
     */
    private function marksEachFindingOnce(array $findings, VerdictStepCall $call): bool
    {
        $given = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        $marked = array_map(static fn (DecidedFinding $mark): string => $mark->id, $call->marks);

        sort($given);
        sort($marked);

        return $given === $marked;
    }

    /**
     * @param list<Finding> $findings
     */
    private function linksOnlyOtherGivenFindings(array $findings, VerdictStepCall $call): bool
    {
        $given = array_map(static fn (Finding $finding): string => $finding->id, $findings);

        return array_all($call->marks, static fn (DecidedFinding $mark): bool => null === $mark->same_cause_as || ($mark->same_cause_as !== $mark->id && in_array($mark->same_cause_as, $given, true)));
    }
}
