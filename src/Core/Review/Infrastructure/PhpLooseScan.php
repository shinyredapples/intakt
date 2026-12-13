<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One pass over the tokens of a PHP file that finds its declarations, its namespace and its imports without a full parse, so it also reads a file that does not parse; excluded, because it is built per file, not by the container, and it keeps the state of its one pass.
#[Exclude]
final class PhpLooseScan
{
    private const array CLASS_LIKES = [T_CLASS => 'class', T_INTERFACE => 'interface', T_TRAIT => 'trait', T_ENUM => 'enum'];
    private const array MODIFIERS = [T_ABSTRACT, T_FINAL, T_READONLY];
    private const array OPENERS = ['(', '[', '{', T_ATTRIBUTE, T_DOLLAR_OPEN_CURLY_BRACES];
    private const array CLOSERS = [')', ']', '}'];
    private const array STATEMENT_ENDS = [';', T_CLOSE_TAG];
    // Because after these a keyword is a member or constant name (`Cart::class`, `$cart->class`), never a declaration.
    private const array MEMBER_ACCESS = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
    private const array ANONYMOUS_CLASS_STARTS = ['(', '{', T_EXTENDS, T_IMPLEMENTS];
    private const array REFERENCE_MARKS = ['&', T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];
    private const string NAMESPACE_FRAME = 'namespace';
    private const string CLASS_FRAME = 'class';
    private const string ANONYMOUS_FRAME = 'anonymous';
    private const string CODE_FRAME = 'code';

    /** @var list<array{type: string, name: string, certain: bool}> */
    private array $frames = [];
    /** @var array{type: string, name: string, certain: bool}|null */
    private ?array $pending = null;
    private int $pendingNesting = 0;
    private int $nesting = 0;
    private bool $atStart = true;
    private bool $atTopLevelStart = false;
    // Any top-level statement other than a namespace, declare, import or declaration, because after one a declaration may never run.
    private bool $codeBefore = false;
    // Any top-level statement other than a namespace, declare or import, because an import below one does not reach the code above it.
    private bool $statementBefore = false;
    private bool $lateImport = false;
    private int $namespaces = 0;
    private string $namespace = '';
    private PhpImports $imports;
    /** @var list<array{kind: string, name: string, certain: bool}> */
    private array $declarations = [];

    /**
     * @param list<PhpToken> $tokens
     */
    private function __construct(private readonly array $tokens)
    {
        $this->imports = PhpImports::none();
    }

    /**
     * @param list<PhpToken> $tokens
     */
    public static function of(array $tokens): self
    {
        $scan = new self($tokens);
        $scan->scan();

        return $scan;
    }

    // Certain only for a declaration at the top level of its file with nothing but namespaces, declares, imports and other declarations before it, or for a member of such a class-like.
    /**
     * @return list<array{kind: string, name: string, certain: bool}>
     */
    public function declarations(): array
    {
        return $this->declarations;
    }

    // Because two namespaces or an import below other code give the names of the file more than one meaning.
    public function hasOneScope(): bool
    {
        return $this->namespaces <= 1 && !$this->lateImport;
    }

    public function namespace(): string
    {
        return $this->namespace;
    }

    public function imports(): PhpImports
    {
        return $this->imports;
    }

    private function scan(): void
    {
        for ($i = $this->next(-1); null !== $i; $i = $this->next($i)) {
            $i = $this->step($i);
        }
    }

    private function next(int $i): ?int
    {
        for ($j = $i + 1, $count = count($this->tokens); $j < $count; ++$j) {
            if (!$this->tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    // Returns the last token it consumed.
    private function step(int $i): int
    {
        $token = $this->tokens[$i];
        $this->atTopLevelStart = $this->atStart && $this->isTopLevel();
        $this->atStart = false;

        if ($token->is(self::STATEMENT_ENDS)) {
            return $this->endStatement($i);
        }

        if ($token->is('}')) {
            return $this->close($i);
        }

        return $this->atTopLevelStart ? $this->topLevel($i) : $this->code($i);
    }

    private function isTopLevel(): bool
    {
        return 0 === $this->nesting && array_all($this->frames, static fn (array $frame): bool => self::NAMESPACE_FRAME === $frame['type']);
    }

    private function endStatement(int $i): int
    {
        $this->atStart = true;
        $this->pending = null;

        return $i;
    }

    private function close(int $i): int
    {
        array_pop($this->frames);
        $this->atStart = true;

        return $i;
    }

    private function topLevel(int $i): int
    {
        $token = $this->tokens[$i];

        if ($token->is(T_ATTRIBUTE) || $token->is(self::MODIFIERS)) {
            $this->atStart = true;

            return $token->is(T_ATTRIBUTE) ? $this->matching($i) : $i;
        }

        return match (true) {
            $token->is(T_NAMESPACE) => $this->namespaceStatement($i),
            $token->is(T_DECLARE) => $this->declareStatement($i),
            $token->is(T_USE) => $this->import($i),
            $token->is(T_CONST) => $this->topLevelConstants($i),
            $token->is(array_keys(self::CLASS_LIKES)) && null !== $this->declaredNameAfter($i) => $this->classLike($i),
            $token->is(T_FUNCTION) && null !== $this->functionNameAfter($i) => $this->functionDeclaration($i),
            $token->is(T_HALT_COMPILER) => count($this->tokens) - 1,
            default => $this->otherCode($i),
        };
    }

    // Skips a whole bracketed group, such as an attribute with its arguments.
    private function matching(int $i): int
    {
        $depth = 0;

        for ($j = $i; null !== $j; $j = $this->next($j)) {
            $depth += $this->depthChange($this->tokens[$j]);

            if (0 === $depth) {
                return $j;
            }
        }

        return count($this->tokens) - 1;
    }

    private function depthChange(PhpToken $token): int
    {
        return $token->is(self::OPENERS) ? 1 : ($token->is(self::CLOSERS) ? -1 : 0);
    }

    private function namespaceStatement(int $i): int
    {
        ++$this->namespaces;
        $name = $this->next($i);
        $named = null !== $name && $this->tokens[$name]->is([T_STRING, T_NAME_QUALIFIED]);
        $this->namespace = $named ? $this->tokens[$name]->text : '';
        $this->imports = PhpImports::none();
        $end = $named ? $this->next($name) : $name;

        if (null !== $end && $this->tokens[$end]->is('{')) {
            $this->frames[] = ['type' => self::NAMESPACE_FRAME, 'name' => $this->namespace, 'certain' => true];
            $this->atStart = true;

            return $end;
        }

        return null === $end ? $i : $end - 1;
    }

    // Only `declare(...);` is no code, because a declare block holds statements of its own.
    private function declareStatement(int $i): int
    {
        $open = $this->next($i);
        $close = null === $open ? $i : $this->matching($open);
        $after = $this->next($close);

        if (null === $after || !$this->tokens[$after]->is(self::STATEMENT_ENDS)) {
            $this->codeBefore = true;
            $this->statementBefore = true;
        }

        return $close;
    }

    // Hands the raw text between `use` and the statement end to PhpImports, comments included, because it reads them as PHP does.
    private function import(int $i): int
    {
        $this->lateImport = $this->lateImport || $this->statementBefore;
        $end = $this->statementEnd($i);
        $text = implode('', array_map(static fn (PhpToken $token): string => $token->text, array_slice($this->tokens, $i + 1, $end - $i - 1)));
        $this->imports = $this->imports->with($text);

        return $end - 1;
    }

    private function statementEnd(int $i): int
    {
        for ($j = $this->next($i); null !== $j; $j = $this->next($j)) {
            if ($this->tokens[$j]->is(self::STATEMENT_ENDS)) {
                return $j;
            }
        }

        return count($this->tokens);
    }

    private function topLevelConstants(int $i): int
    {
        $owner = ['type' => self::NAMESPACE_FRAME, 'name' => '' === $this->namespace ? '' : $this->namespace.'\\', 'certain' => $this->isCertainHere()];
        $this->statementBefore = true;

        return $this->constants($i, $owner);
    }

    private function isCertainHere(): bool
    {
        return $this->atTopLevelStart && !$this->codeBefore;
    }

    // Each name directly before an `=` outside brackets, because `const A = 1, B = [2, 3];` declares A and B and a typed class constant puts its type first; the owner's name is the prefix of each constant's name.
    /**
     * @param array{type: string, name: string, certain: bool} $owner
     */
    private function constants(int $i, array $owner): int
    {
        $depth = 0;
        $previous = null;

        for ($j = $this->next($i); null !== $j; $j = $this->next($j)) {
            $token = $this->tokens[$j];

            if (0 === $depth && ($token->is(self::STATEMENT_ENDS) || $token->is(self::CLOSERS))) {
                return $j - 1;
            }

            $depth += $this->depthChange($token);

            if (0 === $depth && $token->is('=') && null !== $previous && $this->tokens[$previous]->is(T_STRING)) {
                $this->record(['kind' => 'constant', 'name' => $owner['name'].$this->tokens[$previous]->text, 'certain' => $owner['certain']]);
            }

            $previous = $j;
        }

        return count($this->tokens) - 1;
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private function record(array $declaration): void
    {
        $this->declarations[] = $declaration;
    }

    // A class-like keyword declares only when a name follows it, because a named argument spelled as the keyword (`foo(class: 1)`) or `Cart::class` declares nothing.
    private function declaredNameAfter(int $i): ?int
    {
        $previous = $this->previous($i);

        if (null !== $previous && $this->tokens[$previous]->is(self::MEMBER_ACCESS)) {
            return null;
        }

        $name = $this->next($i);

        return null !== $name && $this->tokens[$name]->is(T_STRING) ? $name : null;
    }

    private function previous(int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; --$j) {
            if (!$this->tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    private function classLike(int $i): int
    {
        $name = $this->declaredNameAfter($i) ?? $i;
        $declaration = ['kind' => self::CLASS_LIKES[$this->tokens[$i]->id], 'name' => $this->qualified($this->tokens[$name]->text), 'certain' => $this->isCertainHere()];
        $this->record($declaration);
        $this->expect(['type' => self::CLASS_FRAME, 'name' => $declaration['name'], 'certain' => $declaration['certain']]);
        $this->statementBefore = true;

        return $name;
    }

    private function qualified(string $name): string
    {
        return '' === $this->namespace ? $name : $this->namespace.'\\'.$name;
    }

    // The frame the next brace at this depth opens, because a class body follows its `extends` and `implements` and an anonymous class may take arguments with braces of their own.
    /**
     * @param array{type: string, name: string, certain: bool} $frame
     */
    private function expect(array $frame): void
    {
        $this->pending = $frame;
        $this->pendingNesting = $this->nesting;
    }

    private function functionNameAfter(int $i): ?int
    {
        $name = $this->next($i);

        if (null !== $name && $this->tokens[$name]->is(self::REFERENCE_MARKS)) {
            $name = $this->next($name);
        }

        return null !== $name && $this->tokens[$name]->is(T_STRING) ? $name : null;
    }

    private function functionDeclaration(int $i): int
    {
        $name = $this->functionNameAfter($i) ?? $i;
        $this->record(['kind' => 'function', 'name' => $this->qualified($this->tokens[$name]->text), 'certain' => $this->isCertainHere()]);
        $this->statementBefore = true;

        return $name;
    }

    private function otherCode(int $i): int
    {
        $this->codeBefore = true;
        $this->statementBefore = true;

        return $this->code($i);
    }

    private function code(int $i): int
    {
        $token = $this->tokens[$i];

        if ($token->is(['{', T_DOLLAR_OPEN_CURLY_BRACES])) {
            return $this->open($i);
        }

        if ($token->is(self::OPENERS) || $token->is(self::CLOSERS)) {
            return $this->nest($this->depthChange($token), $i);
        }

        $frame = array_last($this->frames);

        return null !== $frame && in_array($frame['type'], [self::CLASS_FRAME, self::ANONYMOUS_FRAME], true) ? $this->member($i, $frame) : $this->nested($i);
    }

    private function open(int $i): int
    {
        $frame = $this->pendingNesting === $this->nesting && $this->tokens[$i]->is('{') ? $this->pending : null;
        $this->frames[] = $frame ?? ['type' => self::CODE_FRAME, 'name' => '', 'certain' => false];
        $this->pending = null === $frame ? $this->pending : null;
        $this->atStart = true;

        return $i;
    }

    private function nest(int $change, int $i): int
    {
        $this->nesting = max(0, $this->nesting + $change);

        return $i;
    }

    // A member of a named class-like is as certain as the class-like; an anonymous class names no member anyone can look up.
    /**
     * @param array{type: string, name: string, certain: bool} $frame
     */
    private function member(int $i, array $frame): int
    {
        $token = $this->tokens[$i];
        $named = self::CLASS_FRAME === $frame['type'];

        if ($token->is(T_FUNCTION)) {
            $name = $this->functionNameAfter($i);

            if (null !== $name && $named) {
                $this->record(['kind' => 'method', 'name' => $frame['name'].'::'.$this->tokens[$name]->text, 'certain' => $frame['certain']]);
            }

            return $name ?? $i;
        }

        if ($token->is(T_CONST) && $named) {
            return $this->constants($i, ['type' => self::CLASS_FRAME, 'name' => $frame['name'].'::', 'certain' => $frame['certain']]);
        }

        return $token->is(T_USE) ? $this->traitUse($i) : $i;
    }

    // Skips `use A, B { b as c; }`, because the semicolons inside its braces end no class member.
    private function traitUse(int $i): int
    {
        for ($j = $this->next($i); null !== $j; $j = $this->next($j)) {
            if ($this->tokens[$j]->is(self::STATEMENT_ENDS)) {
                return $j - 1;
            }

            if ($this->tokens[$j]->is('{')) {
                return $this->matching($j);
            }
        }

        return count($this->tokens) - 1;
    }

    // Never certain, because a declaration inside a block, a function body or after other code may never run.
    private function nested(int $i): int
    {
        $token = $this->tokens[$i];

        if ($token->is(array_keys(self::CLASS_LIKES))) {
            return null !== $this->declaredNameAfter($i) ? $this->classLike($i) : $this->anonymousClass($i);
        }

        if ($token->is(T_FUNCTION) && null !== $this->functionNameAfter($i)) {
            return $this->functionDeclaration($i);
        }

        return $i;
    }

    private function anonymousClass(int $i): int
    {
        $after = $this->next($i);
        $previous = $this->previous($i);
        $starts = null !== $after && $this->tokens[$i]->is(T_CLASS) && $this->tokens[$after]->is(self::ANONYMOUS_CLASS_STARTS);

        if ($starts && (null === $previous || !$this->tokens[$previous]->is(self::MEMBER_ACCESS))) {
            $this->expect(['type' => self::ANONYMOUS_FRAME, 'name' => '', 'certain' => false]);
        }

        return $i;
    }
}
