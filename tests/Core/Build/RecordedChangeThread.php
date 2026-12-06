<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Serves the recorded text and reviews of pull requests, because the local git forge has neither, so the evidence of intakt:build:rework needs no GitHub; GitHubChangeReads serves an installed instance.
/**
 * @phpstan-type Thread array{text: array{title: string, body: string}, reviews: array<string, list<array{author: string, body: string}>>}
 */
final readonly class RecordedChangeThread implements HeadReviews, ChangeTexts
{
    public function __construct(
        #[Autowire('%env(REWORK_THREAD)%')]
        private string $recording,
    ) {
    }

    #[Override]
    public function publishedOf(string $project, ChangeId $change): ChangeText
    {
        $text = $this->read()['text'];

        return new ChangeText($text['title'], $text['body']);
    }

    #[Override]
    public function writtenOn(string $project, ChangeId $change, CommitId $head): array
    {
        return array_map(static fn (array $review): HeadReview => new HeadReview($review['author'], $review['body']), $this->read()['reviews'][$head->hash] ?? []);
    }

    /**
     * @return Thread
     */
    private function read(): array
    {
        $file = is_file($this->recording) ? $this->recording : throw new LogicException('REWORK_THREAD names no recording file.');

        /** @var Thread $recorded */
        $recorded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return $recorded;
    }
}
