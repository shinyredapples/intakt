<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The old or the new page of a file as far as the patch shows it. A line that encloses moved text counts whole, also when it moved or did not change, so it leaves its block and no word of it counts twice.
#[Exclude]
final readonly class PageSide
{
    /** @var list<string> */
    public array $enclosing;

    /** @var array<int, array<int, string>> */
    public array $left;

    /**
     * @param Closure(ChangeBlock): array<int, string> $side
     * @param list<ChangeBlock>                        $whole
     * @param list<ChangeBlock>                        $unmoved
     */
    public function __construct(Closure $side, array $whole, array $unmoved)
    {
        $left = array_map($side, $unmoved);
        [$page, $moved, $places] = [[], [], []];
        foreach ($whole as $block => $change) {
            array_push($page, ...$change->before);
            foreach ($side($change) as $line => $text) {
                $places[count($page)] = [$block, $line];
                $moved += isset($left[$block][$line]) ? [] : [count($page) => true];
                $page[] = $text;
            }
        }

        $enclosing = [];
        foreach ([] === $moved ? [] : EnclosingLines::of($page, $moved) as $at) {
            $enclosing[] = $page[$at];
            if (isset($places[$at])) {
                [$block, $line] = $places[$at];
                unset($left[$block][$line]);
            }
        }

        $this->enclosing = $enclosing;
        $this->left = $left;
    }
}
