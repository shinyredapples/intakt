<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, so a claimed build whose issue changed after the claim check comes back and is checked again instead of building a revision nobody vouched for.
final class IssueRevisionChanged extends RecoverableMessageHandlingException
{
    public static function of(BuildTaskRequest $request): self
    {
        return new self(sprintf('Issue %d of project "%s" changed after its claim check, so its build comes back later.', $request->issue, $request->project));
    }
}
