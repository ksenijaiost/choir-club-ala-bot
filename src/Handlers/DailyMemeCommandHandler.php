<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Repositories\UserRepository;
use App\Services\DailyMemeService;
use App\Telegram\MenuReplyHelper;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class DailyMemeCommandHandler
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        DailyMemeService $dailyMeme,
    ): void {
        $bot->onCommand('memday', function (Nutgram $bot) use ($texts, $users, $dailyMeme): void {
            $chat = $bot->chat();
            if ($chat === null || $chat->type !== ChatType::PRIVATE) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
                return;
            }

            self::deliver($bot, $texts, $dailyMeme, $user);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function deliver(Nutgram $bot, TextRepository $texts, DailyMemeService $dailyMeme, array $user): void
    {
        $chatId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);
        $result = $dailyMeme->deliver($chatId, (int) $user['id']);

        if ($result === 'disabled') {
            MenuReplyHelper::sendWithMenu($bot, $texts, $user, $dailyMeme->disabledReplyText());

            return;
        }

        if ($result === 'empty') {
            MenuReplyHelper::sendWithMenu($bot, $texts, $user, $texts->get('daily_meme.empty_pool'));
        }
    }

}