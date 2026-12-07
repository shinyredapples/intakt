<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// Each store kept on its own, because Dotenv can fill $_ENV and $_SERVER with a name it never exported, and restoring all three from getenv() would then remove that name for the tests that follow.
final readonly class SavedVariable
{
    private function __construct(
        private string $name,
        private string|false $exported,
        private ?string $env,
        private ?string $server,
    ) {
    }

    public static function of(string $name): self
    {
        return new self($name, getenv($name), self::text($_ENV[$name] ?? null), self::text($_SERVER[$name] ?? null));
    }

    public function exported(): string|false
    {
        return $this->exported;
    }

    public function restore(): void
    {
        false === $this->exported ? putenv($this->name) : putenv($this->name.'='.$this->exported);
        $this->restoreIn($_ENV, $this->env);
        $this->restoreIn($_SERVER, $this->server);
    }

    /**
     * @param array<array-key, mixed> $store
     */
    private function restoreIn(array &$store, ?string $value): void
    {
        if (null === $value) {
            unset($store[$this->name]);

            return;
        }

        $store[$this->name] = $value;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
