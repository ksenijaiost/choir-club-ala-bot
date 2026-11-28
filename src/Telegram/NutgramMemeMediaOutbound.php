<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class NutgramMemeMediaOutbound implements MemeMediaOutbound
{
    public function __construct(private readonly Nutgram $bot)
    {
    }

    public function sendPhoto(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
        $this->bot->sendPhoto(
            photo: $fileId,
            chat_id: $chatId,
            caption: $caption,
            reply_markup: $replyMarkup,
        );
    }

    public function sendAnimation(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
        $this->bot->sendAnimation(
            animation: $fileId,
            chat_id: $chatId,
            caption: $caption,
            reply_markup: $replyMarkup,
        );
    }
}