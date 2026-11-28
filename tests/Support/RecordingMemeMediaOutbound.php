<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Telegram\MemeMediaOutbound;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class RecordingMemeMediaOutbound implements MemeMediaOutbound
{
    /** @var list<array{kind: string, chat_id: int, file_id: string, caption: ?string, has_keyboard: bool}> */
    public array $sends = [];

    public bool $failNext = false;

    public function sendPhoto(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
        if ($this->failNext) {
            $this->failNext = false;

            throw new \RuntimeException('telegram media error');
        }

        $this->sends[] = [
            'kind' => 'photo',
            'chat_id' => $chatId,
            'file_id' => $fileId,
            'caption' => $caption,
            'has_keyboard' => $replyMarkup !== null,
        ];
    }

    public function sendAnimation(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
        if ($this->failNext) {
            $this->failNext = false;

            throw new \RuntimeException('telegram media error');
        }

        $this->sends[] = [
            'kind' => 'animation',
            'chat_id' => $chatId,
            'file_id' => $fileId,
            'caption' => $caption,
            'has_keyboard' => $replyMarkup !== null,
        ];
    }
}