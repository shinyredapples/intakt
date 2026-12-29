<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use IteratorAggregate;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Traversable;

// What a gateway signs a Codex request in with, apart from the login file, so a job can get the requests signed without the file; iterating gives every secret of the file, because a job must hand back none of them alone either.
/**
 * @implements IteratorAggregate<int, string>
 */
#[Exclude]
final readonly class CodexSignIn implements IteratorAggregate
{
    private SensitiveParameterValue $access;

    /** @var list<SensitiveParameterValue> */
    private array $others;

    public function __construct(
        public string $accountId,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        string ...$otherSecrets,
    ) {
        $this->access = new SensitiveParameterValue($accessToken);
        $this->others = array_map(static fn (#[SensitiveParameter] string $secret): SensitiveParameterValue => new SensitiveParameterValue($secret), array_values($otherSecrets));
    }

    public function accessToken(): string
    {
        return $this->access->getValue();
    }

    /**
     * @return Traversable<int, string>
     */
    public function getIterator(): Traversable
    {
        foreach ([$this->access, ...$this->others] as $secret) {
            yield $secret->getValue();
        }
    }
}
