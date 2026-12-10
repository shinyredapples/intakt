<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\CheckoutNotADirectory;

// Searches every PHP file of the head, unchanged ones too, because a finding may call a name missing that the change only uses; plain code and not a model, so the proof is the same on every run.
final readonly class DeclaredNames
{
    private const string PHP_FILE = '.php';

    public function __construct(private PhpDeclarations $declarations)
    {
    }

    // The first declaration as "path:line" in path order, or null without proof: a checkout that is gone or cannot be listed, a value no declaration can carry, or no regular PHP file of the head that declares it.
    public function declarationOf(string $checkoutRoot, string $value): ?string
    {
        $sought = SoughtName::of($value);
        $checkout = $this->checkoutAt($checkoutRoot);
        $names = $checkout instanceof Checkout ? CheckoutFileNames::in($checkout->root()) : null;

        if (!$sought instanceof SoughtName || !$checkout instanceof Checkout || !$names instanceof CheckoutFileNames) {
            return null;
        }

        foreach ($this->phpFilesOf($names) as $path) {
            $line = $this->lineDeclaring($checkout, $path, $sought);

            if (null !== $line) {
                return $path.':'.$line;
            }
        }

        return null;
    }

    private function checkoutAt(string $root): ?Checkout
    {
        try {
            return new Checkout($root);
        } catch (CheckoutNotADirectory) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function phpFilesOf(CheckoutFileNames $names): array
    {
        $phpNames = array_filter($names->namesOfFiles(), static fn (string $name): bool => str_ends_with($name, self::PHP_FILE));
        $paths = array_merge([], ...array_map($names->pathsNamed(...), array_values($phpNames)));
        sort($paths);

        return $paths;
    }

    // Read behind no link, so a link to a file outside the head never proves anything; tokenized only when the text holds the name at all, because most files do not.
    private function lineDeclaring(Checkout $checkout, string $path, SoughtName $sought): ?int
    {
        $code = CheckedOutFile::contentBehindNoLinkOf($checkout, $path);

        if (null === $code || !str_contains($code, $sought->name)) {
            return null;
        }

        return array_find($this->declarations->in($code), $sought->isDeclaredBy(...))['line'] ?? null;
    }
}
