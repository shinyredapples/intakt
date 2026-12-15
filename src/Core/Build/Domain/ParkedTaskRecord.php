<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Build\Contract\PullRequestHead;

// Written with one insert on the connection, because that keeps the row out of the entity manager's identity map, so resetManager() after a failed parking has no managed record to throw away.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class ParkedTaskRecord
{
    public const string TABLE = 'build_parked_task';

    // JSON, because an accepted question may hold a NUL character, which PostgreSQL's text cannot store and a JSON escape can.
    #[ORM\Column(type: 'json')]
    private string $question;

    /** @var non-empty-list<string> */
    #[ORM\Column(type: 'json')]
    private array $choices;

    #[ORM\Column(type: 'json')]
    private string $recommendation;

    // Nullable for good, because a first build's question belongs to no pull request, and a row parked before the columns existed names none.
    #[ORM\Column(name: 'change_id', length: 255, nullable: true)]
    private ?string $changeId;

    #[ORM\Column(name: 'head_hash', length: 64, nullable: true)]
    private ?string $headHash;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private string $project,
        #[ORM\Id]
        #[ORM\Column]
        private int $task,
        BuildQuestion $question,
        #[ORM\Column(name: 'parked_at', type: 'utc_datetime_immutable')]
        private DateTimeImmutable $parkedAt,
        // Nullable for good, because a row parked before the column existed names no run and a rollback keeps the database.
        #[ORM\Column(length: 36, nullable: true)]
        private ?string $run,
        ?PullRequestHead $pullRequestHead = null,
    ) {
        $this->question = $question->question;
        $this->choices = $question->choices;
        $this->recommendation = $question->recommendation;
        $this->changeId = $pullRequestHead?->change->value;
        $this->headHash = $pullRequestHead?->head->hash;
    }

    /**
     * @return array{project: string, task: int, question: string, choices: non-empty-list<string>, recommendation: string, parked_at: DateTimeImmutable, run: ?string, change_id: ?string, head_hash: ?string}
     */
    public function row(): array
    {
        return ['project' => $this->project, 'task' => $this->task, 'question' => $this->question, 'choices' => $this->choices, 'recommendation' => $this->recommendation, 'parked_at' => $this->parkedAt, 'run' => $this->run, 'change_id' => $this->changeId, 'head_hash' => $this->headHash];
    }

    /**
     * @return array{task: string, question: string, choices: string, recommendation: string, parked_at: string}
     */
    public static function rowTypes(): array
    {
        return ['task' => 'integer', 'question' => 'json', 'choices' => 'json', 'recommendation' => 'json', 'parked_at' => 'utc_datetime_immutable'];
    }
}
