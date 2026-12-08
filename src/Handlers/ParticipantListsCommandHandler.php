<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\UserRepository;
use App\Services\AccessControl;
use SergiX44\Nutgram\Nutgram;

final class ParticipantListsCommandHandler
{
    public static function register(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        AccessControl $access,
        UserRepository $users,
    ): void {
        $bot->onCommand('lists', static function (Nutgram $bot) use ($deps, $access, $users): void {
            $chatId = $bot->chatId();
            if ($chatId !== null && $access->isAdminChatId($chatId)) {
                $user = AdminChatCommandHandler::resolveActor($bot, $access, $users);
                if ($user === null || !$access->canViewParticipantLists($user)) {
                    return;
                }
                ParticipantListsAdminHandler::openHome($bot, $deps, $user);

                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null) {
                return;
            }

            ParticipantListsAdminHandler::openHome($bot, $deps, $user);
        });
    }
}