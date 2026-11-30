<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Services\AccessControl;
use App\Services\UserIdentitySync;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class MemeMessageHandler
{
    public static function register(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
    ): void {
        $bot->onMessage(function (Nutgram $bot) use ($deps, $access): void {
            $message = $bot->message();
            if ($message === null) {
                return;
            }

            if ($message->photo === null && $message->animation === null) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $chat = $bot->chat();
            if ($chat === null) {
                return;
            }

            if ($access->isMemesChatId((int) $chat->id)) {
                return;
            }

            $inAdmin = $access->isAdminChatId($chat->id);
            if (!$inAdmin && $chat->type !== ChatType::PRIVATE) {
                return;
            }

            UserIdentitySync::syncPrivilegedTelegramUser(
                $telegramId,
                trim($bot->user()?->first_name ?? ''),
                $access,
                $deps->users,
            );

            $user = $deps->users->findByTelegramId($telegramId);
            if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
                return;
            }

            if (!$access->canManageBroadcasts($user)) {
                return;
            }

            MemeAdminHandler::handleMediaMessage($bot, $deps, $user, $message, (int) $chat->id);
        });
    }
}