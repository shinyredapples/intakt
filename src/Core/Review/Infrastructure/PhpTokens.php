<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The significant tokens of one PHP file and the walking over them that the declaration scan needs; excluded, because it is built per file, not by the container.
#[Exclude]
final readonly class PhpTokens
{
    public const array CLASS_LIKES = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const string NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/';
    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED];
    private const array OPENERS = ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE];
    private const array CLOSERS = [')', ']', '}'];
    private const array AMPERSANDS = [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];

    private const string STATEMENT_END = ';';

    /**
     * @param list<PhpToken> $tokens
     */
    private function __construct(private array $tokens, public bool $parses)
    {
    }

    // A file PHP cannot parse is still tokenized, but marked, because none of its declarations would ever be loaded. Only parsing is checked: a compile-time error such as a duplicate method is not.
    public static function of(string $source): self
    {
        try {
            return new self(self::significant(PhpToken::tokenize($source, TOKEN_PARSE)), true);
        } catch (ParseError) {
            return new self(self::significant(PhpToken::tokenize($source)), false);
        }
    }

    public function count(): int
    {
        return count($this->tokens);
    }

    // By token id, never by text, because a piece of an interpolated string can read `}` or `;` without being one.
    /**
     * @param int|string|list<int|string> $kinds
     */
    public function is(int $index, int|string|array $kinds): bool
    {
        return isset($this->tokens[$index]) && in_array($this->tokens[$index]->id, self::ids($kinds), true);
    }

    public function text(int $index): string
    {
        return isset($this->tokens[$index]) ? $this->tokens[$index]->text : '';
    }

    // Nothing for any token that is no name, because a caller reads the name of a namespace or class only when one follows.
    public function nameAt(int $index): string
    {
        return $this->is($index, self::NAME_TOKENS) ? $this->text($index) : '';
    }

    public function isName(int $index): bool
    {
        return isset($this->tokens[$index]) && 1 === preg_match(self::NAME, $this->text($index)) && !$this->is($index, T_VARIABLE);
    }

    /**
     * @param list<string> $texts
     */
    public function indexOfNext(array $texts, int $from): ?int
    {
        for ($i = $from; $i < $this->count(); ++$i) {
            if ($this->is($i, $texts)) {
                return $i;
            }
        }

        return null;
    }

    // Just after the closer that matches the opener at $from, because the caller skips the whole group.
    public function endOfGroup(int $from): int
    {
        $depth = 0;

        for ($i = $from; $i < $this->count(); ++$i) {
            $depth += $this->depthChange($i);

            if (0 === $depth) {
                return $i + 1;
            }
        }

        return $this->count();
    }

    public function endOfStatement(int $from): int
    {
        $depth = 0;

        for ($i = $from; $i < $this->count(); ++$i) {
            $depth += $this->depthChange($i);

            if (0 === $depth && $this->is($i, ';')) {
                return $i;
            }
        }

        return $this->count();
    }

    public function depthChange(int $index): int
    {
        return match (true) {
            $this->is($index, self::OPENERS) => 1,
            $this->is($index, self::CLOSERS) => -1,
            default => 0,
        };
    }

    // The name after `function` and an optional `&`, or null for a closure; a reserved word is a valid method name, so any identifier counts.
    public function functionNameAt(int $keyword): ?string
    {
        $name = $this->is($keyword + 1, self::AMPERSANDS) ? $keyword + 2 : $keyword + 1;

        return $this->isName($name) ? $this->text($name) : null;
    }

    /**
     * @return list<string>
     */
    public function constantNames(int $const, int $end): array
    {
        $names = [];
        $depth = 0;

        for ($i = $const + 1; $i < $end; ++$i) {
            $depth += $this->depthChange($i);

            if (0 === $depth && $this->is($i, '=') && $this->isName($i - 1)) {
                $names[] = $this->text($i - 1);
            }
        }

        return $names;
    }

    // Joined by a space, because the import parser needs the word borders, and it closes up the gaps around a namespace separator itself.
    public function textBetween(int $from, int $end): string
    {
        return implode(' ', array_map(static fn (PhpToken $token): string => $token->text, array_slice($this->tokens, $from, $end - $from)));
    }

    /**
     * @param int|string|list<int|string> $kinds
     *
     * @return list<int>
     */
    private static function ids(int|string|array $kinds): array
    {
        return array_map(static fn (int|string $kind): int => is_int($kind) ? $kind : ord($kind), is_array($kinds) ? $kinds : [$kinds]);
    }

    // A closing tag ends the statement before it as a `;` does, so it is kept as one.
    /**
     * @param array<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private static function significant(array $tokens): array
    {
        $kept = [];

        foreach ($tokens as $token) {
            if ($token->is(T_CLOSE_TAG)) {
                $kept[] = new PhpToken(ord(self::STATEMENT_END[0]), self::STATEMENT_END, $token->line, $token->pos);
            } elseif (!$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])) {
                $kept[] = $token;
            }
        }

        return $kept;
    }
}
