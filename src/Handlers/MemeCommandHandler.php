<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\UserRepository;
use App\Services\AccessControl;
use SergiX44\Nutgram\Nutgram;

final class MemeCommandHandler
{
    public static function register(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
        UserRepository $users,
    ): void {
        $bot->onCommand('memes', function (Nutgram $bot) use ($deps, $access, $users): void {
            $chatId = $bot->chatId();
            if ($chatId === null) {
                return;
            }

            if ($access->isAdminChatId($chatId)) {
                $user = AdminChatCommandHandler::resolveActor($bot, $access, $users);
            } else {
                $telegramId = $bot->userId();
                if ($telegramId === null) {
                    return;
                }
                $user = $users->findByTelegramId($telegramId);
            }

            if ($user === null || !$access->canManageBroadcasts($user)) {
                if (!$access->isAdminChatId($chatId)) {
                    $bot->sendMessage($deps->texts->get('memes.forbidden'));
                }

                return;
            }

            MemeAdminHandler::openHome($bot, $deps, $user);
        });
    }
}