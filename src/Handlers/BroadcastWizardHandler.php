<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\BroadcastRepository;
use App\Services\AccessControl;
use App\Services\TelegramDeliveryReason;
use App\Telegram\CallbackUi;
use App\Telegram\FlowStepCleanup;
use App\Telegram\GroupFlowSession;
use App\Telegram\InlineMenuHelper;
use App\Telegram\MenuReplyHelper;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramApiErrors;
use App\Telegram\TelegramApiRetry;
use App\Telegram\TelegramHtml;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class BroadcastWizardHandler
{
    public const FLOW = 'broadcast_wizard';

    public const FLOW_REDELIVER = 'broadcast_redeliver';

    public const TEXT_BODY_MAX = 3900;

    /**
     * @param array<string, mixed> $actor
     */
    public static function start(
        Nutgram $bot,
        BroadcastDeps $deps,
        AccessControl $access,
        array $actor,
        ?int $targetChatId = null,
        ?int $replyToMessageId = null,
    ): void {
        if (!$access->canManageBroadcasts($actor)) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('broadcast.forbidden'));

            return;
        }

        $telegramId = (int) ($actor['telegram_id'] ?? $bot->userId() ?? 0);
        $resolvedChatId = $targetChatId ?? $bot->chatId();
        if (GroupFlowSession::flowBlocksOtherChat($deps->flows, $telegramId, $resolvedChatId !== null ? (int) $resolvedChatId : null)) {
            $notice = $deps->texts->get('broadcast.wizard_other_chat_busy');
            if ($resolvedChatId !== null && $access->isAdminChatId((int) $resolvedChatId)) {
                SafeTelegram::sendMessage($bot, $notice, (int) $resolvedChatId, null, null, false, $replyToMessageId);
            } else {
                MenuReplyHelper::sendWithMenu($bot, $deps->texts, $actor, $notice);
            }

            return;
        }

        $ctx = [
            'step' => 'kind',
            'kind' => null,
            'multi' => false,
            'allow_custom' => false,
            'options' => [],
        ];
        self::bindAdminChatContext($bot, $access, $ctx, $telegramId, $targetChatId, $replyToMessageId);
        $deps->flows->set($telegramId, self::FLOW, $ctx);
        self::presentStep($bot, $deps, $telegramId);
    }

    public static function handleCallback(
        Nutgram $bot,
        BroadcastDeps $deps,
        AccessControl $access,
        array $actor,
        string $data,
    ): bool {
        if (!str_starts_with($data, 'bc:w:')) {
            return false;
        }

        if (!$access->canManageBroadcasts($actor)) {
            SafeTelegram::answerCallbackQuery($bot, [
                'text' => $deps->texts->get('broadcast.forbidden'),
                'show_alert' => true,
            ]);

            return true;
        }

        $telegramId = (int) ($actor['telegram_id'] ?? 0);
        if (preg_match('/^bc:w:rd:(\d+)$/', $data, $retryMatch) === 1) {
            return self::handleRedeliver($bot, $deps, $access, $actor, $telegramId, (int) $retryMatch[1]);
        }

        $chatId = $bot->chatId();
        if ($chatId !== null && $access->isAdminChatId($chatId)) {
            if (!$deps->interactiveMenus->callbackAllowed($bot, $telegramId, $deps->texts->get('common.unavailable'))) {
                return true;
            }
        }

        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW) {
            if ($chatId !== null && $access->isAdminChatId($chatId)) {
                SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('common.unavailable')]);
            } else {
                SafeTelegram::answerCallbackQuery($bot);
            }

            return true;
        }

        SafeTelegram::answerCallbackQuery($bot);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];

        if ($data === 'bc:w:cn') {
            FlowStepCleanup::purgeAll($bot, $ctx);
            $deps->flows->clear($telegramId);
            CallbackUi::editCurrentMessage($bot, $deps->texts->get('broadcast.wizard_cancelled'), null, $deps->interactiveMenus, $telegramId);
            if (GroupFlowSession::isGroupContext($ctx)) {
                SafeTelegram::sendMessage(
                    $bot,
                    $deps->texts->get('broadcast.wizard_cancelled'),
                    GroupFlowSession::targetChatId($ctx, $bot, $telegramId),
                );
            } else {
                MenuReplyHelper::sendWithMenu($bot, $deps->texts, $actor, $deps->texts->get('broadcast.wizard_cancelled'));
            }

            return true;
        }

        if ($data === 'bc:w:kt:t') {
            $ctx['kind'] = BroadcastRepository::KIND_TEXT;
            $ctx['step'] = 'body';
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            if (GroupFlowSession::isGroupContext($ctx)) {
                self::lockKindSelectionMenu($bot, $deps, $telegramId, BroadcastRepository::KIND_TEXT);
            }
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:kt:p') {
            $ctx['kind'] = BroadcastRepository::KIND_POLL;
            $ctx['step'] = 'body';
            $ctx['options'] = [];
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            if (GroupFlowSession::isGroupContext($ctx)) {
                self::lockKindSelectionMenu($bot, $deps, $telegramId, BroadcastRepository::KIND_POLL);
            }
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:mu') {
            $ctx['multi'] = !((bool) ($ctx['multi'] ?? false));
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:cu') {
            $ctx['allow_custom'] = !((bool) ($ctx['allow_custom'] ?? false));
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:op:done') {
            $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
            if (count($options) < BroadcastRepository::MIN_OPTIONS) {
                self::presentStep($bot, $deps, $telegramId, $deps->texts->get('broadcast.wizard_need_options'));

                return true;
            }
            $ctx['step'] = 'preview';
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:pr') {
            $ctx['step'] = 'preview';
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($data === 'bc:w:sn') {
            return self::sendBroadcast($bot, $deps, $actor, $telegramId, $ctx);
        }

        return true;
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        BroadcastDeps $deps,
        AccessControl $access,
        int $telegramId,
        string $text,
        ?int $chatId = null,
        ?string $htmlBody = null,
    ): bool {
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW) {
            return false;
        }

        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null || !$access->canManageBroadcasts($user)) {
            $deps->flows->clear($telegramId);

            return false;
        }

        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (!GroupFlowSession::matchesChat($ctx, $chatId)) {
            return false;
        }

        $step = (string) ($ctx['step'] ?? '');
        FlowStepCleanup::recordUserReply($bot, $ctx, $chatId);
        $deps->flows->set($telegramId, self::FLOW, $ctx);

        if ($step === 'body' || $step === 'preview') {
            $trimmed = trim($text);
            if ($trimmed === '' || mb_strlen($trimmed) > self::TEXT_BODY_MAX) {
                self::sendWizardPrompt($bot, $deps, $ctx, $telegramId, 'broadcast.wizard_body_invalid');

                return true;
            }
            self::storeBodyText($ctx, $trimmed, $htmlBody);
            $kind = (string) ($ctx['kind'] ?? '');
            if ($kind === BroadcastRepository::KIND_POLL) {
                $ctx['step'] = 'options';
                if ($step === 'body') {
                    $ctx['options'] = [];
                }
            } else {
                $ctx['step'] = 'preview';
            }
            if ($ctx['step'] === 'preview' && GroupFlowSession::isGroupContext($ctx)) {
                FlowStepCleanup::purgeAll($bot, $ctx);
                $ctx[FlowStepCleanup::CTX_PROMPTS] = [];
                $ctx[FlowStepCleanup::CTX_USER_REPLIES] = [];
                unset($ctx['wizard_message_id']);
            }
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($step === 'options') {
            $option = trim($text);
            if ($option === '' || mb_strlen($option) > BroadcastRepository::OPTION_LABEL_MAX) {
                self::sendWizardPrompt($bot, $deps, $ctx, $telegramId, 'broadcast.wizard_option_invalid');

                return true;
            }
            $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
            if (count($options) >= BroadcastRepository::MAX_OPTIONS) {
                self::sendWizardPrompt($bot, $deps, $ctx, $telegramId, 'broadcast.wizard_options_full');

                return true;
            }
            $options[] = $option;
            $ctx['options'] = $options;
            $deps->flows->set($telegramId, self::FLOW, $ctx);
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function sendBroadcast(
        Nutgram $bot,
        BroadcastDeps $deps,
        array $actor,
        int $telegramId,
        array $ctx,
    ): bool {
        if (($ctx['step'] ?? '') !== 'preview') {
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        $kind = (string) ($ctx['kind'] ?? '');
        $body = (string) ($ctx['text'] ?? '');
        $authorId = (int) ($actor['id'] ?? 0);
        if ($authorId <= 0 || $body === '') {
            self::presentStep($bot, $deps, $telegramId);

            return true;
        }

        if ($kind === BroadcastRepository::KIND_POLL) {
            $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
            if (count($options) < BroadcastRepository::MIN_OPTIONS) {
                $ctx['step'] = 'options';
                $deps->flows->set($telegramId, self::FLOW, $ctx);
                self::presentStep($bot, $deps, $telegramId);

                return true;
            }
            $broadcastId = $deps->broadcasts->createPoll(
                $authorId,
                $body,
                $options,
                (bool) ($ctx['multi'] ?? false),
                (bool) ($ctx['allow_custom'] ?? false),
            );
        } else {
            $broadcastId = $deps->broadcasts->createText($authorId, $body);
        }

        $stats = $deps->delivery->deliverToParticipants($broadcastId, $actor);
        FlowStepCleanup::purgeAll($bot, $ctx);
        $deps->flows->clear($telegramId);
        self::presentDeliveryResult($bot, $deps, $actor, $telegramId, $ctx, $stats, $broadcastId);

        return true;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $ctx
     * @param array{
     *   sent: int,
     *   failed: int,
     *   total: int,
     *   failures: list<array{user_id: int, name: string, reason_label: string, error_code: string}>
     * } $stats
     */
    private static function presentDeliveryResult(
        Nutgram $bot,
        BroadcastDeps $deps,
        array $actor,
        int $telegramId,
        array $ctx,
        array $stats,
        int $broadcastId,
    ): void {
        $result = TelegramDeliveryReason::formatSummary(
            $deps->texts,
            (int) $stats['sent'],
            (int) $stats['total'],
            $stats['failures'],
        );
        $keyboard = ((int) ($stats['failed'] ?? 0)) > 0
            ? self::deliveryResultKeyboard($deps, $broadcastId)
            : null;
        CallbackUi::editCurrentMessage($bot, $result, $keyboard, $deps->interactiveMenus, $telegramId);
        if (GroupFlowSession::isGroupContext($ctx)) {
            if ($keyboard !== null) {
                InlineMenuHelper::sendInteractiveMenu(
                    $bot,
                    $deps->interactiveMenus,
                    $telegramId,
                    $result,
                    $keyboard,
                    GroupFlowSession::targetChatId($ctx, $bot, $telegramId),
                );
            } else {
                SafeTelegram::sendMessage(
                    $bot,
                    $result,
                    GroupFlowSession::targetChatId($ctx, $bot, $telegramId),
                );
            }
        } elseif ($keyboard !== null) {
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->interactiveMenus,
                $telegramId,
                $result,
                $keyboard,
                $telegramId,
            );
        } else {
            MenuReplyHelper::sendWithMenu($bot, $deps->texts, $actor, $result);
        }
    }

    /**
     * @param array<string, mixed> $actor
     */
    private static function handleRedeliver(
        Nutgram $bot,
        BroadcastDeps $deps,
        AccessControl $access,
        array $actor,
        int $telegramId,
        int $broadcastId,
    ): bool {
        $busy = $deps->flows->get($telegramId);
        if ($busy !== null && ($busy['flow'] ?? '') === self::FLOW_REDELIVER) {
            SafeTelegram::answerCallbackQuery($bot, [
                'text' => $deps->texts->get('broadcast.retry_busy'),
                'show_alert' => true,
            ]);

            return true;
        }

        $chatId = $bot->chatId();
        if ($chatId !== null && $access->isAdminChatId($chatId)) {
            if (!$deps->interactiveMenus->callbackAllowed($bot, $telegramId, $deps->texts->get('common.unavailable'))) {
                return true;
            }
        }

        SafeTelegram::answerCallbackQuery($bot);
        $deps->flows->set($telegramId, self::FLOW_REDELIVER, ['broadcast_id' => $broadcastId]);

        $stats = $deps->delivery->redeliverFailed($broadcastId, $actor);
        $deps->flows->clear($telegramId);

        $ctx = [];
        if ($chatId !== null && $access->isAdminChatId($chatId)) {
            GroupFlowSession::bindGroup($ctx, (int) $chatId, $telegramId, null);
        }
        self::presentDeliveryResult($bot, $deps, $actor, $telegramId, $ctx, $stats, $broadcastId);

        return true;
    }

    private static function deliveryResultKeyboard(BroadcastDeps $deps, int $broadcastId): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->texts->get('broadcast.retry_failed'),
                callback_data: 'bc:w:rd:' . $broadcastId,
            ),
            InlineMenuHelper::closeButton($deps->texts),
        );
    }

    private static function presentStep(
        Nutgram $bot,
        BroadcastDeps $deps,
        int $telegramId,
        ?string $extra = null,
    ): void {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return;
        }
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        $step = (string) ($ctx['step'] ?? 'kind');
        $kind = (string) ($ctx['kind'] ?? '');

        $text = match ($step) {
            'kind' => $deps->texts->get('broadcast.wizard_pick_kind'),
            'body' => $kind === BroadcastRepository::KIND_POLL
                ? $deps->texts->get('broadcast.wizard_ask_poll_question')
                : $deps->texts->get('broadcast.wizard_ask_text'),
            'options' => self::optionsStepText($deps, $ctx),
            'preview' => self::previewText($deps, $ctx),
            default => $deps->texts->get('broadcast.wizard_pick_kind'),
        };

        if ($extra !== null && $extra !== '') {
            $text .= "\n\n" . $extra;
        }

        if (GroupFlowSession::isGroupContext($ctx) && ($step === 'body' || $step === 'options')) {
            GroupFlowSession::sendTextPrompt(
                $bot,
                $deps->texts,
                $text,
                $ctx,
                'bc:w:cn',
                $deps->interactiveMenus,
                $telegramId,
            );
            $deps->flows->set($telegramId, self::FLOW, $ctx);

            return;
        }

        $keyboard = self::stepKeyboard($deps, $ctx, $step);
        $parseMode = ($step === 'preview' && $kind !== BroadcastRepository::KIND_POLL)
            ? ParseMode::HTML
            : null;
        $disableLinkPreview = $step === 'preview';
        $forceNewMessage = GroupFlowSession::isGroupContext($ctx) && $step === 'preview';
        $target = $forceNewMessage ? null : self::wizardMessageTarget($bot, $deps, $telegramId);
        $targetChatId = $bot->chatId() ?? $telegramId;
        if ($target !== null) {
            $targetChatId = (int) $target['chat_id'];
        }

        if ($target === null || (int) ($target['message_id'] ?? 0) <= 0) {
            $message = InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->interactiveMenus,
                $telegramId,
                $text,
                $keyboard,
                $targetChatId,
                $parseMode,
                $disableLinkPreview,
            );
            if ($message !== null) {
                self::persistWizardMessage($deps, $telegramId, (int) $message->message_id);
                if (GroupFlowSession::isGroupContext($ctx)) {
                    $deps->interactiveMenus->recordOpen($telegramId, $targetChatId, (int) $message->message_id);
                }
            }

            return;
        }

        SafeTelegram::editMessageText(
            $bot,
            (int) $target['chat_id'],
            (int) $target['message_id'],
            $text,
            $keyboard,
            $parseMode,
            $disableLinkPreview,
        );
        InlineMenuHelper::trackEditedMenu(
            $deps->interactiveMenus,
            $telegramId,
            (int) $target['chat_id'],
            (int) $target['message_id'],
            $keyboard,
        );
        if (GroupFlowSession::isGroupContext($ctx)) {
            $deps->interactiveMenus->recordOpen(
                $telegramId,
                (int) $target['chat_id'],
                (int) $target['message_id'],
            );
        }
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function storeBodyText(array &$ctx, string $plain, ?string $html): void
    {
        $ctx['text'] = ($html !== null && $html !== '') ? $html : TelegramHtml::escape($plain);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function optionsStepText(BroadcastDeps $deps, array $ctx): string
    {
        $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
        $lines = [$deps->texts->get('broadcast.wizard_options_hint', [
            'count' => (string) count($options),
            'max' => (string) BroadcastRepository::MAX_OPTIONS,
        ])];
        foreach ($options as $i => $label) {
            $lines[] = ($i + 1) . '. ' . $label;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function previewText(BroadcastDeps $deps, array $ctx): string
    {
        $kind = (string) ($ctx['kind'] ?? '');
        $body = (string) ($ctx['text'] ?? '');
        if ($kind === BroadcastRepository::KIND_POLL) {
            $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
            $optLines = [];
            foreach ($options as $i => $label) {
                $optLines[] = ($i + 1) . '. ' . $label;
            }
            $flags = [];
            if ((bool) ($ctx['multi'] ?? false)) {
                $flags[] = $deps->texts->get('broadcast.flag_multi');
            }
            if ((bool) ($ctx['allow_custom'] ?? false)) {
                $flags[] = $deps->texts->get('broadcast.flag_custom');
            }
            $flagLine = $flags === [] ? '' : "\n\n" . implode(' · ', $flags);

            return $deps->texts->get('broadcast.wizard_preview_poll', [
                'question' => $body,
                'options' => implode("\n", $optLines),
                'flags' => $flagLine,
            ]);
        }

        return $deps->texts->get('broadcast.wizard_preview_text', ['text' => $body]);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function stepKeyboard(BroadcastDeps $deps, array $ctx, string $step): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make();
        if ($step === 'kind') {
            return $keyboard
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('broadcast.kind_text'), callback_data: 'bc:w:kt:t'),
                    InlineKeyboardButton::make($deps->texts->get('broadcast.kind_poll'), callback_data: 'bc:w:kt:p'),
                )
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('broadcast.wizard_cancel'), callback_data: 'bc:w:cn'),
                );
        }

        if ($step === 'options') {
            $options = is_array($ctx['options'] ?? null) ? $ctx['options'] : [];
            $keyboard = $keyboard
                ->addRow(
                    InlineKeyboardButton::make(
                        $deps->texts->get('broadcast.wizard_options_done'),
                        callback_data: 'bc:w:op:done',
                    ),
                )
                ->addRow(
                    InlineKeyboardButton::make(
                        ($ctx['multi'] ?? false) ? '✓ ' . $deps->texts->get('broadcast.toggle_multi') : $deps->texts->get('broadcast.toggle_multi'),
                        callback_data: 'bc:w:mu',
                    ),
                    InlineKeyboardButton::make(
                        ($ctx['allow_custom'] ?? false) ? '✓ ' . $deps->texts->get('broadcast.toggle_custom') : $deps->texts->get('broadcast.toggle_custom'),
                        callback_data: 'bc:w:cu',
                    ),
                );
            if (count($options) >= BroadcastRepository::MIN_OPTIONS) {
                $keyboard = $keyboard->addRow(
                    InlineKeyboardButton::make($deps->texts->get('broadcast.wizard_preview_button'), callback_data: 'bc:w:pr'),
                );
            }

            return InlineMenuHelper::appendFooter($keyboard, $deps->texts, 'bc:w:cn');
        }

        if ($step === 'preview') {
            return $keyboard
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('broadcast.wizard_send'), callback_data: 'bc:w:sn'),
                )
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('broadcast.wizard_cancel'), callback_data: 'bc:w:cn'),
                );
        }

        return InlineMenuHelper::appendFooter($keyboard, $deps->texts, 'bc:w:cn');
    }

    private static function lockKindSelectionMenu(
        Nutgram $bot,
        BroadcastDeps $deps,
        int $telegramId,
        string $kind,
    ): void {
        $target = self::wizardMessageTarget($bot, $deps, $telegramId);
        if ($target === null || (int) ($target['message_id'] ?? 0) <= 0) {
            return;
        }

        $text = $kind === BroadcastRepository::KIND_POLL
            ? $deps->texts->get('broadcast.wizard_kind_locked_poll')
            : $deps->texts->get('broadcast.wizard_kind_locked_text');
        $emptyKeyboard = InlineKeyboardMarkup::make();
        $chatId = (int) $target['chat_id'];
        $messageId = (int) $target['message_id'];

        try {
            TelegramApiRetry::run(static function () use ($bot, $chatId, $messageId, $text, $emptyKeyboard): mixed {
                return $bot->editMessageText(
                    text: $text,
                    chat_id: $chatId,
                    message_id: $messageId,
                    reply_markup: $emptyKeyboard,
                );
            });
        } catch (\Throwable $e) {
            if (!TelegramApiErrors::isMessageNotModified($e)) {
                SafeTelegram::deleteMessage($bot, $chatId, $messageId);
            }
        }
    }

    /**
     * @return array{chat_id: int, message_id: int}|null
     */
    private static function wizardMessageTarget(Nutgram $bot, BroadcastDeps $deps, int $telegramId): ?array
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return null;
        }
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        $messageId = (int) ($ctx['wizard_message_id'] ?? 0);
        $callbackMessage = CallbackUi::callbackMessage($bot);
        if ($messageId === 0 && $callbackMessage !== null) {
            $messageId = (int) $callbackMessage->message_id;
            self::persistWizardMessage($deps, $telegramId, $messageId);
        }

        $sessionChatId = (int) ($ctx[GroupFlowSession::CTX_CHAT] ?? 0);

        return [
            'chat_id' => $sessionChatId !== 0 ? $sessionChatId : (int) ($bot->chatId() ?? $telegramId),
            'message_id' => $messageId,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function bindAdminChatContext(
        Nutgram $bot,
        AccessControl $access,
        array &$ctx,
        int $ownerTelegramId,
        ?int $targetChatId = null,
        ?int $replyToMessageId = null,
    ): void {
        $chatId = $targetChatId ?? $bot->chatId();
        if ($chatId === null || !$access->isAdminChatId((int) $chatId)) {
            return;
        }

        if ($replyToMessageId === null) {
            $callbackMessage = CallbackUi::callbackMessage($bot);
            if ($callbackMessage !== null) {
                $replyToMessageId = (int) $callbackMessage->message_id;
            } else {
                $commandMessageId = (int) ($bot->message()?->message_id ?? 0);
                $replyToMessageId = $commandMessageId > 0 ? $commandMessageId : null;
            }
        }

        GroupFlowSession::bindGroup($ctx, (int) $chatId, $ownerTelegramId, $replyToMessageId);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function sendWizardPrompt(
        Nutgram $bot,
        BroadcastDeps $deps,
        array &$ctx,
        int $telegramId,
        string $textKey,
    ): void {
        GroupFlowSession::sendTextPrompt(
            $bot,
            $deps->texts,
            $deps->texts->get($textKey),
            $ctx,
            'bc:w:cn',
            $deps->interactiveMenus,
            $telegramId,
        );
        $deps->flows->set($telegramId, self::FLOW, $ctx);
    }

    private static function persistWizardMessage(BroadcastDeps $deps, int $telegramId, int $messageId): void
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return;
        }
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        $ctx['wizard_message_id'] = $messageId;
        $deps->flows->set($telegramId, self::FLOW, $ctx);
    }
}