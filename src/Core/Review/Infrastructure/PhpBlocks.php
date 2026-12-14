<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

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
    // A stack, because the arguments of an anonymous class may hold another one whose body comes first.
    /** @var list<array{frame: array{type: string, name: string, certain: bool}, nesting: int, depth: int}> */
    private array $pending = [];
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

    // Only at the depth of the keyword or deeper, because a `;` there means the expected body never came, while a `;` in a closure among the arguments of `new class(...)` ends only a statement of that closure.
    public function forgetExpectedBody(): void
    {
        while ([] !== $this->pending && $this->isHereOrDeeper(array_last($this->pending))) {
            array_pop($this->pending);
        }
    }

    public function open(): void
    {
        $expected = array_last($this->pending);

        if (null !== $expected && $this->isHere($expected)) {
            array_pop($this->pending);
            $this->frames[] = $expected['frame'];

            return;
        }

        $this->openCode();
    }

    // Never a class body, because `{$x}` and `${x}` in a string only interpolate.
    public function openCode(): void
    {
        $this->frames[] = ['type' => self::CODE, 'name' => '', 'certain' => false];
    }

    // Drops the bodies expected inside the closed block too, because a later block of the same depth is not theirs.
    public function close(): void
    {
        array_pop($this->frames);
        $this->pending = array_values(array_filter($this->pending, fn (array $expected): bool => $expected['depth'] <= count($this->frames)));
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
        $this->pending[] = ['frame' => $frame, 'nesting' => $this->nesting, 'depth' => count($this->frames)];
    }

    /**
     * @param array{frame: array{type: string, name: string, certain: bool}, nesting: int, depth: int} $expected
     */
    private function isHere(array $expected): bool
    {
        return $expected['nesting'] === $this->nesting && $expected['depth'] === count($this->frames);
    }

    /**
     * @param array{frame: array{type: string, name: string, certain: bool}, nesting: int, depth: int} $expected
     */
    private function isHereOrDeeper(array $expected): bool
    {
        return $expected['nesting'] >= $this->nesting && $expected['depth'] >= count($this->frames);
    }
}
