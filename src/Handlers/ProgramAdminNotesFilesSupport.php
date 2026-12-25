<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\ProgramFileRepository;
use App\Repositories\ProgramRepository;
use App\Services\AccessControl;
use App\Telegram\CallbackUi;
use App\Telegram\FlowStepCleanup;
use App\Telegram\GroupFlowSession;
use App\Telegram\InlineMenuHelper;
use App\Telegram\MenuReplyHelper;
use App\Telegram\ProgramAttachmentExtractor;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class ProgramAdminNotesFilesSupport
{
    public const FLOW_SET_NOTES = 'program_set_notes';

    public const FLOW_ADD_FILE = 'program_add_file';

    private const ADMIN_FLOWS = [
        ProgramAdminHandler::FLOW_CREATE_TITLE,
        ProgramAdminHandler::FLOW_CREATE_DATE,
        ProgramAdminHandler::FLOW_RENAME,
        ProgramAdminHandler::FLOW_SET_DATE,
        self::FLOW_SET_NOTES,
        self::FLOW_ADD_FILE,
    ];

    public static function isAdminFlow(string $flow): bool
    {
        return in_array($flow, self::ADMIN_FLOWS, true);
    }

    /**
     * @param array<string, mixed> $actor
     */
    public static function handleCallback(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        array $actor,
        string $data,
        int $actorTg,
    ): bool {
        if (preg_match('/^prg:nts:(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            self::openNotesEditor($bot, $deps, $access, $actor, $actorTg, (int) $m[1]);

            return true;
        }

        if (preg_match('/^prg:ntx:(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            $programId = (int) $m[1];
            $deps->flows->clear($actorTg);
            $deps->programs->updateNotes($programId, null);
            ProgramAdminHandler::editDetailPublic($bot, $deps, $programId, $actorTg);

            return true;
        }

        if (preg_match('/^prg:afm:(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            $deps->flows->clear($actorTg);
            self::editFilesList($bot, $deps, (int) $m[1], $actorTg);

            return true;
        }

        if (preg_match('/^prg:afa:(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            self::beginAddFileFlow($bot, $deps, $access, $actor, $actorTg, (int) $m[1]);

            return true;
        }

        if (preg_match('/^prg:afd:(\d+):(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            $deps->programFiles->deleteFile((int) $m[2], (int) $m[1]);
            self::editFilesList($bot, $deps, (int) $m[1], $actorTg);

            return true;
        }

        if (preg_match('/^prg:afdn:(\d+)$/', $data, $m) === 1) {
            SafeTelegram::answerCallbackQuery($bot);
            $deps->flows->clear($actorTg);
            self::editFilesList($bot, $deps, (int) $m[1], $actorTg);

            return true;
        }

        return false;
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        int $telegramId,
        string $text,
        ?int $chatId = null,
    ): bool {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return false;
        }

        $flow = (string) ($state['flow'] ?? '');
        if ($flow === self::FLOW_SET_NOTES) {
            return self::handleNotesText($bot, $deps, $access, $telegramId, $text, $state, $chatId);
        }
        if ($flow === self::FLOW_ADD_FILE) {
            if (trim($text) === '') {
                return true;
            }
            $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
            $targetChatId = GroupFlowSession::targetChatId($ctx, $bot, $telegramId);
            SafeTelegram::sendMessage(
                $bot,
                $deps->texts->get('programs.file_add_need_media'),
                $targetChatId,
            );

            return true;
        }

        return false;
    }

    public static function handleMediaMessage(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        Message $message,
        int $telegramId,
        ?int $chatId = null,
    ): bool {
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW_ADD_FILE) {
            return false;
        }

        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (!GroupFlowSession::matchesChat($ctx, $chatId)) {
            return false;
        }

        $actor = $deps->users->findByTelegramId($telegramId);
        if ($actor === null || !$access->canManageBroadcasts($actor)) {
            $deps->flows->clear($telegramId);

            return false;
        }

        $programId = (int) ($ctx['program_id'] ?? 0);
        if ($programId <= 0) {
            $deps->flows->clear($telegramId);

            return false;
        }

        $attachment = ProgramAttachmentExtractor::fromMessage($message);
        $targetChatId = GroupFlowSession::targetChatId($ctx, $bot, $telegramId);
        if ($attachment === null) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('programs.file_add_unsupported'), $targetChatId);

            return true;
        }

        $added = $deps->programFiles->addFile(
            $programId,
            $attachment['media_type'],
            $attachment['file_id'],
            $attachment['file_name'],
            $attachment['caption'],
            (int) ($actor['id'] ?? 0),
        );

        if ($added === false) {
            $deps->flows->clear($telegramId);
            SafeTelegram::sendMessage($bot, $deps->texts->get('programs.file_limit_reached'), $targetChatId);
            self::editFilesList($bot, $deps, $programId, $telegramId);

            return true;
        }

        FlowStepCleanup::recordUserReply($bot, $ctx, $chatId);
        $deps->flows->set($telegramId, self::FLOW_ADD_FILE, $ctx);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->texts->get('programs.button_files_done'),
                callback_data: 'prg:afdn:' . $programId,
            ),
        );

        if ($deps->programFiles->countForProgram($programId) >= ProgramFileRepository::MAX_FILES) {
            $deps->flows->clear($telegramId);
            $sent = SafeTelegram::sendMessage(
                $bot,
                $deps->texts->get('programs.file_added_limit'),
                $targetChatId,
                $keyboard,
            );
            self::activateDoneMenu($bot, $deps, $telegramId, $targetChatId, $ctx, $sent);
            self::editFilesList($bot, $deps, $programId, $telegramId);

            return true;
        }

        $sent = SafeTelegram::sendMessage(
            $bot,
            $deps->texts->get('programs.file_added_more'),
            $targetChatId,
            $keyboard,
        );
        self::activateDoneMenu($bot, $deps, $telegramId, $targetChatId, $ctx, $sent);
        $deps->flows->set($telegramId, self::FLOW_ADD_FILE, $ctx);

        return true;
    }

    /**
     * @param array<string, mixed> $program
     * @return list<string>
     */
    public static function detailExtraLines(ProgramDeps $deps, array $program): array
    {
        $lines = [];
        $notes = trim((string) ($program['notes'] ?? ''));
        if ($notes === '') {
            $lines[] = $deps->texts->get('programs.detail_notes_none');
        } else {
            $preview = mb_strlen($notes) > 120 ? mb_substr($notes, 0, 117) . '…' : $notes;
            $lines[] = $deps->texts->get('programs.detail_notes_preview', [
                'preview' => TelegramHtml::escape($preview),
            ]);
        }

        $count = $deps->programFiles->countForProgram((int) ($program['id'] ?? 0));
        $lines[] = $count > 0
            ? $deps->texts->get('programs.detail_files_count', ['count' => (string) $count])
            : $deps->texts->get('programs.detail_files_none');

        return $lines;
    }

    public static function detailActionButtons(ProgramDeps $deps, int $programId): array
    {
        return [
            InlineKeyboardButton::make($deps->texts->get('programs.button_notes'), callback_data: 'prg:nts:' . $programId),
            InlineKeyboardButton::make($deps->texts->get('programs.button_files'), callback_data: 'prg:afm:' . $programId),
        ];
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function openNotesEditor(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        array $actor,
        int $actorTg,
        int $programId,
    ): void {
        if (!$access->canManageBroadcasts($actor)) {
            return;
        }

        $program = $deps->programs->find($programId);
        if ($program === null) {
            return;
        }

        $ctx = ['program_id' => $programId];
        ProgramAdminHandler::bindFlowContextFromCallback($bot, $deps, $access, $ctx, $actorTg);
        $deps->flows->set($actorTg, self::FLOW_SET_NOTES, $ctx);

        $lines = [$deps->texts->get('programs.notes_editor_header')];
        $notes = trim((string) ($program['notes'] ?? ''));
        if ($notes !== '') {
            $lines[] = TelegramHtml::escape($notes);
        } else {
            $lines[] = $deps->texts->get('programs.notes_editor_empty');
        }
        $lines[] = '';
        $lines[] = $deps->texts->get('programs.prompt_set_notes');

        $keyboard = InlineKeyboardMarkup::make();
        if ($notes !== '') {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($deps->texts->get('programs.button_clear_notes'), callback_data: 'prg:ntx:' . $programId),
            );
        }
        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make($deps->texts->get('programs.button_back_program'), callback_data: 'prg:st:' . $programId),
        );
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts);

        CallbackUi::editCurrentMessage(
            $bot,
            implode("\n", $lines),
            $keyboard,
            $deps->interactiveMenus,
            $actorTg,
            ParseMode::HTML,
        );
    }

    private static function editFilesList(Nutgram $bot, ProgramDeps $deps, int $programId, int $actorTg): void
    {
        $program = $deps->programs->find($programId);
        if ($program === null) {
            return;
        }

        $files = $deps->programFiles->listForProgram($programId);
        $lines = [
            $deps->texts->get('programs.files_list_header', [
                'title' => TelegramHtml::escape((string) ($program['title'] ?? '')),
            ]),
        ];

        if ($files === []) {
            $lines[] = $deps->texts->get('programs.files_list_empty');
        } else {
            $n = 1;
            foreach ($files as $file) {
                $lines[] = self::formatFileLine($deps, $n, $file);
                $n++;
            }
        }

        $keyboard = InlineKeyboardMarkup::make();
        $n = 1;
        foreach ($files as $file) {
            $fileId = (int) ($file['id'] ?? 0);
            $label = self::deleteButtonLabel($deps, $n, $file);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($label, callback_data: 'prg:afd:' . $programId . ':' . $fileId),
            );
            $n++;
        }

        if (count($files) < ProgramFileRepository::MAX_FILES) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($deps->texts->get('programs.button_add_file'), callback_data: 'prg:afa:' . $programId),
            );
        }

        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make($deps->texts->get('programs.button_back_program'), callback_data: 'prg:st:' . $programId),
        );
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts);

        CallbackUi::editCurrentMessage(
            $bot,
            implode("\n", $lines),
            $keyboard,
            $deps->interactiveMenus,
            $actorTg,
            ParseMode::HTML,
        );
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function beginAddFileFlow(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        array $actor,
        int $actorTg,
        int $programId,
    ): void {
        if (!$access->canManageBroadcasts($actor)) {
            return;
        }

        if ($deps->programFiles->countForProgram($programId) >= ProgramFileRepository::MAX_FILES) {
            self::editFilesList($bot, $deps, $programId, $actorTg);

            return;
        }

        $ctx = ['program_id' => $programId];
        ProgramAdminHandler::bindFlowContextFromCallback($bot, $deps, $access, $ctx, $actorTg);
        $deps->flows->set($actorTg, self::FLOW_ADD_FILE, $ctx);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('programs.button_files_done'), callback_data: 'prg:afdn:' . $programId),
        );

        $text = $deps->texts->get('programs.prompt_add_file');
        $chatId = GroupFlowSession::targetChatId($ctx, $bot, $actorTg);
        if (GroupFlowSession::isGroupContext($ctx)) {
            $message = InlineMenuHelper::sendInteractiveMenu($bot, $deps->interactiveMenus, $actorTg, $text, $keyboard, $chatId);
        } else {
            $message = InlineMenuHelper::sendInteractiveMenu($bot, $deps->interactiveMenus, $actorTg, $text, $keyboard);
        }
        self::activateDoneMenu($bot, $deps, $actorTg, $chatId, $ctx, $message);
        $deps->flows->set($actorTg, self::FLOW_ADD_FILE, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function activateDoneMenu(
        Nutgram $bot,
        ProgramDeps $deps,
        int $actorTg,
        int $chatId,
        array &$ctx,
        ?Message $message,
    ): void {
        $previousId = (int) ($ctx['files_done_message_id'] ?? 0);
        $previousChat = (int) ($ctx['files_done_chat_id'] ?? $chatId);
        if ($previousId > 0 && ($message === null || $previousId !== (int) $message->message_id)) {
            SafeTelegram::editMessageReplyMarkup(
                $bot,
                $previousChat,
                $previousId,
                InlineKeyboardMarkup::make(),
            );
        }

        if ($message === null) {
            return;
        }

        $deps->interactiveMenus->recordOpen($actorTg, $chatId, (int) $message->message_id);
        $ctx['files_done_message_id'] = (int) $message->message_id;
        $ctx['files_done_chat_id'] = $chatId;
    }

    /**
     * @param array{flow: string, context: array<string, mixed>} $state
     */
    private static function handleNotesText(
        Nutgram $bot,
        ProgramDeps $deps,
        AccessControl $access,
        int $telegramId,
        string $text,
        array $state,
        ?int $chatId,
    ): bool {
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (!GroupFlowSession::matchesChat($ctx, $chatId)) {
            return false;
        }

        $programId = (int) ($ctx['program_id'] ?? 0);
        if ($programId <= 0) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $actor = $deps->users->findByTelegramId($telegramId);
        if ($actor === null || !$access->canManageBroadcasts($actor)) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }

        if (mb_strlen($trimmed) > ProgramRepository::NOTES_MAX) {
            SafeTelegram::sendMessage(
                $bot,
                $deps->texts->get('programs.notes_too_long', ['max' => (string) ProgramRepository::NOTES_MAX]),
                GroupFlowSession::targetChatId($ctx, $bot, $telegramId),
            );

            return true;
        }

        $deps->programs->updateNotes($programId, $trimmed);
        FlowStepCleanup::purgeAll($bot, $ctx);
        $deps->flows->clear($telegramId);

        if (GroupFlowSession::isGroupContext($ctx)) {
            SafeTelegram::sendMessage(
                $bot,
                $deps->texts->get('programs.notes_saved'),
                GroupFlowSession::targetChatId($ctx, $bot, $telegramId),
            );
            ProgramAdminHandler::editDetailPublic($bot, $deps, $programId, $telegramId);
        } else {
            MenuReplyHelper::sendWithMenu($bot, $deps->texts, $actor, $deps->texts->get('programs.notes_saved'));
            ProgramAdminHandler::editDetailPublic($bot, $deps, $programId, $telegramId);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $file
     */
    private static function formatFileLine(ProgramDeps $deps, int $number, array $file): string
    {
        $icon = self::mediaIcon((string) ($file['media_type'] ?? ''));
        $name = trim((string) ($file['file_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($file['caption'] ?? ''));
        }
        if ($name === '') {
            $name = $deps->texts->get('programs.file_untitled');
        }
        if (mb_strlen($name) > 48) {
            $name = mb_substr($name, 0, 45) . '…';
        }

        return $number . '. ' . $icon . ' ' . TelegramHtml::escape($name);
    }

    /**
     * @param array<string, mixed> $file
     */
    private static function deleteButtonLabel(ProgramDeps $deps, int $number, array $file): string
    {
        $icon = self::mediaIcon((string) ($file['media_type'] ?? ''));
        $name = trim((string) ($file['file_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($file['caption'] ?? ''));
        }
        if ($name === '') {
            $name = $deps->texts->get('programs.file_untitled');
        }
        if (mb_strlen($name) > 24) {
            $name = mb_substr($name, 0, 21) . '…';
        }

        return '✕ ' . $number . '. ' . $icon . ' ' . $name;
    }

    private static function mediaIcon(string $type): string
    {
        return match ($type) {
            'photo' => '🖼',
            'audio' => '🎵',
            'voice' => '🎤',
            default => '📄',
        };
    }
}