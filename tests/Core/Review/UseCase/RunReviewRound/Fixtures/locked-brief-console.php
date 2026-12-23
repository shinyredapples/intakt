<?php

declare(strict_types=1);

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\LockedBriefs;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryLockedBrief;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Core\Review\SampleIdentity;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Service\ContainerProviderInterface;

// The console entry point a parallel worker process of messenger:consume --concurrency loads for its bus. Its handler stands in for a reviewer whose brief meets a lock, so the order is forced: a delivery without a count finds the database locked, one with a count is reviewed, unless the reviewer is "always-locked".
$handler = static function (ReviewWithReviewer $message, ?LockedBriefs $locked = null): string {
    if ('always-locked' === $message->reviewerId || !$locked instanceof LockedBriefs) {
        $round = new ReviewRound(Uuid::v7(), new ReviewTarget(new ReviewSubject('alpha', __DIR__, 'Add the thing.', 'diff --git a/a b/a'), SampleIdentity::any()), new ChangeRound('feat/thing', 1, '[]'));
        $round->addReviewer(new UuidV7(), new PanelReviewer(new ReviewerRole('role', 'Look.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1));
        $attempt = $round->reviewers()[0];
        $attempt->recordStart(new DateTimeImmutable('2026-12-22 09:00:00Z'));

        throw BriefLocked::afterHandingBack($attempt, static function (): void {}, new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null));
    }

    return sprintf('reviewed after %d locked brief', $locked->count);
};
$container = new Container();
$container->set('messenger.routable_message_bus', new MessageBus([
    // The bound of config/packages/messenger.yaml, without its jitter, because the test sleeps just past each delay.
    new RetryLockedBrief(new CountedRetries(new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0))),
    new HandleMessageMiddleware(new HandlersLocator([ReviewWithReviewer::class => [$handler]])),
]));

return new readonly class($container) implements ContainerProviderInterface {
    public function __construct(private Container $container)
    {
    }

    public function getContainer(): Container
    {
        return $this->container;
    }
};
