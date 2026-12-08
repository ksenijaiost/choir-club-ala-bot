<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Telegram\InlineMenuHelper;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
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

        self::sendIntroCard(
            $bot,
            $deps,
            $user,
            $pick['subject'],
            (bool) ($pick['show_all_complete_banner'] ?? false),
            $backCallback,
            $backLabel,
        );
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
     * @param array<string, mixed> $viewer
     * @param array<string, mixed> $subject
     */
    private static function sendIntroCard(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        array $viewer,
        array $subject,
        bool $showAllCompleteBanner,
        ?string $backCallback = null,
        ?string $backLabel = null,
    ): void {
        $chatId = (int) ($viewer['telegram_id'] ?? $bot->chatId() ?? 0);
        $prefix = null;
        if ($showAllCompleteBanner) {
            $prefix = TelegramHtml::escape($deps->texts->get('intro.all_complete_banner'));
        }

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
            $prefix,
            $deps->texts->get('intro.card_keyboard_anchor'),
        );
    }
}