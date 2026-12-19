<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Services\UserIdentitySync;
use App\Telegram\SafeTelegram;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class ProfilePhotoMessageHandler
{
    private const MEDIA_FLOW_HINT_JOB = 'profile_photo_hint';

    public static function register(Nutgram $bot, ProfileIntroDeps $deps, ?ProgramDeps $programDeps = null): void
    {
        $bot->onMessage(static function (Nutgram $bot) use ($deps, $programDeps): void {
            $message = $bot->message();
            if ($message === null) {
                return;
            }

            if ($message->photo === null && $message->animation === null && $message->document === null
                && $message->audio === null && $message->voice === null) {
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

            if ($programDeps !== null
                && ProgramAdminNotesFilesSupport::handleMediaMessage(
                    $bot,
                    $programDeps,
                    $deps->access,
                    $message,
                    $telegramId,
                    (int) $chat->id,
                )) {
                return;
            }

            if (ProfileExtendedHandler::handlePhotoMessage($bot, $deps, $message, $telegramId)) {
                return;
            }

            if (self::isMediaExpectingFlow($deps, $telegramId, $programDeps)) {
                return;
            }

            self::maybeSendProfilePhotoHint($bot, $deps, $message, (int) $chat->id, $telegramId);
        });
    }

    private static function isMediaExpectingFlow(ProfileIntroDeps $deps, int $telegramId, ?ProgramDeps $programDeps): bool
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return false;
        }

        $flow = (string) ($state['flow'] ?? '');

        if ($flow === ProgramAdminNotesFilesSupport::FLOW_ADD_FILE) {
            return true;
        }

        return in_array($flow, [
            ProfileExtendedHandler::FLOW_PHOTOS,
            MemeDeps::FLOW_UPLOAD,
            'material_upload',
        ], true);
    }

    private static function maybeSendProfilePhotoHint(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        \SergiX44\Nutgram\Telegram\Types\Message\Message $message,
        int $chatId,
        int $telegramId,
    ): void {
        if ($message->photo === null || $message->photo === []) {
            return;
        }

        $groupId = $message->media_group_id ?? null;
        if ($groupId !== null && $groupId !== '') {
            $jobKey = self::MEDIA_FLOW_HINT_JOB . ':' . $chatId . ':' . $groupId;
            if (!$deps->jobDeliveries->tryClaim($jobKey, self::MEDIA_FLOW_HINT_JOB, $telegramId)) {
                return;
            }
        }

        SafeTelegram::sendMessage(
            $bot,
            $deps->texts->get('profile.photo_without_flow_hint'),
            $chatId,
            null,
            null,
            true,
            $message->message_id,
        );
    }
}