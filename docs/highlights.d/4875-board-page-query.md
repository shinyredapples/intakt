## Symfony components
| HttpFoundation's typed query reads (`InputBag::getString()`, `InputBag::getInt()`) | the board reads a Show more link's `project`, `column` and `page`, and a value of the wrong type answers 400 instead of a guessed page | in progress | #4875 (part 2 of #4861), `src/Core/Dashboard/UseCase/ShowBoard/ShowBoardController.php` |
