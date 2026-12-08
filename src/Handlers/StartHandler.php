<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\BotBlockedService;
use App\Services\ExcludedMemberFlow;
use App\Services\UserIdentitySync;
use App\Telegram\InteractiveMenuService;
use App\Telegram\MenuKeyboard;
use App\Telegram\PartKeyboard;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;

final class StartHandler
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        AccessControl $access,
        InteractiveMenuService $interactiveMenus,
        ?BotBlockedService $botBlocked = null,
    ): void {
        $bot->onCommand('start', function (Nutgram $bot) use ($texts, $users, $access, $interactiveMenus, $botBlocked): void {
            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            if ($botBlocked !== null) {
                $botBlocked->clearByTelegramId($telegramId);
            }

            $displayName = trim($bot->user()?->first_name ?? '');
            UserIdentitySync::syncPrivilegedTelegramUser($telegramId, $displayName, $access, $users);

            if ($access->isOwnerTelegramId($telegramId)) {
                $user = $users->findByTelegramId($telegramId);
                if ($user !== null) {
                    if (ProfileHandler::promptOwnerPartIfNeeded($bot, $texts, $user, $interactiveMenus)) {
                        return;
                    }
                    self::respondByStatus($bot, $texts, $user, $interactiveMenus);
                }

                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null) {
                $users->create($telegramId, '', null, UserRole::MEMBER, UserStatus::PENDING);
                $bot->sendMessage($texts->get('registration.welcome'));

                return;
            }

            $username = $bot->user()?->username;
            if ($username !== null && trim($username) !== '') {
                $users->updateTelegramUsername((int) $user['id'], $username);
            }

            self::respondByStatus($bot, $texts, $user, $interactiveMenus);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function respondByStatus(
        Nutgram $bot,
        TextRepository $texts,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): void
    {
        $status = (string) ($user['status'] ?? '');

        if ($status === UserStatus::BLOCKED) {
            $bot->sendMessage($texts->get('registration.blocked'));

            return;
        }

        if ($status === UserStatus::REJECTED) {
            $bot->sendMessage($texts->get('registration.rejected'));

            return;
        }

        if ($status === UserStatus::EXCLUDED) {
            ExcludedMemberFlow::notifyAndOfferReapply($bot, $texts, $user);

            return;
        }

        if ($status === UserStatus::PENDING) {
            if (self::isRegistrationIncomplete($user)) {
                if (trim((string) ($user['display_name'] ?? '')) === '') {
                    $bot->sendMessage($texts->get('registration.welcome'));
                } else {
                    $bot->sendMessage(
                        text: $texts->get('registration.ask_part'),
                        reply_markup: PartKeyboard::registration($texts),
                    );
                }

                return;
            }

            $bot->sendMessage($texts->get('registration.pending_user'));

            return;
        }

        if ($status === UserStatus::ACTIVE) {
            if (ProfileHandler::promptMissingVoicePartIfNeeded($bot, $texts, $user, $interactiveMenus)) {
                return;
            }

            $name = (string) ($user['display_name'] ?? '');
            $bot->sendMessage(
                text: $texts->get('registration.already_registered', ['name' => $name]),
                reply_markup: MenuKeyboard::forCurrentChat($bot, $texts, $user),
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function isRegistrationIncomplete(array $user): bool
    {
        if (trim((string) ($user['display_name'] ?? '')) === '') {
            return true;
        }

        if (($user['role'] ?? '') === UserRole::CONDUCTOR) {
            return false;
        }

        return !\App\Services\VoicePartRules::hasAssignedVoicePart($user);
    }
}
