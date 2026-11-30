<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use HashContext;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A blob is hashed as `git cat-file --batch` prints it, so a blob of any size never sits in memory whole.
#[Exclude]
final readonly class BlobStream
{
    // The longest header the pattern takes (a SHA-256 id, the type and a size of 18 digits), so a longer line is no header git wrote.
    private const int MOST_HEADER = 88;

    private const string HEADER = '/^(?:[0-9a-f]{40}|[0-9a-f]{64}) blob (\d{1,18})$/D';

    /**
     * @param list<string> $hashes
     */
    private function __construct(
        private string $held,
        private ?HashContext $blob,
        private int $left,
        public array $hashes,
        public bool $broken,
    ) {
    }

    public static function begun(): self
    {
        return new self('', null, 0, [], false);
    }

    public static function hashOfNoBlob(): string
    {
        return hash('sha256', '');
    }

    // The hashes are only those of the blobs this chunk ended, so the caller's list is never copied.
    public function fed(string $chunk): self
    {
        $stream = clone($this, ['held' => $this->held.$chunk, 'hashes' => []]);

        while ($stream->canGoOn()) {
            $stream = $stream->blob instanceof HashContext ? $stream->read($stream->blob) : $stream->headerRead();
        }

        return $stream;
    }

    public function ended(): bool
    {
        return !$this->broken && !$this->blob instanceof HashContext && '' === $this->held;
    }

    private function canGoOn(): bool
    {
        if ($this->broken || '' === $this->held) {
            return false;
        }

        return $this->blob instanceof HashContext || str_contains($this->held, "\n") || strlen($this->held) > self::MOST_HEADER;
    }

    // Counted with the blob because git prints a line break after it, which as whitespace is left out anyway.
    private function read(HashContext $blob): self
    {
        $part = substr($this->held, 0, $this->left);
        hash_update($blob, (string) preg_replace('/\s+/', '', $part));
        $left = $this->left - strlen($part);
        $held = substr($this->held, strlen($part));

        if (0 < $left) {
            return clone($this, ['held' => $held, 'left' => $left]);
        }

        return clone($this, ['held' => $held, 'blob' => null, 'left' => 0, 'hashes' => [...$this->hashes, hash_final($blob)]]);
    }

    private function headerRead(): self
    {
        $end = strpos($this->held, "\n");

        if (false === $end || 1 !== preg_match(self::HEADER, substr($this->held, 0, $end), $header)) {
            return clone($this, ['broken' => true]);
        }

        return clone($this, ['held' => substr($this->held, $end + 1), 'blob' => hash_init('sha256'), 'left' => (int) $header[1] + 1]);
    }
}
