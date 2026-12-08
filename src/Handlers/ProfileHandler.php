<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserRole;
use App\Domain\VoicePart;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserRepository;
use App\Services\AchievementService;
use App\Services\AttendanceStreakService;
use App\Services\ChoirWrappedService;
use App\Services\PartBattleService;
use App\Config;
use App\Services\VoicePartRules;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\InteractiveMenuService;
use App\Telegram\MenuKeyboard;
use App\Telegram\MenuReplyHelper;
use App\Telegram\PartKeyboard;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class ProfileHandler
{
    /**
     * @param array<string, mixed> $user
     */
    public static function openProfileFromDeps(Nutgram $bot, ProfileIntroDeps $deps, array $user): void
    {
        self::openProfile(
            $bot,
            $deps->texts,
            $deps->users,
            $user,
            $deps->interactiveMenus,
            null,
            null,
            null,
            $deps->config,
            null,
            $deps,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function openProfile(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        array $user,
        InteractiveMenuService $interactiveMenus,
        ?AttendanceStreakService $streak = null,
        ?AchievementService $achievements = null,
        ?PartBattleService $partBattle = null,
        ?Config $config = null,
        ?ChoirWrappedService $wrapped = null,
        ?ProfileIntroDeps $introDeps = null,
    ): void {
        $fresh = $users->findById((int) $user['id']) ?? $user;
        $isConductor = VoicePartRules::isConductor($fresh);

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $texts->get('profile.change_name'),
                callback_data: 'prf:nm',
            ),
        );

        if (!$isConductor) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $texts->get('profile.change_part'),
                    callback_data: 'prf:ch',
                ),
            );
        }

        $notifyOn = $users->materialNotificationsEnabled($fresh);
        $notifyLine = $notifyOn
            ? $texts->get('profile.notify_line_on')
            : $texts->get('profile.notify_line_off');
        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make(
                $notifyOn
                    ? $texts->get('profile.material_notify_on')
                    : $texts->get('profile.material_notify_off'),
                callback_data: 'prf:matn:t',
            ),
        );

        if (!$isConductor && $wrapped !== null && $config !== null) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($texts->get('wrapped.my_summary_button'), callback_data: 'prf:wr'),
            );
        }

        if ($introDeps !== null) {
            foreach (ProfileExtendedHandler::profileActionKeyboard($introDeps)->inline_keyboard ?? [] as $row) {
                $keyboard = $keyboard->addRow(...$row);
            }
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts);

        $introLines = [
            'real_name_line' => '',
            'birthday_line' => '',
            'photos_line' => '',
            'about_line' => '',
        ];
        if ($introDeps !== null) {
            $introLines = self::introProfileLines($introDeps, $fresh);
        }

        if ($isConductor) {
            $body = $texts->get('profile.card_conductor', array_merge([
                'name' => (string) ($fresh['display_name'] ?? ''),
                'notify_line' => $notifyLine,
            ], $introLines));
        } else {
            $partLabel = VoicePartRules::partLabelForDisplay($texts, $fresh) ?? $texts->get('profile.part_none');
            $body = $texts->get('profile.card', array_merge([
                'name' => (string) ($fresh['display_name'] ?? ''),
                'part' => $partLabel,
                'notify_line' => $notifyLine,
            ], $introLines));
            if ($streak !== null) {
                $section = $streak->formatProfileSection($fresh);
                if ($section !== '') {
                    $body .= "\n\n" . $section;
                }
            }
            if ($achievements !== null) {
                $section = $achievements->formatProfileSection($fresh);
                if ($section !== '') {
                    $body .= "\n\n" . $section;
                }
            }
            if ($partBattle !== null && $config !== null) {
                $line = $partBattle->formatProfileLine($fresh, $config);
                if ($line !== '') {
                    $body .= "\n" . $line;
                }
            }
        }

        if ($introDeps !== null) {
            $body .= ProfileExtendedHandler::missingRealNameHint($introDeps, $fresh);
        }

        $ownerTelegramId = (int) ($fresh['telegram_id'] ?? $bot->userId() ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $body,
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function promptOwnerPartIfNeeded(
        Nutgram $bot,
        TextRepository $texts,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): bool {
        return self::promptMissingVoicePartIfNeeded($bot, $texts, $user, $interactiveMenus);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function promptMissingVoicePartIfNeeded(
        Nutgram $bot,
        TextRepository $texts,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): bool {
        if (!VoicePartRules::requiresAssignedVoicePart($user)) {
            return false;
        }

        if (VoicePartRules::hasAssignedVoicePart($user)) {
            return false;
        }

        $prompt = ($user['role'] ?? '') === UserRole::OWNER
            ? $texts->get('profile.owner_ask_part')
            : $texts->get('profile.ask_part_required');

        $ownerTelegramId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);
        $keyboard = PartKeyboard::profile($texts, $user);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $prompt,
            $keyboard,
        );

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function sendPartPicker(
        Nutgram $bot,
        TextRepository $texts,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): void {
        if (VoicePartRules::isConductor($user)) {
            $bot->sendMessage($texts->get('profile.conductor_no_part'));

            return;
        }

        $ownerTelegramId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);
        $keyboard = PartKeyboard::profile($texts, $user);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('profile.pick_part'),
            $keyboard,
        );
    }

    public static function beginRenameFlow(
        Nutgram $bot,
        TextRepository $texts,
        UserFlowRepository $flows,
        int $telegramId,
        InteractiveMenuService $interactiveMenus,
    ): void {
        $flows->set($telegramId, 'profile_rename', []);
        $keyboard = InlineMenuHelper::appendFooter(InlineKeyboardMarkup::make(), $texts);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $telegramId,
            $texts->get('profile.ask_name'),
            $keyboard,
        );
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        UserFlowRepository $flows,
        int $telegramId,
        string $text,
        InteractiveMenuService $interactiveMenus,
    ): bool {
        $state = $flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== 'profile_rename') {
            return false;
        }

        $name = trim($text);
        $length = mb_strlen($name);
        if ($length < 1 || $length > 64) {
            $bot->sendMessage($texts->get('profile.invalid_name'));

            return true;
        }

        $user = $users->findByTelegramId($telegramId);
        if ($user === null) {
            $flows->clear($telegramId);

            return true;
        }

        $users->updateDisplayName((int) $user['id'], $name);
        $flows->clear($telegramId);
        $fresh = $users->findById((int) $user['id']) ?? $user;
        MenuReplyHelper::sendWithMenu($bot, $texts, $fresh, $texts->get('profile.name_saved'));
        self::openProfile($bot, $texts, $users, $fresh, $interactiveMenus);

        return true;
    }

    public static function handleCallback(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        UserFlowRepository $flows,
        InteractiveMenuService $interactiveMenus,
        string $data,
        int $actorTelegramId,
        ?AttendanceStreakService $streak = null,
        ?AchievementService $achievements = null,
        ?PartBattleService $partBattle = null,
        ?Config $config = null,
        ?ChoirWrappedService $wrapped = null,
        ?ProfileIntroDeps $introDeps = null,
    ): bool {
        if (!str_starts_with($data, 'prf:')) {
            return false;
        }

        if ($introDeps !== null && ProfileExtendedHandler::handleCallback($bot, $introDeps, $data, $actorTelegramId)) {
            return true;
        }

        $user = $users->findByTelegramId($actorTelegramId);
        if ($user === null) {
            $bot->answerCallbackQuery();

            return true;
        }

        if (VoicePartRules::isConductor($user) && (str_starts_with($data, 'prf:pt:') || $data === 'prf:ch')) {
            $bot->answerCallbackQuery(text: $texts->get('profile.conductor_no_part'), show_alert: true);

            return true;
        }

        if ($data === 'prf:nm') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::beginRenameFlow($bot, $texts, $flows, $actorTelegramId, $interactiveMenus);

            return true;
        }

        if ($data === 'prf:ch') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendPartPicker($bot, $texts, $user, $interactiveMenus);

            return true;
        }

        if ($data === 'prf:matn:t') {
            $next = $users->toggleMaterialNotifications((int) $user['id']);
            $bot->answerCallbackQuery(text: $next
                ? $texts->get('profile.material_notify_turned_on')
                : $texts->get('profile.material_notify_turned_off'));
            CallbackUi::clearKeyboard($bot);
            $fresh = $users->findById((int) $user['id']) ?? $user;
            self::openProfile($bot, $texts, $users, $fresh, $interactiveMenus, $streak, $achievements, $partBattle, $config, $wrapped, $introDeps);

            return true;
        }

        if ($data === 'prf:wr' || $data === 'prf:wr:cur') {
            if ($wrapped === null || $config === null) {
                $bot->answerCallbackQuery();

                return true;
            }
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $current = $wrapped->currentCalendarMonth($config);
            self::sendWrapped($bot, $texts, $users, $wrapped, $config, $user, $interactiveMenus, $current['year'], $current['month'], 'cur');

            return true;
        }

        if ($data === 'prf:wr:prev') {
            if ($wrapped === null || $config === null) {
                $bot->answerCallbackQuery();

                return true;
            }
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            $prev = $wrapped->previousCalendarMonth($config);
            self::sendWrapped($bot, $texts, $users, $wrapped, $config, $user, $interactiveMenus, $prev['year'], $prev['month'], 'prev');

            return true;
        }

        if ($data === 'prf:pt:none') {
            $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

            return true;
        }

        if (preg_match('/^prf:pt:([a-z0-9_]+)$/', $data, $m) === 1) {
            $part = $m[1];
            if (!VoicePart::isValid($part)) {
                $bot->answerCallbackQuery();

                return true;
            }

            $users->setVoicePart((int) $user['id'], $part);
            $bot->answerCallbackQuery(text: $texts->get('profile.part_saved'));
            CallbackUi::clearKeyboard($bot);
            $user = $users->findById((int) $user['id']) ?? $user;
            $bot->sendMessage(
                $texts->get('profile.part_updated', ['part' => $texts->get('parts.' . $part)]),
                reply_markup: MenuKeyboard::forCurrentChat($bot, $texts, $user),
            );

            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, string>
     */
    private static function introProfileLines(ProfileIntroDeps $deps, array $user): array
    {
        $fields = $deps->summary->myProfileFieldLines($user, true);
        $texts = $deps->texts;

        return [
            'real_name_line' => $texts->get('profile.card_real_name_line', ['value' => $fields['real_name']]),
            'birthday_line' => $texts->get('profile.card_birthday_line', ['value' => $fields['birthday']]),
            'photos_line' => $texts->get('profile.card_photos_line', ['value' => $fields['photos']]),
            'about_line' => $texts->get('profile.card_about_line', ['value' => $fields['about']]),
        ];
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendWrapped(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        ChoirWrappedService $wrapped,
        Config $config,
        array $user,
        InteractiveMenuService $interactiveMenus,
        int $year,
        int $month,
        string $view,
    ): void {
        $fresh = $users->findById((int) $user['id']) ?? $user;
        $summary = $wrapped->buildMonthlyMemberSummary($fresh, $config, $year, $month);
        $body = $wrapped->formatMonthlyMemberMessage($summary);

        $keyboard = InlineKeyboardMarkup::make();
        if ($view === 'cur') {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($texts->get('part_battle.show_previous'), callback_data: 'prf:wr:prev'),
            );
        } else {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($texts->get('part_battle.show_current'), callback_data: 'prf:wr:cur'),
            );
        }
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'prf:nm');

        $ownerTelegramId = (int) ($fresh['telegram_id'] ?? $bot->userId() ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $body,
            $keyboard,
        );
    }
}