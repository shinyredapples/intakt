<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class ApplicationClass
{
    // Lowercase, because PHP resolves class names in any letter case, so INTAKT\Foo registers the same class.
    private const string NAMESPACE_PREFIX = 'intakt\\';

    public const string ROUTE_RULE = 'declare the route with #[Route] on the controller instead (rule: routes use Symfony\'s attributes)';

    public const string COMMAND_RULE = 'declare the command with #[AsCommand] on its class instead (rule: commands use Symfony\'s attributes)';

    public const string COMMAND_TAG = 'console.command';

    // Because a controller is also written as Class::method, and a prototype as the bare namespace Intakt\.
    public function isNamedBy(mixed $reference): bool
    {
        return is_string($reference) && str_starts_with(strtolower(ltrim($reference, '\\')), self::NAMESPACE_PREFIX);
    }
}
