<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Telegram\InlineMenuHelper;
use App\Telegram\SafeTelegram;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class IntroDayHandler
{
    public static function register(Nutgram $bot, ProfileIntroDeps $deps): void
    {
        $bot->onCommand('intro', static function (Nutgram $bot) use ($deps): void {
            $chat = $bot->chat();
            if ($chat === null || $chat->type !== ChatType::PRIVATE) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $deps->users->findByTelegramId($telegramId);
            if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
                return;
            }

            self::deliver($bot, $deps, $user);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function deliver(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        array $user,
        ?string $backCallback = null,
        ?string $backLabel = null,
    ): void {
        $viewerId = (int) ($user['id'] ?? 0);
        $pick = $deps->introDay->pickNext($viewerId);
        if (($pick['status'] ?? '') === 'no_more') {
            SafeTelegram::sendMessage($bot, $deps->texts->get('intro.no_more'));

            return;
        }
        if (($pick['status'] ?? '') === 'all_complete') {
            self::sendAllCompleteNotice($bot, $deps, $user, $backCallback, $backLabel);

            return;
        }
        if (($pick['status'] ?? '') !== 'ok' || !isset($pick['subject'])) {
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(
                    $deps->texts->get('intro.empty_open_profile'),
                    callback_data: 'prf:rf',
                ),
            );
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->interactiveMenus,
                (int) ($user['telegram_id'] ?? 0),
                $deps->texts->get('intro.empty'),
                $keyboard,
            );

            return;
        }

        self::sendIntroCard($bot, $deps, $user, $pick['subject'], $backCallback, $backLabel);
        self::maybeAwardAfterAllViewed($deps, $user);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function maybeAwardAfterAllViewed(ProfileIntroDeps $deps, array $user): void
    {
        $viewerId = (int) ($user['id'] ?? 0);
        if ($viewerId <= 0) {
            return;
        }

        $fresh = $deps->users->findById($viewerId) ?? $user;
        $viewedAt = trim((string) ($fresh['intro_all_viewed_at'] ?? ''));
        if (!$deps->introDay->allCompleteNoticeShown($viewerId) && $viewedAt === '') {
            return;
        }

        $deps->users->markIntroAllViewed($viewerId);
        $fresh = $deps->users->findById($viewerId) ?? $fresh;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);
    }

    public static function handleCallback(Nutgram $bot, ProfileIntroDeps $deps, string $data, int $actorTelegramId): bool
    {
        if ($data !== 'int:more') {
            return false;
        }

        SafeTelegram::answerCallbackQuery($bot);
        $user = $deps->users->findByTelegramId($actorTelegramId);
        if ($user === null) {
            return true;
        }

        self::deliver($bot, $deps, $user);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendAllCompleteNotice(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        array $user,
        ?string $backCallback = null,
        ?string $backLabel = null,
    ): void {
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('intro.button_more'), callback_data: 'int:more'),
        );
        if ($backCallback !== null && $backCallback !== '') {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $backLabel ?? $deps->texts->get('choir.back_to_hub'),
                    callback_data: $backCallback,
                ),
            );
        }

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->texts->get('intro.all_complete_banner'),
            $keyboard,
        );

        $deps->users->markIntroAllViewed((int) ($user['id'] ?? 0));
        $fresh = $deps->users->findById((int) ($user['id'] ?? 0)) ?? $user;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);
    }

    /**
     * @param array<string, mixed> $viewer
     * @param array<string, mixed> $subject
     */
    private static function sendIntroCard(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        array $viewer,
        array $subject,
        ?string $backCallback = null,
        ?string $backLabel = null,
    ): void {
        $chatId = (int) ($viewer['telegram_id'] ?? $bot->chatId() ?? 0);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('intro.button_more'), callback_data: 'int:more'),
        );
        if ($backCallback !== null && $backCallback !== '') {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $backLabel ?? $deps->texts->get('choir.back_to_hub'),
                    callback_data: $backCallback,
                ),
            );
        }

        $deps->cards->sendCard(
            $bot,
            $chatId,
            $subject,
            $viewer,
            $deps->access->canViewParticipantLists($viewer),
            $keyboard,
            null,
            $deps->texts->get('intro.card_keyboard_anchor'),
        );
    }
}