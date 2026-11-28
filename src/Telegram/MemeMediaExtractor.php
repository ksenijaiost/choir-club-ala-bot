<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class MemeMediaExtractor
{
    /**
     * @return array{media_type: string, file_id: string, file_unique_id: string}|null
     */
    public static function fromMessage(Message $message): ?array
    {
        if ($message->animation !== null) {
            return [
                'media_type' => 'animation',
                'file_id' => $message->animation->file_id,
                'file_unique_id' => $message->animation->file_unique_id,
            ];
        }

        $photos = $message->photo ?? [];
        if ($photos !== []) {
            $largest = $photos[array_key_last($photos)];

            return [
                'media_type' => 'photo',
                'file_id' => $largest->file_id,
                'file_unique_id' => $largest->file_unique_id,
            ];
        }

        return null;
    }
}