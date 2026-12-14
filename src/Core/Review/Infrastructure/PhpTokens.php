<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use CompileError;
use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The tokens of one PHP file, whether PHP's parser accepts it, and the steps a scan takes over them by index; excluded, because it is built per file, not by the container.
#[Exclude]
final readonly class PhpTokens
{
    // With both interpolation openers, because `"{$x}"` and `"${x}"` close with a plain `}`.
    private const array OPENERS = ['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
    private const array CLOSERS = [')', ']', '}'];
    private const array STATEMENT_ENDS = [';', T_CLOSE_TAG];
    // Because after these a keyword is a member or constant name (`Cart::class`, `$cart->class`), never a declaration.
    private const array MEMBER_ACCESS = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
    private const array ANONYMOUS_CLASS_STARTS = ['(', '{', T_EXTENDS, T_IMPLEMENTS];
    private const array REFERENCE_MARKS = ['&', T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];

    /**
     * @param list<PhpToken> $tokens
     */
    private function __construct(
        private array $tokens,
        private bool $parses,
    ) {
    }

    // Tokenized through the parser when the file parses, because only then does PHP mark a reserved word used as a name (`foo(class: 1)`, `function list()`) as a plain name. CompileError, the parent of ParseError, because the parser throws it for some errors too, such as a duplicate modifier (`final final class Cart {}`).
    public static function of(string $source): self
    {
        try {
            return new self(array_values(PhpToken::tokenize($source, TOKEN_PARSE)), true);
        } catch (CompileError) {
            return self::loose($source);
        }
    }

    // Token by token without the parser, because a file that does not parse still has tokens to scan.
    public static function loose(string $source): self
    {
        return new self(array_values(PhpToken::tokenize($source)), false);
    }

    // Only that the file parses: a compile-time fatal such as a duplicate method passes, because the parser does not see it.
    public function parses(): bool
    {
        return $this->parses;
    }

    public function at(int $i): PhpToken
    {
        return $this->tokens[$i];
    }

    public function last(): int
    {
        return count($this->tokens) - 1;
    }

    public function next(int $i): ?int
    {
        for ($j = $i + 1, $count = count($this->tokens); $j < $count; ++$j) {
            if (!$this->tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    public function previous(int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; --$j) {
            if (!$this->tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    // By token ID, because PhpToken::is() compares a punctuation kind with the text, and the text `}` or `;` of a string segment or of markup is no punctuation.
    /**
     * @param list<int|string> $kinds
     */
    public function is(int $i, array $kinds): bool
    {
        $id = $this->tokens[$i]->id;

        return array_any($kinds, static fn (int|string $kind): bool => $id === (is_string($kind) ? ord($kind[0]) : $kind));
    }

    public function isStatementEnd(int $i): bool
    {
        return $this->is($i, self::STATEMENT_ENDS);
    }

    public function depthChange(int $i): int
    {
        return $this->is($i, self::OPENERS) ? 1 : -(int) $this->is($i, self::CLOSERS);
    }

    // The closer of the bracket group that opens at $i, so a scan can step over an attribute or a trait adaptation block whole.
    public function matching(int $i): int
    {
        $depth = 0;

        for ($j = $i; null !== $j; $j = $this->next($j)) {
            $depth += $this->depthChange($j);

            if (0 === $depth) {
                return $j;
            }
        }

        return $this->last();
    }

    // The `;` or closing tag after $i outside brackets, or one past the last token when the file ends first; a closer of an outer group ends the search too, because the statement cannot reach past it.
    public function statementEnd(int $i): int
    {
        $depth = 0;

        for ($j = $this->next($i); null !== $j; $j = $this->next($j)) {
            $depth += $this->depthChange($j);

            if ($depth < 0 || (0 === $depth && $this->isStatementEnd($j))) {
                return $j;
            }
        }

        return count($this->tokens);
    }

    // With comments and spacing, because PhpImports reads an import's text as PHP does.
    public function textBetween(int $from, int $to): string
    {
        return implode('', array_map(static fn (PhpToken $token): string => $token->text, array_slice($this->tokens, $from + 1, max(0, $to - $from - 1))));
    }

    // A class-like keyword declares only when a name follows it, because a named argument spelled as the keyword (`foo(class: 1)`) or `Cart::class` declares nothing.
    public function declaredNameAfter(int $i): ?int
    {
        return $this->followsMemberAccess($i) ? null : $this->plainNameAt($this->next($i));
    }

    // Because `function &total()` returns by reference and still declares `total`.
    public function functionNameAfter(int $i): ?int
    {
        $name = $this->next($i);

        return null !== $name && $this->is($name, self::REFERENCE_MARKS) ? $this->plainNameAt($this->next($name)) : $this->plainNameAt($name);
    }

    // Only `class` before arguments, a body, `extends` or `implements`, because `new class` takes no name and a named argument `class:` is no class at all.
    public function opensAnonymousClass(int $i): bool
    {
        $after = $this->next($i);

        return $this->tokens[$i]->is(T_CLASS) && null !== $after && $this->is($after, self::ANONYMOUS_CLASS_STARTS) && !$this->followsMemberAccess($i);
    }

    // Each name directly before an `=` outside brackets, because `const A = 1, B = [2, 3];` declares A and B and a typed class constant puts its type first.
    /**
     * @return list<string>
     */
    public function constantNamesBetween(int $from, int $to): array
    {
        $names = [];
        $depth = 0;

        for ($j = $this->next($from); null !== $j && $j < $to; $j = $this->next($j)) {
            $depth += $this->depthChange($j);
            $previous = $this->previous($j);

            if (0 === $depth && $this->is($j, ['=']) && null !== $previous && $this->tokens[$previous]->is(T_STRING)) {
                $names[] = $this->tokens[$previous]->text;
            }
        }

        return $names;
    }

    // Because the semicolons inside the adaptation block of `use A, B { b as c; }` end no class member.
    public function traitUseEnd(int $i): int
    {
        for ($j = $this->next($i); null !== $j; $j = $this->next($j)) {
            if ($this->isStatementEnd($j) || $this->is($j, ['{'])) {
                return $this->isStatementEnd($j) ? $j - 1 : $this->matching($j);
            }
        }

        return $this->last();
    }

    private function followsMemberAccess(int $i): bool
    {
        $previous = $this->previous($i);

        return null !== $previous && $this->tokens[$previous]->is(self::MEMBER_ACCESS);
    }

    private function plainNameAt(?int $i): ?int
    {
        return null !== $i && $this->tokens[$i]->is(T_STRING) ? $i : null;
    }
}
