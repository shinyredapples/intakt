## Symfony components

| Clock `ClockInterface` instant as the cutoff of the pool's weekly pace | the one decision instant also bounds which weekly readings the pace sees: a reading taken after it is left out, so a `MockClock` set before a stored reading, or a replay step before a later reading, is paced only on what existed then | done | T40 (#5216, part of #5049), `src/Core/Budget/Domain/PoolPace.php` |
