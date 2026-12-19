<?php

declare(strict_types=1);

namespace App\Services;

use App\Handlers\ProgramDeps;
use App\Telegram\SafeTelegram;
use SergiX44\Nutgram\Nutgram;

final class ProgramFileDeliveryService
{
    public static function sendProgramFiles(Nutgram $bot, ProgramDeps $deps, int $programId, int $chatId): void
    {
        $files = $deps->programFiles->listForProgram($programId);
        if ($files === []) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('programs.member_files_empty'), $chatId);

            return;
        }

        foreach ($files as $file) {
            self::sendOne($bot, $file, $chatId);
        }
    }

    /**
     * @param array<string, mixed> $file
     */
    private static function sendOne(Nutgram $bot, array $file, int $chatId): void
    {
        $fileId = (string) ($file['file_id'] ?? '');
        if ($fileId === '') {
            return;
        }

        $caption = trim((string) ($file['caption'] ?? ''));
        $captionArg = $caption !== '' ? $caption : null;
        $type = (string) ($file['media_type'] ?? 'document');

        try {
            match ($type) {
                'photo' => $bot->sendPhoto(photo: $fileId, chat_id: $chatId, caption: $captionArg),
                'audio' => $bot->sendAudio(audio: $fileId, chat_id: $chatId, caption: $captionArg),
                'voice' => $bot->sendVoice(voice: $fileId, chat_id: $chatId, caption: $captionArg),
                default => $bot->sendDocument(document: $fileId, chat_id: $chatId, caption: $captionArg),
            };
        } catch (\Throwable) {
            SafeTelegram::sendMessage($bot, 'Не удалось отправить файл.', $chatId);
        }
    }
}