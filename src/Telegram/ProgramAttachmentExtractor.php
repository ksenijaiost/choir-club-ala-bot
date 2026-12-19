<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class ProgramAttachmentExtractor
{
    /**
     * @return array{
     *   media_type: 'document'|'photo'|'audio'|'voice',
     *   file_id: string,
     *   file_name: ?string,
     *   caption: ?string
     * }|null
     */
    public static function fromMessage(Message $message): ?array
    {
        $caption = self::captionFromMessage($message);

        if ($message->document !== null) {
            $name = $message->document->file_name ?? null;

            return [
                'media_type' => 'document',
                'file_id' => (string) $message->document->file_id,
                'file_name' => $name !== null && $name !== '' ? $name : null,
                'caption' => $caption,
            ];
        }

        $photos = $message->photo ?? [];
        if ($photos !== []) {
            $largest = $photos[array_key_last($photos)];

            return [
                'media_type' => 'photo',
                'file_id' => (string) $largest->file_id,
                'file_name' => null,
                'caption' => $caption,
            ];
        }

        if ($message->audio !== null) {
            $title = $message->audio->title ?? $message->audio->file_name ?? null;

            return [
                'media_type' => 'audio',
                'file_id' => (string) $message->audio->file_id,
                'file_name' => $title !== null && $title !== '' ? (string) $title : null,
                'caption' => $caption,
            ];
        }

        if ($message->voice !== null) {
            return [
                'media_type' => 'voice',
                'file_id' => (string) $message->voice->file_id,
                'file_name' => null,
                'caption' => $caption,
            ];
        }

        return null;
    }

    private static function captionFromMessage(Message $message): ?string
    {
        $caption = trim((string) ($message->caption ?? ''));
        if ($caption === '') {
            return null;
        }

        return mb_substr($caption, 0, \App\Repositories\ProgramFileRepository::CAPTION_MAX);
    }
}