Repository: `phpstan/phpstan`
Template: Bug report
Title: A sibling key becomes optional after a nested offset write when the offsets come from ?? throw
Posted: 2026-12-10 as `phpstan/phpstan#15997`; the text below is the body as filed.

### Bug report

Since 2.4.0, writing one key of a shape that sits two lists deep makes a sibling key optional, when the list keys come from `array_key_last(...) ?? throw`. 2.3.7 reports nothing.

```php
<?php declare(strict_types = 1);

/**
 * @param list<array{name: string, periods: list<array{when: string, events: list<string>}>}> $sections
 *
 * @return list<array{name: string, periods: list<array{when: string, events: list<string>}>}>
 */
function withEvent(array $sections, string $event): array
{
	$section = array_key_last($sections) ?? throw new LogicException('no section');
	$period = array_key_last($sections[$section]['periods']) ?? throw new LogicException('no period');
	$sections[$section]['periods'][$period]['events'] = [...$sections[$section]['periods'][$period]['events'], $event];

	return $sections;
}
```

Level max on 2.4.0 and on 2.4.x-dev (19f9de5):

```
14: Function withEvent() should return list<array{name: string, periods: list<array{when: string, events: list<string>}>}> but returns non-empty-list<array{name: string, periods: list<array{when: string, events: list<string>}|array{when?: string, events: non-empty-list<string>}>}>.
```

Only `events` is written, yet the second member of the union has `when?: string`.

With `if (null === $x) { return $sections; }` in place of both `?? throw`, 2.3.7, 2.4.0 and 2.4.x-dev report nothing. With that guard for `$period` alone (`$section` still from `?? throw`), all three report the same kind of error one level up, `name?: string`.

Bisected on phpstan-src: 0ce52958b ("Write a shape's optional keys as optional into each item shape of a general array", phpstan/phpstan-src#7219) is the first commit that reports it; its parent a0e20aefd reports nothing. Reverting 0ce52958b alone on 2.4.x (19f9de5c5) does not make the snippet pass.

Related, other shapes: #15906 and #15907 (fixed on 2026-12-01).

### Code snippet that reproduces the problem

https://phpstan.org/r/a673ef83-b005-4c10-8bf1-8259aaa86152

### Expected output

No error, as on 2.3.7: writing `events` leaves `when` as it was.
