<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\VoicePart;
use App\Repositories\UserRepository;
use App\Support\RussianCollation;
use App\Text\TextRepository;

final class ParticipantListService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TextRepository $texts,
    ) {
    }

    /**
     * @return list<string>
     */
    public function buildAlphabeticalLines(): array
    {
        $rows = $this->users->listAttendanceParticipants();
        usort($rows, fn (array $a, array $b): int => $this->compareByRealName($a, $b));

        return $this->formatNumbered($rows);
    }

    /**
     * @return list<string>
     */
    public function buildByVoicePartsLines(): array
    {
        return $this->buildGroupedLines([...VoicePart::CODES, '']);
    }

    /**
     * @param list<string> $selectedParts
     * @return list<string>
     */
    public function buildSelectedPartsLines(array $selectedParts): array
    {
        $parts = VoicePart::sortCodes($selectedParts);

        return $this->buildGroupedLines($parts);
    }

    /**
     * @param list<string> $parts
     * @return list<string>
     */
    private function buildGroupedLines(array $parts): array
    {
        $rows = $this->users->listAttendanceParticipants();
        $byPart = [];
        foreach ($rows as $row) {
            $code = (string) ($row['voice_part'] ?? '');
            if (!VoicePart::isValid($code)) {
                $code = '';
            }
            $byPart[$code][] = $row;
        }

        $lines = [];
        $shownRows = [];
        foreach ($parts as $code) {
            $group = $byPart[$code] ?? [];
            if ($group === []) {
                continue;
            }
            usort($group, fn (array $a, array $b): int => $this->compareByRealName($a, $b));
            $header = $code === ''
                ? $this->texts->get('participant_lists.header_no_part', ['count' => (string) count($group)])
                : $this->texts->get('participant_lists.header_part', [
                    'part' => $this->texts->get('parts.' . $code),
                    'count' => (string) count($group),
                ]);
            $lines[] = $header;
            foreach ($group as $row) {
                $shownRows[] = $row;
            }
            foreach ($this->formatNames($group) as $line) {
                $lines[] = $line;
            }
            $lines[] = '';
        }

        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        $missing = $this->missingFiFooter($shownRows);
        if ($missing !== null) {
            $lines[] = '';
            $lines[] = $missing;
        }

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function formatNumbered(array $rows): array
    {
        $lines = [];
        $n = 1;
        foreach ($this->formatNames($rows) as $line) {
            $lines[] = $n . '. ' . $line;
            $n++;
        }

        $missing = $this->missingFiFooter($rows);
        if ($missing !== null) {
            $lines[] = '';
            $lines[] = $missing;
        }

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function formatNames(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->formatListName($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatListName(array $row): string
    {
        $first = trim((string) ($row['real_first_name'] ?? ''));
        $last = trim((string) ($row['real_last_name'] ?? ''));
        if ($first !== '') {
            return trim($last . ' ' . $first);
        }

        return (string) ($row['display_name'] ?? '') . ' ' . $this->texts->get('participant_lists.missing_real_name_suffix');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function missingFiFooter(array $rows): ?string
    {
        $missing = 0;
        foreach ($rows as $row) {
            if (!$this->users->hasRealFirstName($row)) {
                $missing++;
            }
        }
        if ($missing === 0) {
            return null;
        }

        return $this->texts->get('participant_lists.missing_real_name_footer', [
            'count' => (string) $missing,
        ]);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function compareByRealName(array $a, array $b): int
    {
        $keyA = $this->sortKey($a);
        $keyB = $this->sortKey($b);
        $cmp = RussianCollation::compare($keyA, $keyB);
        if ($cmp !== 0) {
            return $cmp;
        }

        return RussianCollation::compare(
            mb_strtolower(trim((string) ($a['real_first_name'] ?? ''))),
            mb_strtolower(trim((string) ($b['real_first_name'] ?? ''))),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function sortKey(array $row): string
    {
        $last = trim((string) ($row['real_last_name'] ?? ''));
        if ($last === '') {
            return RussianCollation::sortKey((string) ($row['display_name'] ?? ''));
        }

        return RussianCollation::sortKey($last);
    }
}