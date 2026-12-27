## Symfony components

| Console error style (model input on standard output) | `intakt:maintainer:sent-back` writes only the Maintainer's input to standard output and everything said to a person through `SymfonyStyle::getErrorStyle()`, so a session can be started from the output as it is | in progress | T64 (#6025), `src/Core/Maintainer/UseCase/ReceiveSendBacks/ReceiveSendBacksCommand.php` |
