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

    // The declaration as "path:line" only when the head holds exactly one of the resolved name and it is not conditional, because two of them leave open which one the finding means and a conditional one may never be declared; null without proof: a checkout that is gone or cannot be listed, a target that is not certain, or no regular PHP file of the head that declares it as the kind the finding names ("class", "method"; empty when it names none).
    public function declarationOf(string $checkoutRoot, string $value, ?string $citedFile, string $kind): ?string
    {
        $checkout = $this->checkoutAt($checkoutRoot);
        $names = $checkout instanceof Checkout ? CheckoutFileNames::in($checkout->root()) : null;

        if (!$checkout instanceof Checkout || !$names instanceof CheckoutFileNames) {
            return null;
        }

        $sought = SoughtName::of($value, $this->scopeOf($checkout, $citedFile), $kind);

        if (!$sought instanceof SoughtName) {
            return null;
        }

        $found = array_merge([], ...array_map(fn (string $path): array => $this->declarationsIn($checkout, $path, $sought), $this->phpFilesOf($names)));

        return 1 === count($found) && !$found[0]['conditional'] ? $found[0]['at'] : null;
    }

    private function checkoutAt(string $root): ?Checkout
    {
        try {
            return new Checkout($root);
        } catch (CheckoutNotADirectory) {
            return null;
        }
    }

    // Only a PHP file of the head, read behind no link, because a bare name resolves only in PHP's own scope.
    private function scopeOf(Checkout $checkout, ?string $citedFile): ?PhpNameScope
    {
        $code = null !== $citedFile && str_ends_with($citedFile, self::PHP_FILE) ? CheckedOutFile::contentBehindNoLinkOf($checkout, $citedFile) : null;

        return null === $code ? null : PhpNameScope::of($code);
    }

    // Read behind no link, so a link to a file outside the head never proves anything; tokenized only when the text holds the name at all, because most files do not.
    /**
     * @return list<array{at: string, conditional: bool}>
     */
    private function declarationsIn(Checkout $checkout, string $path, SoughtName $sought): array
    {
        $code = CheckedOutFile::contentBehindNoLinkOf($checkout, $path);

        if (null === $code || !str_contains($code, $sought->name)) {
            return [];
        }

        return array_values(array_map(
            static fn (array $declaration): array => ['at' => $path.':'.$declaration['line'], 'conditional' => $declaration['conditional']],
            array_filter($this->declarations->in($code), $sought->isDeclaredBy(...)),
        ));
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
}
