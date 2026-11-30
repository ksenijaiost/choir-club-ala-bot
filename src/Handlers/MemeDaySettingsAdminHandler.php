<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\MemeSituation;
use App\Domain\UserStatus;
use App\Services\AccessControl;
use App\Services\MemeDaySettingsService;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class MemeDaySettingsAdminHandler
{
    private const FLOW_EDIT = 'meme_day_settings_edit';

    public const CB_PREFIX = 'mdm:';

    private const CB_HOME = 'mdm:home';

    private const CB_ENABLE = 'mdm:enable';

    private const CB_DISABLE = 'mdm:disable';

    private const CB_EDIT = 'mdm:edit';

    private const CB_RESET = 'mdm:reset';

    private const CB_CANCEL = 'mdm:cancel';

    public static function register(Nutgram $bot, MemeDeps $deps, AccessControl $access): void
    {
        $bot->onCommand('memeday_settings', function (Nutgram $bot) use ($deps, $access): void {
            $chat = $bot->chat();
            if ($chat === null) {
                return;
            }

            $inPrivate = $chat->type === ChatType::PRIVATE;
            $inMemesChat = $access->isMemesChatId((int) $chat->id);
            if (!$inPrivate && !$inMemesChat) {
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

            if (!$access->isOwner($user)) {
                $bot->sendMessage($deps->texts->get('daily_meme.settings_forbidden'));

                return;
            }

            self::sendHome($bot, $deps, (int) $chat->id);
        });
    }

    public static function handleCallback(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
        array $actor,
        string $data,
        int $actorTelegramId,
    ): bool {
        if (!str_starts_with($data, self::CB_PREFIX)) {
            return false;
        }

        if (!$access->isOwner($actor)) {
            $bot->answerCallbackQuery(
                text: $deps->texts->get('daily_meme.settings_forbidden'),
                show_alert: true,
            );

            return true;
        }

        $bot->answerCallbackQuery();
        $chatId = $bot->chatId() ?? $actorTelegramId;
        $settings = $deps->memeDaySettings;

        if ($data === self::CB_HOME) {
            CallbackUi::clearKeyboard($bot);
            self::sendHome($bot, $deps, $chatId);

            return true;
        }

        if ($data === self::CB_ENABLE) {
            $settings->setEnabled(true);
            self::sendHome($bot, $deps, $chatId);

            return true;
        }

        if ($data === self::CB_DISABLE) {
            $settings->setEnabled(false);
            self::sendHome($bot, $deps, $chatId);

            return true;
        }

        if ($data === self::CB_RESET) {
            $settings->resetDisabledText();
            $deps->flows->clear($actorTelegramId);
            self::sendHome($bot, $deps, $chatId);

            return true;
        }

        if ($data === self::CB_CANCEL) {
            $deps->flows->clear($actorTelegramId);
            CallbackUi::finalizeWithAnswer($bot, $deps->texts->get('daily_meme.settings_edit_cancelled'));
            self::sendHome($bot, $deps, $chatId);

            return true;
        }

        if ($data === self::CB_EDIT) {
            $deps->flows->set($actorTelegramId, self::FLOW_EDIT, ['step' => 'typing']);
            $keyboard = InlineMenuHelper::appendFooter(
                InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make(
                        $deps->texts->get('daily_meme.settings_edit_cancel'),
                        callback_data: self::CB_CANCEL,
                    ),
                ),
                $deps->texts,
                self::CB_HOME,
            );
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->interactiveMenus,
                $actorTelegramId,
                $deps->texts->get('daily_meme.settings_edit_prompt'),
                $keyboard,
                $chatId,
            );

            return true;
        }

        return true;
    }

    public static function handleFlowMessage(Nutgram $bot, MemeDeps $deps, int $telegramId, string $text): bool
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW_EDIT) {
            return false;
        }

        $cancelLabel = $deps->texts->get('daily_meme.settings_edit_cancel');
        if (mb_strtolower(trim($text)) === mb_strtolower($cancelLabel)) {
            $deps->flows->clear($telegramId);
            $bot->sendMessage($deps->texts->get('daily_meme.settings_edit_cancelled'));
            self::sendHome($bot, $deps, $bot->chatId() ?? $telegramId);

            return true;
        }

        $draft = trim($text);
        if ($draft === '') {
            $bot->sendMessage($deps->texts->get('daily_meme.settings_edit_empty'));

            return true;
        }

        if (mb_strlen($draft) > MemeDaySettingsService::MAX_DISABLED_TEXT_LENGTH) {
            $bot->sendMessage($deps->texts->get('daily_meme.settings_edit_too_long'));

            return true;
        }

        $deps->memeDaySettings->setDisabledText($draft);
        $deps->flows->clear($telegramId);
        $bot->sendMessage($deps->texts->get('daily_meme.settings_edit_saved'));
        self::sendHome($bot, $deps, $bot->chatId() ?? $telegramId);

        return true;
    }

    public static function sendHome(Nutgram $bot, MemeDeps $deps, int $chatId): void
    {
        $settings = $deps->memeDaySettings;
        $enabled = $settings->isEnabled();
        $counts = $deps->memes->countBySituation();
        $pool = $counts[MemeSituation::DAILY] ?? 0;

        $body = $deps->texts->get('daily_meme.settings_home', [
            'status' => $enabled
                ? $deps->texts->get('daily_meme.settings_status_on')
                : $deps->texts->get('daily_meme.settings_status_off'),
            'disabled_text' => $settings->getDisabledText(),
            'pool_count' => (string) $pool,
        ]);

        $toggle = $enabled
            ? InlineKeyboardButton::make($deps->texts->get('daily_meme.settings_disable'), callback_data: self::CB_DISABLE)
            : InlineKeyboardButton::make($deps->texts->get('daily_meme.settings_enable'), callback_data: self::CB_ENABLE);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow($toggle)
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('daily_meme.settings_edit_text'), callback_data: self::CB_EDIT),
            )
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('daily_meme.settings_reset_text'), callback_data: self::CB_RESET),
            );

        $bot->sendMessage(chat_id: $chatId, text: $body, reply_markup: $keyboard);
    }
}