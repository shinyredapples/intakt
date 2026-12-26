<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

// What a stopped session's model said, as build.sh hands it back (conversation.log): one JSON string per text, oldest first. The builder's own words, so only a fence may carry them into a prompt.
final readonly class SessionConversation
{
    // The bound build.sh gives its filter; checked here too, because the builder could write the file after all.
    public const int MOST_BYTES = 65536;

    // Said in the conversation's place, because the next session must not take a lost one for a session that said nothing.
    public const string UNREADABLE = 'Intakt could not read what the stopped session said.';

    public static function fromHandedBack(?string $lines): string
    {
        if (null === $lines || strlen($lines) > self::MOST_BYTES) {
            return self::UNREADABLE;
        }

        $texts = [];

        foreach (array_filter(explode("\n", $lines), static fn (string $line): bool => '' !== $line) as $line) {
            $text = json_decode($line, flags: JSON_INVALID_UTF8_SUBSTITUTE);

            if (!is_string($text)) {
                return self::UNREADABLE;
            }

            $texts[] = $text;
        }

        return implode("\n\n", $texts);
    }
}
