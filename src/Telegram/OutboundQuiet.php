<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class OutboundQuiet
{
    public static function sendMessage(
        TelegramOutbound $outbound,
        int $chatId,
        string $text,
        ?InlineKeyboardMarkup $replyMarkup = null,
        ?ParseMode $parseMode = null,
        bool $disableLinkPreview = false,
    ): ?int {
        try {
            return $outbound->sendMessage($chatId, $text, $replyMarkup, $parseMode, $disableLinkPreview);
        } catch (\Throwable $e) {
            error_log('[outbound] send failed chat_id=' . $chatId . ': ' . $e->getMessage());

            return null;
        }
    }
}