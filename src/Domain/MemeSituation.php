<?php

declare(strict_types=1);

namespace App\Domain;

final class MemeSituation
{
    public const THIRD_STRIKE = 'third_strike';

    public const EXPELLED = 'expelled';

    public const STREAK_BROKEN = 'streak_broken';

    public const STREAK_MILESTONE = 'streak_milestone';

    public const PAYMENT_REMINDER = 'payment_reminder';

    public const DAILY = 'daily';

    /**
     * @return list<string>
     */
    public static function situational(): array
    {
        return [
            self::THIRD_STRIKE,
            self::EXPELLED,
            self::STREAK_BROKEN,
            self::STREAK_MILESTONE,
            self::PAYMENT_REMINDER,
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::situational(), self::DAILY];
    }

    public static function isValid(string $code): bool
    {
        return in_array($code, self::all(), true);
    }

    public static function isValidSituational(string $code): bool
    {
        return in_array($code, self::situational(), true);
    }
}