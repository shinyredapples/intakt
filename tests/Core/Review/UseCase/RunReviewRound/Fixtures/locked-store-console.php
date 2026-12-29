<?php

declare(strict_types=1);

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryVerdictStore;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreLocked;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Contracts\Service\ContainerProviderInterface;

// The console entry point a parallel worker process of messenger:consume --concurrency loads for its bus. Its handler stands in for a review whose store meets a lock, so the order is forced: a delivery without an answer reviews and finds the database locked, one with an answer stores it, unless the reviewer is "always-locked".
$handler = static function (ReviewWithReviewer $message, ?PendingVerdict $pending = null): string {
    $answer = $pending?->afterAnotherStore() ?? new PendingVerdict(PendingReviewerEnd::failed('the answer of the first delivery'), 'first-attempt');

    if ('always-locked' === $message->reviewerId || !$pending instanceof PendingVerdict) {
        VerdictStoreLocked::raisedBy($answer, static fn () => throw new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null));
    }

    return $answer->review instanceof PendingReviewerEnd ? $answer->review->reason : 'another answer';
};
$container = new Container();
$container->set('messenger.routable_message_bus', new MessageBus([
    // The bound of config/packages/messenger.yaml, without its jitter, because the test sleeps just past each delay.
    new RetryVerdictStore(new CountedRetries(new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0))),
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
