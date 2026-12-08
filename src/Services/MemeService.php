<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\MemeRepository;
use App\Telegram\MemeMediaOutbound;
use App\Telegram\OutboundQuiet;
use App\Telegram\TelegramOutbound;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class MemeService
{
    public const CAPTION_MAX = 1024;

    public function __construct(
        private readonly MemeRepository $memes,
        private readonly MemeMediaOutbound $media,
        private readonly TelegramOutbound $textOutbound,
    ) {
    }

    public function sendWithText(
        int $chatId,
        string $situation,
        string $text,
        ?InlineKeyboardMarkup $keyboard = null,
    ): void {
        $meme = $this->memes->pickRandom($situation);
        if ($meme === null) {
            OutboundQuiet::sendMessage($this->textOutbound, $chatId, $text, $keyboard);

            return;
        }

        try {
            if (mb_strlen($text) > self::CAPTION_MAX) {
                $this->sendMedia($chatId, $meme, null, null);
                OutboundQuiet::sendMessage($this->textOutbound, $chatId, $text, $keyboard);
            } else {
                $this->sendMedia($chatId, $meme, $text, $keyboard);
            }
        } catch (\Throwable) {
            OutboundQuiet::sendMessage($this->textOutbound, $chatId, $text, $keyboard);
        }
    }

    /**
     * @param array<string, mixed> $meme
     */
    private function sendMedia(
        int $chatId,
        array $meme,
        ?string $caption,
        ?InlineKeyboardMarkup $keyboard,
    ): void {
        $fileId = (string) $meme['file_id'];
        if (($meme['media_type'] ?? '') === 'animation') {
            $this->media->sendAnimation($chatId, $fileId, $caption, $keyboard);
        } else {
            $this->media->sendPhoto($chatId, $fileId, $caption, $keyboard);
        }
    }
}