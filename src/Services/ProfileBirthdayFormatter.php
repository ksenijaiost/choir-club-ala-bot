<?php

declare(strict_types=1);

namespace App\Services;

use App\Text\TextRepository;

final class ProfileBirthdayFormatter
{
    private const MIN_YEAR = 1920;

    /** @var list<int> */
    private const MONTH_DAYS = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    public function __construct(private readonly TextRepository $texts)
    {
    }

    /**
     * @return array{day: int, month: int, year: ?int}|null
     */
    public function parseInput(string $raw, int $currentYear): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})\.(\d{1,2})$/u', $text, $m) === 1) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            if (!$this->isValidDate($day, $month, null)) {
                return null;
            }

            return ['day' => $day, 'month' => $month, 'year' => null];
        }

        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/u', $text, $m) === 1) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
            if ($year < self::MIN_YEAR || $year > $currentYear) {
                return null;
            }
            if (!$this->isValidDate($day, $month, $year)) {
                return null;
            }

            return ['day' => $day, 'month' => $month, 'year' => $year];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $user
     */
    public function formatForUser(array $user, bool $includeYear): string
    {
        $day = (int) ($user['birth_day'] ?? 0);
        $month = (int) ($user['birth_month'] ?? 0);
        if ($day <= 0 || $month <= 0) {
            return '';
        }

        $monthName = $this->texts->get('profile.month_' . $month);
        $year = (int) ($user['birth_year'] ?? 0);
        if ($includeYear && $year > 0) {
            return $this->texts->get('profile.birthday_with_year', [
                'day' => (string) $day,
                'month' => $monthName,
                'year' => (string) $year,
            ]);
        }

        return $this->texts->get('profile.birthday_no_year', [
            'day' => (string) $day,
            'month' => $monthName,
        ]);
    }

    private function isValidDate(int $day, int $month, ?int $year): bool
    {
        if ($month < 1 || $month > 12 || $day < 1) {
            return false;
        }

        if ($month === 2 && $year === null) {
            return $day >= 1 && $day <= 29;
        }

        $max = self::MONTH_DAYS[$month - 1];
        if ($month === 2 && $year !== null) {
            $max = $this->isLeapYear($year) ? 29 : 28;
        }

        return $day <= $max;
    }

    private function isLeapYear(int $year): bool
    {
        if ($year % 400 === 0) {
            return true;
        }
        if ($year % 100 === 0) {
            return false;
        }

        return $year % 4 === 0;
    }
}