<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One pass over the tokens of a PHP file that finds its declarations, its namespace and its imports without a full parse, so it also reads a file that does not parse; excluded, because it is built per file, not by the container, and it keeps the state of its one pass.
#[Exclude]
final class PhpLooseScan
{
    // Public, because PhpDeclarations counts these kinds in one symbol table, as PHP keeps them, and SoughtName accepts exactly these kind words.
    public const array CLASS_LIKES = [T_CLASS => 'class', T_INTERFACE => 'interface', T_TRAIT => 'trait', T_ENUM => 'enum'];
    private const array MODIFIERS = [T_ABSTRACT, T_FINAL, T_READONLY];

    private readonly PhpBlocks $blocks;
    private bool $atStart = true;
    private bool $atTopLevelStart = false;
    // Any top-level statement other than a namespace, declare, import or declaration, because after one a declaration may never run.
    private bool $codeBefore = false;
    // Any top-level statement other than a namespace, declare or import, because an import below one does not reach the code above it.
    private bool $statementBefore = false;
    private bool $lateImport = false;
    // The closer of the top-level attribute being read, because its arguments may hold a closure that declares something, and the declaration after it still starts at the top level.
    private ?int $attributeEnd = null;
    // The terminator of the last constant statement, because it ends a statement the scan already read even where a closing brace in the initializer made it look like a new one.
    private ?int $constantEnd = null;
    private int $namespaces = 0;
    private string $namespace = '';
    private PhpImports $imports;
    /** @var list<array{kind: string, name: string, certain: bool}> */
    private array $declarations = [];

    private function __construct(private readonly PhpTokens $tokens)
    {
        $this->blocks = new PhpBlocks();
        $this->imports = PhpImports::none();
    }

    public static function of(PhpTokens $tokens): self
    {
        $scan = new self($tokens);
        $scan->scan();

        return $scan;
    }

    // Certain only at the top level with nothing but namespaces, declares, imports and other declarations before it, or as a member of such a class-like, because any other code or block may keep the declaration from running.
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

    // Each step returns the last token it consumed, because some read a whole statement at once; never less than the current token, because a step that stops short at the end of a cut-off file would visit the same token forever.
    private function scan(): void
    {
        for ($i = $this->tokens->next(-1); null !== $i; $i = $this->tokens->next($i)) {
            $i = max($i, $this->step($i));
        }
    }

    private function step(int $i): int
    {
        $this->atTopLevelStart = $this->atStart && $this->blocks->isTopLevel();
        $this->atStart = false;

        if ($this->tokens->isStatementEnd($i)) {
            return $this->statementEnd($i);
        }

        if ($this->tokens->is($i, ['}'])) {
            $this->blocks->close();

            return $this->startStatement($i);
        }

        return $this->atTopLevelStart ? $this->topLevel($i) : $this->code($i);
    }

    // A lone `;` at the start of a top-level statement counts as code, because an empty statement is no namespace, declare, import or declaration; a constant's terminator is exempt, because a brace in its initializer also puts it there.
    private function statementEnd(int $i): int
    {
        $this->blocks->forgetExpectedBody();

        if ($this->atTopLevelStart && $this->tokens->is($i, [';']) && $i !== $this->constantEnd) {
            $this->markCode();
        }

        return $this->startStatement($i);
    }

    private function markCode(): void
    {
        $this->codeBefore = true;
        $this->statementBefore = true;
    }

    private function startStatement(int $i): int
    {
        $this->atStart = true;

        return $i;
    }

    private function topLevel(int $i): int
    {
        $token = $this->tokens->at($i);

        return match (true) {
            $token->is(T_ATTRIBUTE) => $this->attribute($i),
            $token->is(self::MODIFIERS) => $this->startStatement($i),
            $token->is(T_NAMESPACE) => $this->namespaceStatement($i),
            $token->is(T_DECLARE) => $this->declareStatement($i),
            $token->is(T_USE) => $this->import($i),
            $token->is(T_CONST) => $this->constants($i, ['type' => 'namespace', 'name' => $this->qualified(''), 'certain' => $this->isCertainHere()]),
            $token->is(T_HALT_COMPILER) => $this->tokens->last(),
            default => $this->declaration($i) ?? $this->otherCode($i),
        };
    }

    private function attribute(int $i): int
    {
        $this->attributeEnd = $this->tokens->matching($i);

        return $this->code($i);
    }

    private function namespaceStatement(int $i): int
    {
        ++$this->namespaces;
        $this->imports = PhpImports::none();
        $name = $this->tokens->next($i);
        $named = null !== $name && $this->tokens->at($name)->is([T_STRING, T_NAME_QUALIFIED]);
        $this->namespace = $named ? $this->tokens->at($name)->text : '';
        $end = $this->tokens->next($named ? $name : $i);

        if (null === $end) {
            return $this->tokens->last();
        }

        if ($this->tokens->is($end, ['{'])) {
            $this->blocks->openNamespace();

            return $this->startStatement($end);
        }

        return $end - 1;
    }

    // Only `declare(...);` is no code, because a declare block holds statements of its own.
    private function declareStatement(int $i): int
    {
        $close = $this->tokens->matching($this->tokens->next($i) ?? $i);
        $after = $this->tokens->next($close);

        if (null === $after || !$this->tokens->isStatementEnd($after)) {
            $this->markCode();
        }

        return $close;
    }

    private function import(int $i): int
    {
        $this->lateImport = $this->lateImport || $this->statementBefore;
        $end = $this->tokens->statementEnd($i);
        $this->imports = $this->imports->with($this->tokens->textBetween($i, $end));

        return $end - 1;
    }

    private function qualified(string $name): string
    {
        return '' === $this->namespace ? $name : $this->namespace.'\\'.$name;
    }

    private function isCertainHere(): bool
    {
        return $this->atTopLevelStart && !$this->codeBefore;
    }

    // The owner's name is the prefix of each constant's name, and the constants are as certain as the owner, because they run only when it does. The scan goes on into the initializers, because a closure there may declare a function or class of its own.
    /**
     * @param array{type: string, name: string, certain: bool} $owner
     */
    private function constants(int $i, array $owner): int
    {
        $this->statementBefore = $this->statementBefore || $this->atTopLevelStart;
        $this->constantEnd = $this->tokens->statementEnd($i);

        foreach ($this->tokens->constantNamesBetween($i, $this->constantEnd) as $name) {
            $this->record(['kind' => 'constant', 'name' => $owner['name'].$name, 'certain' => $owner['certain']]);
        }

        return $i;
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private function record(array $declaration): void
    {
        $this->declarations[] = $declaration;
    }

    private function declaration(int $i): ?int
    {
        $token = $this->tokens->at($i);

        if ($token->is(array_keys(self::CLASS_LIKES)) && null !== $this->tokens->declaredNameAfter($i)) {
            return $this->classLike($i);
        }

        return $token->is(T_FUNCTION) && null !== $this->tokens->functionNameAfter($i) ? $this->functionDeclaration($i) : null;
    }

    private function classLike(int $i): int
    {
        $name = $this->tokens->declaredNameAfter($i) ?? $i;
        $declaration = ['kind' => self::CLASS_LIKES[$this->tokens->at($i)->id], 'name' => $this->qualified($this->tokens->at($name)->text), 'certain' => $this->isCertainHere()];
        $this->record($declaration);
        $this->blocks->expectBodyOf($declaration);
        $this->statementBefore = true;

        return $name;
    }

    private function functionDeclaration(int $i): int
    {
        $name = $this->tokens->functionNameAfter($i) ?? $i;
        $this->record(['kind' => 'function', 'name' => $this->qualified($this->tokens->at($name)->text), 'certain' => $this->isCertainHere()]);
        $this->statementBefore = true;

        return $name;
    }

    private function otherCode(int $i): int
    {
        $this->markCode();

        return $this->code($i);
    }

    private function code(int $i): int
    {
        if ($this->tokens->is($i, ['{'])) {
            $this->blocks->open();

            return $this->startStatement($i);
        }

        if ($this->tokens->is($i, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $this->blocks->openCode();

            return $this->startStatement($i);
        }

        $this->blocks->nest($this->tokens->depthChange($i));

        if ($i === $this->attributeEnd) {
            $this->attributeEnd = null;

            return $this->startStatement($i);
        }

        return $this->blocks->isInClassBody() ? $this->member($i) : $this->nested($i);
    }

    // A member is as certain as its class-like, because it exists exactly when the class-like does.
    private function member(int $i): int
    {
        $token = $this->tokens->at($i);
        $owner = $this->blocks->namedClassBody();

        if ($token->is(T_FUNCTION)) {
            return $this->method($i, $owner);
        }

        if ($token->is(T_CONST) && null !== $owner) {
            return $this->constants($i, ['type' => $owner['type'], 'name' => $owner['name'].'::', 'certain' => $owner['certain']]);
        }

        return $token->is(T_USE) ? $this->tokens->traitUseEnd($i) : $i;
    }

    /**
     * @param array{type: string, name: string, certain: bool}|null $owner
     */
    private function method(int $i, ?array $owner): int
    {
        $name = $this->tokens->functionNameAfter($i);

        if (null !== $name && null !== $owner) {
            $this->record(['kind' => 'method', 'name' => $owner['name'].'::'.$this->tokens->at($name)->text, 'certain' => $owner['certain']]);
        }

        return $name ?? $i;
    }

    // Never certain, because a declaration inside a block, a function body or after other code may never run.
    private function nested(int $i): int
    {
        $declared = $this->declaration($i);

        if (null === $declared && $this->tokens->opensAnonymousClass($i)) {
            $this->blocks->expectAnonymousClassBody();
        }

        return $declared ?? $i;
    }
}
