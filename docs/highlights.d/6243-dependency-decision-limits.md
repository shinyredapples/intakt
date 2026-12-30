## Symfony components

| Clock `MonotonicClock` for the limits of a dependency decision | measures the 30 seconds all tag lookups of a head share and the 60 seconds of its comparisons with main, so a wall clock set back or forward meanwhile moves neither limit | in progress | T64 (#6243), `src/Core/Git/UseCase/DecideDependencyChange/DecideDependencyChange.php`, `src/Plugin/PhpLanguage/Domain/TagLookups.php` |
