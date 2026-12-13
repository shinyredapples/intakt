<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The declarations of one PHP file, read from its tokens and never run. A declaration is certain only while every top-level statement before it is a namespace, declare, import or another declaration; the first other statement (a return, goto, label, block or expression) turns every later declaration uncertain, and so does a body around it, so no flow analysis is needed. Excluded, because it is built per file, not by the container.
#[Exclude]
final class PhpDeclarations
{
    private const array MODIFIERS = [T_ABSTRACT, T_FINAL, T_READONLY];

    private int $position = 0;
    private string $namespace = '';
    private int $namespaces = 0;
    private bool $braced = false;
    private bool $clean;
    private bool $lateImport = false;
    private bool $declaredInNamespace = false;
    /** @var list<PhpDeclaration> */
    private array $declarations = [];
    private PhpImports $imports;

    // A file PHP cannot parse proves nothing, so its scan starts loose.
    private function __construct(private readonly PhpTokens $tokens)
    {
        $this->imports = PhpImports::none();
        $this->clean = $tokens->parses;
    }

    public static function of(string $source): self
    {
        $scan = new self(PhpTokens::of($source));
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

    // A file with two namespaces gives one name two meanings, an import below code may not apply, and a file PHP cannot parse has no scope, so a name is resolved only in a file with none of them.
    public function hasOneScope(): bool
    {
        return $this->tokens->parses && $this->namespaces <= 1 && !$this->lateImport;
    }

    public function importedAs(string $type, string $alias): ?string
    {
        return $this->imports->nameFor($type, $alias);
    }

    private function scan(): void
    {
        while ($this->position < $this->tokens->count()) {
            $this->clean ? $this->statement() : $this->rest();
        }
    }

    private function statement(): void
    {
        match (true) {
            $this->tokens->is($this->position, ';') => $this->emptyStatement(),
            $this->braced && $this->tokens->is($this->position, '}') => $this->closeNamespace(),
            $this->tokens->is($this->position, T_NAMESPACE) && $this->tokens->is($this->position + 1, [T_STRING, T_NAME_QUALIFIED, '{', ';']) => $this->namespaceStatement(),
            $this->tokens->is($this->position, T_DECLARE) => $this->declareStatement(),
            $this->tokens->is($this->position, T_USE) => $this->importStatement(),
            $this->tokens->is($this->position, T_CONST) => $this->constantStatement(),
            default => $this->declarationOrCode(),
        };
    }

    private function rest(): void
    {
        $loose = PhpLooseScan::of($this->tokens, $this->position, $this->namespace);
        array_push($this->declarations, ...$loose->declarations);
        $this->namespace = $loose->namespace;
        $this->namespaces += $loose->namespaces;
        $this->lateImport = $this->lateImport || $loose->lateImport;
        $this->position = $this->tokens->count();
    }

    // Skipped, because an empty statement runs nothing, and a closing tag before more PHP code leaves one behind.
    private function emptyStatement(): void
    {
        ++$this->position;
    }

    private function closeNamespace(): void
    {
        $this->braced = false;
        ++$this->position;
    }

    private function namespaceStatement(): void
    {
        $this->namespace = $this->tokens->nameAt($this->position + 1);
        ++$this->namespaces;
        $this->imports = PhpImports::none();
        $this->declaredInNamespace = false;
        $open = $this->tokens->indexOfNext(['{', ';'], $this->position + 1);
        $this->braced = null !== $open && $this->tokens->is($open, '{');
        $this->position = ($open ?? $this->tokens->count()) + 1;
    }

    // A declare block or its alternative syntax holds statements of its own, so only the plain form stays in the prelude.
    private function declareStatement(): void
    {
        $open = $this->tokens->indexOfNext(['('], $this->position);
        $end = null === $open ? $this->tokens->count() : $this->tokens->endOfGroup($open);

        if (!$this->tokens->is($end, ';')) {
            $this->clean = false;

            return;
        }

        $this->position = $end + 1;
    }

    // An import below a declaration does not apply to the names that declaration already used, so the file then has no single scope.
    private function importStatement(): void
    {
        $this->lateImport = $this->lateImport || $this->declaredInNamespace;
        $end = $this->tokens->endOfStatement($this->position);
        $this->imports = $this->imports->with($this->tokens->textBetween($this->position + 1, $end));
        $this->position = $end + 1;
    }

    private function constantStatement(): void
    {
        $end = $this->tokens->endOfStatement($this->position);

        foreach ($this->tokens->constantNames($this->position, $end) as $name) {
            $this->declarations[] = new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, $this->qualified($name), null, true);
        }

        array_push($this->declarations, ...PhpLooseScan::inCode($this->tokens, $this->position + 1, $end, $this->namespace));

        $this->declaredInNamespace = true;
        $this->position = $end + 1;
    }

    private function declarationOrCode(): void
    {
        $start = $this->afterAttributesAndModifiers();

        match (true) {
            $this->tokens->is($start, PhpTokens::CLASS_LIKES) && $this->tokens->isName($start + 1) => $this->classLikeStatement($start),
            $this->tokens->is($start, T_FUNCTION) && null !== $this->tokens->functionNameAt($start) => $this->functionStatement($start),
            default => $this->turnUncertain(),
        };
    }

    private function afterAttributesAndModifiers(): int
    {
        $i = $this->position;

        while ($this->tokens->is($i, self::MODIFIERS) || $this->tokens->is($i, T_ATTRIBUTE)) {
            $i = $this->tokens->is($i, T_ATTRIBUTE) ? $this->tokens->endOfGroup($i) : $i + 1;
        }

        return $i;
    }

    private function classLikeStatement(int $keyword): void
    {
        $open = $this->tokens->indexOfNext(['{'], $keyword + 2);

        if (null === $open) {
            $this->turnUncertain();

            return;
        }

        $end = $this->tokens->endOfGroup($open);
        $name = $this->qualified($this->tokens->text($keyword + 1));
        $this->declarations[] = new PhpDeclaration(strtolower($this->tokens->text($keyword)), $name, null, true);
        array_push($this->declarations, ...PhpMembers::in($this->tokens, $name, $open));
        array_push($this->declarations, ...PhpLooseScan::inCode($this->tokens, $this->position, $keyword, $this->namespace));
        array_push($this->declarations, ...PhpLooseScan::inClassLikeBody($this->tokens, $open, $this->namespace));
        $this->declaredInNamespace = true;
        $this->position = $end;
    }

    private function functionStatement(int $keyword): void
    {
        $paramsOpen = $this->tokens->indexOfNext(['('], $keyword);
        $open = null === $paramsOpen ? null : $this->tokens->indexOfNext(['{'], $this->tokens->endOfGroup($paramsOpen));

        if (null === $open) {
            $this->turnUncertain();

            return;
        }

        $end = $this->tokens->endOfGroup($open);
        $this->declarations[] = new PhpDeclaration(PhpDeclaration::FUNCTION_KIND, $this->qualified((string) $this->tokens->functionNameAt($keyword)), null, true);
        array_push($this->declarations, ...PhpLooseScan::inCode($this->tokens, $this->position, $keyword, $this->namespace));
        array_push($this->declarations, ...PhpLooseScan::inCode($this->tokens, $paramsOpen, $end - 1, $this->namespace));
        $this->declaredInNamespace = true;
        $this->position = $end;
    }

    private function turnUncertain(): void
    {
        $this->clean = false;
    }

    private function qualified(string $name): string
    {
        return PhpDeclaration::qualify($this->namespace, $name);
    }
}
