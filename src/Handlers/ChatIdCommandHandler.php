<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class ChatIdCommandHandler
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        UserRepository $users,
    ): void {
        $bot->onCommand('chatid', function (Nutgram $bot) use ($texts, $access, $users): void {
            $chat = $bot->chat();
            if ($chat === null || $chat->type === ChatType::PRIVATE) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null || !$access->hasAdminStaffMenu($user)) {
                return;
            }

            $bot->sendMessage(
                chat_id: (int) $chat->id,
                text: $texts->get('chatid.reply', ['id' => (string) $chat->id]),
            );
        });
    }
}