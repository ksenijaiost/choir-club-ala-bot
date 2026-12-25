<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\UserIdentitySync;
use SergiX44\Nutgram\Nutgram;

final class ScheduleCommandHandler
{
    public static function register(
        Nutgram $bot,
        ScheduleDeps $schedule,
        AccessControl $access,
        UserRepository $users,
    ): void {
        $bot->onCommand('schedule', function (Nutgram $bot) use ($schedule, $access, $users): void {
            $chatId = $bot->chatId();
            if ($chatId === null || !$access->isAdminChatId($chatId)) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            UserIdentitySync::syncPrivilegedTelegramUser(
                $telegramId,
                trim($bot->user()?->first_name ?? ''),
                $access,
                $users,
            );

            $user = $users->findByTelegramId($telegramId);
            if ($user === null || !$access->hasAdminStaffMenu($user)) {
                return;
            }

            ScheduleAdminHandler::openAdminHome($bot, $schedule, $access, $user);
        });
    }
}
