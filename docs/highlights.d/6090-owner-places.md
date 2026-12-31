## Symfony components

| Lock (owner's places) | one lock of the install, tried without waiting, covers the count of the heads waiting for the owner and the reservation of a free place, so two workers never take the same last one; a worker that finds it held is brought back by Messenger | in progress | T64 (#6090), `src/Core/Review/UseCase/LimitOwnerWaits/OwnerPlaces.php` |
