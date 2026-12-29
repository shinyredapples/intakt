## Symfony components

| Serializer exception classes as a failure's stage | the serializer's own exception classes (`NotEncodableValueException`, `NotNormalizableValueException`, `ExtraAttributesException`, `MissingConstructorArgumentsException`) tell why a reviewer's answer is no verdict, so a failed reviewer records a fixed text for that stage and never the exception's message, which can quote the model | done | #5120, `src/Core/Review/Contract/VerdictParser.php` |
