<?php

declare(strict_types=1);

namespace App\Services;

use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\MenuKeyboard;

final class MemeReplyHelper
{
    /**
     * @param array<string, mixed> $user
     */
    public static function sendWithOptionalMemeAndMenu(
        Nutgram $bot,
        TextRepository $texts,
        ?MemeService $memes,
        ?string $situation,
        array $user,
        int $chatId,
        string $text,
    ): void {
        if ($memes !== null && $situation !== null) {
            $memes->sendWithText($chatId, $situation, $text);
            \App\Telegram\MenuReplyHelper::sendWithMenu(
                $bot,
                $texts,
                $user,
                $texts->get('common.menu_hint'),
            );

            return;
        }

        \App\Telegram\MenuReplyHelper::sendWithMenu($bot, $texts, $user, $text);
    }
}