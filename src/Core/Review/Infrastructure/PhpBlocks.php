<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The braces and brackets a scan of one PHP file is inside, so it can tell the top level from a class body and a class body from code; excluded, because one scan builds it and keeps its state for that one pass, not the container.
#[Exclude]
final class PhpBlocks
{
    private const string NAMESPACE_BLOCK = 'namespace';
    private const string CLASS_BODY = 'class';
    private const string ANONYMOUS_CLASS_BODY = 'anonymous';
    private const string CODE = 'code';

    /** @var list<array{type: string, name: string, certain: bool}> */
    private array $frames = [];
    /** @var array{type: string, name: string, certain: bool}|null */
    private ?array $pending = null;
    private int $pendingNesting = 0;
    private int $nesting = 0;

    // Inside a namespace block counts as the top level, because its statements are the file's own.
    public function isTopLevel(): bool
    {
        return 0 === $this->nesting && array_all($this->frames, static fn (array $frame): bool => self::NAMESPACE_BLOCK === $frame['type']);
    }

    public function openNamespace(): void
    {
        $this->frames[] = ['type' => self::NAMESPACE_BLOCK, 'name' => '', 'certain' => true];
    }

    // At the depth of the keyword, because the body follows `extends` and `implements`, and an anonymous class may take arguments with braces of their own.
    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    public function expectBodyOf(array $declaration): void
    {
        $this->expect(['type' => self::CLASS_BODY, 'name' => $declaration['name'], 'certain' => $declaration['certain']]);
    }

    public function expectAnonymousClassBody(): void
    {
        $this->expect(['type' => self::ANONYMOUS_CLASS_BODY, 'name' => '', 'certain' => false]);
    }

    // Because a `;` before the brace means the expected body never came.
    public function forgetExpectedBody(): void
    {
        $this->pending = null;
    }

    public function open(PhpToken $brace): void
    {
        $frame = $this->pendingNesting === $this->nesting && $brace->is('{') ? $this->pending : null;
        $this->frames[] = $frame ?? ['type' => self::CODE, 'name' => '', 'certain' => false];
        $this->pending = null === $frame ? $this->pending : null;
    }

    public function close(): void
    {
        array_pop($this->frames);
    }

    public function nest(int $change): void
    {
        $this->nesting = max(0, $this->nesting + $change);
    }

    public function isInClassBody(): bool
    {
        return in_array(array_last($this->frames)['type'] ?? '', [self::CLASS_BODY, self::ANONYMOUS_CLASS_BODY], true);
    }

    // Null in an anonymous class body, because no one can look up a member of a class without a name.
    /**
     * @return array{type: string, name: string, certain: bool}|null
     */
    public function namedClassBody(): ?array
    {
        $frame = array_last($this->frames);

        return null !== $frame && self::CLASS_BODY === $frame['type'] ? $frame : null;
    }

    /**
     * @param array{type: string, name: string, certain: bool} $frame
     */
    private function expect(array $frame): void
    {
        $this->pending = $frame;
        $this->pendingNesting = $this->nesting;
    }
}
