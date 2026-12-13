<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The declarations of one PHP file, read from its tokens and never run. A declaration is certain only while every top-level statement before it is a namespace, declare, import or another declaration; the first other statement (a return, goto, label, block or expression) turns every later declaration uncertain, so no flow analysis is needed. Excluded, because it is built per file, not by the container.
#[Exclude]
final class PhpDeclarations
{
    private const string NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/';
    private const array MODIFIERS = [T_ABSTRACT, T_FINAL, T_READONLY];
    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED];
    private const array NOT_A_DECLARATION_BEFORE = [T_DOUBLE_COLON, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    /** @var list<PhpToken> */
    private array $tokens;
    private int $position = 0;
    private string $namespace = '';
    private int $namespaces = 0;
    private bool $braced = false;
    private bool $clean = true;
    private bool $lateImport = false;
    /** @var list<PhpDeclaration> */
    private array $declarations = [];
    /** @var array{class: array<string, string>, function: array<string, string>, const: array<string, string>} */
    private array $imports = ['class' => [], 'function' => [], 'const' => []];

    private function __construct(string $source)
    {
        $this->tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG]),
        ));
    }

    public static function of(string $source): self
    {
        $scan = new self($source);
        $scan->scan();

        return $scan;
    }

    /**
     * @return list<PhpDeclaration>
     */
    public function declarations(): array
    {
        return $this->declarations;
    }

    public function namespace(): string
    {
        return $this->namespace;
    }

    // A file with two namespaces gives one name two meanings, so a name is resolved only in a file with at most one.
    public function hasOneScope(): bool
    {
        return $this->namespaces <= 1 && !$this->lateImport;
    }

    // $type is class, function or const; a class and function alias is kept in lower case, because PHP compares them without letter case.
    public function importedAs(string $type, string $alias): ?string
    {
        return $this->imports[$type]['const' === $type ? $alias : strtolower($alias)] ?? null;
    }

    private function scan(): void
    {
        while ($this->position < count($this->tokens)) {
            $this->clean ? $this->statement() : $this->looseRest();
        }
    }

    private function statement(): void
    {
        $token = $this->tokens[$this->position];

        match (true) {
            $token->is('}') && $this->braced => $this->closeNamespace(),
            $token->is(T_NAMESPACE) && $this->isNamespaceStatement() => $this->namespaceStatement(),
            $token->is(T_DECLARE) => $this->declareStatement(),
            $token->is(T_USE) => $this->importStatement(),
            $token->is(T_CONST) => $this->constantStatement(),
            default => $this->declarationOrCode(),
        };
    }

    private function isNamespaceStatement(): bool
    {
        $next = $this->tokens[$this->position + 1] ?? null;

        return null !== $next && $next->is([T_STRING, T_NAME_QUALIFIED, '{', ';']);
    }

    private function namespaceStatement(): void
    {
        $next = $this->tokens[$this->position + 1];
        $this->namespace = $next->is(self::NAME_TOKENS) ? $next->text : '';
        $this->namespaces++;
        $this->imports = ['class' => [], 'function' => [], 'const' => []];
        $open = $this->indexOfNext(['{', ';'], $this->position + 1);
        $this->braced = null !== $open && $this->tokens[$open]->is('{');
        $this->position = ($open ?? count($this->tokens)) + 1;
    }

    private function closeNamespace(): void
    {
        $this->braced = false;
        $this->position++;
    }

    // A declare block or its alternative syntax holds statements of its own, so only the plain form stays in the prelude.
    private function declareStatement(): void
    {
        $open = $this->indexOfNext(['('], $this->position);
        $end = null === $open ? count($this->tokens) : $this->endOfGroup($open);

        if (!($this->tokens[$end] ?? null)?->is(';')) {
            $this->clean = false;

            return;
        }

        $this->position = $end + 1;
    }

    private function importStatement(): void
    {
        $end = $this->indexOfNext([';'], $this->position) ?? count($this->tokens);
        $texts = array_map(static fn (PhpToken $token): string => $token->text, array_slice($this->tokens, $this->position + 1, $end - $this->position - 1));
        $this->recordImports(preg_replace('/\s*\\\\\s*/', '\\', implode(' ', $texts)) ?? '');
        $this->position = $end + 1;
    }

    private function recordImports(string $text): void
    {
        $group = 1 === preg_match('/^(?<type>function |const )?(?<prefix>[^{]*)\{(?<items>.*)\}$/', trim($text), $parts);

        foreach (explode(',', $group ? $parts['items'] : $text) as $item) {
            $this->recordImport(trim($item), $group ? $parts['prefix'] : '', $group ? trim($parts['type']) : '');
        }
    }

    private function recordImport(string $item, string $prefix, string $groupType): void
    {
        if (1 !== preg_match('/^(?<type>function |const )?(?<name>\S+)(?: as (?<alias>\S+))?$/', $item, $parts)) {
            return;
        }

        $type = '' !== ($parts['type'] ?? '') ? trim($parts['type']) : $groupType;
        $name = ltrim($prefix.$parts['name'], '\\');
        $alias = '' !== ($parts['alias'] ?? '') ? $parts['alias'] : self::lastPartOf($name);
        $key = '' === $type ? 'class' : $type;
        $this->imports[$key]['const' === $key ? $alias : strtolower($alias)] = $name;
    }

    private function constantStatement(): void
    {
        $end = $this->endOfStatement($this->position);

        foreach ($this->constantNames($this->position, $end) as $name) {
            $this->declarations[] = new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, $this->qualified($name), null, true);
        }

        $this->position = $end + 1;
    }

    private function declarationOrCode(): void
    {
        $start = $this->afterAttributesAndModifiers($this->position);
        $token = $this->tokens[$start] ?? null;

        if (null !== $token && $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $this->isName($this->tokens[$start + 1] ?? null)) {
            $this->classLikeStatement($start);

            return;
        }

        if (null !== $token && $token->is(T_FUNCTION) && null !== $this->functionNameAt($start)) {
            $this->functionStatement($start);

            return;
        }

        $this->clean = false;
    }

    private function afterAttributesAndModifiers(int $from): int
    {
        $i = $from;

        while (isset($this->tokens[$i]) && ($this->tokens[$i]->is(self::MODIFIERS) || $this->tokens[$i]->is(T_ATTRIBUTE))) {
            $i = $this->tokens[$i]->is(T_ATTRIBUTE) ? $this->endOfGroup($i) : $i + 1;
        }

        return $i;
    }

    private function classLikeStatement(int $keyword): void
    {
        $open = $this->indexOfNext(['{'], $keyword + 2);

        if (null === $open) {
            $this->clean = false;

            return;
        }

        $end = $this->endOfGroup($open);
        $name = $this->qualified($this->tokens[$keyword + 1]->text);
        $this->declarations[] = new PhpDeclaration(strtolower($this->tokens[$keyword]->text), $name, null, true);
        $this->recordMembers($name, $open, $end);
        $this->position = $end;
    }

    // Only tokens one level inside the body are members, so a closure or an anonymous class in a method body adds none.
    private function recordMembers(string $owner, int $open, int $end): void
    {
        $depth = 0;

        for ($i = $open; $i < $end; $i++) {
            $depth += self::opens($this->tokens[$i]) ? 1 : (self::closes($this->tokens[$i]) ? -1 : 0);

            if (1 !== $depth) {
                continue;
            }

            if ($this->tokens[$i]->is(T_FUNCTION) && null !== ($method = $this->functionNameAt($i))) {
                $this->declarations[] = new PhpDeclaration(PhpDeclaration::METHOD_KIND, $owner, $method, true);
            }

            if ($this->tokens[$i]->is(T_CONST)) {
                foreach ($this->constantNames($i, $end) as $name) {
                    $this->declarations[] = new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, $owner, $name, true);
                }
            }
        }
    }

    private function functionStatement(int $keyword): void
    {
        $name = $this->functionNameAt($keyword);
        $paramsOpen = $this->indexOfNext(['('], $keyword);
        $open = null === $paramsOpen ? null : $this->indexOfNext(['{'], $this->endOfGroup($paramsOpen));

        if (null === $name || null === $open) {
            $this->clean = false;

            return;
        }

        $this->declarations[] = new PhpDeclaration(PhpDeclaration::FUNCTION_KIND, $this->qualified($name), null, true);
        $this->position = $this->endOfGroup($open);
    }

    // The name after `function` (and an optional `&`), or null for a closure; a reserved word is a valid method name, so any identifier counts.
    private function functionNameAt(int $keyword): ?string
    {
        $next = $this->tokens[$keyword + 1] ?? null;
        $next = null !== $next && $next->is('&') ? ($this->tokens[$keyword + 2] ?? null) : $next;

        return $this->isName($next) ? $next->text : null;
    }

    /**
     * @return list<string>
     */
    private function constantNames(int $const, int $end): array
    {
        $names = [];
        $depth = 0;

        for ($i = $const + 1; $i < $end; $i++) {
            $depth += self::opens($this->tokens[$i]) ? 1 : (self::closes($this->tokens[$i]) ? -1 : 0);

            if (0 === $depth && $this->tokens[$i]->is('=') && $this->isName($this->tokens[$i - 1])) {
                $names[] = $this->tokens[$i - 1]->text;
            }
        }

        return $names;
    }

    // From the first statement that is no declaration on, every declaration found is uncertain, wherever it sits.
    private function looseRest(): void
    {
        $count = count($this->tokens);

        for ($i = $this->position; $i < $count; $i++) {
            $this->looseToken($i);
        }

        $this->position = $count;
    }

    private function looseToken(int $i): void
    {
        $token = $this->tokens[$i];
        $previous = $this->tokens[$i - 1] ?? null;
        $next = $this->tokens[$i + 1] ?? null;

        if ($token->is(T_NAMESPACE) && null !== $next && $next->is([T_STRING, T_NAME_QUALIFIED, '{', ';'])) {
            $this->namespace = $next->is(self::NAME_TOKENS) ? $next->text : '';
            $this->namespaces++;
        }

        if ($token->is(T_USE) && !($previous?->is(')') ?? false)) {
            $this->lateImport = true;
        }

        if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $this->isName($next) && !($previous?->is(self::NOT_A_DECLARATION_BEFORE) ?? false)) {
            $this->declarations[] = new PhpDeclaration(strtolower($token->text), $this->qualified($next->text), null, false);
        }

        if ($token->is(T_FUNCTION) && null !== $this->functionNameAt($i)) {
            $this->declarations[] = new PhpDeclaration(PhpDeclaration::FUNCTION_KIND, $this->qualified((string) $this->functionNameAt($i)), null, false);
        }

        if ($token->is(T_CONST)) {
            foreach ($this->constantNames($i, $this->endOfStatement($i)) as $name) {
                $this->declarations[] = new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, $this->qualified($name), null, false);
            }
        }
    }

    private function qualified(string $name): string
    {
        return '' === $this->namespace ? $name : $this->namespace.'\\'.$name;
    }

    private function isName(?PhpToken $token): bool
    {
        return null !== $token && 1 === preg_match(self::NAME, $token->text) && !$token->is(T_VARIABLE);
    }

    /**
     * @param list<string> $texts
     */
    private function indexOfNext(array $texts, int $from): ?int
    {
        for ($i = $from; $i < count($this->tokens); $i++) {
            if ($this->tokens[$i]->is($texts)) {
                return $i;
            }
        }

        return null;
    }

    private function endOfStatement(int $from): int
    {
        $depth = 0;

        for ($i = $from; $i < count($this->tokens); $i++) {
            $depth += self::opens($this->tokens[$i]) ? 1 : (self::closes($this->tokens[$i]) ? -1 : 0);

            if (0 === $depth && $this->tokens[$i]->is(';')) {
                return $i;
            }
        }

        return count($this->tokens);
    }

    // The index just after the closer that matches the opener at $from.
    private function endOfGroup(int $from): int
    {
        $depth = 0;

        for ($i = $from; $i < count($this->tokens); $i++) {
            $depth += self::opens($this->tokens[$i]) ? 1 : (self::closes($this->tokens[$i]) ? -1 : 0);

            if (0 === $depth) {
                return $i + 1;
            }
        }

        return count($this->tokens);
    }

    private static function opens(PhpToken $token): bool
    {
        return $token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE]);
    }

    private static function closes(PhpToken $token): bool
    {
        return $token->is([')', ']', '}']);
    }

    private static function lastPartOf(string $name): string
    {
        $cut = strrpos($name, '\\');

        return false === $cut ? $name : substr($name, $cut + 1);
    }
}
