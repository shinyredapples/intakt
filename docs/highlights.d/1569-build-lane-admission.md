## Symfony components
| Lock | one build slot's claim at a time (`intakt.lanes.admission`), held from before its transaction until after its commit and tried without waiting, so two slots never both pass the same count of the week's build starts | in progress | T56 (#338, part #1569), `src/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandler.php` |
