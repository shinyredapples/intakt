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
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// Reads the account's own answer, so its cooldown and metadata stay as they are; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final class TypedRejectionConverter implements ResultConverterInterface
{
    private const string TOKEN_USAGE = 'token_usage';

    // The answer that was read last, because a limit read from the first answer moves the call to another account whose answer then holds the usage and the account.
    private DeferredResult $answering;

    /**
     * @param Closure(): Throwable                                $typed
     * @param Closure(RateLimitExceededException): DeferredResult $continued
     */
    public function __construct(
        private readonly DeferredResult $answer,
        private readonly Closure $typed,
        private readonly Closure $continued,
    ) {
        $this->answering = $answer;
    }

    #[Override]
    public function supports(Model $model): bool
    {
        return $this->answer->getResultConverter()->supports($model);
    }

    // A limit read before any answer was converted sends the call on, because nothing of it reached the caller yet; a stream cut off after its first chunk fails while it is read instead, so it never comes here.
    #[Override]
    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        try {
            return $this->answer->getResult();
        } catch (AuthenticationException) {
            throw ($this->typed)();
        } catch (RateLimitExceededException $limit) {
            $this->answering = ($this->continued)($limit);

            return $this->answering->getResult();
        }
    }

    // None once the answer that was read carries its usage, because the result read above already holds it and DeferredResult would add it a second time; an answer that failed to map carries none, so its usage is still read from the raw answer.
    #[Override]
    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        if ($this->answering->getMetadata()->has(self::TOKEN_USAGE)) {
            return null;
        }

        return $this->answering->getResultConverter()->getTokenUsageExtractor();
    }

    public function answering(): DeferredResult
    {
        return $this->answering;
    }
}
