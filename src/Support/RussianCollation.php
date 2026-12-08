<?php

declare(strict_types=1);

namespace App\Support;

final class RussianCollation
{
    public static function compare(string $a, string $b): int
    {
        return strcmp(self::sortKey($a), self::sortKey($b));
    }

    public static function sortKey(string $text): string
    {
        $lower = mb_strtolower(trim($text));
        $chars = mb_str_split($lower);
        $out = '';
        foreach ($chars as $ch) {
            if ($ch === 'ё') {
                $out .= "е\u{FFFE}";

                continue;
            }
            $out .= $ch;
        }

        return $out;
    }
}