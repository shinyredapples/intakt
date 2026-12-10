<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The fence is rendered here, so every value of this type wraps its content in markers whose boundary that content cannot forge: docs/design/05-architecture/14-threat-model.md#third-party-text
final readonly class FencedText
{
    public const string BOUNDARY_PREFIX = 'fence-';

    private const string CUT_NOTE = "\n\nIntakt cut this text: %d of %d bytes are shown and the rest is left out. Read what you need with your tools; an approval of a review with a cut text is refused.";

    private const string OMITTED_NOTE = "\n\nIntakt cut this text: %d of %d bytes are shown and the rest is left out.";

    // The job's Read tool puts its line number and a tab or an arrow before every line it shows, the fence's markers included, so the note says where the marker lines of the instructions' fence syntax are in such a result.
    public const string NUMBERED_FENCE = 'Your Read tool shows each line of that file after its line number and a tab or an arrow (→); that prefix is not part of the line. So the fence opens at line 1, whose text after the prefix is the line "<<<UNTRUSTED <source> <boundary>>>>", and closes only at the last line, whose text after the prefix is the line "<<<END <boundary>>>>" with the same boundary.';

    private const string REST_NOTE = "\n\nIntakt cut this text: %d of %d bytes are shown. The rest of this text is in the file %s, fenced like this text and outside the change: read that whole file in one read, without an offset and with a limit of %d, the number of lines it has, because without a limit your Read tool shows only its first lines. ".self::NUMBERED_FENCE." An approval of a review with a cut text is refused unless the job's own record shows that whole read, and always when another text was cut.";

    private string $fence;

    private string $note;

    private int $contentBytes;

    public function __construct(UntrustedSource $source, string $content)
    {
        $this->contentBytes = strlen($content);
        $boundary = $this->boundaryFor($content);
        $this->fence = sprintf("<<<UNTRUSTED %s %s>>>\n%s\n<<<END %s>>>", $source->value, $boundary, $content, $boundary);
        $this->note = '';
    }

    // The note stays outside the fence because it is Intakt's own text; inside, the reviewer would have to ignore it as data.
    public function cut(int $shownBytes, int $allBytes): self
    {
        return clone ($this, ['note' => sprintf(self::CUT_NOTE, $shownBytes, $allBytes)]);
    }

    // For a reader whose own tool record can prove that it read the file holding the rest whole, so an approval can count after that read; the shown bytes are this text's own content.
    public function restIn(int $allBytes, string $file, int $fileLines): self
    {
        return clone ($this, ['note' => sprintf(self::REST_NOTE, $this->contentBytes, $allBytes, $file, $fileLines)]);
    }

    // For a reader with no tools, which cannot be told to read the rest itself.
    public function omitted(int $shownBytes, int $allBytes): self
    {
        return clone ($this, ['note' => sprintf(self::OMITTED_NOTE, $shownBytes, $allBytes)]);
    }

    public function rendered(): string
    {
        return $this->fence.$this->note;
    }

    // Derived from the text, not random, so the same text gives the same prompt and a provider's prompt cache still hits; the text cannot contain a hash of itself.
    private function boundaryFor(string $content): string
    {
        return self::BOUNDARY_PREFIX.substr(hash('sha256', $content), 0, 16);
    }
}
