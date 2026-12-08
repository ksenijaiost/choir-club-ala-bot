<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Services\BotBlockedService;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class TrackingTelegramOutbound implements TelegramOutbound
{
    public function __construct(
        private readonly TelegramOutbound $inner,
        private readonly BotBlockedService $botBlocked,
    ) {
    }

    public function sendMessage(
        int $chatId,
        string $text,
        ?InlineKeyboardMarkup $replyMarkup = null,
        ?ParseMode $parseMode = null,
        bool $disableLinkPreview = false,
    ): ?int {
        try {
            return $this->inner->sendMessage($chatId, $text, $replyMarkup, $parseMode, $disableLinkPreview);
        } catch (\Throwable $e) {
            $this->botBlocked->recordDeliveryFailure($chatId, $e);

            throw $e;
        }
    }

    public function closeCheckinPrompt(int $chatId, int $messageId, string $questionText, string $closedSuffix): void
    {
        $this->inner->closeCheckinPrompt($chatId, $messageId, $questionText, $closedSuffix);
    }
}