<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use InvalidArgumentException;

// The names bin/probe accepts, so a name it would refuse is refused before any snapshot is taken.
final readonly class ProbeFile
{
    public const string FOLDER = 'tests/Probe';

    private const string NAME = '/^[A-Za-z0-9_][A-Za-z0-9_.-]*\.php$/D';

    public function __construct(
        public string $name,
        public string $content,
    ) {
        if (!self::accepts($name)) {
            throw new InvalidArgumentException(sprintf('"%s" is no probe name bin/probe accepts.', $name));
        }
    }

    // Asked before a probe is built from untrusted text, so a name bin/probe would refuse becomes a refusal and not an exception.
    public static function accepts(string $name): bool
    {
        return 1 === preg_match(self::NAME, $name);
    }

    public function path(): string
    {
        return self::FOLDER.'/'.$this->name;
    }
}
