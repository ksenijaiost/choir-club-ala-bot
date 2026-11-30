<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\MemeSituation;
use App\Services\AccessControl;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\MemeMediaExtractor;
use App\Telegram\SafeTelegram;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class MemeAdminHandler
{
    private const PREFIX = 'mem:';

    private const HOME = 'mem:home';

    /**
     * @param array<string, mixed> $actor
     */
    public static function openHome(Nutgram $bot, MemeDeps $deps, array $actor): void
    {
        $header = $deps->texts->get('memes.home_header');
        $counts = $deps->memes->countBySituation();
        $keyboard = InlineKeyboardMarkup::make();

        foreach (MemeSituation::situational() as $code) {
            $count = $counts[$code] ?? 0;
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->texts->get('memes.situation_label', ['situation' => $deps->texts->get('memes.situations.' . $code), 'count' => (string) $count]),
                    callback_data: self::PREFIX . 'sit:' . $code,
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts, self::HOME);
        $ownerTelegramId = (int) ($actor['telegram_id'] ?? $bot->userId() ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $ownerTelegramId,
            $header,
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    /**
     * @param array<string, mixed> $actor
     */
    public static function handleCallback(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
        array $actor,
        string $data,
    ): bool {
        if (!str_starts_with($data, self::PREFIX)) {
            return false;
        }

        if ($data === self::HOME) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::editHome($bot, $deps, $actor);

            return true;
        }

        if (preg_match('/^mem:sit:([\w_]+)$/', $data, $m) === 1) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            if (!MemeSituation::isValidSituational($m[1])) {
                SafeTelegram::answerCallbackQuery($bot);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::editSituation($bot, $deps, $actor, $m[1]);

            return true;
        }

        if (preg_match('/^mem:add:([\w_]+)$/', $data, $m) === 1) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            if (!MemeSituation::isValidSituational($m[1])) {
                SafeTelegram::answerCallbackQuery($bot);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::beginUpload($bot, $deps, $actor, $m[1]);

            return true;
        }

        if (preg_match('/^mem:view:(\d+)$/', $data, $m) === 1) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::sendPreview($bot, $deps, (int) $m[1]);

            return true;
        }

        if (preg_match('/^mem:del:(\d+)$/', $data, $m) === 1) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::confirmDelete($bot, $deps, $actor, (int) $m[1]);

            return true;
        }

        if (preg_match('/^mem:del:yes:(\d+)$/', $data, $m) === 1) {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::deleteMeme($bot, $deps, $actor, (int) $m[1]);

            return true;
        }

        if ($data === 'mem:upload:done') {
            if (!$access->canManageBroadcasts($actor)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('memes.forbidden'), 'show_alert' => true]);

                return true;
            }
            SafeTelegram::answerCallbackQuery($bot);
            self::finishUpload($bot, $deps, $actor);

            return true;
        }

        return false;
    }

    public static function handleFlowMessage(Nutgram $bot, MemeDeps $deps, int $telegramId, string $text): bool
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== MemeDeps::FLOW_UPLOAD) {
            return false;
        }

        $doneLabel = $deps->texts->get('memes.button_done');
        if (mb_strtolower(trim($text)) !== mb_strtolower($doneLabel)) {
            return false;
        }

        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null) {
            return false;
        }

        self::finishUpload($bot, $deps, $user);

        return true;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public static function handleMediaMessage(
        Nutgram $bot,
        MemeDeps $deps,
        array $actor,
        Message $message,
        int $chatId,
    ): bool {
        $telegramId = (int) $actor['telegram_id'];
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== MemeDeps::FLOW_UPLOAD) {
            return false;
        }

        $situation = (string) ($state['context']['situation'] ?? '');
        if (!MemeSituation::isValidSituational($situation)) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $media = MemeMediaExtractor::fromMessage($message);
        if ($media === null) {
            $bot->sendMessage(
                chat_id: $chatId,
                text: $deps->texts->get('memes.upload_wrong_type'),
            );

            return true;
        }

        $deps->memes->create(
            $situation,
            $media['file_id'],
            $media['file_unique_id'],
            $media['media_type'],
            isset($actor['id']) ? (int) $actor['id'] : null,
        );

        $count = count($deps->memes->listBySituation($situation));
        $bot->sendMessage(
            chat_id: $chatId,
            text: $deps->texts->get('memes.upload_saved', ['count' => (string) $count]),
        );

        return true;
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function editHome(Nutgram $bot, MemeDeps $deps, array $actor): void
    {
        $header = $deps->texts->get('memes.home_header');
        $counts = $deps->memes->countBySituation();
        $keyboard = InlineKeyboardMarkup::make();

        foreach (MemeSituation::situational() as $code) {
            $count = $counts[$code] ?? 0;
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->texts->get('memes.situation_label', ['situation' => $deps->texts->get('memes.situations.' . $code), 'count' => (string) $count]),
                    callback_data: self::PREFIX . 'sit:' . $code,
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts, self::HOME);
        $ownerTelegramId = (int) ($actor['telegram_id'] ?? 0);
        CallbackUi::editCurrentMessage($bot, $header, $keyboard, $deps->interactiveMenus, $ownerTelegramId);
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function editSituation(Nutgram $bot, MemeDeps $deps, array $actor, string $situation): void
    {
        $title = $deps->texts->get('memes.situations.' . $situation);
        $items = $deps->memes->listBySituation($situation);
        $text = $deps->texts->get('memes.situation_header', ['situation' => $title, 'count' => (string) count($items)]);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('memes.button_add'), callback_data: self::PREFIX . 'add:' . $situation),
        );

        foreach ($items as $row) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->texts->get('memes.item_button', ['id' => (string) $row['id']]),
                    callback_data: self::PREFIX . 'view:' . $row['id'],
                ),
                InlineKeyboardButton::make(
                    $deps->texts->get('memes.button_delete'),
                    callback_data: self::PREFIX . 'del:' . $row['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts, self::HOME);
        $ownerTelegramId = (int) ($actor['telegram_id'] ?? 0);
        CallbackUi::editCurrentMessage($bot, $text, $keyboard, $deps->interactiveMenus, $ownerTelegramId);
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function beginUpload(Nutgram $bot, MemeDeps $deps, array $actor, string $situation): void
    {
        $telegramId = (int) $actor['telegram_id'];
        $chatId = (int) ($bot->chatId() ?? $telegramId);
        $deps->flows->set($telegramId, MemeDeps::FLOW_UPLOAD, [
            'situation' => $situation,
            'chat_id' => $chatId,
        ]);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('memes.button_done'), callback_data: 'mem:upload:done'),
        );

        $ownerTelegramId = $telegramId;
        CallbackUi::editCurrentMessage(
            $bot,
            $deps->texts->get('memes.upload_prompt', [
                'situation' => $deps->texts->get('memes.situations.' . $situation),
                'button_done' => $deps->texts->get('memes.button_done'),
            ]),
            InlineMenuHelper::appendFooter($keyboard, $deps->texts, self::PREFIX . 'sit:' . $situation),
            $deps->interactiveMenus,
            $ownerTelegramId,
        );
    }

    private static function sendPreview(Nutgram $bot, MemeDeps $deps, int $memeId): void
    {
        $row = $deps->memes->findById($memeId);
        if ($row === null) {
            return;
        }

        $chatId = (int) ($bot->chatId() ?? $bot->userId() ?? 0);
        $caption = $deps->texts->get('memes.preview_caption', ['id' => (string) $memeId]);
        $fileId = (string) $row['file_id'];

        if (($row['media_type'] ?? '') === 'animation') {
            $bot->sendAnimation(animation: $fileId, chat_id: $chatId, caption: $caption);
        } else {
            $bot->sendPhoto(photo: $fileId, chat_id: $chatId, caption: $caption);
        }
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function confirmDelete(Nutgram $bot, MemeDeps $deps, array $actor, int $memeId): void
    {
        $row = $deps->memes->findById($memeId);
        if ($row === null) {
            return;
        }

        $situation = (string) $row['situation'];
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('memes.confirm_delete'), callback_data: self::PREFIX . 'del:yes:' . $memeId),
                InlineKeyboardButton::make($deps->texts->get('common.cancel'), callback_data: self::PREFIX . 'sit:' . $situation),
            );

        $ownerTelegramId = (int) ($actor['telegram_id'] ?? 0);
        CallbackUi::editCurrentMessage(
            $bot,
            $deps->texts->get('memes.delete_prompt', ['id' => (string) $memeId]),
            InlineMenuHelper::appendFooter($keyboard, $deps->texts, self::HOME),
            $deps->interactiveMenus,
            $ownerTelegramId,
        );
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function deleteMeme(Nutgram $bot, MemeDeps $deps, array $actor, int $memeId): void
    {
        $row = $deps->memes->findById($memeId);
        if ($row === null) {
            self::editHome($bot, $deps, $actor);

            return;
        }

        $deps->memes->deleteById($memeId);
        self::editSituation($bot, $deps, $actor, (string) $row['situation']);
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function finishUpload(Nutgram $bot, MemeDeps $deps, array $actor): void
    {
        $telegramId = (int) $actor['telegram_id'];
        $state = $deps->flows->get($telegramId);
        $situation = is_array($state['context'] ?? null)
            ? (string) ($state['context']['situation'] ?? '')
            : '';

        $deps->flows->clear($telegramId);

        if ($situation !== '' && MemeSituation::isValidSituational($situation)) {
            self::editSituation($bot, $deps, $actor, $situation);

            return;
        }

        self::editHome($bot, $deps, $actor);
    }
}