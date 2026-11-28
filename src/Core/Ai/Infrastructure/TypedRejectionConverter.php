<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Closure;
use Override;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// Reads the account's own answer, so its cooldown and metadata stay as they are; not readonly, because a limit read before the answer starts hands the call to the next account, whose answer is then the one read; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final class TypedRejectionConverter implements ResultConverterInterface
{
    private const string TOKEN_USAGE = 'token_usage';

    private ?ResultInterface $read = null;

    /**
     * @param Closure(DeferredResult): Throwable                                  $typed
     * @param Closure(RateLimitExceededException, DeferredResult): DeferredResult $handOff
     */
    public function __construct(
        private DeferredResult $answer,
        private readonly Closure $typed,
        private readonly Closure $handOff,
    ) {
    }

    public function answer(): DeferredResult
    {
        return $this->answer;
    }

    #[Override]
    public function supports(Model $model): bool
    {
        return $this->answer->getResultConverter()->supports($model);
    }

    // A limit thrown here comes before any answer: a stream is read up to its first delta, because its provider reports a limit only then, while one that is cut off later fails while it is read, after this conversion returned. The result is kept, because a stream's first delta can be read only once.
    #[Override]
    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        while (true) {
            try {
                return $this->read ??= $this->started($this->answer->getResult());
            } catch (AuthenticationException) {
                throw ($this->typed)($this->answer);
            } catch (RateLimitExceededException $limited) {
                $this->answer = ($this->handOff)($limited, $this->answer);
            }
        }
    }

    // None once the account's answer carries its usage, because the result read above already holds it and DeferredResult would add it a second time; an answer that failed to map carries none, so its usage is still read from the raw answer.
    #[Override]
    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        if ($this->answer->getMetadata()->has(self::TOKEN_USAGE)) {
            return null;
        }

        return $this->answer->getResultConverter()->getTokenUsageExtractor();
    }

    private function started(ResultInterface $result): ResultInterface
    {
        return $result instanceof StreamResult ? new StartedStream($result)->result() : $result;
    }
}
