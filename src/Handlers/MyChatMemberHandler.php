<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Services\BotBlockedService;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class MyChatMemberHandler
{
    public static function register(Nutgram $bot, BotBlockedService $botBlocked): void
    {
        $bot->onMyChatMember(static function (Nutgram $bot) use ($botBlocked): void {
            self::handle($bot, $botBlocked);
        });
    }

    public static function handle(Nutgram $bot, BotBlockedService $botBlocked): void
    {
        $update = $bot->update();
        $memberUpdate = $update?->my_chat_member;
        if ($memberUpdate === null) {
            return;
        }

        $chat = $memberUpdate->chat;
        if ($chat->type !== ChatType::PRIVATE) {
            return;
        }

        $telegramId = $memberUpdate->from->id ?? 0;
        if ($telegramId <= 0) {
            return;
        }

        $status = self::memberStatusValue($memberUpdate->new_chat_member->status);
        if ($status === ChatMemberStatus::KICKED->value) {
            $botBlocked->markByTelegramId($telegramId);

            return;
        }

        if ($status === ChatMemberStatus::MEMBER->value) {
            $botBlocked->clearByTelegramId($telegramId);
        }
    }

    private static function memberStatusValue(ChatMemberStatus|string $status): string
    {
        return $status instanceof ChatMemberStatus ? $status->value : (string) $status;
    }
}