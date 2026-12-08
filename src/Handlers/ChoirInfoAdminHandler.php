<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Telegram\InlineMenuHelper;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class ChoirInfoAdminHandler
{
    public const FLOW_HISTORY_TEXT = 'choir_history_text';

    public const FLOW_HISTORY_PHOTO = 'choir_history_photo';

    public const FLOW_FACT_ADD = 'choir_fact_add';

    public const FLOW_FACT_EDIT = 'choir_fact_edit';

    private const MANAGE_FLOWS = [
        self::FLOW_HISTORY_TEXT,
        self::FLOW_HISTORY_PHOTO,
        self::FLOW_FACT_ADD,
        self::FLOW_FACT_EDIT,
    ];

    public static function isManageFlow(string $flow): bool
    {
        return in_array($flow, self::MANAGE_FLOWS, true);
    }

    public const HISTORY_TEXT_MAX = 4000;

    public const FACT_TEXT_MAX = 1000;

    public static function register(Nutgram $bot, ChoirSectionDeps $deps): void
    {
        $bot->onCommand('choirinfo', static function (Nutgram $bot) use ($deps): void {
            $chatId = $bot->chatId();
            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $deps->profile->users->findByTelegramId($telegramId);
            if ($user === null || !$deps->profile->access->canManageChoirInfo($user)) {
                return;
            }

            if ($deps->profile->access->isAdminChatId($chatId ?? '')) {
                self::openManageHome($bot, $deps, $user);

                return;
            }

            if ($bot->chat()?->type === ChatType::PRIVATE) {
                self::openManageHome($bot, $deps, $user);
            }
        });

        $bot->onMessage(static function (Nutgram $bot) use ($deps): void {
            $message = $bot->message();
            if ($message === null || $message->photo === null) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            self::tryHandleHistoryPhoto($bot, $deps, $telegramId, $message);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function openManageHome(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_history'),
                callback_data: 'chr:mg:hh',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_facts'),
                callback_data: 'chr:mg:fl:0',
            ));

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, ChoirSectionHandler::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.manage_title'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function handleManageCallback(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $user,
        string $data,
    ): bool {
        if ($data === 'chr:mg:h') {
            self::openManageHome($bot, $deps, $user);

            return true;
        }

        if (!$deps->profile->access->canManageChoirInfo($user)) {
            return true;
        }

        if ($data === 'chr:mg:hh') {
            self::openHistoryManage($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:ht') {
            self::startHistoryTextFlow($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:hp') {
            self::startHistoryPhotoFlow($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:hr') {
            self::removeHistoryPhoto($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:htsave') {
            self::savePendingHistoryText($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:hpcancel') {
            $deps->profile->flows->clear((int) ($user['telegram_id'] ?? 0));
            self::openHistoryManage($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:mg:fa') {
            self::startFactAddFlow($bot, $deps, $user);

            return true;
        }

        if (preg_match('/^chr:mg:fl:(\d+)$/', $data, $m) === 1) {
            self::openFactsList($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        if (preg_match('/^chr:mg:fv:(\d+)$/', $data, $m) === 1) {
            self::openFactView($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        if (preg_match('/^chr:mg:fe:(\d+)$/', $data, $m) === 1) {
            self::startFactEditFlow($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        if (preg_match('/^chr:mg:fd:(\d+)$/', $data, $m) === 1) {
            self::confirmFactDelete($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        if (preg_match('/^chr:mg:fdy:(\d+)$/', $data, $m) === 1) {
            self::deleteFact($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        return true;
    }

    /**
     * @param array{flow: string, context: array<string, mixed>} $state
     */
    public static function handleFlowMessage(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        int $telegramId,
        string $text,
        array $state,
    ): bool {
        $flow = (string) ($state['flow'] ?? '');
        if (!self::isManageFlow($flow)) {
            return false;
        }

        $user = $deps->profile->users->findByTelegramId($telegramId);
        if ($user === null || !$deps->profile->access->canManageChoirInfo($user)) {
            $deps->profile->flows->clear($telegramId);

            return false;
        }

        if ($text === $deps->profile->texts->get('buttons.cancel')) {
            $deps->profile->flows->clear($telegramId);
            self::openManageHome($bot, $deps, $user);

            return true;
        }

        if ($flow === self::FLOW_HISTORY_TEXT) {
            return self::handleHistoryTextDraft($bot, $deps, $user, $telegramId, $text, $state);
        }
        if ($flow === self::FLOW_FACT_ADD || $flow === self::FLOW_FACT_EDIT) {
            return self::handleFactTextDraft($bot, $deps, $user, $telegramId, $text, $state);
        }

        return false;
    }

    private static function tryHandleHistoryPhoto(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        int $telegramId,
        Message $message,
    ): void {
        $state = $deps->profile->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW_HISTORY_PHOTO) {
            return;
        }

        $user = $deps->profile->users->findByTelegramId($telegramId);
        if ($user === null || !$deps->profile->access->canManageChoirInfo($user)) {
            $deps->profile->flows->clear($telegramId);

            return;
        }

        $photos = $message->photo;
        if ($photos === null || $photos === []) {
            return;
        }

        $fileId = (string) ($photos[count($photos) - 1]->file_id ?? '');
        if ($fileId === '') {
            return;
        }

        $deps->profile->flows->set($telegramId, self::FLOW_HISTORY_PHOTO, ['pending_file_id' => $fileId]);
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.yes'),
                callback_data: 'chr:mg:htsave',
            ),
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.cancel'),
                callback_data: 'chr:mg:hpcancel',
            ),
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            $telegramId,
            $deps->profile->texts->get('choir.manage_history_photo_preview'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openHistoryManage(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_history_replace_text'),
                callback_data: 'chr:mg:ht',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_history_replace_photo'),
                callback_data: 'chr:mg:hp',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_history_remove_photo'),
                callback_data: 'chr:mg:hr',
            ));

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, 'chr:mg:h');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.manage_history_title'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startHistoryTextFlow(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $deps->profile->flows->set((int) ($user['telegram_id'] ?? 0), self::FLOW_HISTORY_TEXT, []);
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_text_prompt'));
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startHistoryPhotoFlow(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $deps->profile->flows->set((int) ($user['telegram_id'] ?? 0), self::FLOW_HISTORY_PHOTO, []);
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_photo_prompt'));
    }

    /**
     * @param array<string, mixed> $user
     * @param array{flow: string, context: array<string, mixed>} $state
     */
    private static function handleHistoryTextDraft(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $user,
        int $telegramId,
        string $text,
        array $state,
    ): bool {
        $trimmed = trim($text);
        if ($trimmed === '') {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_text_empty'));

            return true;
        }

        if (mb_strlen($trimmed) > self::HISTORY_TEXT_MAX) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_too_long', [
                'max' => (string) self::HISTORY_TEXT_MAX,
            ]));

            return true;
        }

        $deps->profile->flows->set($telegramId, self::FLOW_HISTORY_TEXT, [
            'pending_html' => TelegramHtml::sanitizeUserHtml(null, $trimmed),
        ]);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.yes'),
                callback_data: 'chr:mg:htsave',
            ),
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.cancel'),
                callback_data: 'chr:mg:hpcancel',
            ),
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            $telegramId,
            $deps->profile->texts->get('choir.manage_history_text_preview', [
                'text' => $deps->profile->flows->get($telegramId)['context']['pending_html'] ?? '',
            ]),
            $keyboard,
            parseMode: ParseMode::HTML,
        );

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function savePendingHistoryText(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $telegramId = (int) ($user['telegram_id'] ?? 0);
        $state = $deps->profile->flows->get($telegramId);
        $context = is_array($state['context'] ?? null) ? $state['context'] : [];

        if (isset($context['pending_html'])) {
            $deps->choirInfo->updateHistoryText((string) $context['pending_html'], (int) ($user['id'] ?? 0));
            self::logAction($deps, $telegramId, $deps->profile->texts->get('choir.log_history_text_saved'));
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_text_saved'));
        } elseif (isset($context['pending_file_id'])) {
            $deps->choirInfo->updateHistoryPhoto((string) $context['pending_file_id'], (int) ($user['id'] ?? 0));
            self::logAction($deps, $telegramId, $deps->profile->texts->get('choir.log_history_photo_saved'));
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_photo_saved'));
        }

        $deps->profile->flows->clear($telegramId);
        self::openHistoryManage($bot, $deps, $user);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function removeHistoryPhoto(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $deps->choirInfo->updateHistoryPhoto(null, (int) ($user['id'] ?? 0));
        self::logAction($deps, (int) ($user['telegram_id'] ?? 0), $deps->profile->texts->get('choir.log_history_photo_removed'));
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_history_photo_removed'));
        self::openHistoryManage($bot, $deps, $user);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openFactsList(Nutgram $bot, ChoirSectionDeps $deps, array $user, int $page): void
    {
        $facts = $deps->choirFacts->listPage($page);
        $total = $deps->choirFacts->countAll();
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.manage_fact_add'),
                callback_data: 'chr:mg:fa',
            ),
        );

        foreach ($facts as $fact) {
            $preview = mb_substr(TelegramHtml::plainText((string) ($fact['fact_text'] ?? '')), 0, 40);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    '#' . (int) $fact['id'] . ' ' . $preview,
                    callback_data: 'chr:mg:fv:' . (int) $fact['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $deps->profile->texts,
            $page,
            $total,
            'chr:mg:fl:',
            'chr:mg:h',
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.manage_facts_title', ['count' => (string) $total]),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openFactView(Nutgram $bot, ChoirSectionDeps $deps, array $user, int $factId): void
    {
        $fact = $deps->choirFacts->find($factId);
        if ($fact === null) {
            self::openFactsList($bot, $deps, $user, 0);

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    $deps->profile->texts->get('choir.manage_fact_edit'),
                    callback_data: 'chr:mg:fe:' . $factId,
                ),
                InlineKeyboardButton::make(
                    $deps->profile->texts->get('choir.manage_fact_delete'),
                    callback_data: 'chr:mg:fd:' . $factId,
                ),
            );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, 'chr:mg:fl:0');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            (string) ($fact['fact_text'] ?? ''),
            $keyboard,
            parseMode: ParseMode::HTML,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startFactAddFlow(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $deps->profile->flows->set((int) ($user['telegram_id'] ?? 0), self::FLOW_FACT_ADD, []);
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_add_prompt'));
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startFactEditFlow(Nutgram $bot, ChoirSectionDeps $deps, array $user, int $factId): void
    {
        $deps->profile->flows->set((int) ($user['telegram_id'] ?? 0), self::FLOW_FACT_EDIT, ['fact_id' => $factId]);
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_edit_prompt'));
    }

    /**
     * @param array<string, mixed> $user
     * @param array{flow: string, context: array<string, mixed>} $state
     */
    private static function handleFactTextDraft(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $user,
        int $telegramId,
        string $text,
        array $state,
    ): bool {
        $trimmed = trim($text);
        if ($trimmed === '') {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_text_empty'));

            return true;
        }

        if (mb_strlen(TelegramHtml::plainText($trimmed)) > self::FACT_TEXT_MAX) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_too_long', [
                'max' => (string) self::FACT_TEXT_MAX,
            ]));

            return true;
        }

        $stored = TelegramHtml::sanitizeUserHtml(null, $trimmed);
        $flow = (string) ($state['flow'] ?? '');
        if ($flow === self::FLOW_FACT_ADD) {
            $deps->choirFacts->create($stored, (int) ($user['id'] ?? 0));
            self::logAction($deps, $telegramId, $deps->profile->texts->get('choir.log_fact_added'));
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_added'));
        } else {
            $factId = (int) ($state['context']['fact_id'] ?? 0);
            if ($factId > 0) {
                $deps->choirFacts->updateText($factId, $stored);
                self::logAction($deps, $telegramId, $deps->profile->texts->get('choir.log_fact_edited', ['id' => (string) $factId]));
                SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_saved'));
            }
        }

        $deps->profile->flows->clear($telegramId);
        self::openFactsList($bot, $deps, $user, 0);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function confirmFactDelete(Nutgram $bot, ChoirSectionDeps $deps, array $user, int $factId): void
    {
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.yes'),
                callback_data: 'chr:mg:fdy:' . $factId,
            ),
            InlineKeyboardButton::make(
                $deps->profile->texts->get('buttons.cancel'),
                callback_data: 'chr:mg:fv:' . $factId,
            ),
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.manage_fact_delete_confirm'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function deleteFact(Nutgram $bot, ChoirSectionDeps $deps, array $user, int $factId): void
    {
        $deps->choirFacts->delete($factId);
        self::logAction($deps, (int) ($user['telegram_id'] ?? 0), $deps->profile->texts->get('choir.log_fact_deleted', ['id' => (string) $factId]));
        SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.manage_fact_deleted'));
        self::openFactsList($bot, $deps, $user, 0);
    }

    private static function logAction(ChoirSectionDeps $deps, int $telegramId, string $action): void
    {
        try {
            $deps->userActions->add($telegramId, 'admin', mb_substr($action, 0, 200));
        } catch (\Throwable) {
        }
    }
}