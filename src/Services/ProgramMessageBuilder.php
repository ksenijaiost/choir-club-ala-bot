<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ProgramFileRepository;
use App\Repositories\ProgramRepository;
use App\Telegram\TelegramHtml;
use App\Text\TextRepository;

final class ProgramMessageBuilder
{
    public function __construct(
        private readonly TextRepository $texts,
        private readonly ProgramRepository $programs,
        private readonly ProgramFileRepository $programFiles,
    ) {
    }

    public function numberedSongLines(int $programId): string
    {
        $songs = $this->programs->getSongs($programId);
        $lines = [];
        $n = 1;
        foreach ($songs as $row) {
            $lines[] = $n . '. ' . TelegramHtml::escape((string) ($row['title'] ?? ''));
            $n++;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $program
     */
    public function memberCardBody(array $program): string
    {
        $programId = (int) ($program['id'] ?? 0);
        $title = TelegramHtml::escape((string) ($program['title'] ?? ''));
        $date = TelegramHtml::escape($this->formatDateLine($program));
        $songsBlock = $this->numberedSongLines($programId);
        $body = $this->texts->get('programs.member_card_body', [
            'title' => $title,
            'date' => $date,
            'songs' => $songsBlock,
        ]);

        $notes = trim((string) ($program['notes'] ?? ''));
        if ($notes !== '') {
            $body .= "\n\n" . $this->texts->get('programs.member_notes_block', [
                'notes' => TelegramHtml::escape($notes),
            ]);
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $program
     */
    public function notifyBody(array $program, bool $isUpdate): string
    {
        $title = TelegramHtml::escape((string) ($program['title'] ?? ''));
        $dateSuffix = $this->dateSuffix($program);
        $headerKey = $isUpdate ? 'programs.notify_header_updated' : 'programs.notify_header_new';
        $lines = [$this->texts->get($headerKey, [
            'title' => $title,
            'date_suffix' => $dateSuffix,
        ])];

        $lines[] = $this->numberedSongLines((int) $program['id']);

        $notes = trim((string) ($program['notes'] ?? ''));
        if ($notes !== '') {
            $lines[] = $this->texts->get('programs.notify_notes_block', [
                'notes' => TelegramHtml::escape($notes),
            ]);
        }

        $fileCount = $this->programFiles->countForProgram((int) ($program['id'] ?? 0));
        if ($fileCount > 0) {
            $lines[] = $this->texts->get('programs.notify_files_hint', [
                'count' => (string) $fileCount,
            ]);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $program
     */
    public function formatDateLine(array $program): string
    {
        $eventDate = $program['event_date'] ?? null;
        if ($eventDate === null || $eventDate === '') {
            return $this->texts->get('programs.date_none');
        }

        $parts = explode('-', (string) $eventDate);
        if (count($parts) !== 3) {
            return (string) $eventDate;
        }

        return $this->texts->get('programs.date_display', [
            'day' => ltrim($parts[2], '0'),
            'month' => ltrim($parts[1], '0'),
            'year' => $parts[0],
        ]);
    }

    /**
     * @param array<string, mixed> $program
     */
    private function dateSuffix(array $program): string
    {
        $eventDate = $program['event_date'] ?? null;
        if ($eventDate === null || $eventDate === '') {
            return '';
        }

        return $this->texts->get('programs.date_title_suffix', [
            'date' => TelegramHtml::escape($this->formatDateLine($program)),
        ]);
    }

    /**
     * @param array<string, mixed> $program
     */
    public function listButtonDate(array $program): string
    {
        $eventDate = $program['event_date'] ?? null;
        if ($eventDate === null || $eventDate === '') {
            return $this->texts->get('programs.list_date_none');
        }

        return $this->formatDateLine($program);
    }
}