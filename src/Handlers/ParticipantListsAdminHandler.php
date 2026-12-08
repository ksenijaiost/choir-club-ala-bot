<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramMessageChunker;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class ParticipantListsAdminHandler
{
    public const FLOW_PICK_PARTS = 'participant_lists_parts';

    /**
     * @param array<string, mixed> $actor
     */
    public static function openHome(Nutgram $bot, ProfileIntroDeps $deps, array $actor): void
    {
        if (!$deps->access->canViewParticipantLists($actor)) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('participant_lists.forbidden'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($deps->texts->get('participant_lists.mode_alphabet'), callback_data: 'lst:ab'))
            ->addRow(InlineKeyboardButton::make($deps->texts->get('participant_lists.mode_parts'), callback_data: 'lst:vp'))
            ->addRow(InlineKeyboardButton::make($deps->texts->get('participant_lists.mode_pick_parts'), callback_data: 'lst:pk'));

        $telegramId = (int) ($actor['telegram_id'] ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('participant_lists.home'),
            InlineMenuHelper::appendFooter($keyboard, $deps->texts),
            $bot->chatId() ?? $telegramId,
        );
    }

    /**
     * @param array<string, mixed> $actor
     */
    public static function handleCallback(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        array $actor,
        string $data,
    ): bool {
        if (!str_starts_with($data, 'lst:')) {
            return false;
        }

        if (!$deps->access->canViewParticipantLists($actor)) {
            SafeTelegram::answerCallbackQuery($bot, [
                'text' => $deps->texts->get('participant_lists.forbidden'),
                'show_alert' => true,
            ]);

            return true;
        }

        $telegramId = (int) ($actor['telegram_id'] ?? 0);

        if ($data === 'lst:hm') {
            SafeTelegram::answerCallbackQuery($bot);
            self::openHome($bot, $deps, $actor);

            return true;
        }

        if ($data === 'lst:ab') {
            SafeTelegram::answerCallbackQuery($bot);
            self::sendLines($bot, $deps, $telegramId, $deps->participantLists->buildAlphabeticalLines());

            return true;
        }

        if ($data === 'lst:vp') {
            SafeTelegram::answerCallbackQuery($bot);
            self::sendLines($bot, $deps, $telegramId, $deps->participantLists->buildByVoicePartsLines());

            return true;
        }

        if ($data === 'lst:pk') {
            SafeTelegram::answerCallbackQuery($bot);
            $deps->flows->set($telegramId, self::FLOW_PICK_PARTS, ['selected' => []]);
            self::showPartPicker($bot, $deps, $telegramId, []);

            return true;
        }

        if (preg_match('/^lst:pt:t:([a-z0-9_]+)$/', $data, $m) === 1) {
            $state = $deps->flows->get($telegramId);
            if ($state === null || ($state['flow'] ?? '') !== self::FLOW_PICK_PARTS) {
                SafeTelegram::answerCallbackQuery($bot);

                return true;
            }
            $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
            $selected = is_array($ctx['selected'] ?? null) ? $ctx['selected'] : [];
            $code = $m[1];
            if (in_array($code, $selected, true)) {
                $selected = array_values(array_filter($selected, static fn (string $v): bool => $v !== $code));
            } else {
                $selected[] = $code;
            }
            $ctx['selected'] = $selected;
            $deps->flows->set($telegramId, self::FLOW_PICK_PARTS, $ctx);
            SafeTelegram::answerCallbackQuery($bot);
            self::editPartPicker($bot, $deps, $selected);

            return true;
        }

        if ($data === 'lst:pt:go') {
            $state = $deps->flows->get($telegramId);
            if ($state === null || ($state['flow'] ?? '') !== self::FLOW_PICK_PARTS) {
                SafeTelegram::answerCallbackQuery($bot);

                return true;
            }
            $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
            $selected = is_array($ctx['selected'] ?? null) ? $ctx['selected'] : [];
            if ($selected === []) {
                SafeTelegram::answerCallbackQuery($bot, [
                    'text' => $deps->texts->get('participant_lists.pick_parts_empty'),
                    'show_alert' => true,
                ]);

                return true;
            }
            $deps->flows->clear($telegramId);
            SafeTelegram::answerCallbackQuery($bot);
            self::sendLines($bot, $deps, $telegramId, $deps->participantLists->buildSelectedPartsLines($selected));

            return true;
        }

        return true;
    }

    /**
     * @param list<string> $lines
     */
    private static function sendLines(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, array $lines): void
    {
        $chatId = $bot->chatId() ?? $telegramId;
        if ($lines === []) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('participant_lists.empty'), $chatId);

            return;
        }
        $chunks = TelegramMessageChunker::splitByBlocks($lines, 3900);
        foreach ($chunks as $chunk) {
            SafeTelegram::sendMessage($bot, $chunk, $chatId);
        }
    }

    /**
     * @param list<string> $selected
     */
    private static function showPartPicker(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, array $selected): void
    {
        $keyboard = $deps->partPicker->build('lst:pt:t:', 'lst:pt:go', 'lst:hm', $selected);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('participant_lists.pick_parts_prompt'),
            $keyboard,
            $bot->chatId() ?? $telegramId,
        );
    }

    /**
     * @param list<string> $selected
     */
    private static function editPartPicker(Nutgram $bot, ProfileIntroDeps $deps, array $selected): void
    {
        $message = CallbackUi::callbackMessage($bot);
        if ($message === null) {
            return;
        }

        SafeTelegram::editMessageReplyMarkup(
            $bot,
            (int) $message->chat->id,
            (int) $message->message_id,
            $deps->partPicker->build('lst:pt:t:', 'lst:pt:go', 'lst:hm', $selected),
        );
    }
}