## Symfony components

| Clock `ClockInterface` for the pool's expiring room | the clock decides which accounts' weekly readings are still trusted each time the build lane asks for the room, so a test pins it, moves it to a reading's trust limit and one second past, and sees the measured sum turn unknown | done | T40 (#4600, part of #4539), `src/Core/Budget/Infrastructure/MeasuredExpiringRoom.php`, `tests/Core/Budget/Infrastructure/MeasuredExpiringRoomTest.php` |
