<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\LinkPreviewOptions;

final class NutgramOutbound implements TelegramOutbound
{
    public function __construct(private readonly Nutgram $bot)
    {
    }

    public function sendMessage(
        int $chatId,
        string $text,
        ?InlineKeyboardMarkup $replyMarkup = null,
        ?ParseMode $parseMode = null,
        bool $disableLinkPreview = false,
    ): ?int {
        $linkPreview = $disableLinkPreview ? LinkPreviewOptions::make(is_disabled: true) : null;

        return TelegramApiErrorPropagation::run(function () use (
            $chatId,
            $text,
            $replyMarkup,
            $parseMode,
            $linkPreview,
        ): ?int {
            $message = TelegramApiRetry::run(function () use (
                $chatId,
                $text,
                $replyMarkup,
                $parseMode,
                $linkPreview,
            ): mixed {
                return $this->bot->sendMessage(
                    text: $text,
                    chat_id: $chatId,
                    reply_markup: $replyMarkup,
                    parse_mode: $parseMode,
                    link_preview_options: $linkPreview,
                );
            });

            return $message?->message_id;
        });
    }

    public function closeCheckinPrompt(int $chatId, int $messageId, string $questionText, string $closedSuffix): void
    {
        $text = $questionText;
        if (!str_contains($text, $closedSuffix)) {
            $text .= "\n\n" . $closedSuffix;
        }

        try {
            $this->bot->editMessageText(
                text: $text,
                chat_id: $chatId,
                message_id: $messageId,
                reply_markup: InlineKeyboardMarkup::make(),
            );
        } catch (\Throwable) {
            try {
                $this->bot->editMessageReplyMarkup(
                    chat_id: $chatId,
                    message_id: $messageId,
                    reply_markup: InlineKeyboardMarkup::make(),
                );
            } catch (\Throwable) {
            }
        }
    }
}
