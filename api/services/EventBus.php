<?php
declare(strict_types=1);

/** Minimal synchronous event bus. Controllers emit events; listeners (NotificationService) react. */
final class EventBus
{
    /** @var array<string, list<callable>> */
    private static array $listeners = [];

    public static function on(string $event, callable $fn): void
    {
        self::$listeners[$event][] = $fn;
    }

    /** A failing listener never breaks the request that emitted the event. */
    public static function emit(string $event, array $payload = []): void
    {
        foreach ([...(self::$listeners[$event] ?? []), ...(self::$listeners['*'] ?? [])] as $fn) {
            try {
                $fn($event, $payload);
            } catch (\Throwable $e) {
                error_log("EventBus[$event]: " . $e->getMessage());
            }
        }
    }
}
