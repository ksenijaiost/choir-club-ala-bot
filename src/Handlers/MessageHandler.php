<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserStatus;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\BotBlockedService;
use App\Services\ExcludedMemberFlow;
use App\Services\ErrorReportService;
use App\Services\UserIdentitySync;
use App\Telegram\MenuKeyboard;
use App\Telegram\TelegramHtml;
use App\Telegram\MenuReplyHelper;
use App\Telegram\PartKeyboard;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;

final class MessageHandler
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        AccessControl $access,
        ScheduleDeps $schedule,
        AttendanceDeps $attendance,
        PaymentDeps $payments,
        ?MaterialsDeps $materials = null,
        ?AdminHistoryContext $adminHistory = null,
        ?AdminChatDeps $adminChat = null,
        ?BroadcastDeps $broadcast = null,
        ?ProgramDeps $programDeps = null,
        ?ErrorReportService $errorReports = null,
        ?MemeDeps $memeDeps = null,
        ?ProfileIntroDeps $profileIntro = null,
        ?ChoirSectionDeps $choir = null,
        ?BotBlockedService $botBlocked = null,
    ): void {
        $bot->onMessage(function (Nutgram $bot) use ($texts, $users, $access, $schedule, $attendance, $payments, $materials, $adminHistory, $adminChat, $broadcast, $programDeps, $errorReports, $memeDeps, $profileIntro, $choir, $botBlocked): void {
            if ($bot->message()?->text === null) {
                return;
            }

            $chat = $bot->chat();
            if ($chat === null || $chat->type !== ChatType::PRIVATE) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            if ($botBlocked !== null) {
                $botBlocked->clearByTelegramId($telegramId);
            }

            UserIdentitySync::syncPrivilegedTelegramUser(
                $telegramId,
                trim($bot->user()?->first_name ?? ''),
                $access,
                $users,
            );

            $message = $bot->message();
            $text = trim($message->text ?? '');
            if ($text === '') {
                return;
            }
            $htmlBody = TelegramHtml::fromMessage($message);

            if (str_starts_with($text, '/')) {
                return;
            }

            if (
                $errorReports !== null
                && ErrorReportHandler::handleFlowMessage($bot, $schedule->flows, $errorReports, $telegramId, $text)
            ) {
                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null) {
                return;
            }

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
                if (StartHandler::isRegistrationIncomplete($user)) {
                    self::handleRegistrationName($bot, $texts, $users, $user, $text);

                    return;
                }

                ExcludedMemberFlow::notifyAndOfferReapply($bot, $texts, $user);

                return;
            }

            if ($status === UserStatus::PENDING) {
                if (StartHandler::isRegistrationIncomplete($user)) {
                    self::handleRegistrationName($bot, $texts, $users, $user, $text);

                    return;
                }

                $bot->sendMessage($texts->get('registration.pending_user'));

                return;
            }

            if ($status === UserStatus::ACTIVE) {
                if (in_array($text, MenuKeyboard::allMenuLabels($texts), true)) {
                    self::clearActiveFlows($telegramId, $schedule, $attendance, $materials, $payments, $broadcast, $memeDeps);
                    MenuActionDispatcher::dispatchMenuByLabel(
                        $bot,
                        $texts,
                        $users,
                        $access,
                        $schedule,
                        $attendance,
                        $payments,
                        $materials,
                        $adminHistory,
                        $adminChat,
                        $broadcast,
                        $programDeps,
                        $memeDeps,
                        $profileIntro,
                        $choir,
                        $user,
                        $text,
                    );

                    return;
                }

                if ($memeDeps !== null && MemeDaySettingsAdminHandler::handleFlowMessage($bot, $memeDeps, $telegramId, $text)) {
                    return;
                }

                if ($memeDeps !== null && MemeAdminHandler::handleFlowMessage($bot, $memeDeps, $telegramId, $text)) {
                    return;
                }

                if ($adminChat !== null && $telegramId !== null && AdminChatOwnerHandler::handleFlowMessage(
                    $bot,
                    $adminChat,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($payments !== null && $telegramId !== null && PaymentReminderTextAdminHandler::handleFlowMessage(
                    $bot,
                    $payments,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($payments !== null && $telegramId !== null && PaymentMemberHandler::handleFlowMessage(
                    $bot,
                    $payments,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($telegramId !== null && AttendanceMemberHandler::handleFlowMessage(
                    $bot,
                    $attendance,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($choir !== null && $telegramId !== null && ChoirSectionHandler::handleFlowMessage(
                    $bot,
                    $choir,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($profileIntro !== null && $telegramId !== null && ProfileExtendedHandler::handleFlowMessage(
                    $bot,
                    $profileIntro,
                    $telegramId,
                    $text,
                    $htmlBody,
                )) {
                    return;
                }

                if ($telegramId !== null && ProfileHandler::handleFlowMessage(
                    $bot,
                    $texts,
                    $users,
                    $schedule->flows,
                    $telegramId,
                    $text,
                    $schedule->interactiveMenus,
                )) {
                    return;
                }

                if ($materials !== null && $telegramId !== null && MaterialsFlowHandler::handleFlowMessage(
                    $bot,
                    $materials,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($materials !== null && $telegramId !== null && SongMemberHandler::handleFlowMessage(
                    $bot,
                    $materials,
                    $materials->delivery,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($broadcast !== null && $telegramId !== null && BroadcastWizardHandler::handleFlowMessage(
                    $bot,
                    $broadcast,
                    $access,
                    $telegramId,
                    $text,
                    $bot->chatId(),
                    $htmlBody,
                )) {
                    return;
                }

                if ($broadcast !== null && $telegramId !== null && BroadcastRecipientHandler::handleFlowMessage(
                    $bot,
                    $broadcast,
                    $telegramId,
                    $text,
                )) {
                    return;
                }

                if ($programDeps !== null && $telegramId !== null && ProgramAdminHandler::handleFlowMessage(
                    $bot,
                    $programDeps,
                    $access,
                    $telegramId,
                    $text,
                    $bot->chatId(),
                )) {
                    return;
                }

                if ($telegramId !== null && ScheduleAdminHandler::handleFlowMessage(
                    $bot,
                    $texts,
                    $schedule->config,
                    $schedule->rehearsals,
                    $schedule->templates,
                    $schedule->flows,
                    $schedule->generator,
                    $schedule->broadcast,
                    $schedule->settings,
                    $telegramId,
                    $text,
                    $bot->chatId(),
                    $access,
                    $users,
                    $schedule->interactiveMenus,
                )) {
                    return;
                }

                if (
                    MenuKeyboard::isPrivateChat($bot)
                    && !in_array($text, MenuKeyboard::allMenuLabels($texts), true)
                ) {
                    MenuReplyHelper::sendWithMenu($bot, $texts, $user, $texts->get('common.unknown_menu_hint'));
                }

                return;
            }
        });
    }

    private static function clearActiveFlows(
        ?int $telegramId,
        ScheduleDeps $schedule,
        AttendanceDeps $attendance,
        ?MaterialsDeps $materials,
        ?PaymentDeps $payments = null,
        ?BroadcastDeps $broadcast = null,
        ?MemeDeps $memeDeps = null,
    ): void {
        if ($telegramId === null) {
            return;
        }

        $schedule->flows->clear($telegramId);
        $attendance->flows->clear($telegramId);
        if ($materials !== null) {
            $materials->flows->clear($telegramId);
        }
        if ($payments !== null) {
            $payments->flows->clear($telegramId);
        }
        if ($broadcast !== null) {
            $broadcast->flows->clear($telegramId);
        }
        if ($memeDeps !== null) {
            $memeDeps->flows->clear($telegramId);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function handleRegistrationName(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        array $user,
        string $text,
    ): void {
        if (trim((string) ($user['display_name'] ?? '')) !== '') {
            $bot->sendMessage(
                text: $texts->get('common.use_part_buttons'),
                reply_markup: PartKeyboard::registration($texts),
            );

            return;
        }

        if (mb_strlen($text) < 2 || mb_strlen($text) > 100) {
            $bot->sendMessage($texts->get('common.invalid_name'));

            return;
        }

        $users->updateDisplayName((int) $user['id'], $text);
        $bot->sendMessage(
            text: $texts->get('registration.ask_part'),
            reply_markup: PartKeyboard::registration($texts),
        );
    }
}