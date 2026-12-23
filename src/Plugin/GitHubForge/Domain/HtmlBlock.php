<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Read apart from Markdown, because GitHub shows a backtick inside an HTML block as text.
#[Exclude]
final readonly class HtmlBlock
{
    // Each opener with the text that ends its block, an empty one for a blank line, because each kind ends by its own rule (https://spec.commonmark.org/0.31.2/#html-blocks).
    private const array ENDS = [
        '/^ {0,3}<(pre|script|style|textarea)(?=[ \t>]|$)/i' => '</$1>',
        '/^ {0,3}<!(?=--)/' => '-->',
        '/^ {0,3}<\?/' => '?>',
        '/^ {0,3}<!\[CDATA\[/' => ']]>',
        '/^ {0,3}<![A-Za-z]/' => '>',
        '/^ {0,3}<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:[ \t]|\/?>|$)/i' => '',
    ];
    private const string LONE_TAG = '/^ {0,3}'.InlineMarkdown::TAG.'[ \t]*$/';

    private function __construct(
        private string $end,
        public bool $isOpen,
    ) {
    }

    public static function openedBy(string $line, MarkdownLine $before): ?self
    {
        $opener = array_find_key(self::ENDS, static fn (string $end, string $opener): bool => 1 === preg_match($opener, $line));

        if (null === $opener) {
            // Any other tag alone on its line opens a block too, but it interrupts no paragraph, because CommonMark reads it as inline HTML there.
            return MarkdownLine::Paragraph !== $before && 1 === preg_match(self::LONE_TAG, $line) ? new self('', true) : null;
        }

        preg_match($opener, $line, $match);
        $end = str_replace('$1', $match[1] ?? '', self::ENDS[$opener]);

        return new self($end, '' === $end || false === stripos($line, $end, strlen($match[0] ?? '')));
    }

    public function after(string $line): self
    {
        $ends = '' === $this->end ? '' === trim($line) : false !== stripos($line, $this->end);

        return clone($this, ['isOpen' => !$ends]);
    }
}
