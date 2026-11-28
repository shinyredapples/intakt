<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactoryInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

// Ahead of Symfony AI's structured output (priority 10 against its 0), because it unwraps a fenced block and lets fields go missing or unknown.
#[AsEventListener(event: ResultEvent::class, method: 'processResult', priority: 10)]
final readonly class StrictVerdictSubscriber
{
    public function __construct(
        private ResponseFormatFactoryInterface $responseFormats,
        private SerializerInterface $serializer,
        private ValidatorInterface $validator,
    ) {
    }

    public function processResult(ResultEvent $event): void
    {
        if (!$this->asksForAVerdict($event->getOptions())) {
            return;
        }

        $deferred = $event->getDeferredResult();
        $converter = new StrictVerdictConverter($deferred->getResultConverter(), $this->serializer, $this->validator, $this->formOf($event->getModel()));
        $event->setDeferredResult(new DeferredResult($converter, $deferred->getRawResult(), $event->getOptions()));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function asksForAVerdict(array $options): bool
    {
        return ($options[PlatformSubscriber::RESPONSE_FORMAT] ?? null) === $this->responseFormats->create(Verdict::class);
    }

    private function formOf(Model $model): AnswerForm
    {
        return $model instanceof ClaudeCode || $model instanceof Codex ? AnswerForm::ProseAroundBlock : AnswerForm::Json;
    }
}
