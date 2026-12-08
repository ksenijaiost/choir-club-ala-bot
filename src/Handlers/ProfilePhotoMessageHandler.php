<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Services\UserIdentitySync;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class ProfilePhotoMessageHandler
{
    public static function register(Nutgram $bot, ProfileIntroDeps $deps): void
    {
        $bot->onMessage(static function (Nutgram $bot) use ($deps): void {
            $message = $bot->message();
            if ($message === null) {
                return;
            }

            if ($message->photo === null && $message->animation === null && $message->document === null) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $chat = $bot->chat();
            if ($chat === null || $chat->type !== ChatType::PRIVATE) {
                return;
            }

            UserIdentitySync::syncPrivilegedTelegramUser(
                $telegramId,
                trim($bot->user()?->first_name ?? ''),
                $deps->access,
                $deps->users,
            );

            $user = $deps->users->findByTelegramId($telegramId);
            if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
                return;
            }

            ProfileExtendedHandler::handlePhotoMessage($bot, $deps, $message, $telegramId);
        });
    }
}