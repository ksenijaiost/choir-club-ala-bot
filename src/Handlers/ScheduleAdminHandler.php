<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Clock;
use App\Repositories\BotSettingsRepository;
use App\Repositories\RehearsalRepository;
use App\Repositories\UserRepository;
use App\Repositories\ScheduleTemplateRepository;
use App\Repositories\UserFlowRepository;
use App\Services\AccessControl;
use App\Services\ScheduleBroadcastService;
use App\Services\ScheduleGenerator;
use App\Services\ScheduleListParser;
use App\Services\SchedulePresenter;
use App\Services\ScheduleTime;
use App\Telegram\CallbackUi;
use App\Telegram\GroupFlowSession;
use App\Telegram\InlineMenuHelper;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class ScheduleAdminHandler
{
    private const FLOW_VACATION = 'schedule_vacation';
    private const FLOW_BULK_ADD = 'schedule_bulk_add';
    private const FLOW_BULK_EDIT = 'schedule_bulk_edit';

    /**
     * @param array<string, mixed> $user
     */
    public static function openAdminHome(
        Nutgram $bot,
        ScheduleDeps $schedule,
        AccessControl $access,
        array $user,
    ): void {
        $texts = $schedule->texts;
        if (!$access->hasAdminStaffMenu($user)) {
            $bot->sendMessage($texts->get('admin.only_conductor_or_owner'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.admin_list'), callback_data: 'sch:adm:list'),
                InlineKeyboardButton::make($texts->get('schedule.admin_templates'), callback_data: 'sch:adm:tpl'),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.admin_add'), callback_data: 'sch:adm:add'),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.admin_vacation'), callback_data: 'sch:adm:vac'),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.admin_bulk_add'), callback_data: 'sch:adm:ba'),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.admin_bulk_edit'), callback_data: 'sch:adm:be'),
            );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts);

        $ownerTelegramId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $schedule->interactiveMenus,
            $ownerTelegramId,
            $texts->get('schedule.admin_menu'),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    public static function handleCallback(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        AccessControl $access,
        ScheduleTemplateRepository $templates,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        ScheduleGenerator $generator,
        ScheduleBroadcastService $broadcast,
        SchedulePresenter $presenter,
        BotSettingsRepository $settings,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        string $data,
        int $actorTelegramId,
    ): bool {
        if (!str_starts_with($data, 'sch:')) {
            return false;
        }

        if ($data === 'sch:view') {
            ScheduleMemberHandler::handleViewCallback($bot, $texts, $config, $generator, $presenter);

            return true;
        }

        $actor = $users->findByTelegramId($actorTelegramId);
        if ($actor === null || !$access->hasAdminStaffMenu($actor)) {
            if (str_starts_with($data, 'sch:adm:')) {
                $bot->answerCallbackQuery(text: $texts->get('admin.only_conductor_or_owner'), show_alert: true);

                return true;
            }

            return false;
        }

        $chatId = $bot->chatId();
        if ($chatId !== null && $access->isAdminChatId($chatId) && str_starts_with($data, 'sch:adm:')) {
            if (!$interactiveMenus->callbackAllowed($bot, $actorTelegramId, $texts->get('common.unavailable'))) {
                return true;
            }
        }

        $tz = new \DateTimeZone($config->timezone);
        $now = Clock::now($config);

        if ($data === 'sch:adm:home') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::openAdminHome($bot, new ScheduleDeps(
                $config,
                $templates,
                $rehearsals,
                $flows,
                $settings,
                $generator,
                $presenter,
                $broadcast,
                $users,
                $texts,
                $interactiveMenus,
            ), $access, $actor);

            return true;
        }

        if ($data === 'sch:adm:list') {
            $bot->answerCallbackQuery();
            self::sendRehearsalAdminList($bot, $texts, $rehearsals, $interactiveMenus, $actorTelegramId, $now, $tz, 0);

            return true;
        }

        if (preg_match('/^sch:adm:l:pg:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendRehearsalAdminList($bot, $texts, $rehearsals, $interactiveMenus, $actorTelegramId, $now, $tz, (int) $m[1]);

            return true;
        }

        if ($data === 'sch:adm:tpl') {
            $bot->answerCallbackQuery();
            self::sendTemplateList($bot, $texts, $templates, $interactiveMenus, $actorTelegramId, $tz);

            return true;
        }

        if ($data === 'sch:adm:add') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $duration = $settings->getInt('rehearsal_default_duration_minutes', 120);
            $ctx = ['step' => 'datetime', 'duration' => $duration];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'add_extra', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_add_datetime'));

            return true;
        }

        if ($data === 'sch:adm:vac') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::startVacation($bot, $texts, $access, $flows, $actorTelegramId);

            return true;
        }

        if ($data === 'sch:adm:vac:ed') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::startVacation($bot, $texts, $access, $flows, $actorTelegramId);

            return true;
        }

        if ($data === 'sch:adm:vac:ok') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::confirmVacation($bot, $texts, $config, $rehearsals, $flows, $broadcast, $actorTelegramId);

            return true;
        }

        if ($data === 'sch:adm:ba') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['step' => 'range'];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, self::FLOW_BULK_ADD, $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_bulk_add_range'));

            return true;
        }

        if ($data === 'sch:adm:ba:tpl' || $data === 'sch:adm:ba:cst') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::chooseBulkAddMode(
                $bot,
                $texts,
                $config,
                $templates,
                $rehearsals,
                $flows,
                $interactiveMenus,
                $actorTelegramId,
                $data === 'sch:adm:ba:tpl' ? 'template' : 'custom',
            );

            return true;
        }

        if ($data === 'sch:adm:ba:ed') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::resumeBulkAddEdit($bot, $texts, $flows, $actorTelegramId);

            return true;
        }

        if ($data === 'sch:adm:ba:ok') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::confirmBulkAdd($bot, $texts, $rehearsals, $flows, $broadcast, $actorTelegramId);

            return true;
        }

        if ($data === 'sch:adm:be') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::startBulkEdit($bot, $texts, $config, $rehearsals, $flows, $access, $actorTelegramId, $now, $tz);

            return true;
        }

        if ($data === 'sch:adm:be:ed') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $state = $flows->get($actorTelegramId);
            $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
            $ctx['step'] = 'list';
            $flows->set($actorTelegramId, self::FLOW_BULK_EDIT, $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_bulk_edit_list'));

            return true;
        }

        if ($data === 'sch:adm:be:ok') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::confirmBulkEdit($bot, $texts, $rehearsals, $flows, $broadcast, $actorTelegramId);

            return true;
        }

        if (preg_match('/^sch:adm:r:(\d+)$/', $data, $m) === 1) {
            $id = (int) $m[1];
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendRehearsalActions($bot, $texts, $rehearsals, $interactiveMenus, $actorTelegramId, $id);

            return true;
        }

        if (preg_match('/^sch:adm:mv:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = [
                'rehearsal_id' => (int) $m[1],
                'step' => 'datetime',
            ];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'reschedule', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_reschedule_datetime'));

            return true;
        }

        if (preg_match('/^sch:adm:addr:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['rehearsal_id' => (int) $m[1]];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'change_address', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_change_address'));

            return true;
        }

        if (preg_match('/^sch:adm:cancel:(\d+)$/', $data, $m) === 1) {
            $id = (int) $m[1];
            $rehearsals->cancel($id);
            $bot->answerCallbackQuery();
            CallbackUi::finalizeWithAnswer($bot, $texts->get('schedule.inline_cancelled'));
            $bot->sendMessage($texts->get('schedule.admin_cancelled_ok'));
            $broadcast->notifyScheduleChanged($bot);

            return true;
        }

        if (preg_match('/^sch:adm:tpl:(\d+):time$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['template_id' => (int) $m[1]];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'template_time', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_template_time'));

            return true;
        }

        if (preg_match('/^sch:adm:tpl:(\d+):end$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['template_id' => (int) $m[1]];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'template_end', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_template_end_time'));

            return true;
        }

        if (preg_match('/^sch:adm:tpl:(\d+):wd$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['template_id' => (int) $m[1]];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'template_weekday', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_template_weekday'));

            return true;
        }

        if (preg_match('/^sch:adm:tpl:(\d+):addr$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $ctx = ['template_id' => (int) $m[1]];
            self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
            $flows->set($actorTelegramId, 'template_address', $ctx);
            self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_template_address'));

            return true;
        }

        if (preg_match('/^sch:adm:tpl:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendTemplateActions($bot, $texts, $templates, $interactiveMenus, $actorTelegramId, (int) $m[1]);

            return true;
        }

        return false;
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        ScheduleTemplateRepository $templates,
        UserFlowRepository $flows,
        ScheduleGenerator $generator,
        ScheduleBroadcastService $broadcast,
        BotSettingsRepository $settings,
        int $telegramId,
        string $text,
        ?int $chatId = null,
        ?AccessControl $access = null,
        ?UserRepository $users = null,
        ?InteractiveMenuService $interactiveMenus = null,
    ): bool {
        $state = $flows->get($telegramId);
        if ($state === null) {
            return false;
        }

        $flow = (string) $state['flow'];
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (!self::isScheduleFlow($flow)) {
            return false;
        }

        if (!GroupFlowSession::matchesChat($ctx, $chatId)) {
            return false;
        }

        if ($access !== null && $users !== null) {
            $actor = $users->findByTelegramId($telegramId);
            if ($actor === null || !$access->hasAdminStaffMenu($actor)) {
                return false;
            }
        }

        $tz = new \DateTimeZone($config->timezone);
        $now = Clock::now($config);

        if ($flow === self::FLOW_VACATION) {
            return self::handleVacationText($bot, $texts, $config, $rehearsals, $flows, $telegramId, $text, $ctx, $tz, $interactiveMenus);
        }

        if ($flow === self::FLOW_BULK_ADD) {
            return self::handleBulkAddText($bot, $texts, $config, $rehearsals, $templates, $flows, $settings, $telegramId, $text, $ctx, $tz, $interactiveMenus);
        }

        if ($flow === self::FLOW_BULK_EDIT) {
            return self::handleBulkEditText($bot, $texts, $config, $rehearsals, $flows, $settings, $telegramId, $text, $ctx, $now, $tz, $interactiveMenus);
        }

        if ($flow === 'reschedule') {
            $step = (string) ($ctx['step'] ?? 'datetime');
            if ($step === 'datetime') {
                $dt = ScheduleTime::parseUserDateTime($text, $tz);
                if ($dt === null) {
                    self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_datetime'));

                    return true;
                }

                $ctx['starts_at'] = ScheduleTime::toStorage($dt);
                $ctx['step'] = 'end';
                $flows->set($telegramId, 'reschedule', $ctx);
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_reschedule_end_time'));

                return true;
            }

            $starts = new \DateTimeImmutable((string) ($ctx['starts_at'] ?? ''), $tz);
            $ends = ScheduleTime::endsAfterStarts($starts, $text, $tz);
            if ($ends === null) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_end_time'));

                return true;
            }

            $id = (int) ($ctx['rehearsal_id'] ?? 0);
            $rehearsals->updateSchedule($id, (string) $ctx['starts_at'], ScheduleTime::toStorage($ends));
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.admin_rescheduled_ok'));
            $broadcast->notifyScheduleChanged($bot);

            return true;
        }

        if ($flow === 'change_address') {
            $address = trim($text);
            if ($address === '') {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_address'));

                return true;
            }

            $rehearsals->updateAddress((int) ($ctx['rehearsal_id'] ?? 0), $address);
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.admin_address_ok'));
            $broadcast->notifyScheduleChanged($bot);

            return true;
        }

        if ($flow === 'add_extra') {
            $step = (string) ($ctx['step'] ?? 'datetime');
            if ($step === 'datetime') {
                $dt = ScheduleTime::parseUserDateTime($text, $tz);
                if ($dt === null) {
                    self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_datetime'));

                    return true;
                }

                $ctx['starts_at'] = ScheduleTime::toStorage($dt);
                $ctx['step'] = 'address';
                $flows->set($telegramId, 'add_extra', $ctx);
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_add_address'));

                return true;
            }

            $address = trim($text);
            if ($address === '') {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_address'));

                return true;
            }

            $starts = new \DateTimeImmutable((string) $ctx['starts_at'], $tz);
            $duration = (int) ($ctx['duration'] ?? $settings->getInt('rehearsal_default_duration_minutes', 120));
            $ends = $starts->modify('+' . $duration . ' minutes');
            $rehearsals->create(null, (string) $ctx['starts_at'], ScheduleTime::toStorage($ends), $address);
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.admin_added_ok'));
            $broadcast->notifyScheduleChanged($bot);

            return true;
        }

        if ($flow === 'template_address') {
            $templateId = (int) ($ctx['template_id'] ?? 0);
            $tpl = $templates->findById($templateId);
            if ($tpl === null) {
                $flows->clear($telegramId);

                return true;
            }

            $address = trim($text);
            if ($address === '') {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_address'));

                return true;
            }

            $templates->update(
                $templateId,
                (int) $tpl['weekday'],
                (string) $tpl['start_time'],
                (int) $tpl['duration_minutes'],
                $address,
                (int) $tpl['is_active'] === 1,
            );
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.template_saved'));

            return true;
        }

        if ($flow === 'template_time') {
            $templateId = (int) ($ctx['template_id'] ?? 0);
            $tpl = $templates->findById($templateId);
            if ($tpl === null) {
                $flows->clear($telegramId);

                return true;
            }

            $parsed = ScheduleTime::parseHmInput($text);
            if ($parsed === null) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_time'));

                return true;
            }

            $time = $parsed . ':00';
            $templates->update(
                $templateId,
                (int) $tpl['weekday'],
                $time,
                (int) $tpl['duration_minutes'],
                (string) $tpl['address'],
                (int) $tpl['is_active'] === 1,
            );
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.template_saved'));

            return true;
        }

        if ($flow === 'template_end') {
            $templateId = (int) ($ctx['template_id'] ?? 0);
            $tpl = $templates->findById($templateId);
            if ($tpl === null) {
                $flows->clear($telegramId);

                return true;
            }

            $endHm = ScheduleTime::parseHmInput($text);
            if ($endHm === null) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_end_time'));

                return true;
            }

            $duration = ScheduleTime::minutesBetweenHm(
                ScheduleTime::templateStartHm((string) $tpl['start_time']),
                $endHm,
            );
            if ($duration === null) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_end_time'));

                return true;
            }

            $templates->update(
                $templateId,
                (int) $tpl['weekday'],
                (string) $tpl['start_time'],
                $duration,
                (string) $tpl['address'],
                (int) $tpl['is_active'] === 1,
            );
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.template_saved'));

            return true;
        }

        if ($flow === 'template_weekday') {
            $templateId = (int) ($ctx['template_id'] ?? 0);
            $tpl = $templates->findById($templateId);
            if ($tpl === null) {
                $flows->clear($telegramId);

                return true;
            }

            $day = (int) trim($text);
            if ($day < 1 || $day > 7) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_weekday'));

                return true;
            }

            $templates->update(
                $templateId,
                $day,
                (string) $tpl['start_time'],
                (int) $tpl['duration_minutes'],
                (string) $tpl['address'],
                (int) $tpl['is_active'] === 1,
            );
            $flows->clear($telegramId);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.template_saved'));

            return true;
        }

        return false;
    }

    private static function isScheduleFlow(string $flow): bool
    {
        return in_array($flow, [
            'reschedule',
            'change_address',
            'add_extra',
            'template_address',
            'template_time',
            'template_end',
            'template_weekday',
            self::FLOW_VACATION,
            self::FLOW_BULK_ADD,
            self::FLOW_BULK_EDIT,
        ], true);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function bindGroupFromBot(
        Nutgram $bot,
        AccessControl $access,
        array &$ctx,
        int $ownerTelegramId,
    ): void {
        $chatId = $bot->chatId();
        if ($chatId === null || !$access->isAdminChatId((int) $chatId)) {
            return;
        }

        $callbackMessage = CallbackUi::callbackMessage($bot);
        $replyTo = $callbackMessage !== null
            ? (int) $callbackMessage->message_id
            : (int) ($bot->message()?->message_id ?? 0);
        GroupFlowSession::bindGroup($ctx, (int) $chatId, $ownerTelegramId, $replyTo > 0 ? $replyTo : null);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function reply(
        Nutgram $bot,
        array $ctx,
        int $telegramId,
        string $text,
        ?InlineKeyboardMarkup $keyboard = null,
        ?InteractiveMenuService $interactiveMenus = null,
    ): void {
        $chatId = GroupFlowSession::targetChatId($ctx, $bot, $telegramId);
        $message = $bot->sendMessage(
            text: $text,
            chat_id: $chatId,
            reply_markup: $keyboard,
        );
        if ($keyboard !== null && $interactiveMenus !== null && $message !== null) {
            $interactiveMenus->recordOpen($telegramId, $chatId, (int) $message->message_id);
        }
    }

    private static function startVacation(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        UserFlowRepository $flows,
        int $actorTelegramId,
    ): void {
        $ctx = ['step' => 'range'];
        self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
        $flows->set($actorTelegramId, self::FLOW_VACATION, $ctx);
        self::reply($bot, $ctx, $actorTelegramId, $texts->get('schedule.flow_vacation_range'));
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function handleVacationText(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        int $telegramId,
        string $text,
        array $ctx,
        \DateTimeZone $tz,
        ?InteractiveMenuService $interactiveMenus,
    ): bool {
        $range = ScheduleListParser::parseDateRange($text, $tz);
        if ($range === null) {
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_range'));

            return true;
        }

        $from = ScheduleTime::toStorage($range['from']);
        $toExclusive = ScheduleTime::toStorage($range['to']->modify('+1 day'));
        $rows = $rehearsals->listUpcomingScheduledInRange($from, $toExclusive);
        if ($rows === []) {
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make($texts->get('schedule.vacation_change_dates'), callback_data: 'sch:adm:vac:ed'),
                InlineKeyboardButton::make($texts->get('ui.back'), callback_data: 'sch:adm:home'),
            );
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.vacation_empty'), $keyboard, $interactiveMenus);

            return true;
        }

        $lines = [
            $texts->get('schedule.vacation_preview', [
                'from' => $range['from']->format('d.m.Y'),
                'to' => $range['to']->format('d.m.Y'),
            ]),
        ];
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
            $lines[] = self::formatCopyLine($row, $tz);
        }

        $ctx['step'] = 'preview';
        $ctx['from'] = $range['from']->format('Y-m-d');
        $ctx['to'] = $range['to']->format('Y-m-d');
        $ctx['ids'] = $ids;
        $flows->set($telegramId, self::FLOW_VACATION, $ctx);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($texts->get('schedule.vacation_change_dates'), callback_data: 'sch:adm:vac:ed'),
            InlineKeyboardButton::make($texts->get('schedule.vacation_confirm'), callback_data: 'sch:adm:vac:ok'),
        );
        self::reply($bot, $ctx, $telegramId, implode("\n", $lines), $keyboard, $interactiveMenus);

        return true;
    }

    private static function confirmVacation(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        ScheduleBroadcastService $broadcast,
        int $telegramId,
    ): void {
        $state = $flows->get($telegramId);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (($state['flow'] ?? '') !== self::FLOW_VACATION || ($ctx['step'] ?? '') !== 'preview') {
            return;
        }

        $ids = is_array($ctx['ids'] ?? null) ? $ctx['ids'] : [];
        $tz = new \DateTimeZone($config->timezone);
        $cancelled = [];
        $rehearsals->runInTransaction(static function () use ($rehearsals, $ids, &$cancelled): void {
            foreach ($ids as $id) {
                $row = $rehearsals->findById((int) $id);
                if ($row === null || ($row['status'] ?? '') !== 'scheduled') {
                    continue;
                }
                $rehearsals->cancel((int) $id);
                $cancelled[] = $row;
            }
        });

        $flows->clear($telegramId);
        self::reply($bot, $ctx, $telegramId, $texts->get('schedule.vacation_done', ['count' => (string) count($cancelled)]));

        $list = [];
        foreach ($cancelled as $row) {
            $list[] = self::formatCopyLine($row, $tz);
        }
        $broadcast->notifyText($bot, $texts->get('schedule.vacation_broadcast', [
            'from' => self::isoToDmy((string) ($ctx['from'] ?? '')),
            'to' => self::isoToDmy((string) ($ctx['to'] ?? '')),
            'list' => implode("\n", $list),
        ]));
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function handleBulkAddText(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        ScheduleTemplateRepository $templates,
        UserFlowRepository $flows,
        BotSettingsRepository $settings,
        int $telegramId,
        string $text,
        array $ctx,
        \DateTimeZone $tz,
        ?InteractiveMenuService $interactiveMenus,
    ): bool {
        $step = (string) ($ctx['step'] ?? 'range');
        if ($step === 'range') {
            $range = ScheduleListParser::parseDateRange($text, $tz);
            if ($range === null) {
                self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_invalid_range'));

                return true;
            }
            $ctx['from'] = $range['from']->format('Y-m-d');
            $ctx['to'] = $range['to']->format('Y-m-d');
            $ctx['step'] = 'mode';
            $flows->set($telegramId, self::FLOW_BULK_ADD, $ctx);
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make($texts->get('schedule.bulk_add_template'), callback_data: 'sch:adm:ba:tpl'),
                InlineKeyboardButton::make($texts->get('schedule.bulk_add_custom'), callback_data: 'sch:adm:ba:cst'),
            );
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_bulk_add_mode'), $keyboard, $interactiveMenus);

            return true;
        }

        if ($step !== 'list') {
            return true;
        }

        $parsed = ScheduleListParser::parseRehearsalLines($text);
        if ($parsed['ok'] === false) {
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_parse_errors', [
                'errors' => implode("\n", $parsed['errors']),
            ]));

            return true;
        }

        $duration = $settings->getInt('rehearsal_default_duration_minutes', 120);
        $toAdd = [];
        $errors = [];
        foreach ($parsed['rows'] as $row) {
            $starts = new \DateTimeImmutable($row['date'] . ' ' . $row['start'] . ':00', $tz);
            $endHm = $row['end'] ?? null;
            if ($endHm === null) {
                $ends = $starts->modify('+' . $duration . ' minutes');
            } else {
                $ends = ScheduleTime::endsAfterStarts($starts, $endHm, $tz);
                if ($ends === null) {
                    $errors[] = 'строка ' . $row['line'] . ': окончание должно быть позже начала';
                    continue;
                }
            }
            $address = $row['address'];
            if ($address === null || $address === '') {
                $errors[] = 'строка ' . $row['line'] . ': нужно указать место';
                continue;
            }
            if ($rehearsals->existsAtStarts(ScheduleTime::toStorage($starts))) {
                continue;
            }
            $toAdd[] = [
                'template_id' => null,
                'starts_at' => ScheduleTime::toStorage($starts),
                'ends_at' => ScheduleTime::toStorage($ends),
                'address' => $address,
            ];
        }

        if ($errors !== []) {
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_parse_errors', [
                'errors' => implode("\n", $errors),
            ]));

            return true;
        }

        self::showBulkAddPreview($bot, $texts, $flows, $telegramId, $ctx, $toAdd, [], $tz, $interactiveMenus);

        return true;
    }

    private static function chooseBulkAddMode(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        ScheduleTemplateRepository $templates,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        InteractiveMenuService $interactiveMenus,
        int $telegramId,
        string $mode,
    ): void {
        $state = $flows->get($telegramId);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (($state['flow'] ?? '') !== self::FLOW_BULK_ADD || ($ctx['from'] ?? '') === '') {
            return;
        }

        $tz = new \DateTimeZone($config->timezone);
        $ctx['mode'] = $mode;
        if ($mode === 'custom') {
            $ctx['step'] = 'list';
            $flows->set($telegramId, self::FLOW_BULK_ADD, $ctx);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_bulk_add_list'));

            return;
        }

        $from = new \DateTimeImmutable((string) $ctx['from'] . ' 00:00:00', $tz);
        $to = new \DateTimeImmutable((string) $ctx['to'] . ' 00:00:00', $tz);
        $toAdd = [];
        $skipped = [];
        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->modify('+1 day')) {
            foreach ($templates->listActive() as $template) {
                if ((int) $cursor->format('N') !== (int) $template['weekday']) {
                    continue;
                }
                $starts = ScheduleTime::combineLocalDateAndTime($cursor, (string) $template['start_time'], $tz);
                $startsStored = ScheduleTime::toStorage($starts);
                $ends = $starts->modify('+' . (int) $template['duration_minutes'] . ' minutes');
                $item = [
                    'template_id' => (int) $template['id'],
                    'starts_at' => $startsStored,
                    'ends_at' => ScheduleTime::toStorage($ends),
                    'address' => (string) $template['address'],
                ];
                if ($rehearsals->existsAtStarts($startsStored)) {
                    $skipped[] = $item;
                } else {
                    $toAdd[] = $item;
                }
            }
        }

        self::showBulkAddPreview($bot, $texts, $flows, $telegramId, $ctx, $toAdd, $skipped, $tz, $interactiveMenus);
    }

    /**
     * @param array<string, mixed> $ctx
     * @param list<array{template_id: ?int, starts_at: string, ends_at: string, address: string}> $toAdd
     * @param list<array{template_id: ?int, starts_at: string, ends_at: string, address: string}> $skipped
     */
    private static function showBulkAddPreview(
        Nutgram $bot,
        TextRepository $texts,
        UserFlowRepository $flows,
        int $telegramId,
        array $ctx,
        array $toAdd,
        array $skipped,
        \DateTimeZone $tz,
        ?InteractiveMenuService $interactiveMenus,
    ): void {
        $lines = [$texts->get('schedule.bulk_add_preview')];
        foreach ($toAdd as $item) {
            $lines[] = '+ ' . self::formatStoredLine($item, $tz);
        }
        foreach ($skipped as $item) {
            $lines[] = $texts->get('schedule.bulk_add_skip') . ' ' . self::formatStoredLine($item, $tz);
        }
        if ($toAdd === []) {
            $lines[] = $texts->get('schedule.bulk_add_nothing');
        }

        $ctx['step'] = 'preview';
        $ctx['to_add'] = $toAdd;
        $flows->set($telegramId, self::FLOW_BULK_ADD, $ctx);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($texts->get('schedule.bulk_edit_change'), callback_data: 'sch:adm:ba:ed'),
            InlineKeyboardButton::make($texts->get('schedule.bulk_save'), callback_data: 'sch:adm:ba:ok'),
        );
        self::reply($bot, $ctx, $telegramId, implode("\n", $lines), $keyboard, $interactiveMenus);
    }

    private static function resumeBulkAddEdit(
        Nutgram $bot,
        TextRepository $texts,
        UserFlowRepository $flows,
        int $telegramId,
    ): void {
        $state = $flows->get($telegramId);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (($state['flow'] ?? '') !== self::FLOW_BULK_ADD) {
            return;
        }
        if (($ctx['mode'] ?? '') === 'template') {
            $ctx['step'] = 'range';
            $flows->set($telegramId, self::FLOW_BULK_ADD, $ctx);
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_bulk_add_range'));

            return;
        }
        $ctx['step'] = 'list';
        $flows->set($telegramId, self::FLOW_BULK_ADD, $ctx);
        self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_bulk_add_list'));
    }

    private static function confirmBulkAdd(
        Nutgram $bot,
        TextRepository $texts,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        ScheduleBroadcastService $broadcast,
        int $telegramId,
    ): void {
        $state = $flows->get($telegramId);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (($state['flow'] ?? '') !== self::FLOW_BULK_ADD || ($ctx['step'] ?? '') !== 'preview') {
            return;
        }
        $toAdd = is_array($ctx['to_add'] ?? null) ? $ctx['to_add'] : [];
        $rehearsals->runInTransaction(static function () use ($rehearsals, $toAdd): void {
            foreach ($toAdd as $item) {
                $rehearsals->create(
                    isset($item['template_id']) && $item['template_id'] !== null ? (int) $item['template_id'] : null,
                    (string) $item['starts_at'],
                    (string) $item['ends_at'],
                    (string) $item['address'],
                );
            }
        });
        $flows->clear($telegramId);
        self::reply($bot, $ctx, $telegramId, $texts->get('schedule.bulk_add_done', ['count' => (string) count($toAdd)]));
        if ($toAdd !== []) {
            $broadcast->notifyScheduleChanged($bot);
        }
    }

    private static function startBulkEdit(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        AccessControl $access,
        int $actorTelegramId,
        \DateTimeImmutable $now,
        \DateTimeZone $tz,
    ): void {
        $localNow = $now->setTimezone($tz);
        $from = ScheduleTime::toStorage($localNow);
        $to = ScheduleTime::toStorage($localNow->modify('+30 days'));
        $rows = $rehearsals->listUpcomingScheduledInRange($from, $to);
        $lines = [$texts->get('schedule.bulk_edit_intro')];
        foreach ($rows as $row) {
            $lines[] = self::formatCopyLine($row, $tz);
        }
        $ctx = ['step' => 'list'];
        self::bindGroupFromBot($bot, $access, $ctx, $actorTelegramId);
        $flows->set($actorTelegramId, self::FLOW_BULK_EDIT, $ctx);
        self::reply($bot, $ctx, $actorTelegramId, implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function handleBulkEditText(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        BotSettingsRepository $settings,
        int $telegramId,
        string $text,
        array $ctx,
        \DateTimeImmutable $now,
        \DateTimeZone $tz,
        ?InteractiveMenuService $interactiveMenus,
    ): bool {
        $parsed = ScheduleListParser::parseRehearsalLines($text);
        if ($parsed['ok'] === false) {
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_parse_errors', [
                'errors' => implode("\n", $parsed['errors']),
            ]));

            return true;
        }

        $localNow = $now->setTimezone($tz);
        $from = ScheduleTime::toStorage($localNow);
        $to = ScheduleTime::toStorage($localNow->modify('+30 days'));
        $existing = $rehearsals->listUpcomingScheduledInRange($from, $to);
        $byDate = [];
        foreach ($existing as $row) {
            $date = substr((string) $row['starts_at'], 0, 10);
            $byDate[$date][] = $row;
        }

        $usedIds = [];
        $changes = [];
        $adds = [];
        $unchanged = 0;
        $duration = $settings->getInt('rehearsal_default_duration_minutes', 120);
        $errors = [];

        foreach ($parsed['rows'] as $line) {
            $candidates = $byDate[$line['date']] ?? [];
            $match = null;
            if (count($candidates) === 1) {
                $match = $candidates[0];
            } elseif (count($candidates) > 1) {
                foreach ($candidates as $candidate) {
                    $startHm = substr((string) $candidate['starts_at'], 11, 5);
                    if ($startHm === $line['start'] && !in_array((int) $candidate['id'], $usedIds, true)) {
                        $match = $candidate;
                        break;
                    }
                }
            }

            if ($match !== null && in_array((int) $match['id'], $usedIds, true)) {
                $match = null;
            }

            $starts = new \DateTimeImmutable($line['date'] . ' ' . $line['start'] . ':00', $tz);
            if ($match === null) {
                $endHm = $line['end'];
                $ends = $endHm === null
                    ? $starts->modify('+' . $duration . ' minutes')
                    : ScheduleTime::endsAfterStarts($starts, $endHm, $tz);
                if ($ends === null) {
                    $errors[] = 'строка ' . $line['line'] . ': окончание должно быть позже начала';
                    continue;
                }
                $address = $line['address'];
                if ($address === null || $address === '') {
                    $errors[] = 'строка ' . $line['line'] . ': для новой репетиции нужно место';
                    continue;
                }
                $adds[] = [
                    'starts_at' => ScheduleTime::toStorage($starts),
                    'ends_at' => ScheduleTime::toStorage($ends),
                    'address' => $address,
                ];
                continue;
            }

            $usedIds[] = (int) $match['id'];
            $currentStart = (string) $match['starts_at'];
            $currentEnd = (string) $match['ends_at'];
            $currentAddress = (string) $match['address'];
            $newStart = ScheduleTime::toStorage($starts);
            if ($line['end'] === null) {
                $oldStarts = new \DateTimeImmutable($currentStart, $tz);
                $oldEnds = new \DateTimeImmutable($currentEnd, $tz);
                $minutes = (int) (($oldEnds->getTimestamp() - $oldStarts->getTimestamp()) / 60);
                $newEnd = ScheduleTime::toStorage($starts->modify('+' . max(1, $minutes) . ' minutes'));
            } else {
                $ends = ScheduleTime::endsAfterStarts($starts, $line['end'], $tz);
                if ($ends === null) {
                    $errors[] = 'строка ' . $line['line'] . ': окончание должно быть позже начала';
                    continue;
                }
                $newEnd = ScheduleTime::toStorage($ends);
            }
            $newAddress = $line['address'] ?? $currentAddress;
            $timeChanged = $newStart !== $currentStart || $newEnd !== $currentEnd;
            if (!$timeChanged && $newAddress === $currentAddress) {
                $unchanged++;
                continue;
            }
            $changes[] = [
                'id' => (int) $match['id'],
                'before' => self::formatCopyLine($match, $tz),
                'after' => self::formatStoredLine([
                    'starts_at' => $newStart,
                    'ends_at' => $newEnd,
                    'address' => $newAddress,
                ], $tz),
                'starts_at' => $newStart,
                'ends_at' => $newEnd,
                'address' => $newAddress,
                'clear_template' => $timeChanged,
            ];
        }

        if ($errors !== []) {
            self::reply($bot, $ctx, $telegramId, $texts->get('schedule.flow_parse_errors', [
                'errors' => implode("\n", $errors),
            ]));

            return true;
        }

        $lines = [$texts->get('schedule.bulk_edit_preview')];
        foreach ($changes as $change) {
            $lines[] = $change['before'] . ' → ' . $change['after'];
        }
        foreach ($adds as $add) {
            $lines[] = '+ ' . self::formatStoredLine($add, $tz);
        }
        $lines[] = $texts->get('schedule.bulk_edit_unchanged', ['count' => (string) $unchanged]);

        $ctx['step'] = 'preview';
        $ctx['changes'] = $changes;
        $ctx['adds'] = $adds;
        $flows->set($telegramId, self::FLOW_BULK_EDIT, $ctx);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($texts->get('schedule.bulk_edit_change'), callback_data: 'sch:adm:be:ed'),
            InlineKeyboardButton::make($texts->get('schedule.bulk_save'), callback_data: 'sch:adm:be:ok'),
        );
        self::reply($bot, $ctx, $telegramId, implode("\n", $lines), $keyboard, $interactiveMenus);

        return true;
    }

    private static function confirmBulkEdit(
        Nutgram $bot,
        TextRepository $texts,
        RehearsalRepository $rehearsals,
        UserFlowRepository $flows,
        ScheduleBroadcastService $broadcast,
        int $telegramId,
    ): void {
        $state = $flows->get($telegramId);
        $ctx = is_array($state['context'] ?? null) ? $state['context'] : [];
        if (($state['flow'] ?? '') !== self::FLOW_BULK_EDIT || ($ctx['step'] ?? '') !== 'preview') {
            return;
        }

        $changes = is_array($ctx['changes'] ?? null) ? $ctx['changes'] : [];
        $adds = is_array($ctx['adds'] ?? null) ? $ctx['adds'] : [];
        $rehearsals->runInTransaction(static function () use ($rehearsals, $changes, $adds): void {
            foreach ($changes as $change) {
                $rehearsals->updateDetails(
                    (int) $change['id'],
                    (string) $change['starts_at'],
                    (string) $change['ends_at'],
                    (string) $change['address'],
                    (bool) $change['clear_template'],
                );
            }
            foreach ($adds as $add) {
                $rehearsals->create(null, (string) $add['starts_at'], (string) $add['ends_at'], (string) $add['address']);
            }
        });

        $flows->clear($telegramId);
        self::reply($bot, $ctx, $telegramId, $texts->get('schedule.bulk_edit_done'));
        if ($changes !== [] || $adds !== []) {
            $broadcast->notifyScheduleChanged($bot);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function formatCopyLine(array $row, \DateTimeZone $tz): string
    {
        $starts = new \DateTimeImmutable((string) $row['starts_at'], $tz);
        $ends = new \DateTimeImmutable((string) $row['ends_at'], $tz);

        return $starts->format('d.m.Y') . ' ' . $starts->format('H:i') . '-' . $ends->format('H:i') . ' | ' . (string) $row['address'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function formatStoredLine(array $row, \DateTimeZone $tz): string
    {
        return self::formatCopyLine($row, $tz);
    }

    private static function isoToDmy(string $iso): string
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $iso);

        return $dt instanceof \DateTimeImmutable ? $dt->format('d.m.Y') : $iso;
    }

    private static function sendRehearsalAdminList(
        Nutgram $bot,
        TextRepository $texts,
        RehearsalRepository $rehearsals,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        \DateTimeImmutable $now,
        \DateTimeZone $tz,
        int $page,
    ): void {
        $localNow = $now->setTimezone($tz);
        $from = ScheduleTime::toStorage($localNow);
        $to = ScheduleTime::toStorage($localNow->modify('+30 days'));
        $total = $rehearsals->countUpcomingInRange($from, $to);
        if ($total === 0) {
            $bot->sendMessage($texts->get('schedule.empty'));

            return;
        }

        $rows = $rehearsals->listUpcomingInRange(
            $from,
            $to,
            $page * InlineMenuHelper::PAGE_SIZE,
            InlineMenuHelper::PAGE_SIZE,
        );

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $starts = new \DateTimeImmutable((string) $row['starts_at'], $tz);
            $label = ScheduleTime::formatLocalDate($starts, $tz) . ' ' . ScheduleTime::formatRehearsalTimeRange($row, $tz);
            if (($row['status'] ?? '') === 'cancelled') {
                $label .= ' (' . $texts->get('schedule.tag_cancelled') . ')';
            }

            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($label, callback_data: 'sch:adm:r:' . (int) $row['id']),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $texts,
            $page,
            $total,
            'sch:adm:l:pg:',
            'sch:adm:list',
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('schedule.admin_list_prompt'),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    private static function sendRehearsalActions(
        Nutgram $bot,
        TextRepository $texts,
        RehearsalRepository $rehearsals,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        int $id,
    ): void {
        $row = $rehearsals->findById($id);
        if ($row === null) {
            $bot->sendMessage($texts->get('errors.generic'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.action_reschedule'), callback_data: 'sch:adm:mv:' . $id),
                InlineKeyboardButton::make($texts->get('schedule.action_address'), callback_data: 'sch:adm:addr:' . $id),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.action_cancel'), callback_data: 'sch:adm:cancel:' . $id),
            );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'sch:adm:list');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('schedule.admin_rehearsal_card', ['id' => (string) $id]),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    private static function sendTemplateList(
        Nutgram $bot,
        TextRepository $texts,
        ScheduleTemplateRepository $templates,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        \DateTimeZone $tz,
    ): void {
        $all = $templates->listAll();
        if ($all === []) {
            $bot->sendMessage($texts->get('schedule.templates_empty'));

            return;
        }

        $lines = [$texts->get('schedule.templates_header')];
        $keyboard = InlineKeyboardMarkup::make();

        foreach ($all as $tpl) {
            $wd = (int) $tpl['weekday'];
            $timeRange = ScheduleTime::formatTemplateTimeRange(
                (string) $tpl['start_time'],
                (int) $tpl['duration_minutes'],
                $tz,
            );
            $lines[] = $texts->get('schedule.template_row', [
                'weekday' => (string) $wd,
                'time' => $timeRange,
                'address' => (string) $tpl['address'],
            ]);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $texts->get('schedule.template_button', ['n' => (string) $tpl['id']]),
                    callback_data: 'sch:adm:tpl:' . (int) $tpl['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'sch:adm:tpl');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            implode("\n", $lines),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    private static function sendTemplateActions(
        Nutgram $bot,
        TextRepository $texts,
        ScheduleTemplateRepository $templates,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        int $id,
    ): void {
        $tpl = $templates->findById($id);
        if ($tpl === null) {
            $bot->sendMessage($texts->get('errors.generic'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.tpl_edit_weekday'), callback_data: 'sch:adm:tpl:' . $id . ':wd'),
                InlineKeyboardButton::make($texts->get('schedule.tpl_edit_time'), callback_data: 'sch:adm:tpl:' . $id . ':time'),
            )
            ->addRow(
                InlineKeyboardButton::make($texts->get('schedule.tpl_edit_end'), callback_data: 'sch:adm:tpl:' . $id . ':end'),
                InlineKeyboardButton::make($texts->get('schedule.tpl_edit_address'), callback_data: 'sch:adm:tpl:' . $id . ':addr'),
            );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'sch:adm:tpl');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('schedule.template_edit_menu', ['id' => (string) $id]),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }
}
