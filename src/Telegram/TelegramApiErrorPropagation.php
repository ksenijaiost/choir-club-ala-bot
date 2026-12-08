<?php

declare(strict_types=1);

namespace App\Telegram;

/**
 * When active, NutgramErrorHooks rethrow Telegram API errors instead of swallowing them.
 */
final class TelegramApiErrorPropagation
{
    private static int $depth = 0;

    public static function isActive(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     * @return T
     */
    public static function run(callable $action): mixed
    {
        self::$depth++;

        try {
            return $action();
        } finally {
            self::$depth--;
        }
    }
}