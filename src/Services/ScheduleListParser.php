<?php

declare(strict_types=1);

namespace App\Services;

final class ScheduleListParser
{
    /**
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}|null
     */
    public static function parseDateRange(string $input, \DateTimeZone $tz): ?array
    {
        $text = trim($input);
        if (!preg_match(
            '/^(\d{1,2}\.\d{1,2}\.\d{4})\s*(?:-|–|—|\s)\s*(\d{1,2}\.\d{1,2}\.\d{4})$/u',
            $text,
            $m,
        )) {
            return null;
        }

        $from = self::parseDate($m[1], $tz);
        $to = self::parseDate($m[2], $tz);
        if ($from === null || $to === null || $to < $from) {
            return null;
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * @return array{ok: true, rows: list<array{line: int, date: string, start: string, end: ?string, address: ?string, raw: string}>}|array{ok: false, errors: list<string>}
     */
    public static function parseRehearsalLines(string $input): array
    {
        $errors = [];
        $rows = [];
        $lines = preg_split('/\R/u', $input) ?: [];
        $lineNo = 0;
        foreach ($lines as $rawLine) {
            $lineNo++;
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            if (!preg_match(
                '/^(\d{1,2}\.\d{1,2}\.\d{4})\s+(\d{1,2}:\d{2})(?:\s*[-–—]\s*(\d{1,2}:\d{2}))?(?:\s*\|\s*(.+))?$/u',
                $line,
                $m,
            )) {
                $errors[] = 'строка ' . $lineNo . ': не распознал формат';
                continue;
            }

            $date = self::normalizeDate($m[1]);
            $start = ScheduleTime::parseHmInput($m[2]);
            $endRaw = isset($m[3]) && $m[3] !== '' ? $m[3] : null;
            $end = $endRaw !== null ? ScheduleTime::parseHmInput($endRaw) : null;
            if ($date === null || $start === null || ($endRaw !== null && $end === null)) {
                $errors[] = 'строка ' . $lineNo . ': неверная дата или время';
                continue;
            }
            if ($end !== null && ScheduleTime::minutesBetweenHm($start, $end) === null) {
                $errors[] = 'строка ' . $lineNo . ': окончание должно быть позже начала';
                continue;
            }

            $address = isset($m[4]) ? trim($m[4]) : null;
            if ($address === '') {
                $address = null;
            }

            $rows[] = [
                'line' => $lineNo,
                'date' => $date,
                'start' => $start,
                'end' => $end,
                'address' => $address,
                'raw' => $line,
            ];
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        if ($rows === []) {
            return ['ok' => false, 'errors' => ['список пуст']];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    public static function parseDate(string $dmy, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $normalized = self::normalizeDate($dmy);
        if ($normalized === null) {
            return null;
        }

        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $normalized . ' 00:00:00', $tz);

        return $dt instanceof \DateTimeImmutable ? $dt : null;
    }

    private static function normalizeDate(string $dmy): ?string
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $dmy, $m)) {
            return null;
        }
        $day = (int) $m[1];
        $month = (int) $m[2];
        $year = (int) $m[3];
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
