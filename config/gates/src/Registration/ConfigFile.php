<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;

// Read once and kept, because the service classes, the findings and the route imports all read the same file.
final readonly class ConfigFile
{
    /**
     * @param array<mixed>|null $yaml
     * @param array<Node>|null  $php
     */
    private function __construct(public string $path, public ?array $yaml, public ?array $php, public ?string $failure)
    {
    }

    /**
     * @param array<mixed> $yaml
     */
    public static function ofYaml(string $path, array $yaml): self
    {
        return new self($path, $yaml, null, null);
    }

    /**
     * @param array<Node> $statements
     */
    public static function ofPhp(string $path, array $statements): self
    {
        return new self($path, null, $statements, null);
    }

    public static function unread(string $path, string $failure): self
    {
        return new self($path, null, null, $failure);
    }
}
