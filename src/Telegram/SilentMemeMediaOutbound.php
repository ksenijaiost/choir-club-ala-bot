<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/** @internal cron/tests without a live Nutgram bot */
final class SilentMemeMediaOutbound implements MemeMediaOutbound
{
    public function sendPhoto(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
    }

    public function sendAnimation(
        int $chatId,
        string $fileId,
        ?string $caption,
        ?InlineKeyboardMarkup $replyMarkup = null,
    ): void {
    }
}