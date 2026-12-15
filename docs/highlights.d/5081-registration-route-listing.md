## Tooling

| Routing `Route::compile()` and `RouteCollection` | the `registration` gate of `bin/check` lists the routes the booted `prod` router serves in the same hooked console run that records the attribute loads, so it boots no separate `debug:router` listing and refuses a config route that replaces an attribute route even when it names no controller | done | #5081, `config/gates/src/RegistrationGate.php` |
