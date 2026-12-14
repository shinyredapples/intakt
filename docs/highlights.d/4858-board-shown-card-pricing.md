## PHP 8.5 in use

- `clone()` with overrides for a placed board card that gets its priced and marked rounds while keeping its timeline, status and close state: `src/Core/Dashboard/Domain/Review.php` (`withRounds()`), `src/Core/Dashboard/Infrastructure/BoardCardRead.php` (in progress, #4858 (part 2 of #4837)).
