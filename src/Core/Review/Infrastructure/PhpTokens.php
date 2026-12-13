<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The tokens of one PHP file and whether PHP's parser accepts it; excluded, because it is built per file, not by the container.
#[Exclude]
final readonly class PhpTokens
{
    /**
     * @param list<PhpToken> $tokens
     */
    private function __construct(
        public array $tokens,
        private bool $parses,
    ) {
    }

    // Tokenized through the parser when the file parses, because only then does PHP mark a reserved word used as a name (`foo(class: 1)`, `function list()`) as a plain name; a file that does not parse is still read token by token, loosely.
    public static function of(string $source): self
    {
        try {
            return new self(PhpToken::tokenize($source, TOKEN_PARSE), true);
        } catch (ParseError) {
            return new self(PhpToken::tokenize($source), false);
        }
    }

    // Only that the file parses: a compile-time fatal such as a duplicate method passes, because the parser does not see it.
    public function parses(): bool
    {
        return $this->parses;
    }
}
