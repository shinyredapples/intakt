## Symfony components

| Config tree for the hard floors | each project's `approval_floors` gets one string list per `ApprovalFloor` case from the enum itself, and a `validate()` rule on the project node adds their entries to `protected_paths` and checks them all, so a malformed entry stops the start and no floor file is left unprotected | in progress | T64 (#6337), `src/Core/Git/Infrastructure/ProtectedPathsConfiguration.php` |
