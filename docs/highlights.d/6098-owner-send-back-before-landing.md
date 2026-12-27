## Symfony components

| Messenger (a landing job and the owner's send-back) | each delivery of the landing job reads the owner's newest recorded decision on the head anew, so a head sent back between two deliveries, while CI runs on its merge, never reaches main | in progress | T64 (#6098, part 1 of #6096), `src/Core/Merge/UseCase/Land/LandingReadiness.php` |
